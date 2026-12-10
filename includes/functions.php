<?php
/**
 * includes/functions.php —— 公共函数库
 *
 * 小节索引：
 *   1. 基础工具        h() 转义、时间格式化、相对时间、截断、随机串、体积换算
 *   2. 错误日志        data/error.log 写入 + 超 500KB 轮转为 error.log.1 + 读取最近 N 条
 *   3. JSON 响应       统一 {ok, msg, data} + HTTP 状态码 200/400/401/403/404/500
 *   4. 友好错误页      一个卡片 + 一句人话 + 返回主页按钮，绝不输出堆栈或英文报错
 *   5. 错误处理器      PHP 警告 / 未捕获异常 / 致命错误统一进日志 + 友好页面
 *   6. CSRF            不使用 session，token = HMAC-SHA256(secret, 'csrf') 派生，前后端一致
 *   7. 跳转            安全跳转 + 登录 redirect 参数的防死循环清洗
 *   8. 字段校验        长度上限（url 2000 / title 255 / description 500 / note 1000 / tags 240）+ 颜色白名单
 *   9. URL 与 SSRF     内网 / 环回地址拦截（抓取元信息、检测链接前必须调用）
 *  10. 限速            按 key 记录时间戳（例如同一域名抓取 10 秒一次）
 *  11. 文件上传        体积、错误码、is_uploaded_file 三层校验
 *  12. 图标缓存工具    assets/icons 的统计、清理、按需删除
 *
 * 运行环境：PHP 8.4+（硬性要求，见本文件开头的版本门槛）。不再为 PHP 8.0–8.3 做兼容，
 * mbstring 也从「可选 + polyfill」改成硬性依赖，换来的是更短、更快的实现。
 *
 * 本文件必须 UTF-8 无 BOM，且 <?php 之前不能有任何字符。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_FUNCTIONS_LOADED')) {
    return;
}
define('BN_FUNCTIONS_LOADED', true);

// UA 分类（点击计数用）：独立文件，便于 CLI 单测
require_once __DIR__ . '/ua_filter.php';

require_once __DIR__ . '/../config/config.php';

// ---------------------------------------------------------------------------
// 运行环境门槛：PHP 8.4+ / mbstring
//
// 1.1.0 起本程序只支持 PHP 8.4 及以上（属性钩子、非对称可见性、类型化常量、
// array_find()/array_any()、mb_trim()、Dom\HTMLDocument、PDO::connect() 都是 8.4 的东西）。
// 版本不够时输出一张中文说明页就退出，不会把 Parse Error 糊到用户脸上。
// ---------------------------------------------------------------------------
if (PHP_VERSION_ID < BN_MIN_PHP_ID) {
    bn_environment_error_page(
        'PHP 版本过低',
        '本程序需要 PHP ' . BN_MIN_PHP_VERSION . ' 或更高版本，当前运行的是 PHP ' . PHP_VERSION . '。'
        . '请在主机控制面板里把 PHP 版本切换到 8.4（或更新）后重试。'
    );
}

// mbstring 是硬性依赖：标题/标签截断、GBK 导入、mb_trim() 都直接用它。
// 不再提供精简 polyfill —— 那套兜底只覆盖 3 个函数，而且中文截断性能差一个数量级。
if (!extension_loaded('mbstring')) {
    bn_environment_error_page(
        '缺少 mbstring 扩展',
        '本程序需要 PHP 的 mbstring 扩展（PHP 8.4 下绝大多数主机默认开启）。'
        . '请在主机控制面板的 PHP 设置 / 扩展列表里勾选 mbstring，然后刷新本页。'
    );
}

// ===========================================================================
// 1. 基础工具
// ===========================================================================

/** HTML 转义：所有输出到页面的动态内容都必须经过它（ENT_QUOTES + UTF-8） */
function h(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * 把任意输入安全地转成字符串。
 *
 * 直接从 $_GET / $_POST / JSON 体里取值时，攻击者可以传数组（?url[]=x），
 * 这时 (string) $v 会触发 "Array to string conversion" 警告并得到 "Array"。
 * 本函数统一处理：只有标量才转字符串，其余一律返回默认值。
 */
function bn_scalar_string(mixed $v, string $default = ''): string
{
    return is_scalar($v) ? (string) $v : $default;
}

/**
 * 把任意 id 输入清洗成正整数数组（去重、去 0、去负数）。
 * 批量操作 / 回收站 / 分类删除都走它，避免 array_map('intval') 把嵌套数组变成 1。
 */
function bn_int_ids(mixed $v): array
{
    if (!is_array($v)) {
        $v = [$v];
    }
    $out = [];
    foreach ($v as $item) {
        $id = bn_scalar_int($item);
        if ($id > 0) {
            $out[$id] = true;
        }
    }
    return array_map('intval', array_keys($out));
}

/** 把任意输入安全地转成整数（数组 / 非数字字符串一律用默认值） */
function bn_scalar_int(mixed $v, int $default = 0): int
{
    if (is_int($v)) {
        return $v;
    }
    if (is_float($v)) {
        return (int) $v;
    }
    if (is_string($v) && preg_match('/^-?\d+$/', trim($v)) === 1) {
        return (int) $v;
    }
    return $default;
}

/**
 * 给 HTML 页面补几条基础安全响应头（API 的 JSON 头在 bn_json()/api.php 里单独设）。
 * 不设 script-src / default-src：页面里有内联脚本和样式，完整 CSP 会打坏站点；
 * 只加 frame-ancestors / base-uri / form-action / object-src 这几条不影响内联脚本的限制。
 *
 * 缓存策略分两种：
 *   - 后台 / 登录 / 安装页：no-store。这些页面含私有书签、CSRF token、甚至 X-Token，
 *     绝不能让浏览器 bfcache 或中间代理留下副本。
 *   - 游客首页：允许协商缓存（定义 BN_CACHEABLE）。同一个小时桶内重复访问直接 304，
 *     跨小时或内容有改动（settings.content_rev 变化）时重新渲染。见 bn_guest_cache_begin()。
 */
function bn_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (defined('BN_CACHEABLE')) {
        // must-revalidate：每次导航都回来问一句，命中就 304（不重绘、不重传）
        header('Cache-Control: private, max-age=0, must-revalidate');
    } else {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    // 窄 CSP：不限制内联脚本/样式（页面结构需要），只补 frame/base/form/object 几个口子
    header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

/** 游客页面的缓存版本号（任何写操作都会让它 +1，见 bn_bump_content_rev()） */
function bn_content_rev(): int
{
    $v = db_int('SELECT "value" FROM settings WHERE "key" = ?', ['content_rev'], 0);
    return $v > 0 ? $v : 0;
}

/**
 * 内容版本 +1。所有会改变前台渲染结果的写路径都应该调用它
 * （书签增删改、分类改动、设置改动都会经过 bn_forget_tag_counts() / set_settings()）。
 */
function bn_bump_content_rev(): void
{
    $exists = db_int('SELECT COUNT(*) FROM settings WHERE "key" = ?', ['content_rev']) > 0;
    if ($exists) {
        db_exec(
            'UPDATE settings SET "value" = CAST(CAST("value" AS INTEGER) + 1 AS TEXT) WHERE "key" = ?',
            ['content_rev']
        );
        return;
    }
    // 老库首次升级时还没有这个键
    db_exec('INSERT INTO settings("key", "value") VALUES(?, ?)', ['content_rev', '1']);
}

/**
 * 游客首页的协商缓存入口：算出 ETag，命中 If-None-Match 就直接回 304。
 *
 * 只在「GET + 未登录 + 首页」时使用。签名由三部分组成：
 *   BN_VERSION（换代码就失效）+ content_rev（内容一改就失效）+ 小时桶 + 查询串
 * 小时桶的作用：链接状态（绿/红/灰）是后台懒惰检测改的，不经过 content_rev；
 * 用 1 小时的粗粒度桶把这类「非用户改动」的陈旧度限制在一小时内，同时保证
 * 同一小时内的重复访问都能命中 304。代价是点击排序（click_count）最多滞后一小时。
 *
 * @return bool true = 已经输出 304 并结束请求
 */
function bn_guest_cache_begin(): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return false;
    }
    if (bn_is_logged_in()) {
        return false;
    }

    $bucket = (string) intdiv(time(), 3600);
    $sig = BN_VERSION . '|' . bn_content_rev() . '|' . $bucket . '|'
        . ($_SERVER['QUERY_STRING'] ?? '') . '|' . ($_SERVER['SCRIPT_NAME'] ?? '');
    $etag = '"' . substr(hash('sha256', $sig), 0, 24) . '"';

    // 这两条必须在任何输出之前设置；page_header() 里的 bn_security_headers() 会读 BN_CACHEABLE
    define('BN_CACHEABLE', true);
    if (!headers_sent()) {
        header('ETag: ' . $etag);
    }

    $inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
    if (is_string($inm) && $inm !== '' && str_contains($inm, $etag)) {
        if (!headers_sent()) {
            http_response_code(304);
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Content-Length: 0');
        }
        return true;
    }
    return false;
}

