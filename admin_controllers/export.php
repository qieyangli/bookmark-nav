<?php
/**
 * admin_controllers/export.php —— 后台「导出」
 *
 * 四种格式：
 *   JSON     带 version / exported_at / bookmarks，字段最全（含私有书签，注意保管）
 *   HTML     Netscape 书签格式，可以直接导入回 Chrome / Edge / Firefox；私有书签标题前加 [私有]
 *   Markdown 按分类分组：- [标题](网址) - 简介
 *   CSV      带 UTF-8 BOM、\r\n 换行、公式注入防护，Excel 直接打开不乱码
 *
 * 下载走 admin.php?c=export&download=json 这种形式，
 * **必须在输出任何 HTML 之前就把文件吐出去**，否则 Content-Disposition 头发不出去，
 * 浏览器会在页面里显示一堆乱码而不是下载。所以下面这段处理排在 admin_header() 之前。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnFormats = [
    'json'     => 'JSON',
    'html'     => 'HTML',
    'markdown' => 'Markdown',
    'csv'      => 'CSV',
];

if (isset($_GET['download'])) {
    $bnFmt = bn_scalar_string($_GET['download']) ;
    if (!array_key_exists($bnFmt, $bnFormats)) {
        $bnFmt = 'json';
    }
    bn_log_action('export', 'bookmark', 0, '导出书签（' . $bnFmt . '）');
    bn_export_download($bnFmt);   // 内部会 echo + exit
}

$bnTotal = db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0');
$bnPrivate = db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0 AND is_private = 1');

admin_header('导出', 'export');
?>

<div class="page-head">
  <h1 class="page-title">导出书签</h1>
  <div class="page-actions">
    <span class="page-sub">共 <?= (int) $bnTotal ?> 条，其中私有 <?= (int) $bnPrivate ?> 条</span>
  </div>
</div>

<div class="export-grid">
  <div class="export-card">
    <h3>JSON</h3>
    <p>字段最完整，带版本号和导出时间，适合做迁移或程序处理。</p>
    <p class="warn">⚠ 包含私有书签，请妥善保管文件。</p>
    <a class="btn primary" href="admin.php?c=export&amp;download=json">下载 JSON</a>
  </div>

  <div class="export-card">
    <h3>HTML</h3>
    <p>Netscape 书签格式，可以直接导入回 Chrome / Edge / Firefox。私有书签标题前会加 <code>[私有]</code> 前缀，再次导入本程序时会自动识别。</p>
    <a class="btn primary" href="admin.php?c=export&amp;download=html">下载 HTML</a>
  </div>

  <div class="export-card">
    <h3>Markdown</h3>
    <p>按分类分组，格式是 <code>- [标题](网址) - 简介</code>，适合放进笔记软件。</p>
    <a class="btn primary" href="admin.php?c=export&amp;download=markdown">下载 Markdown</a>
  </div>

  <div class="export-card">
    <h3>CSV</h3>
    <p>带 UTF-8 BOM 和 <code>\r\n</code> 换行，Excel 双击打开中文不乱码；以 <code>= + - @</code> 开头的内容会自动加单引号前缀，防止公式注入。</p>
    <a class="btn primary" href="admin.php?c=export&amp;download=csv">下载 CSV</a>
  </div>
</div>

<div class="info-card">
  <h2 class="panel-title">导出说明</h2>
  <ul class="info-list">
    <li>导出的都是「未删除」的书签；回收站里的书签不会被导出。</li>
    <li>JSON 和 CSV 保留 <code>is_private</code> 字段，HTML 用 <code>[私有]</code> 前缀标识，Markdown 不保留私有状态（需要保留请用 JSON）。</li>
    <li>导出的数据带着原始网址，不会做任何规范化改写。</li>
    <li>每次导出都会写一条操作日志。</li>
  </ul>
</div>

<?php
admin_footer();
