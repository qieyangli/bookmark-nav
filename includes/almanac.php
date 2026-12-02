<?php
/**
 * includes/almanac.php —— 今日宜忌（showapi 856-2 接口 + 本地缓存）
 *
 * 取数流程（需求第十二章）：
 *   1) 读 settings.almanac_cache。如果缓存里的 date 就是今天，直接返回，不发任何请求；
 *   2) 否则调用 https://route.showapi.com/856-2?appKey=xxx&ymd=YYYYMMDD，超时 5 秒；
 *      curl 不可用时退回 file_get_contents；两者都不可用则视为失败；
 *   3) 检查 showapi_res_body.ret_code == 0，然后抽取 yi / ji / lunar / ganzhi；
 *      showapi 不同套餐返回的嵌套层级不一样（有的在 body 根上，有的在 body.day 里），
 *      所以这里用「按 key 递归找，最多下探 3 层」的兼容写法，而不是写死路径；
 *   4) 成功就 upsert 回 settings.almanac_cache；
 *   5) 失败就记 error.log，并且：
 *        - 旧缓存存在 → 返回旧缓存，并标记 stale = true（前台会加一行「数据更新于昨日」）；
 *        - 没有旧缓存 → 返回 ok = false（前台显示「今日宜忌获取失败」，绝不显示任何本地预置词条）。
 *
 * 因为 Byethost 免费套餐没有 cron，所以触发时机就是「有人在看首页、而缓存不是今天的」。
 * 为了避免接口挂掉时每次刷新都去打一次，失败后会写一个 15 分钟的冷却时间戳。
 *
 * 安全：API Key 只存在 config/config.php 里，永远不会输出到前端。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_ALMANAC_LOADED')) {
    return;
}
define('BN_ALMANAC_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

/** 缓存有效期：同一天内直接命中，不重复请求 */
const BN_ALMANAC_CACHE_KEY = 'almanac_cache';
/** 接口失败后的冷却时间（秒），避免每次刷新都去打接口 */
const BN_ALMANAC_FAIL_COOLDOWN = 900;

/**
 * 取黄历 API Key。
 * 1.2.0 起 key 从 config/config.php 迁移到 settings 表（后台「系统设置」里填写），
 * 这里优先读 settings.almanac_api_key；旧版本仍写在 config 常量里时作为迁移兜底。
 */
function bn_almanac_api_key(): string
{
    $fromSettings = mb_trim(setting('almanac_api_key', ''));
    if ($fromSettings !== '') {
        return $fromSettings;
    }
    return defined('ALMANAC_API_KEY') ? mb_trim((string) ALMANAC_API_KEY) : '';
}

/** 是否已经配置了 API Key（后台 settings 或 config 常量任一即可） */
function bn_almanac_configured(): bool
{
    return bn_almanac_api_key() !== '';
}

/** 空的返回结构（调用方可以无脑取字段） */
function bn_almanac_empty(string $reason): array
{
    return [
        'ok'         => false,
        'stale'      => false,
        'reason'     => $reason,   // no_key / pending / failed
        'date'       => '',
        'lunar'      => '',
        'ganzhi'     => '',
        'yi'         => '',
        'ji'         => '',
        'updated_at' => 0,
    ];
}

/** 把缓存数组整理成统一返回结构 */
function bn_almanac_from_cache(array $cache, bool $stale, string $reason): array
{
    return [
        'ok'         => true,
        'stale'      => $stale,
        'reason'     => $reason,
        'date'       => (string) ($cache['date'] ?? ''),
        'lunar'      => (string) ($cache['lunar'] ?? ''),
        'ganzhi'     => (string) ($cache['ganzhi'] ?? ''),
        'yi'         => (string) ($cache['yi'] ?? ''),
        'ji'         => (string) ($cache['ji'] ?? ''),
        'updated_at' => (int) ($cache['updated_at'] ?? 0),
    ];
}

/** 读缓存，读不到或结构不对返回 null */
function bn_almanac_cache_read(): ?array
{
    $raw = setting(BN_ALMANAC_CACHE_KEY);
    if ($raw === '' || !json_validate($raw)) {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || (string) ($data['date'] ?? '') === '') {
        return null;
    }
    return $data;
}

