<?php
/**
 * includes/maintenance.php —— 响应交付之后的收尾任务
 *
 * 这些活儿原本写在 controllers/home.php 末尾（bn_home_after_render），只有首页会跑。
 * 现在首页支持「304 直接命中缓存」，那条路径压根不会进控制器，所以把它抽到这里，
 * 由 index.php 在响应之后统一调用 —— 无论页面是渲染出来的还是 304，维护任务都不会饿死。
 *
 * 两级降级，绝不拖慢首屏：
 *   1) 有 fastcgi_finish_request()（PHP-FPM）→ 先把响应发给浏览器，再慢慢干活；
 *   2) 没有（HelioHost 常见的 mod_fcgid / CGI）→ ignore_user_abort + flush，
 *      且只做纯数据库维护，绝不发外链请求，避免连接被拖到 45 秒超时；
 *   3) 任何异常都吞掉并记日志 —— 后台任务绝不能影响用户已经看到的页面。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_MAINTENANCE_LOADED')) {
    return;
}
define('BN_MAINTENANCE_LOADED', true);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/check_url.php';
require_once __DIR__ . '/almanac.php';
require_once __DIR__ . '/log.php';

/**
 * 把响应交给浏览器。
 *
 * @return bool 是否用上了 fastcgi_finish_request（true 表示连接已释放）
 */
function bn_finish_response(): bool
{
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        return true;
    }
    ignore_user_abort(true);
    @set_time_limit(0);
    while (ob_get_level() > 0) {
        if (!@ob_end_flush()) {
            break;
        }
    }
    @flush();
    return false;
}

/**
 * 页面已交付后的收尾：黄历补拉 + 每小时一次的本地维护。
 *
 * 不再做任何外链检测。原因：HelioHost / 常见虚拟主机跑的是 mod_fcgid，
 * PHP 没有 fastcgi_finish_request() 可提前释放连接，一次慢检测就会把请求
 * 拖到 45 秒 FastCGI 超时，进而 500。链接检测统一交给 cron.php 与后台手动。
 *
 * 调用前必须已经输出完整响应（或已决定返回 304）。
 */
function bn_after_render_tasks(): void
{
    bn_finish_response();

    // 1) 黄历刷新：当天数据还没拉到、且已配置 Key 时补拉一次（超时 5 秒）。
    try {
        if (function_exists('bn_almanac_refresh')) {
            bn_almanac_refresh();
        }
    } catch (Throwable $e) {
        bn_log_error('黄历', '后台刷新失败：' . $e->getMessage());
    }

    // 2) 本地维护（回收站 / 点击日志清理），纯数据库操作，最多一小时一次。
    try {
        if (bn_rate_limit('home_maintenance', 3600)) {
            bn_run_maintenance();
        }
    } catch (Throwable $e) {
        bn_log_error('维护', $e->getMessage());
    }
}