/**
 * 首屏防闪烁：把 localStorage 里的主题（可选布局）写进 <html>，必须放在所有 CSS 之前。
 * 前台、后台、登录页三处共用这一份，避免改主题策略时漏掉某一处。
 */
function bn_theme_boot_script(bool $withLayout = false): string
{
    $js = '(function(){try{'
        . 'var d=document.documentElement.getAttribute("data-theme-default")||"auto";'
        . 'var t=localStorage.getItem("theme");'
        . 'if(!t){t=(d==="auto")?(window.matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light"):d;}'
        . 'document.documentElement.setAttribute("data-theme",t);';
    if ($withLayout) {
        $js .= 'var l=localStorage.getItem("bn_layout");'
            . 'if(l!=="grid"&&l!=="compact"){l="grid";}'
            . 'document.documentElement.setAttribute("data-layout",l);';
    }
    return '<script>' . $js . '}catch(e){}})();</script>';
}


/** 按 Asia/Shanghai 格式化时间戳（0 或负数返回空串） */
function bn_date(int $ts, string $fmt = 'Y-m-d H:i:s'): string
{
    return $ts > 0 ? date($fmt, $ts) : '';
}

/**
 * 相对时间（需求 22.11 的统一规则）：
 *   < 1 分钟 → 刚刚 ｜ < 60 分钟 → N 分钟前 ｜ < 24 小时 → N 小时前
 *   < 30 天 → N 天前 ｜ ≥ 30 天 → YYYY-MM-DD
 * 前端 assets/script.js 里有一份同规则实现，两边保持一致。
 */
function bn_relative_time(int $ts): string
{
    if ($ts <= 0) {
        return '';
    }
    $diff = time() - $ts;
    if ($diff < 0) {
        return date('Y-m-d', $ts);
    }
    if ($diff < 60) {
        return '刚刚';
    }
    if ($diff < 3600) {
        return intdiv($diff, 60) . ' 分钟前';
    }
    if ($diff < 86400) {
        return intdiv($diff, 3600) . ' 小时前';
    }
    if ($diff < 86400 * 30) {
        return intdiv($diff, 86400) . ' 天前';
    }
    return date('Y-m-d', $ts);
}

/**
 * 链接状态 → 语义后缀（ok / bad / unknown）。
 *
 * 前台磁贴用 s-ok / s-bad / s-unknown（描边色），后台表格用 dot-ok / dot-bad / dot-unknown
 * （小圆点）。两套 class 前缀不同、语义只有一份，所以这里只返回后缀，由调用方拼前缀。
 * 状态取值：1 正常 / 0 异常 / 其他（含 -1）未检测。
 */
function bn_status_key(int $status): string
{
    return match ($status) {
        1 => 'ok',
        0 => 'bad',
        default => 'unknown',
    };
}

/** 链接状态 → 中文标签（后台列表 / 提示文案用） */
function bn_status_label(int $status): string
{
    return match ($status) {
        1 => '正常',
        0 => '异常',
        default => '未检测',
    };
}

/**
 * 「最后检测」的时间描述：相对时间，或「从未检测」。
 * last_checked = 0 和「测过但没结论」是两件事，后者仍然是一个时间点。
 */
