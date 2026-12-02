<?php
/**
 * api_actions/clear_logs.php —— 清空操作日志
 *
 * 参数：filter（可选，只清某一类操作；留空表示全清）
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$filter = trim(api_scalar('filter', ''));
if ($filter !== '' && !isset(bn_log_action_labels()[$filter])) {
    bn_json_err('未知的日志类型');
}

$n = bn_logs_clear($filter);
bn_log_action('settings', 'system', 0, '清空操作日志（' . ($filter === '' ? '全部' : $filter) . '，共 ' . $n . ' 条）');

bn_json_ok(['deleted' => (int) $n], '日志已清空');
