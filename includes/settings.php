<?php
/**
 * includes/settings.php —— 配置读写层（settings 表键值对）
 *
 * 职责：
 *  1) 把 settings 表一次性读进内存缓存，同一个请求内只查一次库；
 *  2) 提供带默认值的读取接口：setting() / setting_int() / setting_bool() / setting_json()；
 *  3) 提供写入接口：set_setting() / set_settings() / delete_setting()，写完全局清缓存；
 *  4) secret / api_token / cron_key 三个自动生成项：首次访问自动补上，绝不出现空 key；
 *  5) search_engines（搜索引擎列表）、food_list（今日菜单）、default_color_list（预设颜色）
 *     三项默认值在这里定义，用户都可以在后台「系统设置 → 站点设置」里自由增删改。
 *
 * 约定：config/config.php 里只有 DB_FILE / DB_DRIVER / ADMIN_USER / ADMIN_PASS_HASH 等安装前常量，
 *      黄历 API Key（almanac_api_key）等运营配置一律走本文件（settings 表）。
 *      修改密码只写 settings.admin_pass_hash，不碰 config.php。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_SETTINGS_LOADED')) {
    return;
}
define('BN_SETTINGS_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';

// ===========================================================================
// 各项默认值（用户可在后台自行修改，这里只给一份开箱即用的初始值）
// ===========================================================================

/** 默认搜索引擎：只内置百度 / Google / Bing 三个，后台可自行增删改 */
function bn_default_search_engines(): array
{
    return [
        ['name' => '百度', 'url' => 'https://www.baidu.com/s?wd=%s'],
        ['name' => 'Google', 'url' => 'https://www.google.com/search?q=%s'],
        ['name' => 'Bing', 'url' => 'https://www.bing.com/search?q=%s'],
    ];
}

/** 默认菜品清单（"今天吃什么"卡用，后台可自行增删改） */
function bn_default_food_list(): array
{
    return [
        '番茄炒蛋', '红烧肉', '宫保鸡丁', '麻辣香锅',
        '兰州拉面', '黄焖鸡米饭', '沙县小吃', '麻辣烫',
        '饺子', '寿司', '汉堡', '轻食沙拉',
    ];
}

/** 默认预设颜色（书签颜色选择用；key 是存库值，label 是显示名，hex 是色块颜色） */
function bn_default_color_list(): array
{
    return [
        ['key' => 'blue', 'label' => '蓝', 'hex' => '#4a7cff'],
        ['key' => 'teal', 'label' => '青绿', 'hex' => '#0ea5a5'],
        ['key' => 'purple', 'label' => '紫', 'hex' => '#8b5cf6'],
        ['key' => 'orange', 'label' => '橙', 'hex' => '#f97316'],
        ['key' => 'pink', 'label' => '粉', 'hex' => '#ec4899'],
        ['key' => 'gray', 'label' => '灰', 'hex' => '#64748b'],
    ];
}

