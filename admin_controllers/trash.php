<?php
/**
 * admin_controllers/trash.php —— 后台「回收站」
 *
 * 列表：复选框 · 图标 · 标题 · 域名 · 原分类 · 删除时间 · 操作（恢复 / 彻底删除）
 * 工具栏：全选 / 恢复选中 / 彻底删除选中 / 清空回收站（二次确认）
 *
 * 需求 20.6 点名的三个自动清理触发点之一就是「打开回收站」，
 * 所以本页一进来先跑一次 bn_purge_expired_trash()，把超过 trash_retention_days
 * 的书签物理删掉。另外两个触发点是 cron.php 和首页的懒惰检测。
 *
 * 「彻底删除」和「清空回收站」都会顺手清理孤立图标（一次目录扫描，
 * 比逐条判断「这个图标还有没有人在用」快得多）。具体 SQL 在 includes/bookmark.php 的
 * bn_trash_purge_ids() / bn_trash_clear() 里，和 api.php?action=trash 共用同一份实现。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnErr = '';
$bnOk = '';

// ---------------------------------------------------------------------------
// 先做一次过期清理（保留期设成 0 表示永不自动清理）
// ---------------------------------------------------------------------------
$bnAutoPurged = bn_purge_expired_trash();

// ---------------------------------------------------------------------------
// 提交处理
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $bnAction = bn_scalar_string($_POST['action'] ?? '');

    if (!bn_verify_csrf()) {
        $bnErr = '页面已过期，请刷新后重试。';
    } elseif ($bnAction === 'restore' || $bnAction === 'purge') {
        $bnIds = bn_int_ids($_POST['ids'] ?? []);
        if ($bnIds === []) {
            $bnErr = '请先选择要操作的书签。';
        } else {
            if ($bnAction === 'restore') {
                bn_trash_restore_ids($bnIds);
                bn_forget_tag_counts();
                bn_log_action('trash_restore', 'bookmark', 0, '从回收站恢复 ' . count($bnIds) . ' 条');
                $bnOk = '已恢复 ' . count($bnIds) . ' 条书签。';
            } else {
                // 只允许物理删除「已经在回收站里」的记录（判断在 bn_trash_purge_ids() 内），
                // 万一有构造请求把正常书签的 id 混进来，也绝不会绕过回收站直接把线上数据删掉。
                // 用实际受影响行数回报，避免请求里混进正常书签时数量对不上
                $bnDeleted = bn_trash_purge_ids($bnIds);
                bn_forget_tag_counts();
                bn_log_action('trash_purge', 'bookmark', 0, '彻底删除 ' . $bnDeleted . ' 条');
                $bnOk = '已彻底删除 ' . $bnDeleted . ' 条书签。';
            }
        }
    } elseif ($bnAction === 'clear') {
        // 先看条数：空回收站不必跑一遍删除 + 扫图标目录，直接给提示
        if (db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at > 0') === 0) {
            $bnErr = '回收站已经是空的。';
        } else {
            $bnCleared = bn_trash_clear();
            bn_forget_tag_counts();
            bn_log_action('trash_clear', 'bookmark', 0, '清空回收站，共 ' . $bnCleared . ' 条');
            $bnOk = '已清空回收站，共删除 ' . $bnCleared . ' 条。';
        }
    }

    if ($bnErr === '' && $bnOk !== '') {
        bn_redirect('admin.php?c=trash&ok=' . urlencode($bnOk));
    }
}

if ($bnErr === '' && isset($_GET['ok']) && is_string($_GET['ok'])) {
    $bnOk = bn_str_limit(bn_scalar_string($_GET['ok']), 200);
}
if (isset($_GET['msg']) && is_string($_GET['msg']) && $_GET['msg'] !== '') {
    $bnErr = bn_str_limit(bn_scalar_string($_GET['msg']), 200);
}

// ---------------------------------------------------------------------------
// 取数（分页）
// ---------------------------------------------------------------------------
$bnPerPage = 50;
$bnPage = isset($_GET['page']) ? max(1, bn_scalar_int($_GET['page'] ?? 0)) : 1;
$bnTotal = db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at > 0');
$bnPages = max(1, (int) ceil($bnTotal / $bnPerPage));
$bnPage = min($bnPage, $bnPages);
$bnOffset = ($bnPage - 1) * $bnPerPage;

$bnRows = db_fetch_all(db_query(
    'SELECT b.id, b.title, b.url, b.icon_url, b.icon_local, b.deleted_at, b.click_count,'
    . ' b.is_private, COALESCE(c.name, \'\') AS category_name'
    . ' FROM bookmarks b LEFT JOIN categories c ON c.id = b.category_id'
    . ' WHERE b.deleted_at > 0'
    . ' ORDER BY b.deleted_at DESC, b.id DESC'
    . ' LIMIT ' . $bnPerPage . ' OFFSET ' . $bnOffset
));

$bnRetention = setting_int('trash_retention_days', 30);

admin_header('回收站', 'trash');
?>

<div class="page-head">
  <h1 class="page-title">回收站<span class="page-sub">共 <?= (int) $bnTotal ?> 条</span></h1>
  <div class="page-actions">
    <button class="btn danger" type="button" data-act="trash-clear" <?= $bnTotal === 0 ? 'disabled' : '' ?>>清空回收站</button>
  </div>
</div>

<?php if ($bnErr !== ''): ?><div class="notice error"><?= h($bnErr) ?></div><?php endif; ?>
<?php if ($bnOk !== ''): ?><div class="notice ok"><?= h($bnOk) ?></div><?php endif; ?>
<?php if ($bnAutoPurged > 0): ?>
  <div class="notice ok">已自动清理 <?= (int) $bnAutoPurged ?> 条超过保留期的书签。</div>
<?php endif; ?>

<div class="info-line">
  <?= $bnRetention > 0
      ? '回收站里的书签超过 ' . (int) $bnRetention . ' 天会被自动彻底删除（打开本页、cron.php、首页懒惰检测时都会顺手清理）。'
      : '自动清理已关闭（保留天数设为 0），回收站里的书签不会被自动删除。' ?>
</div>

<div class="select-tools">
  <button type="button" class="btn ghost sm" data-select="all">全选</button>
  <button type="button" class="btn ghost sm" data-select="invert">反选</button>
  <button type="button" class="btn ghost sm" data-select="none">取消选择</button>
  <span class="select-count" id="selectCount">已选 0 条</span>
</div>

<?php if ($bnRows === []): ?>
  <div class="empty-state">
    <div class="empty-main">回收站是空的</div>
    <div class="empty-sub">在书签管理里删除的书签会先放到这里</div>
    <a class="btn ghost" href="admin.php?c=bookmarks">去书签管理</a>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="data-table" id="trashTable">
      <thead>
        <tr>
          <th class="col-check"><input type="checkbox" id="checkAll" aria-label="全选"></th>
          <th class="col-icon"></th>
          <th>标题</th>
          <th>域名</th>
          <th>原分类</th>
          <th>删除时间</th>
          <th class="col-ops">操作</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($bnRows as $bnR): ?>
          <?php
          $bnId = (int) $bnR['id'];
          $bnIcon = (string) $bnR['icon_local'] !== '' ? bn_icon_url((string) $bnR['icon_local']) : (string) $bnR['icon_url'];
          ?>
          <tr data-id="<?= $bnId ?>">
            <td class="col-check"><input type="checkbox" class="row-check" value="<?= $bnId ?>" aria-label="选择此条"></td>
            <td class="col-icon">
              <?php if ($bnIcon !== ''): ?>
                <span class="cell-icon"><img src="<?= h($bnIcon) ?>" alt="" loading="lazy" referrerpolicy="no-referrer"
                     onerror="this.parentNode.classList.add('icon-fallback');this.remove();"></span>
              <?php else: ?>
                <span class="cell-icon icon-fallback">🔗</span>
              <?php endif; ?>
            </td>
            <td class="col-title" title="<?= h((string) $bnR['title']) ?>">
              <?= h((string) $bnR['title']) ?>
              <?php if ((int) $bnR['is_private'] === 1): ?><span class="mini-tag">私有</span><?php endif; ?>
            </td>
            <td class="col-domain"><?= h(bn_url_host((string) $bnR['url'])) ?></td>
            <td><?= (string) $bnR['category_name'] !== '' ? h((string) $bnR['category_name']) : '<span class="muted">未分类</span>' ?></td>
            <td><span title="<?= h(bn_date((int) $bnR['deleted_at'])) ?>"><?= h(bn_relative_time((int) $bnR['deleted_at'])) ?></span></td>
            <td class="col-ops">
              <button class="btn tiny ghost" type="button" data-act="trash-restore" data-id="<?= $bnId ?>">恢复</button>
              <button class="btn tiny danger" type="button" data-act="trash-purge" data-id="<?= $bnId ?>"
                      data-title="<?= h((string) $bnR['title']) ?>">彻底删除</button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($bnPages > 1): ?>
    <div class="pager">
      <?php if ($bnPage > 1): ?>
        <a class="pager-btn" href="<?= h(bn_admin_url(['page' => $bnPage - 1])) ?>">上一页</a>
      <?php else: ?>
        <span class="pager-btn disabled">上一页</span>
      <?php endif; ?>
      <span class="pager-info">第 <?= $bnPage ?> / <?= $bnPages ?> 页</span>
      <?php if ($bnPage < $bnPages): ?>
        <a class="pager-btn" href="<?= h(bn_admin_url(['page' => $bnPage + 1])) ?>">下一页</a>
      <?php else: ?>
        <span class="pager-btn disabled">下一页</span>
      <?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>

<!-- 底部批量操作栏 -->
<div class="batch-bar" id="batchBar" hidden>
  <span class="batch-count" id="batchCount">已选 0 条</span>
  <div class="batch-actions">
    <button class="btn tiny ghost" type="button" data-act="trash-restore-batch">恢复选中</button>
    <button class="btn tiny danger" type="button" data-act="trash-purge-batch">彻底删除选中</button>
    <button class="btn tiny ghost" type="button" data-batch="clear">取消选择</button>
  </div>
</div>

<!-- 隐藏表单：admin.js 填好 action / ids 后提交 -->
<form method="post" action="admin.php?c=trash" id="trashActionForm" hidden>
  <?= bn_csrf_field() ?>
  <input type="hidden" name="action" id="trashActionName" value="restore">
  <span id="trashActionIds"></span>
</form>

<?php
admin_footer();
