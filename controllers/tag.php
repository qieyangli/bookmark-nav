<?php
/**
 * controllers/tag.php —— 标签筛选入口（?c=tag&tag=xxx）
 *
 * 标签筛选完全由服务端渲染（就是 controllers/home.php 里那套逻辑）：
 * 它会按标签把书签抽出来、合成一个区块、标题写「标签：xxx（N）」。
 *
 * 所以本文件刻意「不做第二套渲染」，只做三件事：
 *   1) 清洗标签参数（去空白、限长、防数组注入）；
 *   2) 带上还需要的其它筛选参数（q）；
 *   3) 302 到 index.php?tag=xxx，由主页统一渲染。
 * 这样就不会出现"两个文件各写一遍筛选逻辑、行为逐渐不一致"的问题。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnTag = $_GET['tag'] ?? '';
if (!is_scalar($bnTag)) {
    $bnTag = '';
}
$bnTag = mb_trim((string) $bnTag);
$bnTag = bn_str_limit($bnTag, 30);
if ($bnTag === '') {
    bn_redirect('index.php');
}

$bnTarget = 'index.php?tag=' . rawurlencode($bnTag);

// 关键词筛选叠加在标签之上，跳转时一起带走
$bnQ = $_GET['q'] ?? '';
if (is_scalar($bnQ)) {
    $bnQ = bn_str_limit(mb_trim((string) $bnQ), 100);
    if ($bnQ !== '') {
        $bnTarget .= '&q=' . rawurlencode($bnQ);
    }
}

bn_redirect($bnTarget, 302);