/** 全部设置的默认值（JSON 类项在这里直接编码成字符串，保持 setting() 返回类型统一） */
function settings_defaults(): array
{
    static $d = null;
    if ($d !== null) {
        return $d;
    }
    $json = static fn(array $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $d = [
        // 安装状态
        'installed'              => '0',
        'admin_user'             => defined('ADMIN_USER') ? (string) ADMIN_USER : 'admin',
        'admin_pass_hash'        => (defined('ADMIN_PASS_HASH') && ADMIN_PASS_HASH !== '__NOT_SET__') ? (string) ADMIN_PASS_HASH : '',
        // 自动生成的密钥
        'secret'                 => '',
        'api_token'              => '',
        'cron_key'               => '',
        'auth_epoch'             => '0',   // 改密码 / 退出登录时递增，旧 Cookie 立即失效
        // 站点
        'site_name'              => '我的书签导航',
        'theme_color'            => 'blue',
        'default_theme'          => 'auto',      // auto / light / dark
        'tag_show_count'         => '20',        // 侧边栏标签默认显示数量（5–50）
        'search_engines'         => $json(bn_default_search_engines()),
        'food_list'              => $json(bn_default_food_list()),
        'default_color_list'     => $json(bn_default_color_list()),
        'almanac_api_key'        => '',          // 今日宜忌 API Key（showapi，后台「系统设置」里填写）
        // 链接检测
        'lazy_check_enabled'     => '1',         // 主页加载后顺手检测
        'lazy_check_count'       => '3',         // 每次最多检测几条
        'lazy_check_interval'    => '3600',      // 同一条多久内不重复检测（秒）
        // 元信息抓取
        'fetch_meta_enabled'     => '1',
        'fetch_timeout'          => '8',
        // 清理与备份
        'trash_retention_days'   => '30',
        'click_log_retention_days' => '90',
        'backup_keep_count'      => '10',
        // 缓存类（内容由程序写入，这里只保证 key 存在）
        'stats_cache'            => '',
        'almanac_cache'          => '',
        'tag_counts_public'      => '',
        'tag_counts_all'         => '',
    ];
    return $d;
}

// ===========================================================================
// 内存缓存 + 读写
// ===========================================================================

final class BN_Settings
{
    /** 缺失就自动生成的三把密钥（key => random_bytes 的字节数） */
    private const array AUTO_KEYS = ['secret' => 32, 'api_token' => 16, 'cron_key' => 16];

    private static ?array $cache = null;

    /** 读全部设置（同一请求只查一次库），并顺手补齐缺失的自动生成项 */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $rows = db_fetch_all(db_query('SELECT "key", "value" FROM settings'));
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['key']] = (string) $r['value'];
        }
        // 三个密钥缺失就自动生成（首次访问、或恢复了一个不含这些键的旧备份时）
        foreach (self::AUTO_KEYS as $k => $bytes) {
            if (($map[$k] ?? '') === '') {
                $map[$k] = bn_random_key($bytes);
                db_exec('INSERT OR REPLACE INTO settings("key", "value") VALUES(?, ?)', [$k, $map[$k]]);
            }
        }
        self::$cache = $map;
        return $map;
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    public static function get(string $key, ?string $default = null): string
    {
        $all = self::all();
        if (isset($all[$key]) && $all[$key] !== '') {
            return $all[$key];
        }
        if ($default !== null) {
            return $default;
        }
        return settings_defaults()[$key] ?? '';
    }
}

/** 写一项设置 */
function set_setting(string $key, $value): bool
{
    $res = db_query('INSERT OR REPLACE INTO settings("key", "value") VALUES(?, ?)', [$key, (string) $value]);
    BN_Settings::forget();
    if ($res === false) {
        return false;
    }
    // 设置会影响前台渲染（站点名 / 主题色 / 菜谱……），让游客页面的 ETag 立刻失效
    bn_bump_content_rev();
    return true;
}

/** 一次写多项（事务包裹，全成功才提交） */
function set_settings(array $kv): bool
{
    if ($kv === []) {
        return true;
    }
    db_begin();
    try {
        foreach ($kv as $k => $v) {
            $res = db_query('INSERT OR REPLACE INTO settings("key", "value") VALUES(?, ?)', [(string) $k, (string) $v]);
            if ($res === false) {
                throw new RuntimeException('写入设置失败：' . $k);
            }
        }
        db_commit_or_fail('保存设置');
        BN_Settings::forget();
        bn_bump_content_rev();
        return true;
    } catch (Throwable $e) {
        db_rollback();
        BN_Settings::forget();
        bn_log_error('设置', $e->getMessage());
        return false;
    }
}

/** 删除一项设置（删除后回到默认值） */
function delete_setting(string $key): bool
{
    $ok = db_query('DELETE FROM settings WHERE "key" = ?', [$key]) !== false;
    BN_Settings::forget();
    return $ok;
}

/** 读取字符串设置 */
function setting(string $key, ?string $default = null): string
{
    return BN_Settings::get($key, $default);
}

/** 读取整型设置 */
function setting_int(string $key, int $default = 0): int
{
    $v = setting($key, (string) $default);
    return is_numeric($v) ? (int) $v : $default;
}

/** 读取布尔设置（'1' 为真） */
function setting_bool(string $key, bool $default = false): bool
{
    return setting($key, $default ? '1' : '0') === '1';
}

