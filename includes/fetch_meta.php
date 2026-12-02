<?php
/**
 * includes/fetch_meta.php —— 自动获取网站信息（标题 / 简介 / 图标 / 标签建议）
 *
 * 抓取策略（需求第十九章）：
 *   1) curl 优先：超时 8 秒、最多 3 次跳转、Chrome UA、CURLOPT_ENCODING 让 curl 自动解压 gzip；
 *   2) curl 不可用或失败时退回 file_get_contents（流式读取，最多读 200KB 就停）；
 *   3) 编码识别：HTTP Content-Type 的 charset → <meta charset> → 按内容猜（GBK / GB18030），统一转 UTF-8；
 *   4) 只解析 <head> 段，手写正则取 <title>、meta description、og:*、twitter:*、<link rel="icon">、keywords；
 *   5) 清洗 + 实体解码 + 截断：标题最多 100 字，简介最多 200 字，keywords 最多取 3 个当标签建议。
 *
 * 安全：
 *   - 发请求前一律过 bn_url_is_safe()（禁 127.0.0.1 / localhost / 10.x / 172.16-31.x / 192.168.x / 169.254.x 等）；
 *   - 不再做同域名抓取限速（已按要求移除）：批量补图标会连续请求同一域名，注意别被目标站封 IP；
 *   - 图标下载只接受 100KB 以内的 png / jpg / gif / webp / ico，
 *     刻意「不」落盘 svg —— 同源 SVG 存在被当成脚本解析的风险，SVG 图标退化为方案 A（只存远程地址）。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_FETCH_META_LOADED')) {
    return;
}
define('BN_FETCH_META_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/http.php';

/** 抓取正文的上限：200KB（需求写死了这个值） */
const BN_FETCH_MAX_BYTES = 204800;

// ===========================================================================
// 1. HTTP 抓取（网络层见 includes/http.php）
//
// 这里只保留一个薄封装：抓取正文的细节（逐跳 SSRF 校验、跳转上限、gzip、
// 正文上限）全部在 bn_http_request() 里，和链接检测共用同一套实现。
// ===========================================================================

/**
 * 抓取一个 URL 的原始内容（不做编码转换，二进制也能取）。
 *
 * @return array{ok: bool, body: string, code: int, final_url: string, content_type: string, msg: string, truncated: bool}
 */
function bn_http_get(string $url, int $timeout = 8, int $maxBytes = BN_FETCH_MAX_BYTES): array
{
    $r = bn_http_request($url, [
        'method'   => 'GET',
        'timeout'  => $timeout,
        'maxBytes' => $maxBytes,
        'wantBody' => true,
        'follow'   => true,
    ]);
    return [
        'ok'           => (bool) $r['ok'],
        'body'         => (string) $r['body'],
        'code'         => (int) $r['code'],
        'final_url'    => (string) $r['final_url'],
        'content_type' => (string) $r['content_type'],
        'msg'          => (string) $r['msg'],
        'truncated'    => (bool) $r['truncated'],
    ];
}

// ===========================================================================
// 2. 编码识别与转换（UTF-8 / GBK / GB2312 → UTF-8）
// ===========================================================================

/** 从 HTTP 头或 <meta> 里猜字符集，猜不到返回空串 */
function bn_detect_charset(string $html, string $contentType = ''): string
{
    if (preg_match('#charset\s*=\s*["\']?([a-zA-Z0-9_\-]+)#i', $contentType, $m)) {
        return strtoupper($m[1]);
    }
    $head = substr($html, 0, 4096);
    if (preg_match('#<meta[^>]+charset\s*=\s*["\']?([a-zA-Z0-9_\-]+)#i', $head, $m)) {
        return strtoupper($m[1]);
    }
    return '';
}

/** 用 mbstring 做一次编码转换（mbstring 是硬依赖，不再需要 iconv 兜底） */
function bn_convert_encoding(string $s, string $from): string
{
    if ($from === '') {
        return $s;
    }
    $r = @mb_convert_encoding($s, 'UTF-8', $from);
    return is_string($r) && $r !== '' ? $r : $s;
}

