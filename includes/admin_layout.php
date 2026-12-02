<?php
/**
 * includes/admin_layout.php —— 后台布局函数
 *
 *   admin_header($title, $active)  输出后台页头：<head> + 侧边栏 + 顶部栏 + <main class="admin-main">
 *   admin_footer()                 输出 </main> + 页脚 + admin.js + </body></html>
 *
 * 注意：调用 admin_header() 之前不能有任何输出（否则 header() / setcookie() 全废）。
 * 侧边栏：仪表盘 / 书签管理 / 分类管理 / 回收站（带条数徽标）/ 重复检测 / 导入 / 导出 /
 *         使用统计 / 操作日志 / 数据备份 / 系统设置，然后一条分割线，再是返回前台 / 退出登录。
 *
 * 本文件 require 了 layout.php，但只为了共用 bn_js_config() 这个前端配置组装函数；
 * 后台绝不会调用 page_header() / page_footer()，前台也不会调用 admin_header() / admin_footer()。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_ADMIN_LAYOUT_LOADED')) {
    return;
}
define('BN_ADMIN_LAYOUT_LOADED', true);

require_once __DIR__ . '/layout.php';

/**
 * 构造后台链接：保留当前 URL 上的所有筛选参数，只覆盖 $overrides 里指定的项。
 * 传 null 表示删除该参数。空字符串会被自动丢掉，链接更干净。
 * 例：在 bookmarks 页调 bn_admin_url(['page' => 2]) → admin.php?c=bookmarks&...&page=2
 */
function bn_admin_url(array $overrides = []): string
{
    $params = [];
    foreach ($_GET as $k => $v) {
        if (is_scalar($v) && (string) $v !== '') {
            $params[(string) $k] = (string) $v;
        }
    }
    if (!isset($params['c'])) {
        $params['c'] = 'dashboard';
    }
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = (string) $v;
        }
    }
    return 'admin.php?' . http_build_query($params);
}

/** 后台侧边栏导航项 */
function bn_admin_nav(): array
{
    return [
        ['key' => 'dashboard',  'label' => '仪表盘',   'icon' => '🏠', 'href' => 'admin.php?c=dashboard'],
        ['key' => 'bookmarks',  'label' => '书签管理', 'icon' => '🔖', 'href' => 'admin.php?c=bookmarks'],
        ['key' => 'categories', 'label' => '分类管理', 'icon' => '📁', 'href' => 'admin.php?c=categories'],
        ['key' => 'trash',      'label' => '回收站',   'icon' => '🗑️', 'href' => 'admin.php?c=trash'],
        ['key' => 'duplicates', 'label' => '重复检测', 'icon' => '🧩', 'href' => 'admin.php?c=duplicates'],
        ['key' => 'import',     'label' => '导入',     'icon' => '⬆️', 'href' => 'admin.php?c=import'],
        ['key' => 'export',     'label' => '导出',     'icon' => '⬇️', 'href' => 'admin.php?c=export'],
        ['key' => 'stats',      'label' => '使用统计', 'icon' => '📈', 'href' => 'admin.php?c=stats'],
        ['key' => 'logs',       'label' => '操作日志', 'icon' => '📝', 'href' => 'admin.php?c=logs'],
        ['key' => 'backups',    'label' => '数据备份', 'icon' => '💾', 'href' => 'admin.php?c=backups'],
        ['key' => 'settings',   'label' => '系统设置', 'icon' => '⚙️', 'href' => 'admin.php?c=settings'],
    ];
}

/** 回收站条数（侧边栏徽标用） */
function bn_admin_trash_count(): int
{
    return db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at > 0');
}

/**
 * 输出后台页头。
 *
 * @param string $title  页面标题（同时用作面包屑末级）
 * @param string $active 当前高亮的导航 key，对应 bn_admin_nav() 里的 key
 */