/** 读取 JSON 设置；解析失败返回 $default */
function setting_json(string $key, array $default = []): array
{
    $raw = setting($key, '');
    if ($raw === '') {
        return $default;
    }
    $v = json_decode($raw, true);
    return is_array($v) ? $v : $default;
}

// ===========================================================================
// 常用设置的类型化读取（业务层直接用这些，别到处 setting() + json_decode）
// ===========================================================================

/** 管理员用户名（安装后以 settings.admin_user 为准，config 里的 ADMIN_USER 只是初始值） */
function bn_admin_user(): string
{
    $u = setting('admin_user');
    return $u !== '' ? $u : 'admin';
}

/** 管理员密码哈希（优先 settings.admin_pass_hash） */
function bn_admin_pass_hash(): string
{
    $h = (string) setting('admin_pass_hash');
    if ($h !== '') {
        return $h;
    }
    return (defined('ADMIN_PASS_HASH') && ADMIN_PASS_HASH !== '__NOT_SET__') ? (string) ADMIN_PASS_HASH : '';
}

/** 是否已经完成首次安装 */
function bn_is_installed(): bool
{
    return setting('installed') === '1' && bn_admin_pass_hash() !== '';
}

/** 完成首次安装：写用户名 + 密码哈希 + installed 标记 */
function bn_complete_install(string $user, string $passHash): bool
{
    return set_settings([
        'admin_user'      => $user,
        'admin_pass_hash' => $passHash,
        'installed'       => '1',
    ]);
}

/**
 * 搜索引擎列表（过滤掉缺 name/url 或 url 里没有 %s 的脏数据）
 *
 * 首页一次请求会取两遍（page_header 的 window.BN 配置 + 控制器渲染下拉框），
 * 所以按「原始设置串」做请求内缓存：同一次请求里保存完设置再读，
 * 原始串变了就会重新解析，不会读到旧值。
 */
function bn_search_engines(): array
{
    static $cache = [];
    $raw = setting('search_engines', '');
    if (isset($cache[$raw])) {
        return $cache[$raw];
    }

    $list = setting_json('search_engines', bn_default_search_engines());
    $out = [];
    foreach ($list as $e) {
        if (!is_array($e)) {
            continue;
        }
        $name = mb_trim(bn_scalar_string($e['name'] ?? ''));
        $url = trim(bn_scalar_string($e['url'] ?? ''));
        if ($name === '' || $url === '' || !preg_match('#^https?://#i', $url) || !str_contains($url, '%s')) {
            continue;
        }
        $out[] = ['name' => $name, 'url' => $url];
    }
    return $cache[$raw] = ($out !== [] ? $out : bn_default_search_engines());
}

/** 今日菜单列表（同样做请求内缓存，首页会取两遍） */
function bn_food_list(): array
{
    static $cache = [];
    $raw = setting('food_list', '');
    if (isset($cache[$raw])) {
        return $cache[$raw];
    }

    $list = setting_json('food_list', bn_default_food_list());
    $out = [];
    foreach ($list as $f) {
        if (is_string($f) && mb_trim($f) !== '') {
            $out[] = mb_trim($f);
        }
    }
    return $cache[$raw] = $out;
}

/** 预设颜色列表（后台可增删；返回 [{key,label,hex}, ...]） */
function bn_color_items(): array
{
    // 渲染磁贴时每条都要查颜色表，做请求内缓存。
    // 缓存 key 用「原始设置字符串」而不是固定一份数组：同一次请求里保存完设置
    // 再读颜色表（比如自检脚本、API 里连续操作）也能立刻拿到新值，不会读到旧缓存。
    static $cache = [];
    $raw = setting('default_color_list', '');
    if (isset($cache[$raw])) {
        return $cache[$raw];
    }

    $list = setting_json('default_color_list', bn_default_color_list());
    $out = [];
    foreach ($list as $item) {
        if (!is_array($item)) {
            continue;
        }
        $key = trim(bn_scalar_string($item['key'] ?? ''));
        if ($key === '') {
            continue;
        }
        $out[] = [
            'key'   => $key,
            'label' => trim(bn_scalar_string($item['label'] ?? $key)),
            'hex'   => trim(bn_scalar_string($item['hex'] ?? '#64748b')),
        ];
    }
    return $cache[$raw] = ($out !== [] ? $out : bn_default_color_list());
}

