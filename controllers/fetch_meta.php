<?php
/**
 * controllers/fetch_meta.php —— 获取网站元信息（兼容入口）
 *
 * 两条路都指向同一套逻辑（Q4 约定）：
 *   index.php?c=fetch_meta&url=xxx   ← 本文件
 *   api.php?action=fetch_meta&url=xxx ← api_actions/fetch_meta.php
 *
 * 共同的安全要求（需求第十九章）：
 *   - 必须登录（或携带合法的 X-Token）；
 *   - 必须带 CSRF token：POST 字段 _token 或请求头 X-CSRF-Token（已不再接受 URL 查询串里的 token）；
 *   - fetch_meta() 内部还会做同域名限速（同域名 10 秒一次）和防 SSRF（拦截内网 / 本机地址）；
 *   - 后台可以用 settings.fetch_meta_enabled 一键关掉这个功能。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

if (!bn_is_logged_in() && !bn_verify_api_token()) {
    bn_json(false, '请先登录', null, 401);
}
// 用 X-Token 调用的场景（脚本 / 外部工具）没有浏览器 Cookie，也就不需要 CSRF
if (bn_is_logged_in()) {
    bn_require_csrf();
}

if (!setting_bool('fetch_meta_enabled', true)) {
    bn_json(false, '管理员已关闭「自动获取网站信息」功能', null, 403);
}

$bnUrl = $_GET['url'] ?? $_POST['url'] ?? '';
if (!is_string($bnUrl)) {
    $bnUrl = '';
}
$bnUrl = trim($bnUrl);
if ($bnUrl === '') {
    bn_json(false, '缺少 url 参数', null, 400);
}
if (mb_strlen($bnUrl, 'UTF-8') > 2000) {
    bn_json(false, '网址太长（最多 2000 个字符）', null, 400);
}

$bnMeta = fetch_meta($bnUrl);
if (!$bnMeta['ok']) {
    bn_json(false, $bnMeta['msg'] !== '' ? $bnMeta['msg'] : '抓取失败', null, 400);
}

bn_json_ok([
    'title'       => $bnMeta['title'],
    'description' => $bnMeta['description'],
    'icon_url'    => $bnMeta['icon_url'],
    'icon_local'  => $bnMeta['icon_local'],
    'tags'        => $bnMeta['tags'],
], '抓取成功');
