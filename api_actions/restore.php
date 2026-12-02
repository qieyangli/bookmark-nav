<?php
/**
 * api_actions/restore.php —— 用 data/backup/ 里的备份还原数据库
 *
 * 参数：name —— 备份文件名，例如 bookmarks-20261019-163404.db
 *
 * 只认备份目录里的文件，不接受任意路径，防止被拿来做任意文件读取。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$name = trim(api_scalar('name', ''));
if ($name === '') {
    bn_json_err('请指定要恢复的备份文件');
}

// 注意：bn_backup_find() 返回的是 ['name','path','size','time'] 或 null，
// 老版本这里误当成字符串用了（is_file(array) 在 PHP 8 会直接 TypeError）。
$item = bn_backup_find($name);
if ($item === null) {
    bn_json_err('备份文件不存在');
}

$r = bn_restore_from_path($item['path']);
if (empty($r['ok'])) {
    bn_json_err((string) ($r['msg'] !== '' ? $r['msg'] : '恢复失败'), 500);
}

bn_log_action('restore', 'system', 0, '恢复备份 ' . $name);

bn_json_ok(['backup' => (string) ($r['backup'] ?? '')], '恢复成功');
