<?php
/**
 * api_actions/find_duplicates.php —— 扫描重复书签
 *
 * 返回：{groups: [{key, url, items: [{id, title, url, category, click_count, created_at}]}]}
 *
 * 判重口径：normalize_url() 之后相同就算重复 —— 去 www、去末尾斜杠、
 * 去 utm_ 系列等跟踪参数、统一大小写和默认端口。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(false);

$hasLegacy = db_int(
    "SELECT 1 FROM bookmarks WHERE deleted_at = 0 AND url <> '' AND url_key = '' LIMIT 1"
) === 1;

$buckets = [];

if ($hasLegacy) {
    // 迁移还没跑完：退回旧的逐条规范化，保证结果正确
    $sql = 'SELECT b.id, b.title, b.url, b.click_count, b.created_at,'
        . ' COALESCE(c.name, \'\') AS category'
        . ' FROM bookmarks b LEFT JOIN categories c ON c.id = b.category_id'
        . ' WHERE b.deleted_at = 0 ORDER BY b.id ASC';
    foreach (db_fetch_all(db_query($sql)) as $r) {
        $key = normalize_url((string) $r['url']);
        if ($key === '') {
            continue;
        }
        $buckets[$key][] = [
            'id'          => (int) $r['id'],
            'title'       => (string) $r['title'],
            'url'         => (string) $r['url'],
            'category'    => (string) $r['category'],
            'click_count' => (int) $r['click_count'],
            'created_at'  => (int) $r['created_at'],
        ];
    }
} else {
    // 只取真正重复的 url_key，再按 key 取明细；命中 idx_bookmarks_url_key，
    // 不再把整张表读进 PHP 逐条 normalize_url()。
    $dupKeys = db_fetch_all(db_query(
        'SELECT url_key, COUNT(*) AS cnt FROM bookmarks'
        . ' WHERE deleted_at = 0 AND url_key <> \'\''
        . ' GROUP BY url_key HAVING cnt > 1 ORDER BY cnt DESC, url_key ASC'
    ));
    $keys = [];
    foreach ($dupKeys as $d) {
        $key = (string) ($d['url_key'] ?? '');
        if ($key !== '') {
            $keys[] = $key;
        }
    }
    foreach (array_chunk($keys, 500) as $chunk) {
        $ph = db_placeholders(count($chunk));
        $rows = db_fetch_all(db_query(
            'SELECT b.id, b.title, b.url, b.url_key, b.click_count, b.created_at,'
            . ' COALESCE(c.name, \'\') AS category'
            . ' FROM bookmarks b LEFT JOIN categories c ON c.id = b.category_id'
            . ' WHERE b.deleted_at = 0 AND b.url_key IN (' . $ph . ')'
            . ' ORDER BY b.id ASC',
            $chunk
        ));
        foreach ($rows as $r) {
            $key = (string) ($r['url_key'] ?? '');
            if ($key === '') {
                continue;
            }
            $buckets[$key][] = [
                'id'          => (int) $r['id'],
                'title'       => (string) $r['title'],
                'url'         => (string) $r['url'],
                'category'    => (string) $r['category'],
                'click_count' => (int) $r['click_count'],
                'created_at'  => (int) $r['created_at'],
            ];
        }
    }
}

$groups = [];
foreach ($buckets as $items) {
    if (count($items) < 2) {
        continue;
    }
    $groups[] = [
        'key'   => normalize_url((string) $items[0]['url']),
        'url'   => $items[0]['url'],
        'items' => $items,
    ];
}

// 重复条数多的组排前面，方便先处理最脏的
usort($groups, static fn(array $a, array $b): int => count($b['items']) <=> count($a['items']));

bn_json_ok(['groups' => $groups]);
