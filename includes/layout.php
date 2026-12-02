<?php
/**
 * includes/layout.php —— 前台布局函数
 *
 * 只提供两个输出函数（前台专用，后台请用 admin_layout.php，两者不混用）：
 *   page_header($title)  输出 <!DOCTYPE html> ... 侧边栏 ... <main class="main"> 的开头
 *   page_footer()        输出 </main> + 页脚 + （仅管理员）底部工具栏 + script + </body></html>
 *
 * 侧边栏结构（需求 11.1）：
 *   顶部：站名（纯文字）+ 主题切换按钮
 *   中间（可滚动）：分类列表（全部 / 各分类 + 数量 / ＋ 添加分类[仅管理员]）
 *                   + 细分隔线 + 标签块（默认 10 个、超出有展开全部、没有标签时整块隐藏）
 *   底部：用户卡片（游客「登录」/ 管理员「退出」）
 *
 * 关于防闪烁：<head> 里在所有 CSS 之前先跑一段内联 JS，
 * 把 localStorage 里的主题和布局偏好写进 <html> 的 data-theme / data-layout，
 * 这样首屏渲染出来就是正确颜色，不会先白一下再变黑。
 *
 * bn_js_config() 是前台和后台共用的「前端配置组装」函数（admin_layout.php 会 require 本文件），
 * 但后台绝不会调用 page_header()/page_footer()。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_LAYOUT_LOADED')) {
    return;
}
define('BN_LAYOUT_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/tags.php';

// ===========================================================================
// 基础数据
// ===========================================================================

/** 当前生效的主题色（必须落在允许的 key 列表里，否则回退 blue） */
function bn_theme_color(): string
{
    $c = setting('theme_color');
    if (!in_array($c, bn_color_list(), true)) {
        $c = 'blue';
    }
    return $c;
}

/** 首次访问时的默认主题：auto / light / dark */
function bn_default_theme(): string
{
    $t = setting('default_theme');
    return in_array($t, ['auto', 'light', 'dark'], true) ? $t : 'auto';
}

/** 分类列表 + 数量（含未分类和总数统计） */
function bn_layout_data(bool $includePrivate): array
{
    // page_header() 和 bn_js_config() 在同一次请求里都会调用它，
    // 这里按口径做请求内缓存，省掉一整轮重复的聚合查询。
    static $cache = [];
    $cacheKey = $includePrivate ? 'all' : 'public';
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $sql = 'SELECT c.id, c.name, COUNT(b.id) AS cnt'
        . ' FROM categories c'
        . ' LEFT JOIN bookmarks b ON b.category_id = c.id AND b.deleted_at = 0';
    if (!$includePrivate) {
        $sql .= ' AND b.is_private = 0';
    }
    $sql .= ' GROUP BY c.id, c.name ORDER BY c.sort_order ASC, c.id ASC';

    $categories = [];
    foreach (db_fetch_all(db_query($sql)) as $r) {
        $categories[] = [
            'id'    => (int) $r['id'],
            'name'  => (string) $r['name'],
            'count' => (int) $r['cnt'],
        ];
    }

    $where = 'deleted_at = 0';
    if (!$includePrivate) {
        $where .= ' AND is_private = 0';
    }
    // 总数和「未分类」用同一条聚合查出来：分类被删掉后 category_id 会指向不存在的分类，
    // 这些一律归「未分类」。
    $row = db_row(
        'SELECT COUNT(*) AS total,'
        . ' SUM(CASE WHEN category_id = 0 OR category_id NOT IN (SELECT id FROM categories)'
        . ' THEN 1 ELSE 0 END) AS uncategorized'
        . ' FROM bookmarks WHERE ' . $where
    ) ?? [];
    $total = (int) ($row['total'] ?? 0);
    $uncategorized = (int) ($row['uncategorized'] ?? 0);

    return $cache[$cacheKey] = [
        'categories'    => $categories,
        'uncategorized' => $uncategorized,
        'total'         => $total,
    ];
}