function bn_last_checked_label(int $ts): string
{
    return $ts > 0 ? bn_relative_time($ts) : '从未检测';
}

/** 按字符数截断（UTF-8 安全），用于标题 / 简介等 */
function bn_str_limit(string $s, int $max): string
{
    $s = mb_trim($s);
    if ($max <= 0) {
        return '';
    }
    return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') : $s;
}

/** 生成随机十六进制串（secret / api_token / cron_key / import_batch_id） */
function bn_random_key(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

/** 管理员密码最小长度：config 可覆盖，旧 config 没定义时也有 10 位兜底 */
function bn_password_min(): int
{
    return defined('BN_PASSWORD_MIN') ? max(6, (int) BN_PASSWORD_MIN) : 10;
}


/**
 * 把 php.ini 的体积写法（2M / 512K / 1G）转成字节数。
 * 8.2 起 PHP 自带 ini_parse_quantity()，这里不再手写一遍解析逻辑；
 * 非法值它会返回 0，用 @ 压掉它自己的警告（我们的错误处理器只记业务日志）。
 */
function bn_parse_size(string $v): int
{
    $v = trim($v);
    return $v === '' ? 0 : @ini_parse_quantity($v);
}

/** 人性化体积显示 */
function bn_human_size(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KB';
    }
    if ($bytes < 1073741824) {
        return round($bytes / 1048576, 2) . ' MB';
    }
    return round($bytes / 1073741824, 2) . ' GB';
}

/** 抓取网页 / 检测链接时统一使用的 UA（伪装成桌面版 Chrome，很多站点对空 UA 直接拒绝） */
const BN_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

/** 清理标签串：按中英文逗号切分 → mb_trim → 去空 → 去重 → 单个不超过 20 字 → 最多 10 个 */
function bn_clean_tags(string $raw): string
{
    $out = [];
    foreach (preg_split('/[,，]/u', $raw) ?: [] as $t) {
        $t = mb_trim($t);   // 8.4 的 mb_trim：连全角空格、全角制表符一起处理
        if ($t === '') {
            continue;
        }
        $t = bn_str_limit($t, 20);
        if ($t !== '' && !in_array($t, $out, true)) {
            $out[] = $t;
        }
        if (count($out) >= 10) {
            break;
        }
    }
    return implode(',', $out);
}

/** 标签串 → 去重数组（前台筛选、统计用） */
function bn_tags_array(string $raw): array
{
    $out = [];
    foreach (explode(',', $raw) as $t) {
        $t = mb_trim($t);
        if ($t !== '' && !in_array($t, $out, true)) {
            $out[] = $t;
        }
    }
    return $out;
}

// ===========================================================================
// 2. 错误日志（data/error.log，超 500KB 轮转，只保留 1 个历史文件 error.log.1）
// ===========================================================================

/** 写一条错误日志。$tag 是分类标签（如 数据库 / 抓取 / PHP），$context 会以 JSON 追加在后面 */
function bn_log_error(string $tag, string $message, array $context = []): void
{
    $file = defined('BN_LOG_FILE') ? BN_LOG_FILE : (BN_DATA_DIR . '/error.log');
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    // 超 500KB 就轮转：先把旧的 .1 删掉，再改名（Windows 下 rename 不能覆盖已存在文件）
    if (is_file($file) && (int) @filesize($file) > 512000) {
        if (is_file($file . '.1')) {
            @unlink($file . '.1');
        }
        @rename($file, $file . '.1');
    }

    $line = sprintf(
        "[%s] [%s] %s%s\n",
        date('Y-m-d H:i:s'),
        strtoupper($tag),
        str_replace(["\r", "\n"], ' ', $message),
        $context !== []
            ? ' | ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : ''
    );
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/** 读取最近 N 条日志（当前文件 + 历史上一个轮转文件，按时间倒序） */
function bn_read_recent_logs(int $limit = 5): array
{
    $files = [];
    if (is_file(BN_LOG_FILE . '.1')) {
        $files[] = BN_LOG_FILE . '.1';   // 更旧，先放
    }
    if (is_file(BN_LOG_FILE)) {
        $files[] = BN_LOG_FILE;          // 更新，后放
    }
    $lines = [];
    foreach ($files as $f) {
        $part = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($part)) {
            $lines = array_merge($lines, $part);
        }
    }
    return $lines === [] ? [] : array_slice(array_reverse($lines), 0, $limit);
}

// ===========================================================================
// 3. JSON 响应（API 统一格式）
// ===========================================================================

/** 当前请求是否期望 JSON 响应（api.php、X-Requested-With、Accept: application/json） */
function bn_wants_json(): bool
{
    if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'api.php') {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
        return true;
    }
    return str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
}

