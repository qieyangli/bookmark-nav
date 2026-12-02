<?php
/**
 * config/config.php —— 全站唯一需要手动编辑的配置文件
 *
 * 本文件只放「安装前就必须确定」的几样东西：
 *   DB_FILE          SQLite 数据库文件绝对路径
 *   DB_DRIVER        数据库驱动（auto / pdo / sqlite3）
 *   ADMIN_USER       管理员用户名（仅首次安装时的初始值）
 *   ADMIN_PASS_HASH  密码哈希占位符，安装完成后真正的哈希存在 settings.admin_pass_hash
 *   ALMANAC_API_KEY  黄历 API Key 占位（1.2.0 起存 settings 表，这里保持空串作迁移兜底）
 *
 * 注意：其余所有可运营的配置（站点名、主题色、搜索引擎、菜单、缓存开关……）全部存在
 *       settings 表里，由后台「系统设置」维护，不要写进本文件。
 *
 * 本文件必须 UTF-8 无 BOM，且第一行第一个字符就是 "<" + "?" + "php"，前面不能有空行或空格。
 */

// 直接访问本文件时兜底拦截（config/.htaccess 之外的第二道防线）
if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

// ---------------------------------------------------------------------------
// 时区：所有入口文件都会 require 本文件，因此在这里统一设定，保证 date() 输出正确
// ---------------------------------------------------------------------------
define('BN_TIMEZONE', 'Asia/Shanghai');
date_default_timezone_set(BN_TIMEZONE);

// ---------------------------------------------------------------------------
// 版本与运行环境
// ---------------------------------------------------------------------------
// 1.1.0 = PHP 8.4 重制版；1.1.1 = 全量检查；1.2.0 = 标签关联表/url_key/标签云/性能与安全优化
// 1.2.1 = 首页排序索引、骨架屏移除、写入路径统一、HTTP 抓取统一（不改变数据格式）
// 1.3.0 = 存储层改 WAL + synchronous=NORMAL、click_log 攒批写、备份/恢复的 WAL 配套
// 1.3.1 = 移除防刷与限流（点击去重 / 登录锁定 / 抓取限速），其余行为不变
// 1.3.2 = PHP 8.5 兼容（移除 curl_close、改用 http_get_last_response_headers），行为不变
define('BN_VERSION', '1.3.2');
// 最低 PHP 版本：8.4。8.4 与 8.5 都已实测；代码里大量使用了 8.4 才有的语法与函数
// （属性钩子 / 非对称可见性 / 类型化常量 / array_find / mb_trim / Dom\HTMLDocument / PDO::connect），
// 低于这个版本会在 includes/functions.php 里直接给出友好提示，不会白屏。
define('BN_MIN_PHP_VERSION', '8.4.0');
define('BN_MIN_PHP_ID', 80400);
// 数据库结构版本（db.php 首次连接时写进 PRAGMA user_version 与 settings.schema_version）
// 3 = bookmarks 增加 url_key（规范化 URL 的 SHA-256，用于重复检测/导入去重索引）
// 4 = 新增 bookmark_tags 关联表（标签统计/筛选走索引，bookmarks.tags 继续保留给展示和导出）
// 5 = 归一化规则调整（保留 t/si），强制重算全部 url_key
// 6 = 新增首页排序复合索引 idx_bookmarks_home（只加索引，不改任何列与数据）
define('BN_SCHEMA_VERSION', 6);
// 管理员密码最小长度（仅影响安装 / 修改密码；已有密码仍可正常登录）
define('BN_PASSWORD_MIN', 10);
// 调试开关：true 时 PHP 错误会显示到页面（仅本机调试用，线上务必保持 false）
define('BN_DEBUG', false);

// ---------------------------------------------------------------------------
// 数据库
// ---------------------------------------------------------------------------
// SQLite 数据库文件。data/ 目录必须可写（Byethost 文件管理器里设成 755，必要时 777）
define('DB_FILE', __DIR__ . '/../data/bookmarks.db');
// 驱动选择：auto（默认，优先 PDO_SQLite，失败自动退回 SQLite3）/ pdo / sqlite3
define('DB_DRIVER', 'auto');
// 错误日志文件（check.php 会读取这里的最近几条）
define('BN_LOG_FILE', __DIR__ . '/../data/error.log');

// ---------------------------------------------------------------------------
// 管理员（首次安装的初始值）
// ---------------------------------------------------------------------------
// 安装向导里填写的管理员用户名会写入 settings.admin_user，这里只是兜底初始值
define('ADMIN_USER', 'admin');
// 保持 __NOT_SET__ 表示「尚未安装」。安装完成后真正生效的是 settings.admin_pass_hash
define('ADMIN_PASS_HASH', '__NOT_SET__');

// ---------------------------------------------------------------------------
// 今日宜忌（showapi.com 856-2 接口）
// 1.2.0 起 API Key 已迁移到 settings 表，请在后台「系统设置 → 今日宜忌」里填写，
// 不要再把明文 key 写进本文件（避免整站打包 / 分享 / 进 Git 时泄露）。
// 这里保留常量定义（空串），仅作旧版本迁移识别。留空时前台「今日宜忌」卡显示「未配置」。
// ---------------------------------------------------------------------------
define('ALMANAC_API_KEY', '');
define('ALMANAC_API_URL', 'https://route.showapi.com/856-2');

// ---------------------------------------------------------------------------
// 目录常量（各文件统一用 __DIR__ 推导，避免相对路径带来的问题）
// ---------------------------------------------------------------------------
define('BN_ROOT', dirname(__DIR__));
define('BN_DATA_DIR', BN_ROOT . '/data');
define('BN_BACKUP_DIR', BN_DATA_DIR . '/backup');
define('BN_ICON_DIR', BN_ROOT . '/assets/icons');