/** 允许的书签颜色 key 列表（functions.php 里的 bn_color_valid() 会调用它） */
function bn_color_list(): array
{
    return array_column(bn_color_items(), 'key');
}

/**
 * 保存某一组设置。后台设置页（直接 POST）和 api.php?action=save_settings 共用这一套逻辑，
 * 保证两条路走出来的结果完全一致。
 *
 * @param string $group 站点分组：site / security / password / check / fetch / cleanup / backup / appearance
 * @param array  $post  表单数据
 * @return array{0: bool, 1: string} [是否成功, 给用户看的中文提示]
 */
function bn_save_settings_group(string $group, array $post): array
{
    $json = static fn(array $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    switch ($group) {
        case 'site':
            // ---- 搜索引擎：至少保留 1 个，URL 里必须含 %s ----
            $engines = [];
            $seNames = (array) ($post['se_name'] ?? []);
            $seUrls = (array) ($post['se_url'] ?? []);
            foreach (array_values($seNames) as $i => $n) {
                $n = mb_trim(bn_scalar_string($n));
                $u = trim(bn_scalar_string($seUrls[$i] ?? ''));
                if ($n === '' && $u === '') {
                    continue;
                }
                if ($n === '' || $u === '') {
                    return [false, '搜索引擎的名称和地址都要填写。'];
                }
                if (!preg_match('#^https?://#i', $u)) {
                    return [false, '搜索引擎「' . $n . '」的地址必须以 http:// 或 https:// 开头。'];
                }
                if (!str_contains($u, '%s')) {
                    return [false, '搜索引擎「' . $n . '」的地址里必须包含 %s 作为关键词占位符。'];
                }
                $engines[] = ['name' => bn_str_limit($n, 20), 'url' => bn_str_limit($u, 500)];
                if (count($engines) >= 10) {
                    break;
                }
            }
            if ($engines === []) {
                return [false, '至少要保留一个搜索引擎。'];
            }

            // ---- 今日菜单 ----
            $foods = [];
            foreach ((array) ($post['food'] ?? []) as $f) {
                $f = mb_trim(bn_scalar_string($f));
                if ($f === '') {
                    continue;
                }
                $foods[] = bn_str_limit($f, 30);
                if (count($foods) >= 60) {
                    break;
                }
            }

            // ---- 预设颜色 ----
            $colors = [];
            $cKeys = (array) ($post['color_key'] ?? []);
            $cLabels = (array) ($post['color_label'] ?? []);
            $cHex = (array) ($post['color_hex'] ?? []);
            foreach (array_values($cKeys) as $i => $k) {
                $k = strtolower(trim(bn_scalar_string($k)));
                if ($k === '' || !preg_match('/^[a-z0-9_\-]{1,20}$/', $k)) {
                    continue;
                }
                $hex = trim(bn_scalar_string($cHex[$i] ?? ''));
                if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', $hex)) {
                    $hex = '#64748b';
                }
                $label = bn_str_limit(mb_trim(bn_scalar_string($cLabels[$i] ?? '')), 12);
                $colors[] = ['key' => $k, 'label' => $label !== '' ? $label : $k, 'hex' => $hex];
                if (count($colors) >= 12) {
                    break;
                }
            }
            if ($colors === []) {
                return [false, '至少要保留一个预设颜色。'];
            }

            $siteName = mb_trim(bn_scalar_string($post['site_name'] ?? ''));
            $ok = set_settings([
                'site_name'          => $siteName !== '' ? bn_str_limit($siteName, 60) : '我的书签导航',
                'search_engines'     => $json($engines),
                'food_list'          => $json($foods),
                'default_color_list' => $json($colors),
            ]);
            return $ok ? [true, '站点设置已保存'] : [false, '保存失败，请检查 data/ 目录权限'];

        case 'security':
            $kv = [];
            if (!empty($post['regenerate_cron'])) {
                $kv['cron_key'] = bn_random_key(16);
            } else {
                $ck = trim(bn_scalar_string($post['cron_key'] ?? ''));
                if ($ck !== '') {
                    if (!preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $ck)) {
                        return [false, 'cron 密钥只能用字母、数字、- 和 _，长度 8–64 位。'];
                    }
                    $kv['cron_key'] = $ck;
                }
            }
            if (!empty($post['regenerate_token'])) {
                $kv['api_token'] = bn_random_key(16);
            }
            if ($kv === []) {
                return [true, '没有需要修改的内容'];
            }
            $ok = set_settings($kv);
            return $ok ? [true, '安全设置已保存'] : [false, '保存失败'];

        case 'password':
            $cur = bn_scalar_string($post['current'] ?? '');
            $new = bn_scalar_string($post['new'] ?? '');
            $new2 = bn_scalar_string($post['new2'] ?? '');
            if (!bn_verify_password($cur)) {
                return [false, '当前密码不正确。'];
            }
            if (mb_strlen($new, 'UTF-8') < bn_password_min()) {
                return [false, '新密码至少 ' . bn_password_min() . ' 位。'];
            }
            if ($new !== $new2) {
                return [false, '两次输入的新密码不一致。'];
            }
            if (!bn_change_password($new)) {
                return [false, '修改密码失败，请稍后重试。'];
            }
            if (function_exists('bn_log_action')) {
                bn_log_action('password', 'admin', 0, '修改了管理员密码');
            }
            // 当前浏览器会自动续签；auth_epoch 已递增，其他设备的旧登录立即失效
            return [true, '密码已修改，当前浏览器保持登录，其他设备的旧登录已失效'];

        case 'check':
            $ok = set_settings([
                'lazy_check_enabled'  => !empty($post['lazy_check_enabled']) ? '1' : '0',
                'lazy_check_count'    => (string) max(1, min(20, bn_scalar_int($post['lazy_check_count'] ?? 3, 3))),
                'lazy_check_interval' => (string) max(60, min(86400, bn_scalar_int($post['lazy_check_interval'] ?? 3600, 3600))),
            ]);
            return $ok ? [true, '检测设置已保存'] : [false, '保存失败'];

        case 'fetch':
            $ok = set_settings([
                'fetch_meta_enabled' => !empty($post['fetch_meta_enabled']) ? '1' : '0',
                'fetch_timeout'      => (string) max(2, min(30, bn_scalar_int($post['fetch_timeout'] ?? 8, 8))),
            ]);
            return $ok ? [true, '抓取设置已保存'] : [false, '保存失败'];

        case 'cleanup':
            $ok = set_settings([
                'trash_retention_days'     => (string) max(0, min(3650, bn_scalar_int($post['trash_retention_days'] ?? 30, 30))),
                'click_log_retention_days' => (string) max(0, min(3650, bn_scalar_int($post['click_log_retention_days'] ?? 90, 90))),
            ]);
            return $ok ? [true, '清理设置已保存'] : [false, '保存失败'];

        case 'backup':
            $ok = set_setting('backup_keep_count', (string) max(1, min(200, bn_scalar_int($post['backup_keep_count'] ?? 10, 10))));
            return $ok ? [true, '备份设置已保存'] : [false, '保存失败'];

        case 'appearance':
            $theme = bn_scalar_string($post['default_theme'] ?? 'auto');
            $color = bn_scalar_string($post['theme_color'] ?? 'blue');
            // 没提交这个字段时保留原值，避免 API 只改主题时把标签数量重置成 20
            $tagShowCount = max(5, min(50, bn_scalar_int(
                $post['tag_show_count'] ?? setting_int('tag_show_count', 20),
                20
            )));
            $ok = set_settings([
                'default_theme' => in_array($theme, ['auto', 'light', 'dark'], true) ? $theme : 'auto',
                'theme_color'   => in_array($color, bn_color_list(), true) ? $color : 'blue',
                'tag_show_count' => (string) $tagShowCount,
            ]);
            return $ok ? [true, '外观设置已保存'] : [false, '保存失败'];

        case 'icon':
            // 站点图标：单独一组，因为要处理文件上传（表单带 enctype，不走 AJAX）
            $old = (string) setting('site_icon');
            if (!empty($post['icon_remove'])) {
                if ($old !== '' && preg_match('/^site-icon\.(ico|png|jpe?g|webp)$/i', $old) === 1) {
                    @unlink(BN_ROOT . '/assets/' . $old);
                }
                set_setting('site_icon', '');
                return [true, '已清除站点图标'];
            }

            // 走统一的上传校验（结构校验 / is_uploaded_file / 体积上限三层都在里面），
            // 不再自己解析 $_FILES —— 以前这里少了 is_uploaded_file，和项目声明的校验模型不一致。
            [$tmp, $uploadErr] = bn_check_upload('icon_file', 512 * 1024);
            if ($tmp === null) {
                if ($uploadErr === '没有选择文件' || $uploadErr === '没有收到上传文件') {
                    return [false, '请先选择一个图标文件。'];
                }
                return [false, str_contains($uploadErr, '超过') ? $uploadErr : '上传失败：' . $uploadErr];
            }
            $f = (array) $_FILES['icon_file'];

            // 只收位图格式。SVG 故意不支持：它可以内嵌脚本，从同源直接打开会有 XSS 风险。
            $ext = strtolower((string) pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
            $allow = ['ico', 'png', 'jpg', 'jpeg', 'webp'];
            if (!in_array($ext, $allow, true)) {
                @unlink($tmp);
                return [false, '只支持 ico / png / jpg / webp 四种格式。'];
            }
            if ($ext !== 'ico') {
                $info = @getimagesize($tmp);
                if ($info === false) {
                    @unlink($tmp);
                    return [false, '这个文件不是有效的图片。'];
                }
            }

            // 换扩展名时把旧文件一起清掉，避免 assets/ 里堆一串 site-icon.*
            foreach ((array) glob(BN_ROOT . '/assets/site-icon.*') as $oldFile) {
                if (is_string($oldFile) && is_file($oldFile)) {
                    @unlink($oldFile);
                }
            }

            $name = 'site-icon.' . $ext;
            $dst = BN_ROOT . '/assets/' . $name;
            if (!@move_uploaded_file($tmp, $dst)) {
                @unlink($tmp);
                return [false, '保存失败，请检查 assets/ 目录是否可写。'];
            }
            @chmod($dst, 0644);
            set_setting('site_icon', $name);
            return [true, '站点图标已更新'];

        case 'almanac':
            // 黄历 API Key：从 config/config.php 迁移到 settings 表，后台可直接填写/清除。
            $key = mb_trim(bn_scalar_string($post['almanac_api_key'] ?? ''));
            if ($key !== '' && (mb_strlen($key, 'UTF-8') > 128 || preg_match('/[\x00-\x1F\x7F]/', $key))) {
                return [false, '黄历 API Key 不合法（不能包含控制字符，最长 128 个字符）。'];
            }
            $ok = set_setting('almanac_api_key', $key);
            if ($ok) {
                // 换 Key 后清掉旧缓存和失败冷却，下一次访问立即用新 Key 拉取
                set_setting('almanac_cache', '');
                set_setting('almanac_fail_at', '0');
            }
            return $ok ? [true, '黄历 API Key 已保存'] : [false, '保存失败，请检查 data/ 目录权限'];
    }

    return [false, '未知的设置分组。'];
}

/**
 * 站点自己的图标地址（相对路径），没设置返回空字符串。
 * 加了文件修改时间作为 ?v=，换图标后浏览器立刻拿到新的。
 */
function bn_site_icon_href(): string
{
    $name = (string) setting('site_icon');
    if ($name === '' || preg_match('/^site-icon\.(ico|png|jpe?g|webp)$/i', $name) !== 1) {
        return '';
    }
    if (!is_file(BN_ROOT . '/assets/' . $name)) {
        return '';
    }
    return 'assets/' . $name . '?v=' . bn_asset_version('assets/' . $name);
}

/** 站点名 */
function bn_site_name(): string
{
    $n = mb_trim(setting('site_name'));
    return $n !== '' ? $n : '我的书签导航';
}
