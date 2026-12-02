<?php
/**
 * admin.php —— 后台唯一入口
 *
 * 这个文件只做三件事（需求 3.3）：参数解析、鉴权、按白名单分发。
 *
 * 执行顺序很关键：
 *   1) 载入全部公共库并连库；
 *   2) 未完成首次安装 → 跳安装页；
 *   3) bn_require_admin() —— 未登录跳登录页，并把当前后台地址塞进 redirect；
 *   4) 最后才 require 控制器。
 * 注意：admin_header() 之前不能有任何输出，所以这里的顺序一步都不能提前。
 *
 * 路由白名单共 12 个，非法值静默回落到 dashboard（不报错、不输出「无效路由」）。
 */

// 版本守卫必须排在最前：低于 8.4 时后续文件连「解析」都过不了
require_once __DIR__ . '/includes/phpcheck.php';

define('BN_APP', true);

require_once __DIR__ . '/includes/bootstrap.php';
// 后台布局函数只在后台入口加载（前台不加载，避免多解析 160 行）
require_once __DIR__ . '/includes/admin_layout.php';

db_connect();

if (!bn_is_installed()) {
    bn_redirect('check.php?c=install');
}

// 后台所有页面（包括 AJAX 之外的普通页面）都必须在分发前完成登录校验
bn_require_admin();

// ---------------------------------------------------------------------------
// 路由白名单
// ---------------------------------------------------------------------------
$bnRoutes = [
    'dashboard'     => 'dashboard.php',
    'bookmarks'     => 'bookmarks.php',
    'bookmark_edit' => 'bookmark_edit.php',
    'categories'    => 'categories.php',
    'trash'         => 'trash.php',
    'duplicates'    => 'duplicates.php',
    'import'        => 'import.php',
    'export'        => 'export.php',
    'stats'         => 'stats.php',
    'logs'          => 'logs.php',
    'backups'       => 'backups.php',
    'settings'      => 'settings.php',
];

$bnKey = $_GET['c'] ?? 'dashboard';
if (!is_string($bnKey) || !isset($bnRoutes[$bnKey])) {
    $bnKey = 'dashboard';
}

$bnController = __DIR__ . '/admin_controllers/' . $bnRoutes[$bnKey];
if (!is_file($bnController)) {
    bn_fatal('页面不存在', '缺少控制器文件 <code>admin_controllers/' . h($bnRoutes[$bnKey]) . '</code>，请确认文件已完整上传。', 500);
}
require $bnController;
