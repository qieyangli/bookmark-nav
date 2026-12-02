<?php
/**
 * includes/bootstrap.php —— 统一引导（所有入口只 require 这一个文件）
 *
 * 以前 index.php / admin.php / api.php / check.php / cron.php 各自手写一份 require 清单
 * （7 到 15 条不等），新增一个公共库要记得改 5 个地方；check.php 只加载 7 个，一旦有人
 * 在它里面调用未加载的库函数就会直接抛「未定义函数」。清单收到这里之后，只有这一处需要维护。
 *
 * 注意：本文件**不连接数据库**。入口的差别就在连库方式上：
 *   index / admin / api → db_connect()（连不上就友好报错并终止）
 *   check.php           → db_try_connect()（连不上也要能把自检页显示出来）
 *   cron.php            → 自己 try/catch（失败就 403 且无输出）
 *
 * 加载顺序有意义：functions.php 是一切的基础；db.php 依赖它；settings/anchor 依赖 db；
 * http.php 被 check_url 与 fetch_meta 共用，所以排在它们前面。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_BOOTSTRAP_LOADED')) {
    return;
}
define('BN_BOOTSTRAP_LOADED', true);

require_once __DIR__ . '/../config/config.php';

$bnLibraries = [
    'functions.php',      // 基础工具 / JSON / 日志 / CSRF / SSRF / 限速
    'db.php',             // 数据库封装 + 建表 + 迁移
    'settings.php',       // settings 表读写
    'auth.php',           // 登录态 / 鉴权守卫
    'normalize_url.php',  // URL 规范化与指纹
    'http.php',           // 服务端 HTTP 请求（逐跳 SSRF 校验）
    'fetch_meta.php',     // 元信息抓取与解析
    'check_url.php',      // 链接可用性检测
    'log.php',            // 操作日志 + 保留期清理
    'backup.php',         // 备份 / 恢复
    'import_export.php',  // 导入导出
    'almanac.php',        // 今日宜忌
    'tags.php',           // 标签统计与关联表
    'bookmark.php',       // 书签写入（唯一实现）
    'layout.php',         // 前台布局 + 前端配置
    'maintenance.php',    // 响应交付后的收尾任务
];

foreach ($bnLibraries as $bnLibrary) {
    require_once __DIR__ . '/' . $bnLibrary;
}
unset($bnLibraries, $bnLibrary);
