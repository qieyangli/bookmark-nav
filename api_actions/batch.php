<?php
/**
 * api_actions/batch.php —— 批量操作
 *
 * 参数：op = delete | move | private | pin | add_tags | remove_tags
 *      ids[]、value（move 是分类 id，private/pin 是 0/1）、tags（加/去标签用的逗号串）
 * 返回：{count, failed}
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$op = api_scalar('op', '');
$ids = api_ids('ids');
if ($ids === []) {
    bn_json_err('请先选择要操作的项');
}

$allowed = ['delete', 'move', 'private', 'pin', 'add_tags', 'remove_tags'];
if (!in_array($op, $allowed, true)) {
    bn_json_err('未知的批量操作');
}

$ph = db_placeholders(count($ids));
$count = 0;
$failed = 0;
$now = time();

if ($op === 'delete') {
    $rows = db_fetch_all(
        db_query('SELECT id FROM bookmarks WHERE deleted_at = 0 AND id IN (' . $ph . ')', $ids)
    );
    $hit = [];
    foreach ($rows as $r) {
        $hit[] = (int) $r['id'];
    }
    $failed = count($ids) - count($hit);
    if ($hit !== []) {
        $hph = db_placeholders(count($hit));
        db_exec(
            'UPDATE bookmarks SET deleted_at = ? WHERE id IN (' . $hph . ')',
            array_merge([$now], $hit)
        );
        // 这里刻意不调 bn_clean_orphan_icons()：
        // 软删除后记录仍然引用着图标（清理只看 bookmarks.icon_local，不看 deleted_at），
        // 所以刚进回收站的图标一个都不会被删 —— 那次调用只是白扫一遍目录 + 全表。
        // 真正的清理发生在彻底删除 / 过期清理 / 撤销导入时。
        $count = count($hit);
    }
} elseif ($op === 'move') {
    $cat = api_int('value', 0);
    if ($cat > 0 && db_int('SELECT COUNT(*) FROM categories WHERE id = ?', [$cat]) === 0) {
        $cat = 0;
    }
    $count = (int) db_exec(
        'UPDATE bookmarks SET category_id = ? WHERE deleted_at = 0 AND id IN (' . $ph . ')',
        array_merge([$cat], $ids)
    );
} elseif ($op === 'private' || $op === 'pin') {
    $value = (api_int('value', 0)) === 1 ? 1 : 0;
    $col = $op === 'private' ? 'is_private' : 'is_pinned';
    $count = (int) db_exec(
        'UPDATE bookmarks SET ' . $col . ' = ? WHERE deleted_at = 0 AND id IN (' . $ph . ')',
        array_merge([$value], $ids)
    );
} else {
    // 加标签 / 去标签：逐条算新标签集合，最多保留 10 个
    $tags = bn_clean_tags(api_scalar('tags', ''));
    $change = bn_tags_array($tags);
    if ($change === []) {
        bn_json_err('请填写标签');
    }
    $rows = db_fetch_all(
        db_query('SELECT id, tags FROM bookmarks WHERE deleted_at = 0 AND id IN (' . $ph . ')', $ids)
    );
    // 批量改标签：UPDATE bookmarks.tags 和 bookmark_tags 关联表放同一事务，失败整体回滚。
    db_begin();
    try {
        foreach ($rows as $r) {
            $cur = bn_tags_array((string) $r['tags']);
            if ($op === 'add_tags') {
                $next = array_values(array_unique(array_merge($cur, $change)));
                if (count($next) > 10) {
                    $next = array_slice($next, 0, 10);
                }
            } else {
                $next = array_values(array_diff($cur, $change));
            }
            $newTags = bn_clean_tags(implode(',', $next));
            db_exec(
                'UPDATE bookmarks SET tags = ? WHERE id = ?',
                [$newTags, (int) $r['id']]
            );
            bn_tags_sync((int) $r['id'], $newTags);
            $count++;
        }
        db_commit_or_fail('批量修改标签');
    } catch (Throwable $e) {
        db_rollback();
        bn_log_error('批量', '批量改标签失败：' . $e->getMessage());
        bn_json_err('批量操作失败，请稍后重试', 500);
    }
}

bn_forget_tag_counts();
bn_log_action('batch', 'bookmark', 0, '批量' . $op . '，' . $count . ' 条' . ($failed > 0 ? '，失败 ' . $failed . ' 条' : ''));

bn_json_ok(['count' => $count, 'failed' => $failed], '已处理 ' . $count . ' 条');
