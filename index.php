<?php
/**
 * index.php —— 前台唯一入口
 *
 * 这个文件只做三件事（需求 3.3）：参数解析、鉴权（需要时）、按白名单分发。
 * 真正的业务逻辑全在 controllers/ 里，公共库在 includes/ 里。
 *
 * 路由白名单：c=home（默认）/ go / fetch_meta / login / logout / tag。
 * 不在白名单里的值一律走 home —— 不报错、也不输出「无效路由」。
 * 绝对不允许出现 include $_GET['c'] . '.php' 这种把用户输入拼进路径的写法。
 */

// 版本守卫必须排在最前：低于 8.4 时后续文件连「解析」都过不了
require_once __DIR__ . '/includes/phpcheck.php';

define('BN_APP', true);

require_once __DIR__ . '/includes/bootstrap.php';

// 连接数据库。连不上会直接输出中文友好错误页，绝不会白屏。
db_connect();

// 还没完成首次安装：无论访问哪个前台路由，都先引导去安装页
if (!bn_is_installed()) {
    bn_redirect('check.php?c=install');
}

// ---------------------------------------------------------------------------
// 路由白名单
// ---------------------------------------------------------------------------
$bnRoutes = [
    'home'       => 'home.php',
    'go'         => 'click.php',
    'fetch_meta' => 'fetch_meta.php',
    'login'      => 'login.php',
    'logout'     => 'login.php',   // 退出登录和登录共用同一个控制器
    'tag'        => 'tag.php',
];

$bnKey = $_GET['c'] ?? 'home';
if (!is_string($bnKey) || !isset($bnRoutes[$bnKey])) {
    $bnKey = 'home';   // 非法值静默回落到默认路由
}

// 游客首页允许协商缓存：命中 If-None-Match 就直接 304，不渲染、不查书签。
// 管理员一律不走缓存（后台要看实时数据，页面里还有 CSRF token）。
if ($bnKey === 'home' && bn_guest_cache_begin()) {
    // 304 也要跑收尾任务，否则「没人看到新页面」会导致懒惰检测永远不跑
    bn_after_render_tasks();
    exit;
}

$bnController = __DIR__ . '/controllers/' . $bnRoutes[$bnKey];
if (!is_file($bnController)) {
    bn_fatal('页面不存在', '缺少控制器文件 <code>controllers/' . h($bnRoutes[$bnKey]) . '</code>，请确认文件已完整上传。', 500);
}
require $bnController;

// 页面已经交给浏览器，再做黄历补拉 / 保留期清理 / 懒惰检测（仅首页需要）
if ($bnKey === 'home') {
    bn_after_render_tasks();
}