/** 输出 JSON 并结束请求。$code 用 HTTP 状态码：200/400/401/403/404/500 */
function bn_json(bool $ok, string $msg = '', $data = null, int $code = 200): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    // JSON_INVALID_UTF8_SUBSTITUTE：数据库里万一带了半个汉字（历史脏数据），
    // 也不会让 json_encode() 返回 false 导致前端拿到一个空响应。
    echo json_encode(
        ['ok' => $ok, 'msg' => $msg, 'data' => $data],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

/** 成功响应：{ok:true, msg:"", data:...} */
function bn_json_ok($data = null, string $msg = ''): void
{
    bn_json(true, $msg, $data, 200);
}

/** 失败响应：默认 400 参数错误；401 未登录；403 无权限；404 不存在；500 服务器错误 */
function bn_json_err(string $msg, int $code = 400, $data = null): void
{
    bn_json(false, $msg, $data, $code);
}

// ===========================================================================
// 4. 友好错误页（一个卡片 + 一句人话 + 返回主页按钮）
// ===========================================================================

/**
 * 生成错误页 HTML。
 * 注意：$message 是「可信字符串」（由程序自己拼装，可含 <code> 等标签），绝不能直接塞用户输入。
 */
function bn_error_html(string $title, string $message): string
{
    return '<!DOCTYPE html>' . "\n"
        . '<html lang="zh-CN"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($title) . '</title>'
        . '<style>'
        . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f5f6f8;'
        . 'font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;color:#333}'
        . '.card{background:#fff;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.08);padding:32px;max-width:520px;margin:16px}'
        . 'h1{font-size:18px;margin:0 0 12px}p{line-height:1.8;color:#667085;margin:0 0 20px;font-size:14px}'
        . 'a.btn{display:inline-block;background:#4a7cff;color:#fff;text-decoration:none;padding:10px 20px;border-radius:8px;font-size:14px}'
        . 'code{background:#f0f1f3;padding:1px 5px;border-radius:4px;font-size:13px}'
        . '</style></head><body><div class="card"><h1>' . h($title) . '</h1><p>' . $message . '</p>'
        . '<a class="btn" href="index.php">返回主页</a></div></body></html>';
}

/**
 * 环境不满足时的说明页（PHP 版本过低 / 缺少扩展）。
 *
 * 刻意不复用 bn_fatal()：触发时错误处理器和错误日志可能都还没就绪，
 * 这里只依赖 PHP 自带的 htmlspecialchars()，保证任何情况下都能正常显示。
 */
function bn_environment_error_page(string $title, string $message): never
{
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
    }
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $t . '</title></head>'
        . '<body style="font-family:system-ui,-apple-system,\'Segoe UI\',\'Microsoft YaHei\',sans-serif;'
        . 'background:#f5f6f8;color:#333;padding:40px 16px;line-height:1.8">'
        . '<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:12px;'
        . 'box-shadow:0 4px 20px rgba(0,0,0,.08);padding:28px 32px">'
        . '<h1 style="font-size:18px;margin:0 0 12px">' . $t . '</h1>'
        . '<p style="margin:0;color:#5a6474;font-size:14px">'
        . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p style="margin:18px 0 0;font-size:12px;color:#98a2b3">PHP '
        . htmlspecialchars(PHP_VERSION . ' · ' . PHP_SAPI, ENT_QUOTES, 'UTF-8') . '</p>'
        . '</div></body></html>';
    exit;
}

/** 输出友好错误页并终止；若当前是 API 请求则改输出 JSON */
function bn_fatal(string $title, string $message, int $code = 500): void
{
    bn_log_error('致命', $title . '：' . strip_tags($message));
    if (bn_wants_json()) {
        bn_json(false, $title, null, $code);
    }
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo bn_error_html($title, $message);
    exit;
}

// ===========================================================================
// 5. 错误处理器：把 PHP 警告 / 异常 / 致命错误统一进日志 + 友好页面
// ===========================================================================

/** 注册全局错误处理（在 includes 阶段自动调用一次） */
function bn_setup_error_handlers(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!BN_DEBUG) {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
    }
    error_reporting(E_ALL);

    // 警告 / 通知：记日志后继续执行，不让用户看到任何 PHP 提示
    set_error_handler(static function (int $no, string $str, string $file = '', int $line = 0): bool {
        if (!(error_reporting() & $no)) {
            return true; // 被 @ 抑制的忽略掉
        }
        if (in_array($no, [E_WARNING, E_NOTICE, E_USER_WARNING, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED], true)) {
            bn_log_error('PHP', $str, ['file' => basename($file), 'line' => $line]);
            return true;
        }
        // 其余（E_USER_ERROR 等）交给异常处理器统一处理
        throw new ErrorException($str, 0, $no, $file, $line);
    });

    // 未捕获异常
    set_exception_handler(static function (Throwable $e): void {
        bn_log_error('异常', $e->getMessage(), [
            'file' => basename($e->getFile()),
            'line' => $e->getLine(),
        ]);
        bn_fatal('出错了', '程序执行时遇到了问题，请稍后重试。如果反复出现，请把 <code>data/error.log</code> 发给管理员。', 500);
    });

    // 致命错误（解析错误、内存超限等）
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if (!is_array($err) || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        bn_log_error('致命', (string) $err['message'], [
            'file' => basename((string) $err['file']),
            'line' => (int) $err['line'],
        ]);
        if (headers_sent()) {
            return; // 已经输出过内容就不再追加，避免把页面弄花
        }
        if (bn_wants_json()) {
            bn_json(false, '服务器内部错误', null, 500);
        }
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        echo bn_error_html('出错了', '程序启动或执行失败，详情已记录到 <code>data/error.log</code>。');
    });
}

// ===========================================================================
// 6. CSRF（不使用 session：token = HMAC(secret, 'csrf')，固定值，前后端都能算出来）
// ===========================================================================

/** 站点密钥（settings.secret）。数据库不可用时退化成一个稳定派生值，保证表单不会直接崩 */
function bn_secret(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $s = '';
    try {
        if (function_exists('db')) {
            $d = db();
            if (!$d->connected) {
                $d->connect();
            }
        }
        if (function_exists('db_fetch_one')) {
            $row = db_fetch_one(db_query('SELECT "value" FROM settings WHERE "key" = ?', ['secret']));
            $s = (string) ($row['value'] ?? '');
        }
    } catch (Throwable $e) {
        $s = '';
    }
    if ($s === '') {
        // 不缓存，等数据库可用后自然能拿到真值
        return 'bn-fallback-' . sha1((defined('DB_FILE') ? DB_FILE : __DIR__) . '|bn');
    }
    return $cached = $s;
}

/** 全站统一的 CSRF token（同一个站点同一个值，页面隐藏域里带出去即可） */
function bn_csrf_token(): string
{
    return substr(hash_hmac('sha256', 'csrf', bn_secret()), 0, 32);
}

/** 表单里直接 echo bn_csrf_field() 即可 */
function bn_csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . h(bn_csrf_token()) . '">';
}

/** 从 POST / X-CSRF-Token 请求头里取 token（写操作已强制 POST，不再接受 URL 里的 token） */
function bn_request_token(): string
{
    $t = $_POST['_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($t) ? $t : '';
}

/**
 * 请求是否来自本站（Origin / Referer 的主机名必须等于当前 Host）。
 *
 * 全站共用一个 CSRF token 且访客也能拿到它，单靠 token 只能挡住「盲发」的跨站请求；
 * 再加上同源校验，跨站表单即使拿到 token 也会被拒。没有 Origin / Referer 的请求
 * （老浏览器、命令行工具）仍然只校验 token，避免误伤。
 */
function bn_same_origin_request(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') {
        return true;
    }
    // HTTP_HOST 可能带端口（含 IPv6 的 [::1]:8080）
    if (preg_match('/^(\[[^\]]+\]|[^:]+)(?::\d+)?$/', $host, $m) === 1) {
        $host = strtolower($m[1]);
    }
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $key) {
        $value = (string) ($_SERVER[$key] ?? '');
        if ($value === '' || $value === 'null') {
            continue;
        }
        $originHost = parse_url($value, PHP_URL_HOST);
        if (is_string($originHost) && $originHost !== '') {
            return strtolower($originHost) === $host;
        }
    }
    return true;
}