/** 写缓存 */
function bn_almanac_cache_write(array $data): void
{
    set_setting(BN_ALMANAC_CACHE_KEY, (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** 取旧缓存的年龄描述，用于前台那行小字 */
function bn_almanac_stale_label(string $date): string
{
    if ($date === '') {
        return '数据可能已过期';
    }
    if ($date === date('Y-m-d', strtotime('-1 day'))) {
        return '数据更新于昨日';
    }
    return '数据更新于 ' . $date . '，可能已过期';
}

// ===========================================================================
// 接口调用
// ===========================================================================

/** 在数组里按 key 递归查找（最多下探 3 层）；值是数组时把里面的字符串拼起来 */
function bn_almanac_search(array $data, string $key, int $depth = 0): string
{
    if ($depth > 3) {
        return '';
    }
    if (isset($data[$key])) {
        $v = $data[$key];
        if (is_array($v)) {
            $parts = [];
            foreach ($v as $item) {
                if (is_string($item) || is_numeric($item)) {
                    $s = trim((string) $item);
                    if ($s !== '') {
                        $parts[] = $s;
                    }
                }
            }
            if ($parts !== []) {
                return implode(' ', $parts);
            }
        } elseif (is_string($v) || is_numeric($v)) {
            $s = trim((string) $v);
            if ($s !== '') {
                return $s;
            }
        }
    }
    foreach ($data as $v) {
        if (is_array($v)) {
            $found = bn_almanac_search($v, $key, $depth + 1);
            if ($found !== '') {
                return $found;
            }
        }
    }
    return '';
}

/**
 * 按候选 key 列表依次查找：返回第一个能取到值的 key 对应的内容。
 *
 * 早先用 array_find() 做「先判断再取值」，每个候选 key 都要把整个返回体遍历两遍；
 * 这里改成一次遍历拿到结果就返回，语义完全一致（同样是「第一个非空」）。
 */
function bn_almanac_pick(array $data, array $keys): string
{
    foreach ($keys as $key) {
        $found = bn_almanac_search($data, $key);
        if ($found !== '') {
            return $found;
        }
    }
    return '';
}

/**
 * 解析 showapi 返回的 JSON。
 * 解析不出来（ret_code 不等于 0、或者四个字段全空）返回 null。
 */
function bn_almanac_parse(array $json): ?array
{
    $body = $json['showapi_res_body'] ?? null;
    if (!is_array($body)) {
        return null;
    }
    if (array_key_exists('ret_code', $body) && (int) $body['ret_code'] !== 0) {
        return null;
    }

    $yi = bn_almanac_pick($body, ['yi', 'day_yi', 'yiList']);
    $ji = bn_almanac_pick($body, ['ji', 'day_ji', 'jiList']);
    $lunar = bn_almanac_pick($body, ['lunar', 'lunarCalendar', 'lunar_date', 'nongli', 'lunarDay', 'lunarMonth']);
    $ganzhi = bn_almanac_pick($body, ['ganzhi', 'ganZhi', 'dayGanZhi', 'yearGanZhi']);

    // 一个都没有说明返回结构完全不对，当作失败处理，免得把空数据缓存一整天
    if ($yi === '' && $ji === '' && $lunar === '' && $ganzhi === '') {
        return null;
    }
    return ['yi' => $yi, 'ji' => $ji, 'lunar' => $lunar, 'ganzhi' => $ganzhi];
}

/** 真正去打接口，失败返回 null */
function bn_almanac_request(string $key): ?array
{
    $base = defined('ALMANAC_API_URL') ? (string) ALMANAC_API_URL : 'https://route.showapi.com/856-2';
    $url = $base . '?appKey=' . urlencode($key) . '&ymd=' . date('Ymd');

    $raw = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 2,
                CURLOPT_USERAGENT      => BN_USER_AGENT,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ]);
            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            // PHP 8.5 起 curl_close() 已弃用；自 8.0 起它就是空操作。
            if ($errno === 0 && $code < 400 && is_string($body)) {
                $raw = $body;
            }
        }
    }
    if ($raw === '' && (bool) ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => [
            'timeout'       => 5,
            'user_agent'    => BN_USER_AGENT,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if (is_string($body)) {
            $raw = $body;
        }
    }
    if ($raw === '') {
        return null;
    }
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        return null;
    }
    return bn_almanac_parse($json);
}

// ===========================================================================
// 对外主函数
// ===========================================================================

/**
 * 取今日宜忌。
 *
 * @return array{ok: bool, stale: bool, reason: string, date: string, lunar: string, ganzhi: string, yi: string, ji: string, updated_at: int}
 */
function get_almanac(): array
{
    $today = date('Y-m-d');
    $cache = bn_almanac_cache_read();

    // 1) 今天的缓存直接命中
    if ($cache !== null && (string) ($cache['date'] ?? '') === $today) {
        return bn_almanac_from_cache($cache, false, 'ok');
    }

    // 2) 缓存不是今天（或没有缓存）：**绝不在这里同步请求接口**。
    //    showapi 一旦慢或不可达，首页会卡 5–10 秒。当天的数据由 bn_almanac_refresh()
    //    在页面输出完成后（fastcgi_finish_request 之后）后台拉取，首屏零阻塞。
    //    这里只返回旧缓存（标 stale）或空，前台会显示「数据更新于…」等占位提示。
    if (!bn_almanac_configured()) {
        return $cache !== null
            ? bn_almanac_from_cache($cache, true, 'no_key')
            : bn_almanac_empty('no_key');
    }
    return $cache !== null
        ? bn_almanac_from_cache($cache, true, 'pending')
        : bn_almanac_empty('pending');
}

/**
 * 拉取当天黄历并写缓存。供 includes/maintenance.php 的 bn_after_render_tasks()
 * 在页面输出完成后调用，首页渲染绝不阻塞在外部接口上。
 * 失败时写冷却时间戳，15 分钟内不再重试。
 */
function bn_almanac_refresh(): void
{
    $today = date('Y-m-d');
    $cache = bn_almanac_cache_read();

    // 已有当天缓存、或没配 Key，都不用动
    if (($cache !== null && (string) ($cache['date'] ?? '') === $today) || !bn_almanac_configured()) {
        return;
    }

    // 失败冷却期内不重复打接口
    $failAt = setting_int('almanac_fail_at', 0);
    if ($failAt > 0 && time() - $failAt < BN_ALMANAC_FAIL_COOLDOWN) {
        return;
    }

    $data = bn_almanac_request(bn_almanac_api_key());
    if ($data === null) {
        bn_log_error('黄历', '今日宜忌接口调用失败或返回结构不符合预期');
        set_setting('almanac_fail_at', (string) time());
        return;
    }
    $data['date'] = $today;
    $data['updated_at'] = time();
    bn_almanac_cache_write($data);
    set_setting('almanac_fail_at', '0');
}
