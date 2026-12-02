<?php
/**
 * admin_controllers/import.php —— 后台「导入」
 *
 * 支持的格式（includes/import_export.php）：
 *   JSON / HTML（Netscape 书签）/ Markdown / CSV / 纯文本，也可以交给程序按内容自动识别。
 * 重复处理：跳过 / 更新已有 / 都导入（都按 normalize_url 规范化后的结果比较）。
 *
 * 导入的原子性（需求 20.8）：
 *   少于 500 条 → 整批一个事务，要么全成功要么全回滚；
 *   500 条及以上 → 每 100 条提交一次，但整批记录打上同一个 import_batch_id；
 *   全部成功后清空该批次标记；中途失败则保留，用户可以用本页的「撤销上次导入」一键删掉。
 * 导入前一定会先自动备份数据库。
 *
 * 上传校验：大小以 upload_max_filesize 为准、扩展名、内容特征，临时文件读完立刻删除。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnErrors = [];
$bnNotice = [];

// ---------------------------------------------------------------------------
// 「撤销上次导入」
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && bn_scalar_string($_POST['action'] ?? '') === 'undo') {
    if (!bn_verify_csrf()) {
        $bnErrors[] = '页面已过期，请刷新后重试。';
    } else {
        $bnBatch = bn_scalar_string($_POST['batch_id'] ?? '');
        $bnRemoved = bn_import_undo($bnBatch);
        if ($bnRemoved > 0) {
            bn_log_action('import_undo', 'bookmark', 0, '撤销导入，删除 ' . $bnRemoved . ' 条（批次 ' . $bnBatch . '）');
            bn_redirect('admin.php?c=import&ok=' . urlencode('已撤销上次导入，删除 ' . $bnRemoved . ' 条书签。'));
        }
        $bnErrors[] = '没有找到这个批次的书签，可能已经被撤销过了。';
    }
}

// ---------------------------------------------------------------------------
// 执行导入
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && bn_scalar_string($_POST['action'] ?? '') === 'import') {
    // 上传体积超过 post_max_size 时，PHP 会把 $_POST / $_FILES 全部清空，只能靠 CONTENT_LENGTH 判断
    if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $bnErrors[] = '上传的内容超过了服务器允许的 post_max_size（' . (string) ini_get('post_max_size') . '），请改用更小的文件，或者拆成多次导入。';
    } elseif (!bn_verify_csrf()) {
        $bnErrors[] = '页面已过期，请刷新后重试。';
    } else {
        $bnFormat = bn_scalar_string($_POST['format'] ?? '');
        if (!array_key_exists($bnFormat, bn_import_formats())) {
            $bnFormat = '';
        }
        $bnDup = bn_scalar_string($_POST['dup'] ?? 'skip');
        if (!in_array($bnDup, ['skip', 'update', 'keep'], true)) {
            $bnDup = 'skip';
        }

        $bnRes = bn_import_from_upload('file', $bnFormat, $bnDup);
        if (!$bnRes['ok']) {
            $bnErrors[] = $bnRes['msg'];
            $bnSt = $bnRes['stat'];
            if (!empty($bnSt['batch_id']) && (int) ($bnSt['success'] ?? 0) > 0) {
                $bnErrors[] = '本次已写入 ' . (int) $bnSt['success'] . ' 条，可以点下面的「撤销上次导入」把它们删掉。';
            }
        } else {
            $bnSt = $bnRes['stat'];
            bn_log_action(
                'import',
                'bookmark',
                0,
                '导入完成：成功 ' . (int) $bnSt['success'] . '，跳过 ' . (int) $bnSt['skipped']
                . '，失败 ' . (int) $bnSt['failed'] . '，重复 ' . (int) $bnSt['duplicate']
            );
            $bnQuery = http_build_query([
                'c'       => 'import',
                'ok'      => 1,
                's'       => (int) $bnSt['success'],
                'k'       => (int) $bnSt['skipped'],
                'f'       => (int) $bnSt['failed'],
                'd'       => (int) $bnSt['duplicate'],
                't'       => (int) $bnSt['total'],
                'atomic'  => $bnSt['atomic'] ? 1 : 0,
                'backup'  => (string) $bnSt['backup'],
            ]);
            bn_redirect('admin.php?' . $bnQuery);
        }
    }
}

// 导入完成后的结果展示
if (isset($_GET['ok']) && bn_scalar_string($_GET['ok'])  === '1') {
    $bnNotice = [
        'total'   => bn_scalar_int($_GET['t'] ?? 0),
        'success' => bn_scalar_int($_GET['s'] ?? 0),
        'skipped' => bn_scalar_int($_GET['k'] ?? 0),
        'failed'  => bn_scalar_int($_GET['f'] ?? 0),
        'dup'     => bn_scalar_int($_GET['d'] ?? 0),
        'atomic'  => bn_scalar_string($_GET['atomic'] ?? '0') === '1',
        'backup'  => isset($_GET['backup']) && is_string($_GET['backup']) ? bn_str_limit((string) $_GET['backup'], 120) : '',
    ];
}
if (isset($_GET['ok']) && is_string($_GET['ok']) && $_GET['ok'] !== '1' && bn_scalar_string($_GET['ok'])  !== '') {
    $bnNotice = ['message' => bn_str_limit(bn_scalar_string($_GET['ok']), 200)];
}

$bnLastBatch = bn_last_import_batch();
$bnUploadMax = bn_upload_max_bytes();

admin_header('导入', 'import');
?>

<div class="page-head">
  <h1 class="page-title">导入书签</h1>
</div>

<?php if ($bnErrors !== []): ?>
  <div class="notice error">
    <ul class="notice-list"><?php foreach ($bnErrors as $bnE): ?><li><?= h($bnE) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<?php if (isset($bnNotice['message'])): ?>
  <div class="notice ok"><?= h((string) $bnNotice['message']) ?></div>
<?php elseif ($bnNotice !== []): ?>
  <div class="notice ok">
    <strong>导入完成。</strong>
    成功 <?= (int) $bnNotice['success'] ?> 条，跳过 <?= (int) $bnNotice['skipped'] ?> 条，
    失败 <?= (int) $bnNotice['failed'] ?> 条，规范化后判定为重复的 <?= (int) $bnNotice['dup'] ?> 条
    （文件里共解析出 <?= (int) $bnNotice['total'] ?> 条）。
    <?= $bnNotice['atomic'] ? '本次使用单事务导入。' : '本次条数较多，已按每 100 条分批提交。' ?>
    <?php if ($bnNotice['backup'] !== ''): ?>
      <br>导入前的自动备份：<code><?= h($bnNotice['backup']) ?></code>（可在「数据备份」页下载或恢复）
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($bnLastBatch !== ''): ?>
  <div class="notice error">
    检测到上次导入中途失败，还残留 <?= (int) db_int('SELECT COUNT(*) FROM bookmarks WHERE import_batch_id = ?', [$bnLastBatch]) ?> 条未完成的记录
    （批次号 <code><?= h($bnLastBatch) ?></code>）。
    <form method="post" action="admin.php?c=import" style="display:inline" onsubmit="return confirm('确定删除这批导入的书签吗？');">
      <?= bn_csrf_field() ?>
      <input type="hidden" name="action" value="undo">
      <input type="hidden" name="batch_id" value="<?= h($bnLastBatch) ?>">
      <button type="submit" class="btn tiny danger">撤销上次导入</button>
    </form>
  </div>
<?php endif; ?>

<form class="form-card" method="post" action="admin.php?c=import" enctype="multipart/form-data">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="action" value="import">

  <div class="form-row">
    <label for="imp-file">选择文件 <span class="req">*</span></label>
    <input type="file" id="imp-file" name="file" required>
    <div class="hint">服务器允许的最大上传体积：<?= h(bn_human_size($bnUploadMax)) ?>
      （upload_max_filesize = <?= h((string) ini_get('upload_max_filesize')) ?>，post_max_size = <?= h((string) ini_get('post_max_size')) ?>）</div>
  </div>

  <div class="form-row">
    <label for="imp-format">文件格式</label>
    <select id="imp-format" name="format">
      <option value="">自动识别（推荐）</option>
      <?php foreach (bn_import_formats() as $bnK => $bnV): ?>
        <option value="<?= h((string) $bnK) ?>"><?= h((string) $bnV) ?></option>
      <?php endforeach; ?>
    </select>
    <div class="hint">自动识别会先看扩展名；扩展名认不出来时再看内容特征（JSON 以 <code>{</code> 开头、HTML 含 NETSCAPE-Bookmark-file、CSV 第一行有英文列名……）。</div>
  </div>

  <div class="form-row">
    <label for="imp-dup">遇到重复书签时</label>
    <select id="imp-dup" name="dup">
      <option value="skip">跳过（保留已有的）</option>
      <option value="update">更新已有书签的标题 / 分类 / 标签等</option>
      <option value="keep">都导入（保留两条）</option>
    </select>
    <div class="hint">是否重复按规范化后的网址判断：去掉 <code>www.</code>、末尾斜杠、<code>#锚点</code> 和 <code>utm_*</code> 等追踪参数后相同即视为同一条。</div>
  </div>

  <div class="form-foot">
    <button type="submit" class="btn primary">开始导入</button>
    <a class="btn ghost" href="admin.php?c=export">去导出页</a>
  </div>
</form>

<div class="info-card">
  <h2 class="panel-title">导入前请了解</h2>
  <ul class="info-list">
    <li>导入前会自动备份一次数据库，文件名带 <code>before-import</code> 标记。</li>
    <li>少于 500 条用单事务导入（全成功或全回滚）；500 条及以上每 100 条提交一次，中途失败可以「撤销上次导入」。</li>
    <li>字段处理：网址必须是 http/https；标题为空时用域名兜底；分类为空归「未分类」；超出长度上限的会被截断。</li>
    <li>导入完成后会自动清空标签统计缓存。</li>
    <li>上传的临时文件读完即删，不会留在服务器上。</li>
  </ul>
</div>

<?php
admin_footer();
