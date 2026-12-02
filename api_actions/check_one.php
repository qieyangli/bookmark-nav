<?php
/**
 * api_actions/check_one.php —— 检测单条书签能不能打开
 *
 * 参数：id
 * 返回：{id, status, http_code, msg, last_checked}
 *   status: 1 正常 / 0 异常 / -1 无法检测
 *
 * 会写库（更新 status 和 last_checked），所以按写操作要求 CSRF。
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

$r = bn_check_bookmark($id);
if (empty($r['ok'])) {
    bn_json_err((string) ($r['msg'] !== '' ? $r['msg'] : '检测失败'));
}

bn_json_ok([
    'id'           => $id,
    'status'       => (int) $r['status'],
    'http_code'    => (int) $r['http_code'],
    'msg'          => (string) $r['msg'],
    'last_checked' => time(),
], '检测完成');
