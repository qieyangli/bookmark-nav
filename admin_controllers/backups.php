<?php
/**
 * admin_controllers/backups.php —— 后台「数据备份」
 *
 * 备份文件放在 data/backup/，文件名固定为 bookmarks-YYYYMMDD-HHMMSS.db（恢复前自动备份会加 -before-restore 后缀）。
 * 文件名走 includes/backup.php 里的正则白名单，下载 / 恢复 / 删除都只认这个形状，从根上杜绝目录穿越。
 *
 * 恢复的四道保险（需求 20.12）：
 *   1) 校验来源文件头必须是 SQLite format 3\0；
 *   2) 先用当前库自动备份一份（-before-restore），备份失败直接中止；
 *   3) 先写临时文件并再次校验；
 *   4) 最后 rename() 一次性替换，中途失败保留当前库不动。
 * 恢复成功后必须重新登录 —— 因为备份里的 settings.secret 可能和现在不一样，旧 Cookie 会失效。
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
// 下载（必须排在 admin_header() 之前，否则 Content-Disposition 发不出去）
// ---------------------------------------------------------------------------
if (isset($_GET['download'])) {
    $bnItem = bn_backup_find(bn_scalar_string($_GET['download']));
    if ($bnItem === null) {
        bn_redirect('admin.php?c=backups&msg=' . urlencode('备份文件不存在或文件名不合法。'));
    }
    // 用 readfile() 直接推向输出缓冲：原来 file_get_contents() 把整个 .db
    // 读进 PHP 内存再 echo，几十 MB 的库会直接顶到 memory_limit。
    // 先 filesize() 拿长度，头部和原来完全一致（含 Content-Length）。
    $bnPath = (string) $bnItem['path'];
    $bnSize = (int) @filesize($bnPath);
    if ($bnSize <= 0) {
        bn_redirect('admin.php?c=backups&msg=' . urlencode('读取备份文件失败。'));
    }
    bn_log_action('backup', 'database', 0, '下载备份：' . $bnItem['name']);
    if (!headers_sent()) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $bnItem['name'] . '"');
        header('Content-Length: ' . $bnSize);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    readfile($bnPath);
    exit;
}

// ---------------------------------------------------------------------------
// 各种写操作
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $bnAction = bn_scalar_string($_POST['action'] ?? '');

    if (!bn_verify_csrf()) {
        $bnErr = '页面已过期，请刷新后重试。';
    } elseif ($bnAction === 'backup') {
        $bnRes = bn_backup_database();
        if ($bnRes['ok']) {
            bn_log_action('backup', 'database', 0, '手动备份：' . $bnRes['file']);
            bn_redirect('admin.php?c=backups&ok=' . urlencode('备份成功：' . $bnRes['file']));
        }
        $bnErr = $bnRes['msg'];
    } elseif ($bnAction === 'delete') {
        $bnName = bn_scalar_string($_POST['name'] ?? '');
        if (bn_backup_delete($bnName)) {
            bn_log_action('backup', 'database', 0, '删除备份：' . $bnName);
            bn_redirect('admin.php?c=backups&ok=' . urlencode('已删除备份 ' . $bnName));
        }
        $bnErr = '删除失败：备份文件不存在或文件名不合法。';
    } elseif ($bnAction === 'restore') {
        $bnName = bn_scalar_string($_POST['name'] ?? '');
        $bnItem = bn_backup_find($bnName);
        if ($bnItem === null) {
            $bnErr = '备份文件不存在或文件名不合法。';
        } else {
            $bnRes = bn_restore_from_path($bnItem['path']);
            if (!$bnRes['ok']) {
                $bnErr = $bnRes['msg'];
            } else {
                bn_log_action('restore', 'database', 0, '从备份恢复数据：' . $bnName);
                bn_clear_auth_cookie();
                bn_redirect('index.php?c=login&restored=1');
            }
        }
    } elseif ($bnAction === 'restore_upload') {
        [$bnTmp, $bnUploadErr] = bn_check_upload('file', bn_upload_max_bytes());
        if ($bnTmp === null) {
            $bnErr = $bnUploadErr;
        } elseif (!bn_is_sqlite_file($bnTmp)) {
            @unlink($bnTmp);
            $bnErr = '这个文件不是有效的 SQLite 数据库（文件头校验失败），已中止。';
        } else {
            $bnRes = bn_restore_from_path($bnTmp);
            @unlink($bnTmp);   // 临时文件用完即删
            if (!$bnRes['ok']) {
                $bnErr = $bnRes['msg'];
            } else {
                bn_log_action('restore', 'database', 0, '上传备份并恢复数据');
                bn_clear_auth_cookie();
                bn_redirect('index.php?c=login&restored=1');
            }
        }
    }
}

if ($bnErr === '' && isset($_GET['ok']) && is_string($_GET['ok'])) {
    $bnOk = bn_str_limit(bn_scalar_string($_GET['ok']), 200);
}
if (isset($_GET['msg']) && is_string($_GET['msg']) && $_GET['msg'] !== '') {
    $bnErr = bn_str_limit(bn_scalar_string($_GET['msg']), 200);
}

$bnList = bn_backup_list();
$bnKeep = setting_int('backup_keep_count', 10);
$bnLast = bn_last_backup_time();

admin_header('数据备份', 'backups');
?>

<div class="page-head">
  <h1 class="page-title">数据备份<span class="page-sub">共 <?= count($bnList) ?> 份</span></h1>
  <div class="page-actions">
    <form method="post" action="admin.php?c=backups" style="display:inline">
      <?= bn_csrf_field() ?>
      <input type="hidden" name="action" value="backup">
      <button type="submit" class="btn primary">💾 立即备份</button>
    </form>
    <button class="btn ghost" type="button" id="btnUploadRestore">⬆️ 上传恢复</button>
  </div>
</div>

<?php if ($bnErr !== ''): ?><div class="notice error"><?= h($bnErr) ?></div><?php endif; ?>
<?php if ($bnOk !== ''): ?><div class="notice ok"><?= h($bnOk) ?></div><?php endif; ?>

<div class="info-line">
  上次备份：<?= $bnLast > 0 ? h(bn_relative_time($bnLast)) : '从未备份' ?> ·
  最多保留 <?= (int) $bnKeep ?> 份（超出的会被自动删除）·
  备份目录：<code>data/backup/</code>（已用 .htaccess 禁止直接访问，下载一律走本页）
</div>

<!-- 上传恢复 -->
<div class="panel" id="uploadRestorePanel" hidden>
  <div class="panel-head"><h2 class="panel-title">上传备份并恢复</h2></div>
  <form method="post" action="admin.php?c=backups" enctype="multipart/form-data"
        onsubmit="return confirm('将用上传的备份覆盖当前数据，此操作不可撤销，确认？');">
    <?= bn_csrf_field() ?>
    <input type="hidden" name="action" value="restore_upload">
    <div class="form-row">
      <label for="bk-file">选择 .db 备份文件</label>
      <input type="file" id="bk-file" name="file" accept=".db" required>
      <div class="hint">文件头会被校验（必须是 SQLite 数据库）；恢复前系统会自动先备份一次当前数据。</div>
    </div>
    <div class="form-foot"><button type="submit" class="btn danger">确认恢复</button></div>
  </form>
</div>

<?php if ($bnList === []): ?>
  <div class="empty-state">
    <div class="empty-main">还没有任何备份</div>
    <div class="empty-sub">点右上角「立即备份」生成第一份；登录、导入、批量删除前也会自动备份</div>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>文件名</th><th class="col-num">大小</th><th>备份时间</th><th class="col-ops">操作</th></tr></thead>
      <tbody>
        <?php foreach ($bnList as $bnB): ?>
          <tr>
            <td class="col-title"><code><?= h($bnB['name']) ?></code></td>
            <td class="col-num"><?= h(bn_human_size((int) $bnB['size'])) ?></td>
            <td><span title="<?= h(bn_date((int) $bnB['time'])) ?>"><?= h(bn_relative_time((int) $bnB['time'])) ?></span></td>
            <td class="col-ops">
              <a class="btn tiny ghost" href="admin.php?c=backups&amp;download=<?= h(rawurlencode($bnB['name'])) ?>">下载</a>
              <form method="post" action="admin.php?c=backups" style="display:inline"
                    onsubmit="return confirm('将用这份备份覆盖当前数据，此操作不可撤销，确认？');">
                <?= bn_csrf_field() ?>
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="name" value="<?= h($bnB['name']) ?>">
                <button type="submit" class="btn tiny danger">恢复</button>
              </form>
              <form method="post" action="admin.php?c=backups" style="display:inline"
                    onsubmit="return confirm('确定要删除这份备份吗？');">
                <?= bn_csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="name" value="<?= h($bnB['name']) ?>">
                <button type="submit" class="btn tiny ghost">删除</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<div class="info-card">
  <h2 class="panel-title">恢复流程说明</h2>
  <ul class="info-list">
    <li>恢复前系统会先用当前数据自动备份一份，文件名带 <code>before-restore</code> 标记；这一步失败就会中止，不动你的现有数据。</li>
    <li>来源文件会做 SQLite 文件头校验，替换时先写临时文件再 rename，中途失败保留当前库。</li>
    <li><strong>恢复成功后需要重新登录</strong>，因为备份里的站点密钥可能已经变了。</li>
    <li>恢复操作会记入操作日志。</li>
  </ul>
</div>

<?php
admin_footer();
