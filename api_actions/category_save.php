<?php
/**
 * api_actions/category_save.php —— 新增 / 重命名分类
 *
 * 参数：id（0 或空表示新增）、name
 * 返回：{category: {id, name, count}}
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
$name = mb_trim(api_scalar('name', ''));

if ($name === '') {
    bn_json_err('请填写分类名称');
}
if (mb_strlen($name) > 50) {
    bn_json_err('分类名称最多 50 个字');
}

$dup = db_row('SELECT id FROM categories WHERE name = ? AND id <> ?', [$name, $id]);
if ($dup !== null) {
    bn_json_err('已经有同名分类了');
}

if ($id > 0) {
    $old = db_row('SELECT id, name FROM categories WHERE id = ?', [$id]);
    if ($old === null) {
        bn_json_err('分类不存在');
    }
    db_exec('UPDATE categories SET name = ? WHERE id = ?', [$name, $id]);
    bn_log_action('category_save', 'category', $id, '重命名「' . (string) $old['name'] . '」→「' . $name . '」');
} else {
    $next = db_int('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM categories');
    db_exec(
        'INSERT INTO categories (name, sort_order, created_at) VALUES (?, ?, ?)',
        [$name, $next, time()]
    );
    $id = (int) db_last_insert_id();
    bn_log_action('category_save', 'category', $id, '新增分类「' . $name . '」');
}

$count = db_int(
    'SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0 AND category_id = ?',
    [$id]
);

bn_json_ok(['category' => ['id' => $id, 'name' => $name, 'count' => $count]], '已保存');
