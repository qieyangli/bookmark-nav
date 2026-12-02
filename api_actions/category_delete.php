<?php
/**
 * api_actions/category_delete.php —— 删除分类
 *
 * 参数：ids[]、mode（move = 书签移到未分类 / trash = 书签一起进回收站）
 * 返回：{deleted, affected}
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$ids = api_ids('ids');
if ($ids === []) {
    bn_json_err('请先选择要删除的分类');
}
$mode = (api_scalar('mode', 'move')) === 'trash' ? 'trash' : 'move';

$ph = db_placeholders(count($ids));
$names = [];
foreach (db_fetch_all(db_query('SELECT name FROM categories WHERE id IN (' . $ph . ')', $ids)) as $r) {
    $names[] = (string) $r['name'];
}
if ($names === []) {
    bn_json_err('分类不存在');
}

db_begin();
try {
    if ($mode === 'trash') {
        $affected = db_exec(
            'UPDATE bookmarks SET deleted_at = ? WHERE deleted_at = 0 AND category_id IN (' . $ph . ')',
            array_merge([time()], $ids)
        );
    } else {
        // 分类没了，书签回到「未分类」，而不是跟着一起消失
        $affected = db_exec(
            'UPDATE bookmarks SET category_id = 0 WHERE category_id IN (' . $ph . ')',
            $ids
        );
    }
    $deleted = db_exec('DELETE FROM categories WHERE id IN (' . $ph . ')', $ids);
    db_commit_or_fail('删除分类');
} catch (Throwable $e) {
    db_rollback();
    bn_log_error('分类', '删除分类失败：' . $e->getMessage());
    bn_json_err('删除失败，请稍后重试', 500);
}

bn_forget_tag_counts();
bn_log_action(
    'category_delete',
    'category',
    0,
    '删除分类「' . implode('、', $names) . '」，书签' . ($mode === 'trash' ? '一起进回收站' : '移到未分类')
);

bn_json_ok(['deleted' => (int) $deleted, 'affected' => (int) $affected], '已删除');
