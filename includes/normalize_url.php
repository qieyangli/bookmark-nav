<?php
/**
 * includes/normalize_url.php —— URL 规范化
 *
 * 用途：判断「两条链接是不是同一个站点资源」，用于重复检测、导入去重。
 * 重要约定：本文件只产出「比较用的规范形式」，绝不修改数据库里存的原始 URL。
 *
 * 规范化规则（需求 20.7）：
 *   1) scheme 和 host 转小写
 *   2) 去掉 host 的 www. 前缀
 *   3) 去掉默认端口（http:80 / https:443）
 *   4) 去掉 #锚点
 *   5) 去掉追踪参数：utm_* 全部、fbclid、gclid、spm 系列、from、ref、share_* 等
 *      刻意保留 t / si —— 它们常被用作分页、时间点或分享标识，去掉会把不同资源误判成重复
 *   6) 去掉路径末尾多余的 /
 *   7) 查询参数按 key 排序后重新拼接
 *   8) 刻意「不」统一 http 和 https —— 有些站点两者行为不同，合并会误伤
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_NORMALIZE_LOADED')) {
    return;
}
define('BN_NORMALIZE_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';

/** 需要整类丢弃的参数名前缀 */
function bn_tracking_prefixes(): array
{
    return ['utm_'];
}

/** 需要精确丢弃的参数名（全部按小写比较） */
function bn_tracking_params(): array
{
    return [
        'fbclid', 'gclid', 'dclid', 'msclkid', 'yclid', 'igshid', 'mc_eid', 'mc_cid',
        'spm', 'spm_id_from', 'scm', 'from', 'from_source', 'ref', 'refer', 'referer',
        'referrer', 'source', 'src', 'share_source', 'share_medium', 'share_medium_id',
        'share_plat', 'share_platform', 'share_tag', 'share_token', 'share_uid',
        'vd_source', 'buvid', 'seid', 'timestamp', '_t', '_time', 'wt_mc',
        'hmsr', 'hmpl', 'hmcu', 'hmkw', 'hmci', 'weibo_id', 'gsid',
    ];
}

/**
 * 规范化查询串：拆成键值对 → 丢追踪参数 → 按 key 排序 → 重新拼回。
 * 注意 usort 在 PHP 8.0 起就是稳定排序（8.4 自然也稳定），所以同 key 的多个值会保持原顺序。
 */
function normalize_url_query(string $query): string
{
    if ($query === '') {
        return '';
    }
    // 丢弃表只建一次：原来每个查询参数都要重建这 40 项的数组并做一次线性 in_array，
    // 导入 / 判重时（每条 URL 都要过一遍）是纯重复计算。flip 成查找表后是 O(1)。
    static $dropSet = null;
    $dropSet ??= array_flip(array_map('strtolower', bn_tracking_params()));
    $prefixes = bn_tracking_prefixes();

    $pairs = [];
    foreach (explode('&', $query) as $chunk) {
        if ($chunk === '') {
            continue;
        }
        $kv = explode('=', $chunk, 2);
        $key = urldecode($kv[0]);
        $val = isset($kv[1]) ? urldecode($kv[1]) : '';
        $lower = strtolower($key);

        $skip = isset($dropSet[$lower]);
        if (!$skip) {
            foreach ($prefixes as $p) {
                if (str_starts_with($lower, $p)) {
                    $skip = true;
                    break;
                }
            }
        }
        if ($skip) {
            continue;
        }
        $pairs[] = [$key, $val];
    }
    if ($pairs === []) {
        return '';
    }

    usort($pairs, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));

    $out = [];
    foreach ($pairs as [$k, $v]) {
        $out[] = $v === '' ? rawurlencode($k) : rawurlencode($k) . '=' . rawurlencode($v);
    }
    return implode('&', $out);
}

/**
 * 规范化一个 URL。
 * 解析不了（比如用户手输的半截地址）时退化成「小写 + 去尾斜杠」，仍然可用于粗略比较。
 */
function normalize_url(string $url): string
{
    $url = mb_trim($url);
    if ($url === '') {
        return '';
    }
    $p = @parse_url($url);
    if (!is_array($p) || empty($p['host'])) {
        return strtolower(rtrim($url, '/'));
    }

    $scheme = strtolower((string) ($p['scheme'] ?? 'http'));
    $host = strtolower((string) $p['host']);
    if (str_starts_with($host, 'www.')) {
        $host = substr($host, 4);
    }

    // 去默认端口
    $portPart = '';
    $port = isset($p['port']) ? (int) $p['port'] : 0;
    $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);
    if ($port > 0 && !$isDefaultPort) {
        $portPart = ':' . $port;
    }

    // 用户名密码（很少见，但保留以免把带 basic auth 的地址误判成同一个）
    $auth = '';
    if (isset($p['user'])) {
        $auth = (string) $p['user'];
        if (isset($p['pass'])) {
            $auth .= ':' . (string) $p['pass'];
        }
        $auth .= '@';
    }

    // 去末尾多余的斜杠（#锚点直接丢弃，不参与拼接）
    $path = rtrim((string) ($p['path'] ?? ''), '/');

    $query = isset($p['query']) ? normalize_url_query((string) $p['query']) : '';

    $out = $scheme . '://' . $auth . $host . $portPart . $path;
    if ($query !== '') {
        $out .= '?' . $query;
    }
    return $out;
}

/**
 * URL 的稳定指纹：sha256(规范化后的 URL)。
 *
 * 只用于重复检测 / 导入去重的索引列，数据库里保存的原始 URL 不受影响。
 * 空地址返回空串，便于和「还没回填」的历史数据区分。
 */
function bn_url_key(string $url): string
{
    $normalized = normalize_url($url);
    return $normalized === '' ? '' : hash('sha256', $normalized);
}