function admin_header(string $title, string $active = ''): void
{
    bn_security_headers();

    $siteName = bn_site_name();
    $color = bn_theme_color();
    $defaultTheme = bn_default_theme();
    $trashCount = bn_admin_trash_count();

    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="zh-CN" data-theme-color="' . h($color) . '" data-theme-default="' . h($defaultTheme) . '">' . "\n";
    echo '<head>' . "\n";
    echo '<meta charset="UTF-8">' . "\n";
    echo '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">' . "\n";
    echo '<meta name="color-scheme" content="light dark">' . "\n";
    echo '<title>' . h($title . ' · ' . $siteName . ' 后台') . '</title>' . "\n";
    // 防闪烁脚本与前台共用同一份实现（后台不需要恢复布局偏好）
    echo bn_theme_boot_script(false) . "\n";
    // 站点图标：后台设置过就用上传的，没设置就内联一个书签 emoji（data URI，不发请求）
    $bnIconHref = bn_site_icon_href();
    if ($bnIconHref === '') {
        $bnIconHref = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><text y=".9em" font-size="90">🔖</text></svg>');
    }
    echo '<link rel="icon" href="' . h($bnIconHref) . '">' . "\n";
    echo '<link rel="stylesheet" href="assets/admin.css?v=' . h(bn_asset_version('assets/admin.css')) . '">' . "\n";
    echo '</head>' . "\n";
    echo '<body class="admin-body">' . "\n";
    echo '<div class="admin-app">' . "\n";

    // ---------------- 侧边栏 ----------------
    echo '<aside class="admin-side" id="adminSide">' . "\n";
    echo '  <div class="admin-brand"><a href="admin.php">' . h($siteName) . '</a><span class="tag-admin">后台</span></div>' . "\n";
    echo '  <nav class="admin-nav">' . "\n";
    foreach (bn_admin_nav() as $item) {
        $cls = 'nav-item' . ($item['key'] === $active ? ' active' : '') . ($item['key'] === 'trash' ? ' nav-trash' : '');
        echo '    <a class="' . $cls . '" href="' . h($item['href']) . '">'
            . '<span class="ico">' . $item['icon'] . '</span>'
            . '<span class="lbl">' . h($item['label']) . '</span>';
        if ($item['key'] === 'trash' && $trashCount > 0) {
            echo '<span class="badge">' . $trashCount . '</span>';
        }
        echo '</a>' . "\n";
    }
    echo '    <div class="nav-divider"></div>' . "\n";
    echo '    <a class="nav-item" href="index.php"><span class="ico">🏡</span><span class="lbl">返回前台</span></a>' . "\n";
    echo '    <a class="nav-item" href="index.php?c=logout"><span class="ico">🚪</span><span class="lbl">退出登录</span></a>' . "\n";
    echo '  </nav>' . "\n";
    echo '</aside>' . "\n";
    echo '<div class="admin-mask" id="adminMask"></div>' . "\n";

    // ---------------- 右侧 ----------------
    echo '<div class="admin-content">' . "\n";
    echo '<header class="admin-top">' . "\n";
    echo '  <button class="hamburger" type="button" data-act="admin-drawer" aria-label="打开菜单">☰</button>' . "\n";
    echo '  <div class="crumb"><a href="admin.php?c=dashboard">后台</a><span class="sep">/</span><span class="cur">' . h($title) . '</span></div>' . "\n";
    echo '  <div class="top-actions">' . "\n";
    echo '    <button class="icon-btn" type="button" data-act="theme" aria-label="切换主题" title="切换主题">☾</button>' . "\n";
    echo '    <span class="admin-name">👤 ' . h(bn_admin_user()) . '</span>' . "\n";
    echo '  </div>' . "\n";
    echo '</header>' . "\n";
    echo '<main class="admin-main">' . "\n";
}

/** 输出后台页尾 */
function admin_footer(): void
{
    echo '</main>' . "\n";
    echo '<footer class="admin-foot">© ' . date('Y') . ' ' . h(bn_site_name()) . ' · ' . h(db_driver_label()) . '</footer>' . "\n";
    echo '</div>' . "\n";   // .admin-content
    echo '</div>' . "\n";   // .admin-app
    echo bn_js_config_tag(true) . "\n";
    echo '<script src="assets/common.js?v=' . h(bn_asset_version('assets/common.js')) . '"></script>' . "\n";
    echo '<script src="assets/admin.js?v=' . h(bn_asset_version('assets/admin.js')) . '"></script>' . "\n";
    echo '</body>' . "\n";
    echo '</html>' . "\n";
}
