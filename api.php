<?php
/**
 * api.php —— AJAX 统一入口
 *
 * 职责（需求 3.1 / 3.2 / 3.5）：
 *   1) 载入全部公共库并连库；
 *   2) 先把响应头设成 JSON，并注册错误处理器 —— 这样即使中途出错，
 *      返回的也是 {ok:false,msg:"出错了"} 而不是一坨 HTML 错误页；
 *   3) 请求体同时兼容两种形式：application/x-www-form-urlencoded（前端 fetch 用的）
 *      和 application/json（外部脚本 / X-Token 调用用的）；
 *   4) 用**白名单映射表**分发到 api_actions/ 下的文件，绝不把 $_GET['action'] 拼进路径。
 *
 * 鉴权分两档（各 action 自己声明）：
 *   api_require_auth(false)  只要求登录（或合法 X-Token）—— 只读类操作
 *   api_require_auth(true)   额外要求 CSRF token 且强制 POST —— 所有写操作
 *   注意：用 X-Token 调用时没有浏览器 Cookie，也就没有 CSRF 风险，会自动跳过 CSRF 校验。
 */

// 版本守卫必须排在最前：低于 8.4 时后续文件连「解析」都过不了
require_once __DIR__ . '/includes/phpcheck.php';

define('BN_APP', true);

// config + functions 必须先单独载入：下面要用 bn_fatal() 输出「JSON 版」错误页，
// 而 bootstrap.php 会把其余公共库一次性载入。
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';

// 先把 JSON 头定下来：这样即使后面连库失败，bn_fatal() 也会走 JSON 分支
if (!headers_sent()) {
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    // 接口返回的是实时数据（还带私有书签信息），任何一层缓存都不该留
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Robots-Tag: noindex, nofollow');
}

require_once __DIR__ . '/includes/bootstrap.php';

// ---------------------------------------------------------------------------
// 请求体：表单编码 与 JSON 两种都收
// ---------------------------------------------------------------------------
$GLOBALS['BN_JSON_BODY'] = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $bnCtype = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($bnCtype, 'application/json')) {
        // JSON 请求体不受 post_max_size 保护：在读取前先限制大小，
        // 避免未登录请求把几百 MB 读进内存。
        $bnMaxJson = 8 * 1024 * 1024;
        $bnLen = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($bnLen > $bnMaxJson) {
            bn_json(false, '请求体过大', null, 413);
        }
        $bnRaw = (string) file_get_contents('php://input', false, null, 0, $bnMaxJson + 1);
        if (strlen($bnRaw) > $bnMaxJson) {
            bn_json(false, '请求体过大', null, 413);
        }
        $bnDecoded = json_decode($bnRaw, true);
        if (is_array($bnDecoded)) {
            $GLOBALS['BN_JSON_BODY'] = $bnDecoded;
        }
    }
}

/** 从 POST / JSON 体 / GET 里按顺序取一个参数 */
function api_input(string $key, $default = null)
{
    if (array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    if (is_array($GLOBALS['BN_JSON_BODY'] ?? null) && array_key_exists($key, $GLOBALS['BN_JSON_BODY'])) {
        return $GLOBALS['BN_JSON_BODY'][$key];
    }
    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }
    return $default;
}

/**
 * 取一个标量参数。
 *
 * 参数既可能来自 $_POST，也可能来自 JSON 体；攻击者可以传数组（?url[]=x），
 * 这时 (string) 会触发 "Array to string conversion" 警告并得到 "Array"。
 * 统一走这里：非标量一律当没传。
 */
function api_scalar(string $key, string $default = ''): string
{
    $v = api_input($key, $default);
    return is_scalar($v) ? (string) $v : $default;
}

/** 取整数参数：只接受整数或纯数字字符串，数组 / 其他类型回落到默认值 */
function api_int(string $key, int $default = 0): int
{
    $v = api_input($key, $default);
    if (is_int($v)) {
        return $v;
    }
    if (is_float($v)) {
        return (int) $v;
    }
    if (is_string($v) && preg_match('/^-?\d+$/', trim($v)) === 1) {
        return (int) trim($v);
    }
    return $default;
}

/** 取浮点参数 */
function api_float(string $key, float $default = 0.0): float
{
    $v = api_input($key, $default);
    return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? (float) $v : $default;
}

/** 取一组 id：强制 intval + 过滤掉 <= 0 的值（需求第二十一章明确要求） */
function api_ids(string $key = 'ids'): array
{
    return bn_int_ids(api_input($key, []));
}

/** 鉴权守卫：$csrf = true 时写操作额外校验 CSRF，并强制使用 POST */
function api_require_auth(bool $csrf = true): void
{
    if ($csrf) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            bn_json(false, '请使用 POST 请求', null, 405);
        }
        bn_require_admin_api();
    } else {
        bn_require_api_auth();
    }
}

// ---------------------------------------------------------------------------
// 连库 + 安装检查
// ---------------------------------------------------------------------------
db_connect();

if (!bn_is_installed()) {
    bn_json(false, '站点还没有完成首次安装', null, 500);
}

// ---------------------------------------------------------------------------
// action 白名单映射表
// ---------------------------------------------------------------------------
$bnActions = [
    // 单条操作
    'check_one'          => 'check_one.php',
    'toggle_private'     => 'toggle_private.php',
    'toggle_pin'         => 'toggle_pin.php',
    'bookmark_save'      => 'bookmark_save.php',
    'bookmark_delete'    => 'bookmark_delete.php',
    // 分类
    'category_save'      => 'category_save.php',
    'category_delete'    => 'category_delete.php',
    // 批量与回收站
    'batch'              => 'batch.php',
    'trash'              => 'trash.php',
    // 重复检测
    'check_duplicate'    => 'check_duplicate.php',
    'find_duplicates'    => 'find_duplicates.php',
    'merge_duplicates'   => 'merge_duplicates.php',
    // 导入导出与备份
    'do_import'          => 'do_import.php',
    'backup'             => 'backup.php',
    'restore'            => 'restore.php',
    // 维护
    'clear_logs'         => 'clear_logs.php',
    'save_settings'      => 'save_settings.php',
    'run_check'          => 'run_check.php',
    // 批量补图标：每次处理一条「还没有图标地址」的书签，前端循环调用直到 done
    'enrich_one'         => 'enrich_one.php',
    // Q4 确认追加：元信息抓取也走 API，这样 CSRF / 限速 / 防 SSRF 都统一在一处
    'fetch_meta'         => 'fetch_meta.php',
];

$bnAction = $_GET['action'] ?? '';
if (!is_string($bnAction) || !isset($bnActions[$bnAction])) {
    bn_json(false, '未知的操作', null, 400);
}

$bnFile = __DIR__ . '/api_actions/' . $bnActions[$bnAction];
if (!is_file($bnFile)) {
    bn_json(false, '缺少处理器文件', null, 500);
}
require $bnFile;
