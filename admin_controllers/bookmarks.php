<?php
/**
 * admin_controllers/bookmarks.php —— 后台「书签管理」
 *
 * 一、工具栏筛选（全部走 GET 参数，刷新和分享链接都不会丢）
 *   q        关键词（匹配标题 / 网址 / 简介 / 标签）
 *   cat      分类（空=全部，正数=指定分类，-1=未分类）
 *   private  私有（空=全部，0=公开，1=私有）
 *   status   状态（空=全部，1=正常，0=异常，-1=从未检测）
 *   clicks   点击（0=从未点击）
 *   sort     排序（default=置顶+点击，newest，oldest，title）
 *   per_page 每页条数（20 / 50 / 100，同时用 localStorage 记住上次的选择）
 *   page     页码
 *
 * 二、批量操作（需求 20.3）
 *   表头复选框 + 工具栏「全选 / 反选 / 取消选择」+ 有选中项时底部固定操作栏滑出。
 *   **全选只作用于当前筛选后的可见行**，不是整库。
 *   批量检测由 admin.js 前端循环逐条调 api.php?action=check_one，实时更新圆点并显示进度，可中断。
 *
 * 三、状态展示
 *   表格里用「小圆点」表示链接状态（表格不适合描边跑马灯），颜色与前台磁贴完全一致。
 *   创建时间：7 天内显示相对时间（3 天前），超过 7 天显示 YYYY-MM-DD，完整时间放在 title 属性里。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnQ       = isset($_GET['q']) ? bn_str_limit(mb_trim(bn_scalar_string($_GET['q'])), 100) : '';
$bnCat     = isset($_GET['cat']) && $_GET['cat'] !== '' ? bn_scalar_int($_GET['cat']) : null;
$bnPrivate = isset($_GET['private']) && $_GET['private'] !== '' ? bn_scalar_int($_GET['private']) : null;
$bnStatus  = isset($_GET['status']) && $_GET['status'] !== '' ? bn_scalar_int($_GET['status']) : null;
$bnClicks  = (isset($_GET['clicks']) && bn_scalar_string($_GET['clicks']) === '0') ? 0 : null;
$bnSort    = isset($_GET['sort']) ? bn_scalar_string($_GET['sort']) : 'default';
$bnSort    = in_array($bnSort, ['default', 'newest', 'oldest', 'title'], true) ? $bnSort : 'default';
$bnPerPage = isset($_GET['per_page']) ? (int) $_GET['per_page'] : 50;
$bnPerPage = in_array($bnPerPage, [20, 50, 100], true) ? $bnPerPage : 50;
$bnPage    = isset($_GET['page']) ? max(1, bn_scalar_int($_GET['page'] ?? 0)) : 1;

// ---------------------------------------------------------------------------
// 组装 WHERE
// ---------------------------------------------------------------------------
$bnWhere = ['b.deleted_at = 0'];
$bnParams = [];

if ($bnQ !== '') {
    // 和前台搜索用同一套转义：% 和 _ 按字面量匹配，否则搜「_」会命中全部书签
    $bnLike = '%' . bn_like_escape($bnQ) . '%';
    $bnEsc = "ESCAPE '\\'";
    $bnWhere[] = "(b.title LIKE ? $bnEsc OR b.url LIKE ? $bnEsc OR b.description LIKE ? $bnEsc OR b.tags LIKE ? $bnEsc)";
    $bnParams[] = $bnLike;
    $bnParams[] = $bnLike;
    $bnParams[] = $bnLike;
    $bnParams[] = $bnLike;
}
if ($bnCat === -1) {
    $bnWhere[] = '(b.category_id = 0 OR b.category_id NOT IN (SELECT id FROM categories))';
} elseif ($bnCat !== null && $bnCat > 0) {
    $bnWhere[] = 'b.category_id = ?';
    $bnParams[] = $bnCat;
}
if ($bnPrivate !== null) {
    $bnWhere[] = 'b.is_private = ?';
    $bnParams[] = $bnPrivate;
}
if ($bnStatus !== null) {
    $bnWhere[] = 'b.status = ?';
    $bnParams[] = $bnStatus;
}
if ($bnClicks === 0) {
    $bnWhere[] = 'b.click_count = 0';
}

$bnOrderBy = match ($bnSort) {
    'newest' => 'b.created_at DESC',
    'oldest' => 'b.created_at ASC',
    'title'  => 'b.title ASC',
    default  => 'b.is_pinned DESC, b.click_count DESC, b.created_at DESC',
};

$bnWhereSql = implode(' AND ', $bnWhere);

// ---------------------------------------------------------------------------
// 分页取数
// ---------------------------------------------------------------------------
$bnTotal = db_int('SELECT COUNT(*) FROM bookmarks b WHERE ' . $bnWhereSql, $bnParams);
$bnPages = max(1, (int) ceil($bnTotal / $bnPerPage));
$bnPage = min($bnPage, $bnPages);
$bnOffset = ($bnPage - 1) * $bnPerPage;

$bnRows = db_fetch_all(db_query(
    'SELECT b.*, COALESCE(c.name, \'\') AS category_name'
    . ' FROM bookmarks b LEFT JOIN categories c ON c.id = b.category_id'
    . ' WHERE ' . $bnWhereSql
    . ' ORDER BY ' . $bnOrderBy
    . ' LIMIT ' . $bnPerPage . ' OFFSET ' . $bnOffset,
    $bnParams
));

$bnCats = db_fetch_all(db_query('SELECT id, name FROM categories ORDER BY sort_order ASC, id ASC'));

/** 表格里的创建时间：7 天内相对时间，超过 7 天显示日期，完整时间放 title */
function bn_bm_time_cell(int $ts): string
{
    if ($ts <= 0) {
        return '<span class="muted">—</span>';
    }
    $full = bn_date($ts);
    $recent = (time() - $ts) < 7 * 86400;
    $text = $recent ? bn_relative_time($ts) : date('Y-m-d', $ts);
    return '<span title="' . h($full) . '">' . h($text) . '</span>';
}

