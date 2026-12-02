<?php
/**
 * includes/http.php —— 服务端发起的 HTTP 请求（唯一实现）
 *
 * 以前这套逻辑写了两遍：includes/check_url.php 一份（HEAD 取状态码）、
 * includes/fetch_meta.php 一份（GET 取正文）。跳转上限、UA、SSL 选项、逐跳 SSRF 校验
 * 全是复制的，改一处漏一处就会出安全问题。现在统一到这里，调用方只描述「要什么」：
 *
 *   bn_http_request($url, method: 'HEAD', timeout: 4)                        → 只看状态码
 *   bn_http_request($url, timeout: 8, maxBytes: 204800, wantBody: true)      → 要正文
 *
 * 安全约定（不因为是内部函数就放松）：
 *   - 只允许 http / https；
 *   - **每一跳**都重新做 bn_url_is_safe()（公网地址 302 到 127.0.0.1 是最经典的绕过）；
 *   - curl 额外限制 CURLOPT_PROTOCOLS_STR，只放行 http/https；
 *   - 正文有硬上限，读满即停（truncated = true），不会把整站拉进内存。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_HTTP_LOADED')) {
    return;
}
define('BN_HTTP_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';

/** 最多跟随几次跳转（检测与抓取共用同一个上限） */
const BN_HTTP_MAX_REDIRECTS = 3;

/** 浏览器形态的请求头：不少站点（尤其国内政务 / 门户）缺 Accept 就直接 403 */
function bn_http_headers(): array
{
    return [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
        'Upgrade-Insecure-Requests: 1',
        'Cache-Control: no-cache',
    ];
}

/**
 * 发一次请求并逐跳跟随跳转。
 *
 * @param array{
 *   method?: string,        // GET（默认）/ HEAD
 *   timeout?: int,          // 单跳超时（秒），默认 8
 *   maxBytes?: int,         // 正文上限，默认 200KB；HEAD 忽略
 *   wantBody?: bool,        // 是否收集正文，默认 true；HEAD 自动为 false
 *   follow?: bool,          // 是否跟随跳转，默认 true
 *   maxRedirects?: int      // 默认 BN_HTTP_MAX_REDIRECTS
 * } $opts
 * @return array{ok: bool, code: int, body: string, content_type: string, final_url: string, location: string, truncated: bool, msg: string}
 */
function bn_http_request(string $url, array $opts = []): array
{
    $method = strtoupper((string) ($opts['method'] ?? 'GET'));
    $head = $method === 'HEAD';
    $timeout = max(2, min(30, (int) ($opts['timeout'] ?? 8)));
    $maxBytes = max(1024, min(2097152, (int) ($opts['maxBytes'] ?? 204800)));
    $wantBody = !$head && (($opts['wantBody'] ?? true) === true);
    $follow = ($opts['follow'] ?? true) === true;
    $maxRedirects = max(0, min(5, (int) ($opts['maxRedirects'] ?? BN_HTTP_MAX_REDIRECTS)));

    $out = [
        'ok'           => false,
        'code'         => 0,
        'body'         => '',
        'content_type' => '',
        'final_url'    => $url,
        'location'     => '',
        'truncated'    => false,
        'msg'          => '',
    ];

    $current = $url;
    $hops = $follow ? $maxRedirects : 0;

    for ($hop = 0; $hop <= $hops; $hop++) {
        if (!preg_match('#^https?://#i', $current)) {
            $out['msg'] = '只支持 http / https 地址';
            return $out;
        }
        if (!bn_url_is_safe($current)) {
            $out['msg'] = '不支持抓取内网或本机地址';
            return $out;
        }

        $r = bn_http_once($current, $head, $timeout, $wantBody ? $maxBytes : 0);
        $out['final_url'] = $current;
        $out['code'] = $r['code'];
        $out['content_type'] = $r['content_type'];
        $out['location'] = $r['location'];
        $out['truncated'] = $r['truncated'];

        // 跳转：自己跟，每一跳回到循环开头重新校验
        if ($follow && in_array($r['code'], [301, 302, 303, 307, 308], true) && $r['location'] !== '') {
            $next = bn_absolutize($current, $r['location']);
            if (!preg_match('#^https?://#i', $next)) {
                $out['msg'] = '跳转目标不是 http / https 地址';
                return $out;
            }
            $current = $next;
            continue;
        }

        if ($r['code'] === 0) {
            $out['msg'] = $r['msg'] !== '' ? $r['msg'] : '目标地址没有响应';
            return $out;
        }
        if ($wantBody) {
            if ($r['code'] >= 400) {
                $out['msg'] = '目标站点返回 HTTP ' . $r['code'];
                return $out;
            }
            if ($r['body'] === '') {
                $out['msg'] = '目标页面内容为空';
                return $out;
            }
            $out['body'] = $r['body'];
            $out['ok'] = true;
            return $out;
        }

        // 只看状态码：拿到任何有效码都算成功（404 也是有效结论）
        $out['ok'] = true;
        return $out;
    }

    $out['msg'] = '跳转次数过多（超过 ' . $maxRedirects . ' 次）';
    return $out;
}