/** 校验 CSRF token（hash_equals 防时序攻击 + 同源校验） */
function bn_verify_csrf(?string $token = null): bool
{
    if (!bn_same_origin_request()) {
        return false;
    }
    if ($token === null) {
        $token = bn_request_token();
    }
    return $token !== '' && hash_equals(bn_csrf_token(), $token);
}

/** API 里用：校验失败直接返回 403 JSON */
function bn_require_csrf(): void
{
    if (!bn_verify_csrf()) {
        bn_json(false, '页面已过期，请刷新后重试', null, 403);
    }
}

// ===========================================================================
// 7. 跳转
// ===========================================================================

/** 安全跳转：允许外部 http(s)（点击计数要用），去掉换行防止响应头注入 */
function bn_redirect(string $url, int $code = 302): void
{
    $url = str_replace(["\r", "\n", "\0"], '', $url);
    if (!headers_sent()) {
        header('Location: ' . $url, true, $code);
    } else {
        // JSON_HEX_TAG 等标志：URL 里万一带了 </script>，也不会从内联脚本里逃出去
        echo '<script>location.replace(' . json_encode(
            $url,
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) . ');</script>';
    }
    exit;
}

/**
 * 清洗登录后的 redirect 参数（需求第 10 章「重定向防死循环」）：
 *   只允许站内路径（以 / 开头、不含 //），且不能指向 login / logout / api.php；
 *   任何不合法的情况一律回后台仪表盘。
 */
function bn_safe_redirect(?string $raw, string $fallback = 'admin.php?c=dashboard'): string
{
    if (!is_string($raw)) {
        return $fallback;
    }
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 500) {
        return $fallback;
    }
    if (!str_starts_with($raw, '/') || str_starts_with($raw, '//')) {
        return $fallback;
    }
    // 反斜杠在 URL 规范里等价于 "/"，"/\evil.com" 会被浏览器当成 "//evil.com"。
    // 先查原文、再查解码后的形式，挡掉 %5c / %2f%2f 这类编码变形。
    $decoded = rawurldecode($raw);
    if (str_contains($raw, '\\') || str_contains($decoded, '\\') || str_starts_with($decoded, '//')) {
        return $fallback;
    }
    if (preg_match('#[\x00-\x1f\x7f]#', $raw) || preg_match('#[\x00-\x1f\x7f]#', $decoded)) {
        return $fallback;
    }
    $low = strtolower($decoded);
    foreach (['login', 'logout', 'api.php'] as $bad) {
        if (str_contains($low, $bad)) {
            return $fallback;
        }
    }
    return $raw;
}

// ===========================================================================
// 8. 字段校验（长度上限见需求第八章）
// ===========================================================================

/** 各字段长度上限 */
function bn_limits(): array
{
    return [
        'url' => 2000,
        'title' => 255,
        'description' => 500,
        'note' => 1000,
        // 10 个标签 × 每个 20 字 + 9 个逗号 = 209，留 31 个字符冗余，避免边界误伤
        'tags' => 240,
        'category_name' => 50,
    ];
}

/** 单字段长度是否合法 */
function bn_len_ok(string $value, string $field): bool
{
    $max = bn_limits()[$field] ?? 0;
    return $max > 0 && mb_strlen($value, 'UTF-8') <= $max;
}

/** 预设主题色 key（需求 14.2） */
function bn_color_presets(): array
{
    return ['blue', 'teal', 'purple', 'orange', 'pink', 'gray'];
}

/**
 * 书签颜色只能取预设 key（空串表示不设置）。
 * 预设列表可以在后台「系统设置 → 站点设置 → 预设颜色列表」里自定义，
 * 所以这里优先问 settings 层的 bn_color_list()，它不存在时才回退到固定的 6 个 key。
 */
function bn_color_valid(string $c): bool
{
    if ($c === '') {
        return true;
    }
    $list = function_exists('bn_color_list') ? bn_color_list() : bn_color_presets();
    return in_array($c, $list, true);
}

/**
 * 批量校验字段长度，返回中文错误信息数组（空数组表示全部通过）。
 * 用法：bn_validate_lengths(['title' => $title, 'url' => $url])
 */
function bn_validate_lengths(array $fields): array
{
    $names = ['url' => '网址', 'title' => '标题', 'description' => '简介', 'note' => '备注', 'tags' => '标签'];
    $errs = [];
    foreach ($fields as $k => $v) {
        $max = bn_limits()[$k] ?? 0;
        if ($max > 0 && mb_strlen((string) $v, 'UTF-8') > $max) {
            $errs[] = ($names[$k] ?? $k) . '不能超过 ' . $max . ' 个字符';
        }
    }
    return $errs;
}

// ===========================================================================
// 9. URL 与 SSRF 防护（抓取元信息 / 检测链接之前必须调用）
// ===========================================================================

/** 判断主机名是否属于内网 / 环回 / 保留地址（防 SSRF） */
function bn_is_private_host(string $host): bool
{
    static $cache = [];
    $key = strtolower(trim($host, "[] \t\n\r\0\x0B"));
    if ($key === '') {
        return true;
    }
    // 同一个请求里会反复校验同一个域名（初始请求 + 每一跳跳转 + 每条书签），
    // 缓存一下，避免重复 gethostbynamel() / dns_get_record()。
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    return $cache[$key] = bn_is_private_host_uncached($key);
}

