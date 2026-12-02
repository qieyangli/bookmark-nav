<?php
/**
 * admin_controllers/categories.php —— 后台「分类管理」
 *
 * 一、列表：复选框 · 分类名 · 书签数量 · 创建时间 · 操作（重命名 / 删除）
 * 二、顶部「添加分类」，行内「重命名」
 * 三、删除统一走同一个选择框（需求 20.5）：
 *       移到未分类（默认）  → UPDATE bookmarks SET category_id = 0
 *       一起进回收站        → UPDATE bookmarks SET deleted_at = now, category_id = 0
 *     单个删除和批量删除用的是同一套逻辑，不会出现两种行为。
 *
 * 注意：bookmarks.category_id 允许指向一个已经不存在的分类（比如手工改过库），
 * 渲染时这类书签一律按「未分类」处理，所以下面的统计也是这么算的。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

/**
 * 把某个分类上移 / 下移一位。
 *
 * 做法：把所有分类按「sort_order, id」排成一条序列 → 交换相邻两项 →
 * 再把 0..n-1 重新写回 sort_order。
 * 这样即使老数据里 sort_order 有大量重复值（比如全是 0，只能靠 id 兜底），
 * 交换后的顺序也一定可靠，不会出现「点了没反应」。
 */
function bn_category_move(int $id, string $dir): bool
{
    $rows = db_fetch_all(db_query('SELECT id FROM categories ORDER BY sort_order ASC, id ASC'));
    $ids = [];
    foreach ($rows as $r) {
        $ids[] = (int) $r['id'];
    }
    $pos = array_search($id, $ids, true);
    if ($pos === false) {
        return false;
    }
    $target = $dir === 'up' ? $pos - 1 : $pos + 1;
    if ($target < 0 || $target >= count($ids)) {
        return false;
    }
    [$ids[$pos], $ids[$target]] = [$ids[$target], $ids[$pos]];

    db_begin();
    try {
        foreach ($ids as $index => $cid) {
            db_exec('UPDATE categories SET sort_order = ? WHERE id = ?', [$index, $cid]);
        }
        db_commit_or_fail('调整分类排序');
    } catch (Throwable $e) {
        db_rollback();
        bn_log_error('分类', '调整排序失败：' . $e->getMessage());
        return false;
    }
    return true;
}

$bnErr = '';
$bnOk = '';