/** 把抓到的 HTML 统一转成 UTF-8 */
function bn_html_to_utf8(string $html, string $contentType = ''): string
{
    if ($html === '') {
        return '';
    }
    if (str_starts_with($html, "\xEF\xBB\xBF")) {
        $html = substr($html, 3);
    }
    $charset = bn_detect_charset($html, $contentType);
    $validUtf8 = mb_check_encoding($html, 'UTF-8');

    if ($charset === '' || in_array($charset, ['UTF8', 'UTF-8', 'UTF'], true)) {
        return $validUtf8 ? $html : bn_convert_encoding($html, 'GB18030');
    }
    if (in_array($charset, ['GB2312', 'GBK', 'GB18030'], true)) {
        return bn_convert_encoding($html, 'GB18030');
    }
    return $html;
}

// ===========================================================================
// 3. HTML 解析（手写正则，只啃 <head>）
// ===========================================================================

/**
 * 从单个 HTML 标签里取某个属性的值（只给正则兜底解析器用）。
 * 支持双引号 / 单引号 / 不带引号三种写法，也不要求属性顺序 —— 真实站点里
 * <link href="..." rel="icon"> 这种反着写的情况很常见。
 */
function bn_tag_attr(string $tag, string $name): string
{
    $re = '#\b' . preg_quote($name, '#') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))#i';
    if (preg_match($re, $tag, $m) !== 1) {
        return '';
    }
    foreach ([1, 2, 3] as $idx) {
        if (isset($m[$idx]) && $m[$idx] !== '') {
            return $m[$idx];
        }
    }
    return '';
}

function bn_meta_content(string $tag): string
{
    if (preg_match('#content\s*=\s*["\'](.*?)["\']#is', $tag, $m)) {
        return $m[1];
    }
    if (preg_match('#content\s*=\s*([^\s>]+)#is', $tag, $m)) {
        return $m[1];
    }
    return '';
}

/** 清洗文本：实体解码 + 折叠空白 + 去首尾空白（mb_trim 连全角空格一起处理） */
function bn_clean_text(string $s): string
{
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/u', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return mb_trim($s);
}

/**
 * 给候选图标打分，返回最优的那个 href（没有合适的返回 '/favicon.ico'）。
 *
 * 打分规则（0.x 时代就定下的，实测最稳）：
 *   apple-touch-icon 3 分 > rel="icon" 2 分；位图（png/ico/jpg/webp/gif）+1，SVG -1。
 * mask-icon 是 Safari 的遮罩图，data: 是内联 base64，两者都直接跳过。
 *
 * @param array<int, array{0: string, 1: string}> $candidates [rel, href] 列表
 */
function bn_choose_icon(array $candidates): string
{
    $icon = '';
    $bestScore = -1;
    foreach ($candidates as [$rel, $href]) {
        $rel = strtolower($rel);
        if ($rel === '' || $href === '' || str_contains($rel, 'mask-icon') || str_starts_with($href, 'data:')) {
            continue;
        }
        if (str_contains($rel, 'apple-touch-icon')) {
            $score = 3;
        } elseif (preg_match('#\bicon\b#', $rel) === 1) {
            $score = 2;
        } else {
            continue;
        }
        if (preg_match('#\.(png|ico|jpe?g|webp|gif)(\?|$)#i', $href) === 1) {
            $score += 1;                  // 位图更可靠
        } elseif (preg_match('#\.svg(\?|$)#i', $href) === 1) {
            $score -= 1;                  // SVG 不一定能当图标显示
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $icon = $href;
        }
    }
    return $icon !== '' ? $icon : '/favicon.ico';
}

/**
 * 解析 HTML 里的元信息。
 *
 * PHP 8.4 的 Dom\HTMLDocument 是 WHATWG 规范的 HTML5 解析器：
 * 标签大小写、属性顺序、缺闭合、实体、<base> 全都按浏览器的方式处理，
 * 比手写正则稳得多，所以优先走它；ext-dom 没开时才退回下面的正则解析器。
 *
 * @return array{title: string, description: string, tags: array, icon: string, base: string}
 */
function bn_parse_html_meta(string $html, string $baseUrl): array
{
    return class_exists(Dom\HTMLDocument::class)
        ? bn_parse_html_meta_dom($html, $baseUrl)
        : bn_parse_html_meta_regex($html, $baseUrl);
}

