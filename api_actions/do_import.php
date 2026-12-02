<?php
/**
 * api_actions/do_import.php —— 执行导入
 *
 * 参数（二选一）：
 *   file    上传的文件（字段名 file）
 *   content 直接贴进来的文本
 * 另有：format（auto / json / netscape / markdown / csv / text）、dup_mode（skip / update / keep）
 * 返回：bn_import_run() 的统计数组 {total, success, skipped, failed, duplicate, batch_id, ...}
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

$format = api_scalar('format', 'auto');
$dupMode = api_scalar('dup_mode', 'skip');

$stat = null;
if (!empty($_FILES['file']) && is_array($_FILES['file'])) {
    $stat = bn_import_from_upload('file', $format, $dupMode);
} else {
    $content = api_scalar('content', '');
    if (trim($content) === '') {
        bn_json_err('请选择要导入的文件，或者把内容贴进来');
    }
    $records = bn_import_parse_content($content, $format);
    $stat = bn_import_run($records, $dupMode);
}

if (!is_array($stat)) {
    bn_json_err('导入失败：解析结果异常', 500);
}
if (!empty($stat['error']) && (int) ($stat['success'] ?? 0) === 0) {
    bn_json_err((string) $stat['error']);
}

bn_forget_tag_counts();
bn_log_action(
    'import',
    'bookmark',
    0,
    '导入 ' . (int) ($stat['total'] ?? 0) . ' 条，成功 ' . (int) ($stat['success'] ?? 0)
        . '，跳过 ' . (int) ($stat['skipped'] ?? 0) . '，失败 ' . (int) ($stat['failed'] ?? 0)
);

bn_json_ok($stat, '导入完成');