// ---------------------------------------------------------------------------
// 提交处理（改完一律 redirect-after-post，避免刷新时重复提交）
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $bnAction = bn_scalar_string($_POST['action'] ?? '');

    if (!bn_verify_csrf()) {
        $bnErr = '页面已过期，请刷新后重试。';
    } elseif ($bnAction === 'add') {
        $bnName = mb_trim(bn_scalar_string($_POST['name'] ?? ''));
        if ($bnName === '') {
            $bnErr = '分类名不能为空。';
        } elseif (!bn_len_ok($bnName, 'category_name')) {
            $bnErr = '分类名不能超过 50 个字符。';
        } elseif (db_row('SELECT id FROM categories WHERE name = ?', [$bnName]) !== null) {
            $bnErr = '已经有同名分类了。';
        } else {
            $bnMax = db_int('SELECT COALESCE(MAX(sort_order), 0) FROM categories');
            db_query('INSERT INTO categories (name, sort_order, created_at) VALUES (?, ?, ?)', [$bnName, $bnMax + 1, time()]);
            bn_log_action('category_save', 'category', db_last_insert_id(), '添加分类：' . $bnName);
            $bnOk = '已添加分类「' . $bnName . '」';
        }
    } elseif ($bnAction === 'rename') {
        $bnId = bn_scalar_int($_POST['id'] ?? 0);
        $bnName = mb_trim(bn_scalar_string($_POST['name'] ?? ''));
        if ($bnId <= 0) {
            $bnErr = '分类不存在。';
        } elseif ($bnName === '') {
            $bnErr = '分类名不能为空。';
        } elseif (!bn_len_ok($bnName, 'category_name')) {
            $bnErr = '分类名不能超过 50 个字符。';
        } elseif (db_row('SELECT id FROM categories WHERE name = ? AND id <> ?', [$bnName, $bnId]) !== null) {
            $bnErr = '已经有同名分类了。';
        } else {
            db_exec('UPDATE categories SET name = ? WHERE id = ?', [$bnName, $bnId]);
            bn_log_action('category_save', 'category', $bnId, '重命名分类为：' . $bnName);
            $bnOk = '已重命名。';
        }
    } elseif ($bnAction === 'move') {
        $bnMoveId = bn_scalar_int($_POST['id'] ?? 0);
        $bnDir = (bn_scalar_string($_POST['dir'] ?? '')) === 'up' ? 'up' : 'down';
        if ($bnMoveId <= 0) {
            $bnErr = '分类不存在。';
        } elseif (bn_category_move($bnMoveId, $bnDir)) {
            bn_log_action('category_save', 'category', $bnMoveId, $bnDir === 'up' ? '分类上移一位' : '分类下移一位');
            $bnOk = '排序已更新。';
        } else {
            $bnErr = $bnDir === 'up' ? '已经在最前面了。' : '已经在最后面了。';
        }
    } elseif ($bnAction === 'delete') {
        $bnIds = bn_int_ids($_POST['ids'] ?? []);
        $bnMode = (bn_scalar_string($_POST['mode'] ?? 'move')) === 'trash' ? 'trash' : 'move';

        if ($bnIds === []) {
            $bnErr = '请先选择要删除的分类。';
        } else {
            $bnPh = db_placeholders(count($bnIds));
            db_begin();
            try {
                if ($bnMode === 'trash') {
                    // 书签一起进回收站
                    db_query(
                        'UPDATE bookmarks SET deleted_at = ?, category_id = 0 WHERE deleted_at = 0 AND category_id IN (' . $bnPh . ')',
                        array_merge([time()], $bnIds)
                    );
                } else {
                    // 默认：书签移到「未分类」（category_id = 0）
                    db_query('UPDATE bookmarks SET category_id = 0 WHERE category_id IN (' . $bnPh . ')', $bnIds);
                }
                db_query('DELETE FROM categories WHERE id IN (' . $bnPh . ')', $bnIds);
                db_commit_or_fail('删除分类');

                // 进回收站会改动 deleted_at，标签统计必须跟着失效
                bn_forget_tag_counts();
                bn_log_action(
                    'category_delete',
                    'category',
                    0,
                    '删除分类 ' . count($bnIds) . ' 个（' . ($bnMode === 'trash' ? '书签一起进回收站' : '书签移到未分类') . '）'
                );
                $bnOk = '已删除 ' . count($bnIds) . ' 个分类。';
            } catch (Throwable $e) {
                db_rollback();
                bn_log_error('分类', '删除分类失败：' . $e->getMessage());
                $bnErr = '删除失败，请稍后重试。';
            }
        }
    }

    if ($bnErr === '' && $bnOk !== '') {
        bn_redirect('admin.php?c=categories&ok=' . urlencode($bnOk));
    }
}

if ($bnErr === '' && isset($_GET['ok']) && is_string($_GET['ok'])) {
    $bnOk = bn_str_limit(bn_scalar_string($_GET['ok']), 200);
}
if (isset($_GET['msg']) && is_string($_GET['msg']) && $_GET['msg'] !== '') {
    $bnErr = bn_str_limit(bn_scalar_string($_GET['msg']), 200);
}

// ---------------------------------------------------------------------------
// 取数
// ---------------------------------------------------------------------------
$bnCats = db_fetch_all(db_query(
    'SELECT c.id, c.name, c.created_at, COUNT(b.id) AS cnt'
    . ' FROM categories c LEFT JOIN bookmarks b ON b.category_id = c.id AND b.deleted_at = 0'
    . ' GROUP BY c.id, c.name, c.created_at'
    . ' ORDER BY c.sort_order ASC, c.id ASC'
));
$bnUncat = db_int(
    'SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0'
    . ' AND (category_id = 0 OR category_id NOT IN (SELECT id FROM categories))'
);

admin_header('分类管理', 'categories');
?>

<div class="page-head">
  <h1 class="page-title">分类管理<span class="page-sub">共 <?= count($bnCats) ?> 个分类</span></h1>
</div>

<?php if ($bnErr !== ''): ?><div class="notice error"><?= h($bnErr) ?></div><?php endif; ?>
<?php if ($bnOk !== ''): ?><div class="notice ok"><?= h($bnOk) ?></div><?php endif; ?>

<!-- 添加分类 -->
<form class="toolbar" method="post" action="admin.php?c=categories">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="action" value="add">
  <div class="tb-field">
    <input type="text" name="name" class="tb-input" maxlength="50" placeholder="新分类名称（最多 50 字）" required>
  </div>
  <button type="submit" class="btn primary">＋ 添加分类</button>
