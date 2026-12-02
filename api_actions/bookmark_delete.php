<?php
/**
 * api_actions/bookmark_delete.php —— 删除单条书签（软删除，进回收站）
 *
 * 参数：id
 * 说明：不真的 DELETE，只写 deleted_at，回收站里还能恢复。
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
if ($id <= 0) {
    bn_json_err('缺少书签 id');
}

$row = db_row('SELECT id, title FROM bookmarks WHERE id = ? AND deleted_at = 0', [$id]);
if ($row === null) {
    bn_json_err('书签不存在或已删除');
}

db_exec('UPDATE bookmarks SET deleted_at = ? WHERE id = ?', [time(), $id]);

// 书签变动会影响标签统计（缓存 5 分钟），必须立刻失效，
// 否则侧边栏会继续显示已经删掉的标签。
bn_forget_tag_counts();

// 这里刻意「不」调用 bn_delete_icon_if_orphan()：软删除只是把 deleted_at 写上去，
// 记录本身还在、仍然引用着图标，而引用计数不看 deleted_at —— 也就是说那次调用
// 100% 会提前返回，只白白换一次 icon_local 的全表 LIKE 扫描。
// 图标真正被清掉的地方是彻底删除 / 过期清理 / 撤销导入（那些才是物理删除）。

bn_log_action('bookmark_delete', 'bookmark', $id, '删除「' . (string) $row['title'] . '」');

bn_json_ok(['id' => $id], '已移入回收站');
