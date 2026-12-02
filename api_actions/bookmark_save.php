<?php
/**
 * api_actions/bookmark_save.php —— 新增 / 修改一条书签
 *
 * 参数：id（0 或空表示新增）、url、title、tags、description、note、color、is_private
 *      quick=1 时是「前台快速添加」：只给了网址，标题等由服务端抓取后兜底
 * 返回：{bookmark: {...}}  —— 前端拿它就地更新磁贴，不用刷新整页
 *
 * 校验与写库全部在 includes/bookmark.php 的 bn_bookmark_upsert() 里，
 * 和后台编辑页共用同一套规则（以前是两份实现，已经漂移过）。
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

$input = [
    'id'          => $id,
    'url'         => api_scalar('url', ''),
    'title'       => mb_trim(api_scalar('title', '')),
    'description' => mb_trim(api_scalar('description', '')),
    'note'        => mb_trim(api_scalar('note', '')),
    'tags'        => api_scalar('tags', ''),
    'color'       => trim(api_scalar('color', '')),
    'is_private'  => api_int('is_private', 0),
    'quick'       => api_int('quick', 0) === 1,
];

// 分类要区分「没传」和「传了 0」：前者（老客户端 / 快捷调用）保留原分类，
// 后者是用户明确选择了「未分类」，必须真的清空。
$bnCategoryRaw = api_input('category_id', null);
if ($bnCategoryRaw !== null) {
    $input['category_id'] = bn_scalar_int($bnCategoryRaw, 0);
}

$bnSaved = bn_bookmark_upsert($input);
if (!$bnSaved['ok']) {
    bn_json_err($bnSaved['errors'][0] ?? '保存失败', !empty($bnSaved['fatal']) ? 500 : 400);
}

$bnRow = $bnSaved['row'];
if ($bnRow !== null) {
    // SQLite 取出来都是字符串，"0" 在 JS 里是 truthy，所以这里统一转成数字
    foreach (['id', 'category_id', 'is_private', 'is_pinned', 'status', 'last_checked', 'click_count', 'created_at'] as $k) {
        $bnRow[$k] = (int) $bnRow[$k];
    }
}

$bnTitle = (string) ($bnRow['title'] ?? '');
bn_log_action(
    $bnSaved['created'] ? 'bookmark_add' : 'bookmark_edit',
    'bookmark',
    $bnSaved['id'],
    ($bnSaved['created'] ? '添加「' : '修改「') . $bnTitle . '」'
);

bn_json_ok(['bookmark' => $bnRow], $bnSaved['created'] ? '已添加' : '已保存');