</form>

<div class="select-tools">
  <button type="button" class="btn ghost sm" data-select="all">全选</button>
  <button type="button" class="btn ghost sm" data-select="invert">反选</button>
  <button type="button" class="btn ghost sm" data-select="none">取消选择</button>
  <span class="select-count" id="selectCount">已选 0 条</span>
</div>

<?php if ($bnCats === []): ?>
  <div class="empty-state">
    <div class="empty-main">还没有分类</div>
    <div class="empty-sub">用上面的输入框建一个，或者导入书签时自动创建</div>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="data-table" id="catTable">
      <thead>
        <tr>
          <th class="col-check"><input type="checkbox" id="checkAll" aria-label="全选"></th>
          <th class="col-sort">排序</th>
          <th>分类名</th>
          <th class="col-num">书签数量</th>
          <th>创建时间</th>
          <th class="col-ops">操作</th>
        </tr>
      </thead>
      <tbody>
        <?php $bnCatTotal = count($bnCats); ?>
        <?php foreach ($bnCats as $bnI => $bnC): ?>
          <?php $bnCid = (int) $bnC['id']; ?>
          <tr data-id="<?= $bnCid ?>">
            <td class="col-check"><input type="checkbox" class="row-check" value="<?= $bnCid ?>" aria-label="选择此分类"></td>
            <td class="col-sort">
              <form method="post" action="admin.php?c=categories">
                <?= bn_csrf_field() ?>
                <input type="hidden" name="action" value="move">
                <input type="hidden" name="id" value="<?= $bnCid ?>">
                <button type="submit" name="dir" value="up" class="btn tiny ghost" title="上移"
                        aria-label="上移"<?= $bnI === 0 ? ' disabled' : '' ?>>↑</button>
                <button type="submit" name="dir" value="down" class="btn tiny ghost" title="下移"
                        aria-label="下移"<?= $bnI === $bnCatTotal - 1 ? ' disabled' : '' ?>>↓</button>
              </form>
            </td>
            <td class="col-title"><?= h((string) $bnC['name']) ?></td>
            <td class="col-num">
              <a href="admin.php?c=bookmarks&amp;cat=<?= $bnCid ?>"><?= (int) $bnC['cnt'] ?></a>
            </td>
            <td><?= (int) $bnC['created_at'] > 0
                ? '<span title="' . h(bn_date((int) $bnC['created_at'])) . '">' . h(bn_relative_time((int) $bnC['created_at'])) . '</span>'
                : '<span class="muted">—</span>' ?></td>
            <td class="col-ops">
              <button class="btn tiny ghost" type="button" data-act="cat-rename"
                      data-id="<?= $bnCid ?>" data-name="<?= h((string) $bnC['name']) ?>">重命名</button>
              <button class="btn tiny danger" type="button" data-act="cat-delete"
                      data-id="<?= $bnCid ?>" data-name="<?= h((string) $bnC['name']) ?>">删除</button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<div class="info-line">未分类书签：<?= $bnUncat ?> 条（分类被删除或 category_id 指向不存在的分类时，都归到未分类）</div>

<!-- 底部批量操作栏（有选中项时由 admin.js 滑出） -->
<div class="batch-bar" id="batchBar" hidden>
  <span class="batch-count" id="batchCount">已选 0 条</span>
  <div class="batch-actions">
    <button class="btn tiny danger" type="button" data-act="cat-delete-batch">批量删除</button>
    <button class="btn tiny ghost" type="button" data-batch="clear">取消选择</button>
  </div>
</div>

<!-- 删除分类时统一走这两个隐藏表单，由 admin.js 填好再提交 -->
<form method="post" action="admin.php?c=categories" id="catDeleteForm" hidden>
  <?= bn_csrf_field() ?>
  <input type="hidden" name="action" value="delete">
  <input type="hidden" name="mode" id="catDeleteMode" value="move">
  <span id="catDeleteIds"></span>
</form>
<form method="post" action="admin.php?c=categories" id="catRenameForm" hidden>
  <?= bn_csrf_field() ?>
  <input type="hidden" name="action" value="rename">
  <input type="hidden" name="id" id="catRenameId" value="">
  <input type="hidden" name="name" id="catRenameName" value="">
</form>

<?php
admin_footer();
