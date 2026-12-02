<?php
/**
 * admin_controllers/logs.php —— 后台「操作日志」
 *
 * 列表：时间 · 操作类型 · 描述；按类型筛选、时间倒序、每页 50。
 * 「清空日志」二次确认后把 logs 表清空（按类型筛选时只清这一类）。
 *
 * 日志的写入时机和自动瘦身规则在 includes/log.php 里：
 * 超过 2000 条会自动删掉最旧的、只保留最近 1000 条。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnAction = isset($_GET['type']) ? mb_trim(bn_scalar_string($_GET['type'])) : '';
if ($bnAction !== '' && !array_key_exists($bnAction, bn_log_action_labels())) {
    $bnAction = '';
}
$bnPage = isset($_GET['page']) ? max(1, bn_scalar_int($_GET['page'] ?? 0)) : 1;

$bnErr = '';
$bnOk = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && bn_scalar_string($_POST['action'] ?? '') === 'clear') {
    if (!bn_verify_csrf()) {
        $bnErr = '页面已过期，请刷新后重试。';
    } else {
        $bnTarget = bn_scalar_string($_POST['type'] ?? '');
        if ($bnTarget !== '' && !array_key_exists($bnTarget, bn_log_action_labels())) {
            $bnTarget = '';
        }
        $bnCount = bn_logs_clear($bnTarget);
        // 注意：清空日志本身也会记一条（否则管理员不知道日志被清过），所以放在清空之后写
        bn_log_action('settings', 'log', 0, $bnTarget === '' ? '清空全部日志' : '清空「' . bn_log_label($bnTarget) . '」日志');
        bn_redirect('admin.php?c=logs&ok=' . urlencode('已清空 ' . $bnCount . ' 条日志。'));
    }
}

if ($bnErr === '' && isset($_GET['ok']) && is_string($_GET['ok'])) {
    $bnOk = bn_str_limit(bn_scalar_string($_GET['ok']), 200);
}
if (isset($_GET['msg']) && is_string($_GET['msg']) && $_GET['msg'] !== '') {
    $bnErr = bn_str_limit(bn_scalar_string($_GET['msg']), 200);
}

$bnList = bn_logs_list($bnPage, 50, $bnAction);
$bnLabels = bn_log_action_labels();

admin_header('操作日志', 'logs');
?>

<div class="page-head">
  <h1 class="page-title">操作日志<span class="page-sub">共 <?= (int) $bnList['total'] ?> 条</span></h1>
  <div class="page-actions">
    <form method="post" action="admin.php?c=logs" onsubmit="return confirm('确定要清空日志吗？此操作不可撤销。');" style="display:inline">
      <?= bn_csrf_field() ?>
      <input type="hidden" name="action" value="clear">
      <input type="hidden" name="type" value="<?= h($bnAction) ?>">
      <button type="submit" class="btn danger">
        <?= $bnAction === '' ? '清空日志' : '清空「' . h(bn_log_label($bnAction)) . '」' ?>
      </button>
    </form>
  </div>
</div>

<?php if ($bnErr !== ''): ?><div class="notice error"><?= h($bnErr) ?></div><?php endif; ?>
<?php if ($bnOk !== ''): ?><div class="notice ok"><?= h($bnOk) ?></div><?php endif; ?>

<form class="toolbar" method="get" action="admin.php">
  <input type="hidden" name="c" value="logs">
  <div class="tb-field">
    <select name="type" class="tb-select" onchange="this.form.submit()">
      <option value="">全部类型</option>
      <?php foreach ($bnLabels as $bnK => $bnV): ?>
        <option value="<?= h($bnK) ?>"<?= $bnAction === $bnK ? ' selected' : '' ?>><?= h($bnV) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <button type="submit" class="btn primary">筛选</button>
  <a class="btn ghost" href="admin.php?c=logs">重置</a>
</form>

<?php if ($bnList['rows'] === []): ?>
  <div class="empty-state">
    <div class="empty-main">日志是空的</div>
    <div class="empty-sub">登录、增删改书签、导入导出等操作都会被记录下来</div>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th style="width:180px">时间</th><th style="width:120px">操作类型</th><th>描述</th></tr></thead>
      <tbody>
        <?php foreach ($bnList['rows'] as $bnR): ?>
          <tr>
            <td><span title="<?= h(bn_date((int) $bnR['created_at'])) ?>"><?= h(bn_relative_time((int) $bnR['created_at'])) ?></span></td>
            <td><span class="mini-tag"><?= h(bn_log_label((string) $bnR['action'])) ?></span></td>
            <td>
              <?= h((string) $bnR['detail']) ?>
              <?php if ((int) $bnR['target_id'] > 0): ?>
                <a class="muted" href="admin.php?c=bookmark_edit&amp;id=<?= (int) $bnR['target_id'] ?>">#<?= (int) $bnR['target_id'] ?></a>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($bnList['pages'] > 1): ?>
    <div class="pager">
      <?php if ($bnList['page'] > 1): ?>
        <a class="pager-btn" href="<?= h(bn_admin_url(['page' => $bnList['page'] - 1])) ?>">上一页</a>
      <?php else: ?>
        <span class="pager-btn disabled">上一页</span>
      <?php endif; ?>
      <span class="pager-info">第 <?= (int) $bnList['page'] ?> / <?= (int) $bnList['pages'] ?> 页</span>
      <?php if ($bnList['page'] < $bnList['pages']): ?>
        <a class="pager-btn" href="<?= h(bn_admin_url(['page' => $bnList['page'] + 1])) ?>">下一页</a>
      <?php else: ?>
        <span class="pager-btn disabled">下一页</span>
      <?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>

<div class="info-line">日志超过 2000 条时会自动删除最旧的，只保留最近 1000 条。点击跳转和链接检测不会记入日志。</div>

<?php
admin_footer();
