<?php
/**
 * api_actions/trash.php —— 回收站操作
 *
 * 参数：action = restore（恢复） | purge（彻底删除） | clear（清空）
 *      ids[]（clear 时不需要）
 * 返回：{count}
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$action = api_scalar('action', 'restore');

// 三个动作的 SQL 统一在 includes/bookmark.php（后台回收站页面共用同一份实现），
// 本文件只做参数校验、日志和 JSON 输出。
if ($action === 'clear') {
    $n = bn_trash_clear();
    bn_forget_tag_counts();
    bn_log_action('trash_clear', 'bookmark', 0, '清空回收站，彻底删除 ' . $n . ' 条');
    bn_json_ok(['count' => $n], '回收站已清空');
}

$ids = api_ids('ids');
if ($ids === []) {
    bn_json_err('请先选择要操作的项');
}

if ($action === 'restore') {
    $n = bn_trash_restore_ids($ids);
    bn_forget_tag_counts();
    bn_log_action('trash_restore', 'bookmark', 0, '从回收站恢复 ' . $n . ' 条');
    bn_json_ok(['count' => $n], '已恢复 ' . $n . ' 条');
}

if ($action === 'purge') {
    $n = bn_trash_purge_ids($ids);
    bn_log_action('trash_purge', 'bookmark', 0, '彻底删除 ' . $n . ' 条');
    bn_json_ok(['count' => $n], '已彻底删除 ' . $n . ' 条');
}

bn_json_err('未知的回收站操作');