/**
 * 单跳请求（不跟随跳转）。curl 优先，缺失时用流封装 / get_headers() 兜底。
 *
 * @param int $maxBytes 0 表示不要正文
 * @return array{code: int, body: string, content_type: string, location: string, truncated: bool, msg: string}
 */
function bn_http_once(string $url, bool $head, int $timeout, int $maxBytes): array
{
    if (function_exists('curl_init')) {
        $r = bn_http_curl($url, $head, $timeout, $maxBytes);
        if ($r['code'] > 0 || $r['msg'] === '') {
            return $r;
        }
        $curlError = $r['msg'];
    } else {
        $curlError = '';
    }

    // HEAD 且没有 curl：get_headers() 最省事
    if ($head && function_exists('get_headers')) {
        $r = bn_http_headers_only($url, $timeout);
        if ($r['code'] > 0 || $curlError === '') {
            return $r;
        }
    }

    $r = bn_http_stream($url, $head, $timeout, $maxBytes);
    if ($r['code'] === 0 && $r['msg'] === '' && $curlError !== '') {
        $r['msg'] = $curlError;
    }
    return $r;
}

/**
 * curl 单跳。
 *
 * @return array{code: int, body: string, content_type: string, location: string, truncated: bool, msg: string}
 */
function bn_http_curl(string $url, bool $head, int $timeout, int $maxBytes): array
{
    $out = ['code' => 0, 'body' => '', 'content_type' => '', 'location' => '', 'truncated' => false, 'msg' => ''];
    $ch = curl_init($url);
    if ($ch === false) {
        $out['msg'] = 'curl 初始化失败';
        return $out;
    }

    $body = '';
    $truncated = false;
    $location = '';
    $wantsBody = !$head && $maxBytes > 0;

    $conf = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_HEADER         => false,
        CURLOPT_NOBODY         => $head,
        CURLOPT_FOLLOWLOCATION => false,   // 跳转自己跟，逐跳做 SSRF 校验
        CURLOPT_MAXREDIRS      => 0,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => BN_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => false,   // 免费空间证书库常年过期，否则会把好站点判成异常
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_ENCODING       => '',      // 让 curl 自己声明支持的压缩并自动解压
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
            if (preg_match('#^Location:\s*(.+)$#i', mb_trim($line), $m) === 1) {
                $location = mb_trim($m[1]);
            }
            return strlen($line);
        },
    ];
    if ($wantsBody) {
        $conf[CURLOPT_HTTPHEADER] = bn_http_headers();
        $conf[CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (&$body, &$truncated, $maxBytes): int {
            $body .= $chunk;
            if (strlen($body) >= $maxBytes) {
                $body = substr($body, 0, $maxBytes);
                $truncated = true;   // 内容被截断，调用方据此放弃
                return 0;            // 返回 0 让 curl 报 CURLE_WRITE_ERROR，这是我们主动截断
            }
            return strlen($chunk);
        };
    } elseif (!$head) {
        $conf[CURLOPT_HTTPHEADER] = bn_http_headers();
    }

    curl_setopt_array($ch, $conf);
    bn_curl_limit_protocols($ch);
    curl_exec($ch);
    $errno = curl_errno($ch);
    $out['code'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $out['content_type'] = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $out['truncated'] = $truncated;
    // PHP 8.5 起 curl_close() 已弃用；它自 8.0 起就是空操作，句柄交给 GC 即可。

    // 23 = CURLE_WRITE_ERROR，是我们主动截断造成的，不算失败
    if ($errno !== 0 && $errno !== 23 && $out['code'] === 0) {
        $out['msg'] = '请求失败（curl 错误码 ' . $errno . '）';
        return $out;
    }
    $out['body'] = $body;
    $out['location'] = $location;
    if ($out['code'] === 0) {
        $out['msg'] = '目标地址没有响应';
    }
    return $out;
}

/**
 * get_headers() 单跳（仅 HEAD、无 curl 时使用）。
 *
 * @return array{code: int, body: string, content_type: string, location: string, truncated: bool, msg: string}
 */
function bn_http_headers_only(string $url, int $timeout): array
{
    $out = ['code' => 0, 'body' => '', 'content_type' => '', 'location' => '', 'truncated' => false, 'msg' => ''];
    if (!(bool) ini_get('allow_url_fopen')) {
        $out['msg'] = '服务器关闭了 allow_url_fopen，且 curl 不可用';
        return $out;
    }
    $ctx = stream_context_create(['http' => [
        'method'          => 'HEAD',
        'timeout'         => $timeout,
        'follow_location' => 0,   // 跳转由 bn_http_request() 逐跳校验
        'max_redirects'   => 0,
        'user_agent'      => BN_USER_AGENT,
        'ignore_errors'   => true,
    ]]);
    $headers = @get_headers($url, true, $ctx);
    if (!is_array($headers)) {
        $out['msg'] = '无法打开目标地址';
        return $out;
    }
    foreach ($headers as $k => $v) {
        if (is_int($k) && is_string($v) && preg_match('#^HTTP/\S+\s+(\d{3})#', $v, $m)) {
            $out['code'] = (int) $m[1];
        } elseif (is_string($k) && strtolower($k) === 'location' && is_string($v)) {
            $out['location'] = $v;
        } elseif (is_string($k) && strtolower($k) === 'content-type' && is_string($v)) {
            $out['content_type'] = $v;
        }
    }
    if ($out['code'] === 0) {
        $out['msg'] = '目标地址没有响应';
    }
    return $out;
}

/**
 * 流封装单跳（curl 不可用时的兜底，GET / HEAD 都支持）。
 * 读到上限就停，不会把整站拉下来。
 *
 * @return array{code: int, body: string, content_type: string, location: string, truncated: bool, msg: string}
 */
function bn_http_stream(string $url, bool $head, int $timeout, int $maxBytes): array
{
    $out = ['code' => 0, 'body' => '', 'content_type' => '', 'location' => '', 'truncated' => false, 'msg' => ''];
    if (!(bool) ini_get('allow_url_fopen')) {
        $out['msg'] = '服务器关闭了 allow_url_fopen，且 curl 不可用';
        return $out;
    }

    $canGzip = function_exists('gzdecode') && !$head;
    $headers = "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8\r\n"
        . "Accept-Language: zh-CN,zh;q=0.9,en;q=0.8\r\n";
    if ($canGzip) {
        $headers .= "Accept-Encoding: gzip\r\n";
    }

    $ctx = stream_context_create(['http' => [
        'method'          => $head ? 'HEAD' : 'GET',
        'timeout'         => $timeout,
        'follow_location' => 0,   // 跳转由 bn_http_request() 逐跳校验
        'max_redirects'   => 0,
        'user_agent'      => BN_USER_AGENT,
        'ignore_errors'   => true,
        'header'          => $headers,
    ]]);
    $fp = @fopen($url, 'rb', false, $ctx);
    if ($fp === false) {
        $out['msg'] = '无法打开目标地址';
        return $out;
    }

    $body = '';
    $truncated = false;
    if (!$head && $maxBytes > 0) {
        while (!feof($fp)) {
            $chunk = fread($fp, 8192);
            if ($chunk === false) {
                break;
            }
            $body .= $chunk;
            if (strlen($body) >= $maxBytes) {
                $body = substr($body, 0, $maxBytes);
                $truncated = true;
                break;
            }
        }
    }
    fclose($fp);
    $out['truncated'] = $truncated;

    $code = 0;
    $ctype = '';
    $location = '';
    // PHP 8.5 弃用了局部魔术变量 $http_response_header；
    // http_get_last_response_headers() 是 8.4 起提供的正式替代。
    $responseHeaders = http_get_last_response_headers();
    if (is_array($responseHeaders)) {
        foreach ($responseHeaders as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $code = (int) $m[1];
            } elseif (stripos($h, 'content-type:') === 0) {
                $ctype = trim(substr($h, 13));
            } elseif (stripos($h, 'location:') === 0) {
                $location = mb_trim(substr($h, 9));
            }
        }
    }
    if ($canGzip && str_starts_with($body, "\x1f\x8b")) {
        $plain = @gzdecode($body);
        if (is_string($plain)) {
            $body = $plain;
        }
    }

    $out['body'] = $body;
    $out['code'] = $code;
    $out['content_type'] = $ctype;
    $out['location'] = $location;
    if ($code === 0) {
        $out['msg'] = '目标地址没有响应';
    }
    return $out;
}