/** 表格里的状态圆点（与前台磁贴用同一套状态色） */
function bn_bm_status_dot(int $status, int $lastChecked): string
{
    $title = bn_status_label($status) . ' · 最后检测：' . bn_last_checked_label($lastChecked);
    return '<span class="dot dot-' . bn_status_key($status) . '" title="' . h($title) . '"></span>';
}

/** 图标单元格 */
function bn_bm_icon_cell(array $r): string
{
    $local = (string) ($r['icon_local'] ?? '');
    $url = (string) ($r['icon_url'] ?? '');
    $src = $local !== '' ? bn_icon_url($local) : $url;
    if ($src === '') {
        return '<span class="cell-icon icon-fallback">🔗</span>';
    }
    return '<span class="cell-icon"><img src="' . h($src) . '" alt="" loading="lazy"'
        . ' referrerpolicy="no-referrer" onerror="this.parentNode.classList.add(\'icon-fallback\');this.remove();"></span>';
}

admin_header('书签管理', 'bookmarks');
?>

<div class="page-head">
  <h1 class="page-title">书签管理<span class="page-sub">共 <?= (int) $bnTotal ?> 条</span></h1>
  <div class="page-actions">
    <a class="btn primary" href="admin.php?c=bookmark_edit">＋ 添加书签</a>
  </div>
</div>

<?php if (isset($_GET['msg']) && is_string($_GET['msg']) && $_GET['msg'] !== ''): ?>
  <div class="notice error"><?= h(bn_str_limit($_GET['msg'], 200)) ?></div>
<?php endif; ?>
<?php if (isset($_GET['ok']) && is_string($_GET['ok']) && $_GET['ok'] !== ''): ?>
  <div class="notice ok"><?= h(bn_str_limit($_GET['ok'], 200)) ?></div>
<?php endif; ?>

