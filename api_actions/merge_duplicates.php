<?php
/**
 * api_actions/merge_duplicates.php —— 把一组重复书签合并到保留项
 *
 * 参数：keep_id、merge_ids[]
 * 合并规则：点击数相加、创建时间取最早、标签取并集、图标取第一个非空的。
 * 被合并的走软删除进回收站，不是物理删除，反悔还能捞回来。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$keepId = api_int('keep_id', 0);
$mergeIds = array_values(array_filter(api_ids('merge_ids'), static fn(int $v): bool => $v !== $keepId));
if ($keepId <= 0) {
    bn_json_err('请指定要保留的书签');
}
if ($mergeIds === []) {
    bn_json_err('没有需要合并的书签');
}

$keep = db_row('SELECT * FROM bookmarks WHERE id = ? AND deleted_at = 0', [$keepId]);
if ($keep === null) {
    bn_json_err('要保留的书签不存在');
}

$ph = db_placeholders(count($mergeIds));
$rows = db_fetch_all(
    db_query('SELECT * FROM bookmarks WHERE deleted_at = 0 AND id IN (' . $ph . ')', $mergeIds)
);
if ($rows === []) {
    bn_json_err('要合并的书签都不存在了');
}

$clicks = (int) $keep['click_count'];
$created = (int) $keep['created_at'];
$tags = bn_tags_array((string) $keep['tags']);
$iconUrl = (string) $keep['icon_url'];
$iconLocal = (string) $keep['icon_local'];

foreach ($rows as $r) {
    $clicks += (int) $r['click_count'];
    $c = (int) $r['created_at'];
    if ($c > 0 && ($created === 0 || $c < $created)) {
        $created = $c;
    }
    $tags = array_values(array_unique(array_merge($tags, bn_tags_array((string) $r['tags']))));
    if ($iconUrl === '' && (string) $r['icon_url'] !== '') {
        $iconUrl = (string) $r['icon_url'];
    }
    if ($iconLocal === '' && (string) $r['icon_local'] !== '') {
        $iconLocal = (string) $r['icon_local'];
    }
}
if (count($tags) > 10) {
    $tags = array_slice($tags, 0, 10);
}

// 先把点击缓冲落库：待处理的点击行还带着旧 bookmark_id，先写进去，
// 后面那句 UPDATE click_log SET bookmark_id 才能把它们一起并到保留项上
bn_click_spool_flush();

db_begin();
try {
    $bnMergedTags = bn_clean_tags(implode(',', $tags));
    db_exec(
        'UPDATE bookmarks SET click_count = ?, created_at = ?, tags = ?, icon_url = ?, icon_local = ? WHERE id = ?',
        [$clicks, $created, $bnMergedTags, $iconUrl, $iconLocal, $keepId]
    );
    bn_tags_sync($keepId, $bnMergedTags);
    db_exec(
        'UPDATE bookmarks SET deleted_at = ? WHERE id IN (' . $ph . ')',
        array_merge([time()], $mergeIds)
    );
    // 点击记录也跟着并过去，否则按点击统计会漏
    db_exec(
        'UPDATE click_log SET bookmark_id = ? WHERE bookmark_id IN (' . $ph . ')',
        array_merge([$keepId], $mergeIds)
    );
    db_commit_or_fail('合并重复书签');
} catch (Throwable $e) {
    db_rollback();
    bn_log_error('重复', '合并失败：' . $e->getMessage());
    bn_json_err('合并失败，请稍后重试', 500);
}

bn_clean_orphan_icons();
bn_forget_tag_counts();
bn_log_action('merge', 'bookmark', $keepId, '合并 ' . count($rows) . ' 条重复书签到「' . (string) $keep['title'] . '」');

bn_json_ok(['keep_id' => $keepId, 'merged' => count($rows)], '已合并 ' . count($rows) . ' 条');