/** 组装给前端 JS 用的配置（前台后台共用） */
function bn_js_config(bool $isAdmin): array
{
    return [
        'isAdmin'       => $isAdmin,
        // 游客没有任何写操作，不需要 CSRF token；不下发可以少暴露一点信息
        'token'         => $isAdmin ? bn_csrf_token() : '',
        'defaultTheme'  => bn_default_theme(),
        'searchEngines' => bn_search_engines(),
        'foodList'      => bn_food_list(),
        'colorList'     => bn_color_items(),
        // 分类数量必须按当前身份取：游客只能看到公开口径，
        // 否则 window.BN 里会带上私有书签的数量，而且还会多跑一次全量聚合
        'categories'    => bn_layout_data($isAdmin)['categories'],
    ];
}

/** 输出 window.BN = {...}（JSON_HEX_TAG 保证不会出现 </script> 截断） */
function bn_js_config_tag(bool $isAdmin): string
{
    $json = (string) json_encode(
        bn_js_config($isAdmin),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    return '<script>window.BN = ' . $json . ';</script>';
}

// ===========================================================================
// 书签磁贴渲染（前台主页用）
// ===========================================================================

/**
 * 渲染一个书签磁贴。
 *
 * 视觉规则（需求 11.2）：
 *   - 只显示「图标 + 标题」，不显示标签胶囊、不显示状态圆点；
 *   - 标题占满剩余空间，过长由 CSS 截断；
 *   - 状态用 2px 描边表达（class s-ok / s-bad / s-unknown）；
 *   - 置顶加 📌、私有加 🔒；
 *   - 图标优先级：icon_local → icon_url → 默认图标（CSS 画的圆角方块 + 🔗）；
 *     远程图标失败时 img 自我移除，露出下面的默认图标。
 *
 * HTML 结构说明：外层是 div，里面放一个绝对定位铺满的 <a class="tile-link">，
 * 这样既能让整块可点、又能让管理员的两个按钮浮在上面——不用 <a> 里嵌 <button> 那种非法结构。
 */
function bn_render_tile(array $b, bool $isAdmin): string
{
    $id = (int) ($b['id'] ?? 0);
    $title = (string) ($b['title'] ?? '');
    $url = (string) ($b['url'] ?? '');
    $domain = bn_url_host($url);
    $tags = (string) ($b['tags'] ?? '');
    $desc = (string) ($b['description'] ?? '');
    $status = (int) ($b['status'] ?? -1);
    $isPrivate = (int) ($b['is_private'] ?? 0) === 1;
    $isPinned = (int) ($b['is_pinned'] ?? 0) === 1;
    $color = (string) ($b['color'] ?? '');
    $iconLocal = (string) ($b['icon_local'] ?? '');
    $iconUrl = (string) ($b['icon_url'] ?? '');
    $lastChecked = (int) ($b['last_checked'] ?? 0);

    // 图标地址：icon_local → icon_url → 站点自己的 /favicon.ico
    // 最后那一级很关键：导入进来的书签本身不带图标地址，靠它才能自动出图标。
    $icon = '';
    if ($iconLocal !== '') {
        $icon = bn_icon_url($iconLocal);
    }
    if ($icon === '' && $iconUrl !== '') {
        $icon = $iconUrl;
    }
    $favicon = bn_site_favicon($url);
    if ($icon === '') {
        $icon = $favicon;
    }
    // https 页面里的 http 图标会被浏览器按混合内容直接拦掉：能升级就升级，
    // 升级后加载失败会走 onerror 的 favicon 兜底，不会留下破图。
    if ($icon !== '' && str_starts_with($icon, 'http://') && bn_is_https()) {
        $icon = 'https://' . substr($icon, 7);
    }
    // 主图标加载失败时再试一次站点根目录的 favicon.ico，还失败才露出默认图标
    $iconRetry = ($favicon !== '' && $favicon !== $icon) ? $favicon : '';

    // 状态配色与后台表格共用同一份映射（bn_status_key()），这里只加前台的前缀
    $statusClass = 's-' . bn_status_key($status);

    // 自定义颜色：只接受 #RRGGBB / #RGB 形状，防止把任意内容注进 style。
    // array_find() 是 8.4 新增的：这里直接从颜色表里捞出这一项，命中即停。
    $style = '';
    if ($color !== '') {
        $item = array_find(bn_color_items(), static fn(array $i): bool => $i['key'] === $color);
        if ($item !== null && preg_match('/^#[0-9a-fA-F]{3,8}$/', $item['hex']) === 1) {
            $style = ' style="--tile-accent:' . h($item['hex']) . '"';
        }
    }

    $checkLabel = '最后检测：' . bn_last_checked_label($lastChecked);

    // data-checked 区分「从没测过」和「测过但连不上」，两者都是 status = -1，
    // 但一个该显示虚线（未验证）、一个该显示实线灰（已验证但不通）。
    // 游客页面没有编辑弹窗，data-url / data-note 就不下发了，少传不少字节；
    // 图标地址的两个 data-* 没有任何 JS 使用，直接去掉。
    $html = '<div class="tile ' . $statusClass . '"'
        . ' data-checked="' . ($lastChecked > 0 ? '1' : '0') . '"'
        . ' data-id="' . $id . '"'
        . ' data-category-id="' . (int) ($b['category_id'] ?? 0) . '"'
        . ' data-tags="' . h($tags) . '"'
        . ' data-title="' . h($title) . '"'
        . ' data-domain="' . h($domain) . '"'
        . ' data-desc="' . h($desc) . '"';
    if ($isAdmin) {
        // 这些字段只有编辑弹窗 / 右键菜单 / 检测用，游客不输出
        $html .= ' data-note="' . h((string) ($b['note'] ?? '')) . '"'
            . ' data-url="' . h($url) . '"'
            . ' data-pinned="' . ($isPinned ? 1 : 0) . '"'
            . ' data-private="' . ($isPrivate ? 1 : 0) . '"'
            . ' data-status="' . $status . '"'
            . ' data-last-checked="' . $lastChecked . '"'
            . ' data-color="' . h($color) . '"';
    }
    $html .= $style . '>';
    $html .= '<span class="tile-icon"><span class="icon-fallback">🔗</span>';
    if ($icon !== '') {
        // onerror 里做两件事：先换 data-fav 再试一次，第二次还失败才移除 img 露出默认图标。
        // 写成内联表达式是为了不依赖 script.js 是否已经加载（图片报错可能早于脚本执行）。
        $html .= '<img src="' . h($icon) . '" alt="" loading="lazy" referrerpolicy="no-referrer"'
            . ($iconRetry !== '' ? ' data-fav="' . h($iconRetry) . '"' : '')
            . ' onerror="if(this.dataset.fav&&!this.dataset.tried){this.dataset.tried=\'1\';this.src=this.dataset.fav;}else{this.remove();}">';
    }
    $html .= '</span>';
    $html .= '<span class="tile-title">' . h($title) . '</span>';
    if ($isPinned || $isPrivate) {
        $html .= '<span class="tile-flags">' . ($isPinned ? '📌' : '') . ($isPrivate ? '🔒' : '') . '</span>';
    }
    // target="_blank"：在新标签页打开。href 仍然指向 ?c=go，
    // 所以点击数照样会 +1、click_log 照样会记录，只是不再把当前页顶掉。
    $html .= '<a class="tile-link" href="index.php?c=go&id=' . $id . '"'
        . ' target="_blank" rel="noopener noreferrer"'
        . ' aria-label="打开 ' . h($title) . '（新标签页）" title="' . h($checkLabel) . '"></a>';
    if ($isAdmin) {
        $html .= '<span class="tile-admin">'
            . '<button type="button" data-act="tile-edit" data-id="' . $id . '">编辑</button>'
            . '<button type="button" data-act="tile-delete" data-id="' . $id . '">删除</button>'
            . '</span>';
    }
    $html .= '</div>';
    return $html;
}

// ===========================================================================
// 前台页面输出
// ===========================================================================

/**
 * 输出前台页面头部：<head> + 侧边栏 + 主区开头。
 * 调用本函数之前不能有任何输出，否则 header() 会失效。
 */
function page_header(string $title): void
{
    bn_security_headers();

    $isAdmin = bn_is_logged_in();
    $siteName = bn_site_name();
    $pageTitle = ($title !== '' && $title !== $siteName) ? $title . ' · ' . $siteName : $siteName;
    $color = bn_theme_color();
    $defaultTheme = bn_default_theme();
    $data = bn_layout_data($isAdmin);
    $tags = $isAdmin ? bn_tag_counts(true) : bn_tag_counts(false);

    $curCat = isset($_GET['category']) ? bn_scalar_int($_GET['category'] ?? 0)  : 0;
    $curTag = isset($_GET['tag']) ? mb_trim(bn_scalar_string($_GET['tag'])) : '';

    echo '<!DOCTYPE html>' . "\n";
    echo '<html lang="zh-CN" data-theme-color="' . h($color) . '" data-theme-default="' . h($defaultTheme) . '">' . "\n";
    echo '<head>' . "\n";
    echo '<meta charset="UTF-8">' . "\n";
    echo '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">' . "\n";
    echo '<meta name="color-scheme" content="light dark">' . "\n";
    echo '<title>' . h($pageTitle) . '</title>' . "\n";
    // 防闪烁：必须放在所有 CSS 之前（主题 + 布局偏好，和后台共用同一份实现）
    echo bn_theme_boot_script(true) . "\n";
    echo bn_js_config_tag($isAdmin) . "\n";
    // 站点图标：后台设置过就用上传的，没设置就内联一个书签 emoji（data URI，不发请求）
    $bnIconHref = bn_site_icon_href();
    if ($bnIconHref === '') {
        $bnIconHref = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><text y=".9em" font-size="90">🔖</text></svg>');
    }
    echo '<link rel="icon" href="' . h($bnIconHref) . '">' . "\n";
    echo '<link rel="stylesheet" href="assets/style.css?v=' . h(bn_asset_version('assets/style.css')) . '">' . "\n";
    echo '</head>' . "\n";
    echo '<body' . ($isAdmin ? ' class="has-toolbar"' : '') . '>' . "\n";
    echo '<div class="app">' . "\n";

    // ---------------- 左侧栏 ----------------
    echo '<aside class="sidebar" id="sidebar">' . "\n";
    echo '  <div class="sidebar-head">' . "\n";
    echo '    <a class="brand" href="index.php">' . h($siteName) . '</a>' . "\n";
    echo '  </div>' . "\n";
    echo '  <div class="sidebar-body">' . "\n";

    // 分类列表
    echo '    <nav class="cat-list">' . "\n";
    $allActive = ($curCat === 0 && $curTag === '') ? ' active' : '';
    echo '      <a class="cat-item' . $allActive . '" href="index.php" data-cat="0">'
        . '<span class="nm">全部</span><span class="cnt">' . (int) $data['total'] . '</span></a>' . "\n";
    foreach ($data['categories'] as $cat) {
        $active = ($curCat === $cat['id'] && $curTag === '') ? ' active' : '';
        echo '      <a class="cat-item' . $active . '" href="index.php?category=' . (int) $cat['id'] . '" data-cat="' . (int) $cat['id'] . '">'
            . '<span class="nm">' . h($cat['name']) . '</span><span class="cnt">' . (int) $cat['count'] . '</span></a>' . "\n";
    }
    if ($isAdmin) {
        echo '      <button class="cat-add" type="button" data-act="add-category">＋ 添加分类</button>' . "\n";
    }
    echo '    </nav>' . "\n";

    // 标签块：一个标签都没有时整块隐藏。
    // 显示成随机排列的小胶囊：当前选中的标签固定第一，其余每次刷新随机；
    // 数量超过后台设置的 tag_show_count 后收进「展开全部」。
    if ($tags !== []) {
        $tagShowCount = max(5, min(50, setting_int('tag_show_count', 20)));
        $tagItems = [];
        $tagActive = null;
        foreach ($tags as $name => $cnt) {
            $item = ['name' => (string) $name, 'count' => (int) $cnt];
            if ($curTag !== '' && $curTag === (string) $name) {
                $tagActive = $item;
            } else {
                $tagItems[] = $item;
            }
        }
        shuffle($tagItems);
        if ($tagActive !== null) {
            array_unshift($tagItems, $tagActive);
        }

        echo '    <div class="tag-block" id="tagBlock">' . "\n";
        echo '      <div class="tag-title">标签</div>' . "\n";
        echo '      <div class="tag-list" id="tagList">' . "\n";
        foreach ($tagItems as $i => $item) {
            $extra = $i >= $tagShowCount ? ' is-extra' : '';
            $active = ($tagActive !== null && $item['name'] === $tagActive['name']) ? ' active' : '';
            echo '        <a class="tag-item' . $extra . $active . '" href="index.php?tag=' . h(rawurlencode($item['name'])) . '"'
                . ' data-tag="' . h($item['name']) . '"'
                . ' title="' . h($item['name']) . '（' . $item['count'] . '）">'
                . '<span class="nm">' . h($item['name']) . '</span>'
                . '<span class="cnt">' . $item['count'] . '</span></a>' . "\n";
        }
        echo '      </div>' . "\n";
        if (count($tagItems) > $tagShowCount) {
            echo '      <button class="tag-more" type="button" data-act="tag-more">展开全部</button>' . "\n";
        }
        echo '    </div>' . "\n";
    }

    echo '  </div>' . "\n";

    // 底部用户卡片
    echo '  <div class="sidebar-foot">' . "\n";
    if ($isAdmin) {
        echo '    <div class="user-card"><span class="user-name">👤 ' . h(bn_admin_user()) . '</span>'
            . '<a class="user-act" href="index.php?c=logout">退出</a></div>' . "\n";
    } else {
        echo '    <div class="user-card"><a class="user-act login" href="index.php?c=login">登录</a></div>' . "\n";
    }
    echo '  </div>' . "\n";
    echo '</aside>' . "\n";

    echo '<div class="drawer-mask" id="drawerMask"></div>' . "\n";
    echo '<div class="content">' . "\n";
    echo '<main class="main">' . "\n";

    // 移动端顶栏（汉堡 + 站名 + 布局切换 + 明暗切换）
    echo '  <div class="mobile-bar">' . "\n";
    echo '    <button class="hamburger" type="button" data-act="drawer" aria-label="打开菜单">☰</button>' . "\n";
    echo '    <span class="mobile-brand">' . h($siteName) . '</span>' . "\n";
    echo '    <div class="view-actions">' . "\n";
    echo '      <div class="layout-switch" role="group" aria-label="布局切换">' . "\n";
    echo '        <button type="button" data-layout="grid" title="网格布局">▦</button>' . "\n";
    echo '        <button type="button" data-layout="compact" title="紧凑布局">≣</button>' . "\n";
    echo '      </div>' . "\n";
    echo '      <button class="icon-btn" type="button" data-act="theme" aria-label="切换主题">☾</button>' . "\n";
    echo '    </div>' . "\n";
    echo '  </div>' . "\n";
}

/**
 * 输出前台页面尾部：主区结束 + 页脚 + 底部管理员工具栏（仅管理员）+ 脚本。
 * 游客页面里根本不存在这段工具栏 DOM（不是靠 CSS 隐藏）。
 */
function page_footer(): void
{
    $isAdmin = bn_is_logged_in();

    echo '</main>' . "\n";
    echo '<footer class="site-foot">© ' . date('Y') . ' ' . h(bn_site_name());
    if ($isAdmin) {
        echo ' · ' . h(db_driver_label());
    }
    echo '</footer>' . "\n";
    echo '</div>' . "\n";   // .content
    echo '</div>' . "\n";   // .app

    if ($isAdmin) {
        echo '<div class="admin-toolbar" id="adminToolbar">' . "\n";
        echo '  <button class="tb-handle" type="button" data-act="toolbar-toggle" aria-label="更多操作">⋯</button>' . "\n";
        echo '  <div class="tb-items">' . "\n";
        echo '    <button class="tb-btn" type="button" data-act="quick-add" title="点击快速添加，长按打开完整编辑">➕<span>添加书签</span></button>' . "\n";
        echo '    <button class="tb-btn" type="button" data-act="add-category">📁<span>添加分类</span></button>' . "\n";
        echo '    <button class="tb-btn" type="button" data-act="check-all">🔍<span>检测全部</span></button>' . "\n";
        echo '    <a class="tb-btn" href="admin.php">📊<span>进入后台</span></a>' . "\n";
        echo '    <button class="tb-btn" type="button" data-act="theme">🌙<span>主题</span></button>' . "\n";
        echo '    <button class="tb-btn" type="button" data-act="top">⬆️<span>返回顶部</span></button>' . "\n";
        echo '    <a class="tb-btn" href="index.php?c=logout">🚪<span>退出登录</span></a>' . "\n";
        echo '  </div>' . "\n";
        echo '</div>' . "\n";
    }

    echo '<script src="assets/common.js?v=' . h(bn_asset_version('assets/common.js')) . '"></script>' . "\n";
    echo '<script src="assets/script.js?v=' . h(bn_asset_version('assets/script.js')) . '"></script>' . "\n";
    echo '</body>' . "\n";
    echo '</html>' . "\n";
}