<!-- ① 工具栏 -->
<form class="toolbar" method="get" action="admin.php" id="bmFilterForm">
  <input type="hidden" name="c" value="bookmarks">
  <div class="tb-field">
    <input type="text" name="q" value="<?= h($bnQ) ?>" placeholder="搜索标题 / 网址 / 简介 / 标签" class="tb-input">
  </div>
  <div class="tb-field">
    <select name="cat" class="tb-select">
      <option value="">全部分类</option>
      <option value="-1"<?= $bnCat === -1 ? ' selected' : '' ?>>未分类</option>
      <?php foreach ($bnCats as $bnC): ?>
        <option value="<?= (int) $bnC['id'] ?>"<?= $bnCat === (int) $bnC['id'] ? ' selected' : '' ?>><?= h((string) $bnC['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="tb-field">
    <select name="private" class="tb-select">
      <option value="">全部可见性</option>
      <option value="0"<?= $bnPrivate === 0 ? ' selected' : '' ?>>公开</option>
      <option value="1"<?= $bnPrivate === 1 ? ' selected' : '' ?>>私有</option>
    </select>
  </div>
  <div class="tb-field">
    <select name="status" class="tb-select">
      <option value="">全部状态</option>
      <option value="1"<?= $bnStatus === 1 ? ' selected' : '' ?>>正常</option>
      <option value="0"<?= $bnStatus === 0 ? ' selected' : '' ?>>异常</option>
      <option value="-1"<?= $bnStatus === -1 ? ' selected' : '' ?>>从未检测</option>
    </select>
  </div>
  <div class="tb-field">
    <select name="clicks" class="tb-select">
      <option value="">全部点击</option>
      <option value="0"<?= $bnClicks === 0 ? ' selected' : '' ?>>从未点击</option>
    </select>
  </div>
  <div class="tb-field">
    <select name="sort" class="tb-select">
      <option value="default"<?= $bnSort === 'default' ? ' selected' : '' ?>>默认排序</option>
      <option value="newest"<?= $bnSort === 'newest' ? ' selected' : '' ?>>最新添加</option>
      <option value="oldest"<?= $bnSort === 'oldest' ? ' selected' : '' ?>>最早添加</option>
      <option value="title"<?= $bnSort === 'title' ? ' selected' : '' ?>>按标题</option>
    </select>
  </div>
  <div class="tb-field">
    <select name="per_page" class="tb-select" id="bmPerPage">
      <?php foreach ([20, 50, 100] as $bnPp): ?>
        <option value="<?= $bnPp ?>"<?= $bnPerPage === $bnPp ? ' selected' : '' ?>><?= $bnPp ?> 条/页</option>
      <?php endforeach; ?>
    </select>
  </div>
  <button type="submit" class="btn primary">筛选</button>
  <a class="btn ghost" href="admin.php?c=bookmarks">重置</a>
</form>

<!-- ② 选择辅助 -->
<div class="select-tools">
  <button type="button" class="btn ghost sm" data-select="all">全选</button>
  <button type="button" class="btn ghost sm" data-select="invert">反选</button>
  <button type="button" class="btn ghost sm" data-select="none">取消选择</button>
  <span class="select-count" id="selectCount">已选 0 条</span>
</div>

<?php if ($bnRows === []): ?>
  <div class="empty-state">
    <div class="empty-main"><?= $bnTotal === 0 && $bnQ === '' && $bnCat === null && $bnPrivate === null && $bnStatus === null && $bnClicks === null
        ? '还没有书签，点右上角「添加书签」开始'
        : '没有搜索到匹配的书签' ?></div>
    <div class="empty-sub">可以调整上面的筛选条件，或者清空筛选重新看看</div>
    <a class="btn ghost" href="admin.php?c=bookmarks">清空筛选</a>
  </div>
<?php else: ?>
  <div class="table-wrap">
    <table class="data-table" id="bmTable">
      <thead>
        <tr>
          <th class="col-check"><input type="checkbox" id="checkAll" aria-label="全选"></th>
          <th class="col-icon"></th>
          <th>标题</th>
          <th>域名</th>
          <th>分类</th>
          <th>标签</th>
          <th class="col-center">私有</th>
          <th class="col-center">状态</th>
          <th class="col-num">点击</th>
          <th>创建时间</th>
          <th class="col-ops">操作</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($bnRows as $bnR): ?>
          <?php $bnId = (int) $bnR['id']; ?>
          <tr data-id="<?= $bnId ?>">
            <td class="col-check"><input type="checkbox" class="row-check" value="<?= $bnId ?>" aria-label="选择此条"></td>
            <td class="col-icon"><?= bn_bm_icon_cell($bnR) ?></td>
            <td class="col-title">
              <?php if (preg_match('#^https?://#i', (string) $bnR['url']) === 1): ?>
                <a href="<?= h((string) $bnR['url']) ?>" target="_blank" rel="noopener noreferrer" title="<?= h((string) $bnR['title']) ?>">
                  <?= h((string) $bnR['title']) ?>
                </a>
              <?php else: ?>
                <span title="<?= h((string) $bnR['title']) ?>"><?= h((string) $bnR['title']) ?></span>
              <?php endif; ?>
              <?php if ((int) $bnR['is_pinned'] === 1): ?><span class="mini-tag">置顶</span><?php endif; ?>
            </td>
            <td class="col-domain"><?= h(bn_url_host((string) $bnR['url'])) ?></td>
            <td><?= (string) $bnR['category_name'] !== '' ? h((string) $bnR['category_name']) : '<span class="muted">未分类</span>' ?></td>
            <td class="col-tags"><?= (string) $bnR['tags'] !== '' ? h(bn_str_limit((string) $bnR['tags'], 24)) : '<span class="muted">—</span>' ?></td>
            <td class="col-center"><?= (int) $bnR['is_private'] === 1 ? '🔒' : '<span class="muted">—</span>' ?></td>
            <td class="col-center"><?= bn_bm_status_dot((int) $bnR['status'], (int) $bnR['last_checked']) ?></td>
            <td class="col-num"><?= (int) $bnR['click_count'] ?></td>
            <td><?= bn_bm_time_cell((int) $bnR['created_at']) ?></td>
            <td class="col-ops">
              <a class="btn tiny ghost" href="admin.php?c=bookmark_edit&amp;id=<?= $bnId ?>">编辑</a>
              <button class="btn tiny ghost" type="button" data-act="check-one" data-id="<?= $bnId ?>">检测</button>
              <button class="btn tiny ghost" type="button" data-act="toggle-pin" data-id="<?= $bnId ?>"
                      data-value="<?= (int) $bnR['is_pinned'] === 1 ? '0' : '1' ?>"><?= (int) $bnR['is_pinned'] === 1 ? '取消置顶' : '置顶' ?></button>
              <button class="btn tiny danger" type="button" data-act="delete-one" data-id="<?= $bnId ?>"
                      data-title="<?= h((string) $bnR['title']) ?>">删除</button>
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

<!-- ③ 底部批量操作栏（有选中项时由 admin.js 滑出） -->
<div class="batch-bar" id="batchBar" hidden>
  <span class="batch-count" id="batchCount">已选 0 条</span>
  <div class="batch-actions">
    <button class="btn tiny danger" type="button" data-batch="delete">批量删除</button>
    <span class="batch-move">
      <select id="batchCat" class="tb-select">
        <option value="0">移动到「未分类」</option>
        <?php foreach ($bnCats as $bnC): ?>
          <option value="<?= (int) $bnC['id'] ?>"><?= h((string) $bnC['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn tiny ghost" type="button" data-batch="move">移动分类</button>
    </span>
    <button class="btn tiny ghost" type="button" data-batch="private" data-value="1">设为私有</button>
    <button class="btn tiny ghost" type="button" data-batch="private" data-value="0">设为公开</button>
    <button class="btn tiny ghost" type="button" data-batch="pin" data-value="1">置顶</button>
    <button class="btn tiny ghost" type="button" data-batch="pin" data-value="0">取消置顶</button>
    <button class="btn tiny ghost" type="button" data-batch="check">检测链接</button>
    <button class="btn tiny ghost" type="button" data-batch="add_tags">批量加标签</button>
    <button class="btn tiny ghost" type="button" data-batch="remove_tags">批量去标签</button>
    <button class="btn tiny ghost" type="button" data-batch="clear">取消选择</button>
  </div>
</div>

<?php
admin_footer();