/** 实际判断逻辑（不带缓存；递归调用仍然走上面的带缓存入口） */
function bn_is_private_host_uncached(string $host): bool
{
    $host = strtolower(trim($host, "[] \t\n\r\0\x0B"));
    if ($host === '') {
        return true;
    }
    if (in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost'], true)) {
        return true;
    }
    foreach (['.localhost', '.local', '.internal', '.lan', '.home'] as $suffix) {
        if (str_ends_with($host, $suffix)) {
            return true;
        }
    }

    // 不是 IP：把 A 记录和 AAAA 记录都解析出来逐个判断。
    // 只用 gethostbyname()（只有 IPv4）会漏掉「只解析到 ::1」的域名，
    // 那种域名在 curl 里走 IPv6 一样能打到本机。
    if (filter_var($host, FILTER_VALIDATE_IP) === false) {
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (is_array($rec) && isset($rec['ipv6']) && is_string($rec['ipv6'])) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            return false;   // 解析不出来就放行，避免把「主机没有可用 DNS」误判成内网
        }
        return array_any($ips, static fn(string $ip): bool => bn_is_private_host($ip));
    }

    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $long = ip2long($host);
        if ($long === false) {
            return true;
        }
        // 本网络 / 私有 / 环回 / 链路本地 / CGNAT / 文档与基准测试段 / 组播 / 保留段。
        // 只要目标落在这张表里，服务端就绝不主动去请求它（防 SSRF）。
        $ranges = [
            ['0.0.0.0', '0.255.255.255'],
            ['10.0.0.0', '10.255.255.255'],
            ['100.64.0.0', '100.127.255.255'],
            ['127.0.0.0', '127.255.255.255'],
            ['169.254.0.0', '169.254.255.255'],
            ['172.16.0.0', '172.31.255.255'],
            ['192.0.0.0', '192.0.0.255'],
            ['192.0.2.0', '192.0.2.255'],
            ['192.88.99.0', '192.88.99.255'],
            ['192.168.0.0', '192.168.255.255'],
            ['198.18.0.0', '198.19.255.255'],
            ['198.51.100.0', '198.51.100.255'],
            ['203.0.113.0', '203.0.113.255'],
            ['224.0.0.0', '239.255.255.255'],
            ['240.0.0.0', '255.255.255.255'],
        ];
        return array_any($ranges, static fn(array $r): bool => $long >= ip2long($r[0]) && $long <= ip2long($r[1]));
    }

    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $bin = @inet_pton($host);
        if (!is_string($bin) || strlen($bin) !== 16) {
            return true;
        }
        // ::1 / ::  （环回 / 未指定）
        if ($bin === str_repeat("\0", 15) . "\x01" || $bin === str_repeat("\0", 16)) {
            return true;
        }
        $b0 = ord($bin[0]);
        $b1 = ord($bin[1]);
        if ($b0 === 0xfe && ($b1 & 0xC0) === 0x80) {
            return true;   // fe80::/10 链路本地
        }
        if (($b0 & 0xFE) === 0xFC) {
            return true;   // fc00::/7 唯一本地地址
        }
        if ($b0 === 0xFF) {
            return true;   // ff00::/8 组播
        }
        // ::ffff:0:0/96 IPv4 映射地址：还原成点分十进制再判断一次
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            $v4 = @inet_ntop(substr($bin, 12));
            return is_string($v4) ? bn_is_private_host($v4) : true;
        }
        return false;
    }

    return true;
}

/**
 * 给 curl 句柄加上「只允许 http / https」的协议白名单。
 *
 * CURLOPT_PROTOCOLS_STR 需要 libcurl >= 7.85（PHP 8.3+ 才暴露该常量）；
 * 老一点的 libcurl 上没有这个常量，直接写会变成未定义常量错误，
 * 所以这里按常量是否存在分两档，都没有就跳过（URL 本身已经校验过 http/https）。
 */
function bn_curl_limit_protocols(CurlHandle $ch): void
{
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
    } elseif (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    }
}

/**
 * 这个 URL 是否允许我们主动发起请求（协议白名单 + 非内网）。
 *
 * 残余风险：DNS 重绑定（校验时解析到公网 IP、curl 真正连接时换成内网 IP）在
 * 纯 PHP + 共享主机上没有可靠的彻底解法，本程序接受这一点；跳转则已经逐跳校验。
 */
function bn_url_is_safe(string $url): bool
{
    $p = parse_url($url);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
        return false;
    }
    if (!in_array(strtolower((string) $p['scheme']), ['http', 'https'], true)) {
        return false;
    }
    return !bn_is_private_host((string) $p['host']);
}

/** 规范化用户手动输入的地址：缺协议自动补 http:// */
function bn_normalize_input_url(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (!preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $raw)) {
        $raw = str_starts_with($raw, '//') ? 'http:' . $raw : 'http://' . $raw;
    }
    return $raw;
}


/**
 * 转义 LIKE 模式里的通配符，配合 ESCAPE '\' 使用。
 * 这样用户搜索 100%、a_b、C:\\path 时都按字面量匹配。
 */
function bn_like_escape(string $s): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

/** 取 URL 的域名（去掉 www. 前缀），用于默认标题 */
function bn_url_host(string $url): string
{
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
    $host = strtolower($host);
    return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
}

/**
 * 把相对地址补成绝对地址（图标链接、<base href>、HTTP 跳转的 Location 都用它）。
 * 解析不了 base 时原样返回 link。
 */
function bn_absolutize(string $base, string $link): string
{
    $link = mb_trim($link);
    if ($link === '') {
        return '';
    }
    if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $link)) {
        return $link;
    }
    $b = @parse_url($base);
    if (!is_array($b) || empty($b['host'])) {
        return $link;
    }
    $scheme = strtolower((string) ($b['scheme'] ?? 'http'));
    if (str_starts_with($link, '//')) {
        return $scheme . ':' . $link;
    }
    $port = isset($b['port']) ? ':' . (int) $b['port'] : '';
    $root = $scheme . '://' . $b['host'] . $port;
    $basePath = (string) ($b['path'] ?? '/');
    if (str_starts_with($link, '/')) {
        return $root . $link;
    }
    if (str_starts_with($link, '?') || str_starts_with($link, '#')) {
        return $root . $basePath . $link;
    }
    $dir = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
    if ($dir === '') {
        $dir = '/';
    }
    // 折叠 ./ 和 ../
    $segments = [];
    foreach (explode('/', $dir . $link) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($segments);
            continue;
        }
        $segments[] = $seg;
    }
    return $root . '/' . implode('/', $segments);
}

