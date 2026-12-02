<?php
/**
 * api_actions/save_settings.php —— 保存某一组站点设置
 *
 * 参数：group（site / security / password / check / fetch / cleanup / backup / appearance）
 *      + 该组对应的表单字段（整份 $_POST 交给 bn_save_settings_group 处理）
 * 返回：{group}
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$group = trim(api_scalar('group', ''));
if ($group === '') {
    bn_json_err('缺少设置分组');
}

$post = $_POST;
if (is_array($GLOBALS['BN_JSON_BODY'] ?? null)) {
    $post = array_merge($post, $GLOBALS['BN_JSON_BODY']);
}

$r = bn_save_settings_group($group, $post);
if (is_array($r) && count($r) === 2) {
    [$ok, $msg] = $r;
} else {
    $ok = true;
    $msg = '已保存';
}

if (!$ok) {
    bn_json_err((string) $msg);
}

bn_log_action('settings', 'system', 0, '修改设置：' . $group);

bn_json_ok(['group' => $group], (string) $msg);