/** Dom\HTMLDocument 版解析器（PHP 8.4+，推荐路径） */
function bn_parse_html_meta_dom(string $html, string $baseUrl): array
{
    $out = ['title' => '', 'description' => '', 'tags' => [], 'icon' => '/favicon.ico', 'base' => $baseUrl];
    if (trim($html) === '') {
        return $out;
    }
    try {
        // 只允许这几个标志：LIBXML_NOERROR / LIBXML_COMPACT / LIBXML_HTML_NOIMPLIED / Dom\HTML_NO_DEFAULT_NS，
        // 传 LIBXML_NOWARNING 之类会直接抛 ValueError。
        $doc = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8');
    } catch (Throwable $e) {
        bn_log_error('抓取', 'HTML5 解析失败，改用正则解析：' . $e->getMessage());
        return bn_parse_html_meta_regex($html, $baseUrl);
    }

    // ---- 标题：<title> 优先，其次 og:title / twitter:title ----
    $titleEl = $doc->querySelector('title');
    $title = $titleEl !== null ? (string) $titleEl->textContent : '';

    // ---- 简介 / 关键词 ----
    $desc = '';
    $keywords = '';
    foreach ($doc->querySelectorAll('meta') as $meta) {
        $name = strtolower(trim((string) ($meta->getAttribute('name') ?? '')));
        if ($name === '') {
            $name = strtolower(trim((string) ($meta->getAttribute('property') ?? '')));
        }
        $content = (string) ($meta->getAttribute('content') ?? '');
        if ($name === '' || $content === '') {
            continue;
        }
        if ($title === '' && in_array($name, ['og:title', 'twitter:title'], true)) {
            $title = $content;
        }
        if ($desc === '' && in_array($name, ['description', 'og:description', 'twitter:description'], true)) {
            $desc = $content;
        }
        if ($keywords === '' && $name === 'keywords') {
            $keywords = $content;
        }
    }

    $tags = [];
    if ($keywords !== '') {
        $kw = str_replace(['，', ';', '；', '|', '、'], ',', $keywords);
        foreach (bn_tags_array($kw) as $t) {
            $tags[] = $t;
            if (count($tags) >= 3) {
                break;
            }
        }
    }

    // ---- <base href> 会影响相对图标地址的解析 ----
    $baseEl = $doc->querySelector('base[href]');
    if ($baseEl !== null) {
        $href = trim((string) $baseEl->getAttribute('href'));
        if ($href !== '') {
            $out['base'] = bn_absolutize($baseUrl, $href);
        }
    }

    // ---- 图标 ----
    $candidates = [];
    foreach ($doc->querySelectorAll('link') as $link) {
        $candidates[] = [
            (string) ($link->getAttribute('rel') ?? ''),
            (string) ($link->getAttribute('href') ?? ''),
        ];
    }

    $out['title'] = $title;
    $out['description'] = $desc;
    $out['tags'] = $tags;
    $out['icon'] = bn_choose_icon($candidates);
    return $out;
}