/** 静态资源的版本号（文件修改时间 + 大小），用于 ?v= 打破浏览器缓存 */
function bn_asset_version(string $relPath): string
{
    $path = (defined('BN_ROOT') ? BN_ROOT : dirname(__DIR__)) . '/' . ltrim($relPath, '/');
    if (!is_file($path)) {
        return defined('BN_VERSION') ? BN_VERSION : '1';
    }
    // 同时带上修改时间和文件大小：有些 FTP 客户端上传时会「保留原时间戳」，
    // 只用 mtime 的话版本号可能不变，浏览器就会一直用旧的缓存文件。
    return (int) @filemtime($path) . '.' . (int) @filesize($path);
}

/**
 * 由书签地址推导出站点自己的 /favicon.ico 地址，作为图标的最后一级兜底。
 *
 * 为什么需要它：从 Chrome / Edge 导出的书签文件里**不包含图标地址**，
 * 导入进来的书签 icon_url 全是空的。如果不兜底，这些磁贴会一律显示灰色的默认图标。
 * 有了这一级之后，只要目标站点在根目录放了 favicon.ico（绝大多数站点都有），
 * 不需要任何额外抓取，磁贴立刻就能出图标。
 * 浏览器请求失败时会自动退回默认图标，不会留下破图。
 */
function bn_site_favicon(string $url): string
{
    $p = @parse_url($url);
    if (!is_array($p) || empty($p['host'])) {
        return '';
    }
    // 注意：这里刻意「不」调用 bn_is_private_host()。
    // 那个函数内部会做 gethostbyname()，而本函数在渲染每一个磁贴时都会执行，
    // 一页 100 条书签就是 100 次 DNS 解析，会明显拖慢首屏。
    // 而且这里只是拼一个给浏览器用的 URL，服务端并不会去请求它，不需要 SSRF 判断。
    $scheme = strtolower((string) ($p['scheme'] ?? 'https'));
    if (!in_array($scheme, ['http', 'https'], true)) {
        $scheme = 'https';
    }
    // 当前页面是 https 时，图标也必须走 https，否则浏览器会按「混合内容」直接拦掉，
    // 表现就是所有图标都不显示。这里统一升级到 https。
    static $pageHttps = null;
    if ($pageHttps === null) {
        $pageHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
    if ($pageHttps) {
        $scheme = 'https';
    }
    $port = isset($p['port']) ? ':' . (int) $p['port'] : '';
    return $scheme . '://' . $p['host'] . $port . '/favicon.ico';
}

// ===========================================================================
// 10. 限速（每个 key 一个时间戳文件，读写都是 O(1)）
//
// 早期实现把所有 key 塞进一个 data/.rate.json：每写一次就要把整张表读出来、
// json_decode、遍历、再整体重写，全程持独占锁。键的数量随「IP × 书签」增长，
// 高峰期所有点击都在抢同一把锁，还会随文件变大线性变慢。
// 现在一个 key 一个文件（文件名 = sha1(key)），单次操作只碰一个几十字节的文件。
// 每天按概率清理一次过期文件，目录规模自然收敛。
// ===========================================================================

/** 限速文件目录（正常在 data/rate/，拿不到 data 时退到系统临时目录并加站点指纹） */
function bn_rate_dir(): string
{
    $base = defined('BN_DATA_DIR') ? BN_DATA_DIR : sys_get_temp_dir();
    $suffix = defined('BN_DATA_DIR') ? '' : '-' . substr(sha1((defined('DB_FILE') ? DB_FILE : __DIR__)), 0, 8);
    return $base . '/rate' . $suffix;
}

/** 清掉一天前的限速文件（按概率触发，避免每次请求都扫目录） */
function bn_rate_gc(string $dir, int $now): void
{
    $dh = @opendir($dir);
    if ($dh === false) {
        return;
    }
    while (($f = readdir($dh)) !== false) {
        if (!str_ends_with($f, '.ts')) {
            continue;
        }
        $path = $dir . '/' . $f;
        if (@filemtime($path) < $now - 86400) {
            @unlink($path);
        }
    }
    closedir($dh);
}

/** 是否允许执行。true = 允许（并记录本次时间），false = 太频繁被拦 */
function bn_rate_limit(string $key, int $seconds): bool
{
    $dir = bn_rate_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return true; // 目录建不出来就不限速，避免影响正常使用
    }

    $file = $dir . '/' . sha1($key) . '.ts';
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return true;
    }

    $allowed = false;
    $now = time();
    if (flock($fp, LOCK_EX)) {
        $last = (int) trim((string) stream_get_contents($fp));
        if ($now - $last >= $seconds) {
            $allowed = true;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) $now);
            fflush($fp);
        }
        flock($fp, LOCK_UN);
    }
    fclose($fp);

    // 1/200 的概率顺手清一次过期文件（每个 key 一个文件，不清理会越积越多）
    if ($allowed && random_int(1, 200) === 1) {
        bn_rate_gc($dir, $now);
    }
    return $allowed;
}

// ===========================================================================
// 11. 文件上传
// ===========================================================================

/** 服务器允许的最大上传体积（取 upload_max_filesize 与 post_max_size 的较小值） */
function bn_upload_max_bytes(): int
{
    $a = bn_parse_size((string) ini_get('upload_max_filesize'));
    $b = bn_parse_size((string) ini_get('post_max_size'));
    $candidates = array_values(array_filter([$a, $b], static fn(int $v): bool => $v > 0));
    $min = $candidates === [] ? 0 : min($candidates);
    return $min > 0 ? $min : 2097152;
}

/**
 * 校验上传文件，返回临时路径。
 * 返回值：[临时路径|null, 错误信息]；成功时错误信息为空串。
 *
 * @return array{0: ?string, 1: string}
 */
