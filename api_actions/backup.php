<?php
/**
 * api_actions/backup.php —— 立刻做一次数据库备份
 *
 * 返回：{file}
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$r = bn_backup_database('manual');
if (empty($r['ok'])) {
    bn_json_err((string) ($r['msg'] !== '' ? $r['msg'] : '备份失败'), 500);
}

bn_log_action('backup', 'system', 0, '手动备份 ' . (string) $r['file']);

bn_json_ok(['file' => (string) $r['file']], '备份成功');
