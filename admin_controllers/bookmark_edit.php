<?php
/**
 * admin_controllers/bookmark_edit.php —— 后台书签编辑页（独立页面，不是弹窗）
 *
 * 字段：标题 / 网址 / 分类 / 标签 / 备注 / 简介 / 私有开关 / 颜色，底部「保存 / 取消」。
 * 网址输入框失焦时会触发抓取元信息 + 重复检测（由 assets/admin.js 处理，输入框 id 前缀是 ae-）。
 *
 * 需求 17.1 点名的那条：编辑一个已经被删掉（进过回收站并被彻底删除）的书签时，
 * 不能白屏也不能报数据库错误，而是提示「书签不存在或已被删除」并跳回书签列表。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnId = isset($_POST['id']) ? bn_scalar_int($_POST['id'] ?? 0) : (isset($_GET['id']) ? bn_scalar_int($_GET['id'] ?? 0)  : 0);
$bnIsNew = $bnId <= 0;

$bnRow = null;
if (!$bnIsNew) {
    $bnRow = db_row('SELECT * FROM bookmarks WHERE id = ? AND deleted_at = 0', [$bnId]);
    if ($bnRow === null) {
        bn_redirect('admin.php?c=bookmarks&msg=' . urlencode('书签不存在或已被删除'));
    }
}

$bnErrors = [];

// 表单初值：新建用默认值，编辑用数据库里的值
$bnForm = $bnRow !== null ? [
    'id'          => (int) $bnRow['id'],
    'title'       => (string) $bnRow['title'],
    'url'         => (string) $bnRow['url'],
    'category_id' => (int) $bnRow['category_id'],
    'tags'        => (string) $bnRow['tags'],
    'description' => (string) $bnRow['description'],
    'note'        => (string) $bnRow['note'],
    'is_private'  => (int) $bnRow['is_private'],
    'color'       => (string) $bnRow['color'],
] : [
    'id'          => 0,
    'title'       => '',
    'url'         => '',
    'category_id' => 0,
    'tags'        => '',
    'description' => '',
    'note'        => '',
    'is_private'  => 0,
    'color'       => '',
];

// ---------------------------------------------------------------------------
// 提交保存
//
// 校验与写库统一走 bn_bookmark_upsert()（和 api_actions/bookmark_save.php 同一套），
// 这里只负责：CSRF → 取表单 → 记日志 → 跳转。
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!bn_verify_csrf()) {
        $bnErrors[] = '页面已过期，请刷新后重试。';
    }

    $bnForm['title']       = mb_trim(bn_scalar_string($_POST['title'] ?? ''));
    $bnForm['url']         = trim(bn_scalar_string($_POST['url'] ?? ''));
    $bnForm['category_id'] = bn_scalar_int($_POST['category_id'] ?? 0);
    $bnForm['tags']        = bn_clean_tags(bn_scalar_string($_POST['tags'] ?? ''));
    $bnForm['description'] = mb_trim(bn_scalar_string($_POST['description'] ?? ''));
    $bnForm['note']        = mb_trim(bn_scalar_string($_POST['note'] ?? ''));
    $bnForm['is_private']  = isset($_POST['is_private']) ? 1 : 0;
    $bnForm['color']       = trim(bn_scalar_string($_POST['color'] ?? ''));

    if ($bnErrors === []) {
        $bnSaved = bn_bookmark_upsert([
            'id'          => $bnIsNew ? 0 : $bnId,
            'url'         => $bnForm['url'],
            'title'       => $bnForm['title'],
            'category_id' => $bnForm['category_id'],
            'tags'        => $bnForm['tags'],
            'description' => $bnForm['description'],
            'note'        => $bnForm['note'],
            'is_private'  => $bnForm['is_private'],
            'color'       => $bnForm['color'],
            'quick'       => false,   // 后台页由前端失焦触发抓取，服务端不再重复请求
        ]);

        if (!$bnSaved['ok']) {
            foreach ($bnSaved['errors'] as $bnE) {
                $bnErrors[] = $bnE;
            }
        } else {
            $bnSavedTitle = (string) ($bnSaved['row']['title'] ?? $bnForm['title']);
            bn_log_action(
                $bnSaved['created'] ? 'bookmark_add' : 'bookmark_edit',
                'bookmark',
                $bnSaved['id'],
                ($bnSaved['created'] ? '添加书签：' : '编辑书签：') . $bnSavedTitle
            );
            bn_redirect('admin.php?c=bookmarks&ok=' . urlencode(
                ($bnSaved['created'] ? '已添加「' : '已保存「') . $bnSavedTitle . '」'
            ));
        }
    }
}

$bnCats = db_fetch_all(db_query('SELECT id, name FROM categories ORDER BY sort_order ASC, id ASC'));
$bnPageTitle = $bnIsNew ? '添加书签' : '编辑书签';

admin_header($bnPageTitle, 'bookmarks');
?>

<div class="page-head">
  <h1 class="page-title"><?= h($bnPageTitle) ?></h1>
  <div class="page-actions">
    <a class="btn ghost" href="admin.php?c=bookmarks">← 返回列表</a>
  </div>
</div>

<?php if ($bnErrors !== []): ?>
  <div class="notice error">
    <ul class="notice-list">
      <?php foreach ($bnErrors as $bnE): ?><li><?= h($bnE) ?></li><?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<form class="form-card" method="post" action="admin.php?c=bookmark_edit" id="aeForm">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int) $bnForm['id'] ?>">
  <input type="hidden" name="color" id="ae-color" value="<?= h((string) $bnForm['color']) ?>">

  <div class="form-row">
    <label for="ae-url">网址 <span class="req">*</span></label>
    <input type="text" id="ae-url" name="url" maxlength="2000" value="<?= h((string) $bnForm['url']) ?>" placeholder="https://example.com">
    <div class="hint" id="ae-url-hint">失焦后会自动抓取网站标题和简介，并检查是否重复。</div>
  </div>

  <div class="form-row">
    <label for="ae-title">标题 <span class="req">*</span></label>
    <input type="text" id="ae-title" name="title" maxlength="255" value="<?= h((string) $bnForm['title']) ?>">
  </div>

  <div class="form-row">
    <label for="ae-cat">分类</label>
    <select id="ae-cat" name="category_id">
      <option value="0">未分类</option>
      <?php foreach ($bnCats as $bnC): ?>
        <option value="<?= (int) $bnC['id'] ?>"<?= (int) $bnForm['category_id'] === (int) $bnC['id'] ? ' selected' : '' ?>><?= h((string) $bnC['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>

  <div class="form-row">
    <label for="ae-tags">标签</label>
    <input type="text" id="ae-tags" name="tags" maxlength="240" value="<?= h((string) $bnForm['tags']) ?>" placeholder="用逗号分隔，最多 10 个，每个不超过 20 字">
  </div>

  <div class="form-row">
    <label for="ae-desc">简介</label>
    <textarea id="ae-desc" name="description" maxlength="500"><?= h((string) $bnForm['description']) ?></textarea>
  </div>

  <div class="form-row">
    <label for="ae-note">备注</label>
    <textarea id="ae-note" name="note" maxlength="1000"><?= h((string) $bnForm['note']) ?></textarea>
  </div>

  <div class="form-row">
    <label>颜色</label>
    <div class="color-picker" id="ae-colors">
      <button type="button" class="color-swatch<?= $bnForm['color'] === '' ? ' active' : '' ?>" data-color="" title="不设置"></button>
      <?php foreach (bn_color_items() as $bnCi): ?>
        <button type="button" class="color-swatch<?= $bnForm['color'] === $bnCi['key'] ? ' active' : '' ?>"
                data-color="<?= h($bnCi['key']) ?>" style="background: <?= h($bnCi['hex']) ?>" title="<?= h($bnCi['label']) ?>"></button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="form-row switch-row">
    <input type="checkbox" id="ae-private" name="is_private" value="1"<?= (int) $bnForm['is_private'] === 1 ? ' checked' : '' ?>>
    <label for="ae-private" style="margin:0">私有（只有登录后的管理员能看到）</label>
  </div>

  <div class="form-foot">
    <button type="submit" class="btn primary">保存</button>
    <a class="btn ghost" href="admin.php?c=bookmarks">取消</a>
  </div>
</form>

<?php
admin_footer();
