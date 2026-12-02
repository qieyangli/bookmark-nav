<?php
/**
 * api_actions/toggle_pin.php —— 置顶 / 取消置顶
 *
 * 参数：id, value（1 置顶，0 取消）
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$id = api_int('id', 0);
$value = (api_int('value', 0)) === 1 ? 1 : 0;
if ($id <= 0) {
    bn_json_err('缺少书签 id');
}

$row = db_row('SELECT id, title FROM bookmarks WHERE id = ? AND deleted_at = 0', [$id]);
if ($row === null) {
    bn_json_err('书签不存在或已删除');
}

db_exec('UPDATE bookmarks SET is_pinned = ? WHERE id = ?', [$value, $id]);
bn_log_action('bookmark_edit', 'bookmark', $id, ($value === 1 ? '置顶「' : '取消置顶「') . (string) $row['title'] . '」');

bn_json_ok(['id' => $id, 'is_pinned' => $value], '已更新');
