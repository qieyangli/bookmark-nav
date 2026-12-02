<?php
/**
 * admin_controllers/duplicates.php —— 后台「重复检测」
 *
 * 判定依据是 includes/normalize_url.php 里的 normalize_url()：
 *   scheme/host 转小写、去 www. 前缀、去默认端口、去 #锚点、
 *   去掉 utm_ 系列、fbclid、gclid、spm、from、ref、share_ 系列等追踪参数、查询参数排序、去末尾多余斜杠，
 *   但**不统一 http 和 https**（有些站点两者行为不同，合并会误伤）。
 *   注意：规范化只用于「比较」，数据库里存的原始 url 一个字都不改。
 *
 * 本页只渲染外壳，「开始扫描」和「合并」都由 assets/admin.js 调 API 完成：
 *   扫描 → api.php?action=find_duplicates → 返回分组
 *   合并 → api.php?action=merge_duplicates → keep_id 不能在 merge_ids 里，全部服务端再校验一遍
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

admin_header('重复检测', 'duplicates');
?>

<div class="page-head">
  <h1 class="page-title">重复检测</h1>
  <div class="page-actions">
    <button class="btn primary" type="button" id="btnScanDup">开始扫描</button>
    <button class="btn ghost" type="button" id="btnMergeAll" disabled>全部自动合并</button>
  </div>
</div>

<div class="info-line">
  扫描范围是「未删除的书签」。判重时会把 <code>www.</code>、末尾斜杠、<code>#锚点</code>、
  <code>utm_*</code> / <code>fbclid</code> / <code>gclid</code> / <code>spm</code> / <code>from</code> / <code>ref</code> / <code>share_*</code>
  这些追踪参数去掉再比较，但 <code>http</code> 和 <code>https</code> 不合并。
</div>

<div id="dupResult">
  <div class="empty-state">
    <div class="empty-main">还没有扫描</div>
    <div class="empty-sub">点右上角「开始扫描」，找出指向同一个地址的书签</div>
  </div>
</div>

<?php
admin_footer();