/** 正则兜底解析器（ext-dom 未开启时用；只啃 <head> 的前 64KB） */
function bn_parse_html_meta_regex(string $html, string $baseUrl): array
{
    // 只解析 <head>，能显著提速（正文里也常有 og:xxx，但那不是我们要的）
    $head = $html;
    if (preg_match('#<head[^>]*>(.*?)</head>#is', $html, $m)) {
        $head = $m[1];
    }
    if (strlen($head) > 65536) {
        $head = substr($head, 0, 65536);
    }
    // <base href> 会影响相对图标地址的解析
    $base = $baseUrl;
    if (preg_match('#<base[^>]+href\s*=\s*["\']([^"\']+)["\']#i', $head, $m)) {
        $base = bn_absolutize($baseUrl, $m[1]);
    }

    // ---- 标题：<title> 优先，其次 og:title / twitter:title ----
    $title = '';
    if (preg_match('#<title[^>]*>(.*?)</title>#is', $head, $m)) {
        $title = $m[1];
    }
    if (trim($title) === '') {
        foreach ([
            '#<meta[^>]+property\s*=\s*["\']og:title["\'][^>]*>#i',
            '#<meta[^>]+name\s*=\s*["\']twitter:title["\'][^>]*>#i',
        ] as $re) {
            if (preg_match($re, $head, $m)) {
                $title = bn_meta_content($m[0]);
                break;
            }
        }
    }

    // ---- 简介：description → og:description → twitter:description ----
    $desc = '';
    foreach ([
        '#<meta[^>]+name\s*=\s*["\']description["\'][^>]*>#i',
        '#<meta[^>]+property\s*=\s*["\']og:description["\'][^>]*>#i',
        '#<meta[^>]+name\s*=\s*["\']twitter:description["\'][^>]*>#i',
    ] as $re) {
        if (preg_match($re, $head, $m)) {
            $desc = bn_meta_content($m[0]);
            if (trim($desc) !== '') {
                break;
            }
        }
    }

    // ---- 关键词 → 标签建议（最多 3 个） ----
    $tags = [];
    if (preg_match('#<meta[^>]+name\s*=\s*["\']keywords["\'][^>]*>#i', $head, $m)) {
        $kw = str_replace(['，', ';', '；', '|', '、'], ',', bn_meta_content($m[0]));
        foreach (bn_tags_array($kw) as $t) {
            $tags[] = $t;
            if (count($tags) >= 3) {
                break;
            }
        }
    }

    // ---- 图标 ----
    // 逐个 <link> 拆开，统一交给 bn_choose_icon() 打分。
    $candidates = [];
    if (preg_match_all('#<link\b[^>]*>#i', $head, $bnLinks) > 0) {
        foreach ($bnLinks[0] as $bnTag) {
            $candidates[] = [bn_tag_attr($bnTag, 'rel'), bn_tag_attr($bnTag, 'href')];
        }
    }

    return ['title' => $title, 'description' => $desc, 'tags' => $tags, 'icon' => bn_choose_icon($candidates), 'base' => $base];
}

// ===========================================================================
// 5. 对外主函数
// ===========================================================================

/**
 * 抓取一个网址的元信息。
 *
 * 图标只保存远程地址（icon_url），不再下载到本地 —— 这样不占空间，也不会因为
 * 图片下载失败而多一次超时。
 *
 * @return array{ok: bool, title: string, description: string, icon_url: string, icon_local: string, tags: array, msg: string}
 */
function fetch_meta(string $url): array
{
    $result = [
        'ok'          => false,
        'title'       => '',
        'description' => '',
        'icon_url'    => '',
        'icon_local'  => '',
        'tags'        => [],
        'msg'         => '',
    ];

    // 后台可以一键关闭抓取。放在最外层统一判断，
    // bookmark_save（快速添加）、enrich_one（批量补图标）等所有调用方都会遵守。
    if (!setting_bool('fetch_meta_enabled', true)) {
        $result['msg'] = '管理员已关闭「自动获取网站信息」功能';
        return $result;
    }

    $url = bn_normalize_input_url($url);
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        $result['msg'] = '网址格式不正确';
        return $result;
    }
    if (!bn_url_is_safe($url)) {
        $result['msg'] = '不支持抓取内网或本机地址';
        return $result;
    }

    $timeout = setting_int('fetch_timeout', 8);
    $r = bn_http_get($url, $timeout, BN_FETCH_MAX_BYTES);
    if (!$r['ok']) {
        $result['msg'] = $r['msg'] !== '' ? $r['msg'] : '抓取失败';
        return $result;
    }

    $html = bn_html_to_utf8($r['body'], (string) $r['content_type']);
    $finalUrl = $r['final_url'] !== '' ? $r['final_url'] : $url;
    $meta = bn_parse_html_meta($html, $finalUrl);

    $result['ok'] = true;
    $result['title'] = bn_str_limit(bn_clean_text((string) $meta['title']), 100);
    $result['description'] = bn_str_limit(bn_clean_text((string) $meta['description']), 200);
    $result['tags'] = array_slice(array_values((array) $meta['tags']), 0, 3);
    if ($result['title'] === '') {
        $result['title'] = bn_url_host($url);   // 抓不到标题就用域名兜底
    }

    $iconUrl = bn_absolutize((string) ($meta['base'] ?? $finalUrl), (string) $meta['icon']);
    if ($iconUrl !== '' && preg_match('#^https?://#i', $iconUrl)) {
        $result['icon_url'] = $iconUrl;
    }

    return $result;
}
