<?php
/**
 * api_actions/check_duplicate.php —— 检查某个网址是不是已经收过了
 *
 * 参数：url
 * 返回：{count, titles[]}
 * 只读，不写库。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(false);

$url = bn_normalize_input_url(api_scalar('url', ''));
if ($url === '') {
    bn_json_err('请填写网址');
}

$key = bn_url_key($url);
$count = 0;
$titles = [];

if ($key !== '') {
    // 迁移还没跑完时可能有 url_key 为空的历史书签：退回旧的逐条规范化，
    // 保证「检测重复」不会因为迁移状态而漏报。
    $hasLegacy = db_int(
        "SELECT 1 FROM bookmarks WHERE deleted_at = 0 AND url <> '' AND url_key = '' LIMIT 1"
    ) === 1;
    if ($hasLegacy) {
        $rows = db_fetch_all(db_query('SELECT title, url FROM bookmarks WHERE deleted_at = 0 ORDER BY id ASC'));
        foreach ($rows as $r) {
            if (bn_url_key((string) $r['url']) !== $key) {
                continue;
            }
            $count++;
            if (count($titles) < 5) {
                $titles[] = (string) $r['title'];
            }
        }
    } else {
        // 命中 idx_bookmarks_url_key，不再把整张表读进 PHP
        $count = db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0 AND url_key = ?', [$key]);
        if ($count > 0) {
            $rows = db_fetch_all(db_query(
                'SELECT title FROM bookmarks WHERE deleted_at = 0 AND url_key = ? ORDER BY id ASC LIMIT 5',
                [$key]
            ));
            foreach ($rows as $r) {
                $titles[] = (string) $r['title'];
            }
        }
    }
}

bn_json_ok(['count' => $count, 'titles' => $titles]);