function bn_check_upload(string $field, int $maxBytes = 0): array
{
    $maxBytes = $maxBytes > 0 ? $maxBytes : bn_upload_max_bytes();
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
        return [null, '没有收到上传文件'];
    }
    $f = $_FILES[$field];
    // 攻击者可以伪造 file[]=... 让 $_FILES 的字段变成数组，这里先确认结构是单文件
    if (!isset($f['error'], $f['tmp_name']) || !is_int($f['error']) || !is_string($f['tmp_name'])) {
        return [null, '上传参数格式不正确'];
    }
    $err = $f['error'];
    if ($err !== UPLOAD_ERR_OK) {
        $msg = match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '文件超过服务器允许的上传大小',
            UPLOAD_ERR_PARTIAL => '文件只上传了一部分，请重试',
            UPLOAD_ERR_NO_FILE => '没有选择文件',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录，请联系主机商',
            UPLOAD_ERR_CANT_WRITE => '服务器无法写入临时文件',
            default => '上传失败，请重试',
        };
        return [null, $msg];
    }
    $tmp = $f['tmp_name'];
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return [null, '上传文件校验失败'];
    }
    $size = isset($f['size']) && is_int($f['size']) ? $f['size'] : 0;
    if ($size > $maxBytes) {
        return [null, '文件超过允许大小（最大 ' . bn_human_size($maxBytes) . '）'];
    }
    return [$tmp, ''];
}

// ===========================================================================
// 12. 图标缓存工具（assets/icons/ 的统计、清理、按需删除）
// 命名约定：本程序下载的图标统一存成「32 位 md5 + 图片后缀」，
//           例如 assets/icons/8f14e45fceea167a5a36dedd4bea2543.png
//           只有符合这个命名规则的文件才会被删除，用户自己放进去的文件绝不动。
// ===========================================================================

/** 本程序自己下载的图标文件名规则 */
function bn_icon_filename_pattern(): string
{
    return '/^[a-f0-9]{32}\.(png|jpe?g|gif|webp|ico|svg)$/i';
}

/** 把 icon_local 字段值统一成纯文件名（兼容历史上存过带路径的写法） */
function bn_icon_basename(string $iconLocal): string
{
    return basename(str_replace('\\', '/', trim($iconLocal)));
}

/** 图标的站内访问地址（供前台 <img src> 使用） */
function bn_icon_url(string $iconLocal): string
{
    $name = bn_icon_basename($iconLocal);
    return $name === '' ? '' : 'assets/icons/' . $name;
}

/** 图标缓存统计：文件个数、占用字节、目录是否存在 */
function bn_icon_stats(): array
{
    $dir = BN_ICON_DIR;
    $stats = ['dir' => $dir, 'exists' => is_dir($dir), 'count' => 0, 'bytes' => 0];
    if (!$stats['exists']) {
        return $stats;
    }
    $dh = @opendir($dir);
    if ($dh === false) {
        return $stats;
    }
    while (($f = readdir($dh)) !== false) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        if (!is_file($p)) {
            continue;
        }
        $stats['count']++;
        $stats['bytes'] += (int) @filesize($p);
    }
    closedir($dh);
    return $stats;
}

/**
 * 当前还有多少条书签在引用这个图标文件。
 *
 * 先用 LIKE 在 SQL 里把候选行缩到「包含这个文件名」的极少数（历史数据里 icon_local
 * 可能存的是带路径的写法，所以不能直接等值比较），再在 PHP 里按 basename 精确核对。
 * 早先是把整张表的 icon_local 全捞出来循环，书签一多就是几千行的无谓 IO。
 */
function bn_icon_reference_count(string $iconLocal): int
{
    $name = bn_icon_basename($iconLocal);
    if ($name === '') {
        return 0;
    }
    $rows = db_fetch_all(db_query(
        'SELECT icon_local FROM bookmarks WHERE icon_local LIKE ?',
        ['%' . $name]
    ));
    return count(array_filter(
        $rows,
        static fn(array $r): bool => bn_icon_basename((string) ($r['icon_local'] ?? '')) === $name
    ));
}

/** 删除某个书签记录后，如果它的图标已经没人引用就删掉文件（需求 22.6） */
function bn_delete_icon_if_orphan(string $iconLocal): void
{
    $name = bn_icon_basename($iconLocal);
    if ($name === '' || !preg_match(bn_icon_filename_pattern(), $name)) {
        return;
    }
    try {
        if (bn_icon_reference_count($name) > 0) {
            return;
        }
    } catch (Throwable $e) {
        bn_log_error('图标', '检查图标引用失败，已跳过删除：' . $e->getMessage());
        return;
    }
    $path = BN_ICON_DIR . '/' . $name;
    if (is_file($path)) {
        @unlink($path);
    }
}

/**
 * 清理孤立图标（check.php 的「清理孤立图标」按钮用）。
 * 安全兜底：一旦读不到书签引用表就立刻返回 0，绝不在信息不全的情况下删文件。
 *
 * @return int 实际删除的文件数
 */
function bn_clean_orphan_icons(): int
{
    if (!is_dir(BN_ICON_DIR)) {
        return 0;
    }
    $referenced = [];
    try {
        $rows = db_fetch_all(db_query('SELECT icon_local FROM bookmarks WHERE icon_local <> \'\''));
        foreach ($rows as $r) {
            $n = bn_icon_basename((string) ($r['icon_local'] ?? ''));
            if ($n !== '') {
                $referenced[$n] = true;
            }
        }
    } catch (Throwable $e) {
        bn_log_error('图标', '清理孤立图标时读取引用失败，本次不执行删除：' . $e->getMessage());
        return 0;
    }

    $removed = 0;
    $dh = @opendir(BN_ICON_DIR);
    if ($dh === false) {
        return 0;
    }
    while (($f = readdir($dh)) !== false) {
        if ($f === '.' || $f === '..' || isset($referenced[$f])) {
            continue;
        }
        // 只删符合命名规则的图片，用户手动放的文件（如 index.html）一律不动
        if (!preg_match(bn_icon_filename_pattern(), $f)) {
            continue;
        }
        if (@unlink(BN_ICON_DIR . '/' . $f)) {
            $removed++;
        }
    }
    closedir($dh);
    return $removed;
}

// ---------------------------------------------------------------------------
// 立即注册错误处理，保证后面任何代码出错都是友好页面 + 日志
// ---------------------------------------------------------------------------
bn_setup_error_handlers();
