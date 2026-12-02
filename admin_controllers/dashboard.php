<?php
/**
 * admin_controllers/dashboard.php —— 后台仪表盘
 *
 * 内容（需求 20.2）：
 *   1) 8 张统计卡片，每张都可以点，跳到对应的筛选视图；
 *   2) 「从未点击的书签」最多 10 条，每条带一个删除快捷按钮，并给「查看全部」入口（放在显眼位置）；
 *   3) 最近添加的 5 条 + 最近检测出异常的 5 条；
 *   4) 快捷操作：添加书签 / 检测所有链接 / 立即备份。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnNow = time();
$bnTodayStart = strtotime('today');   // 今天 00:00:00（Asia/Shanghai，config 里已设时区）
$bnWeekAgo = $bnNow - 7 * 86400;

// 书签的统计口径合并成一条聚合查询（原来要扫好几遍 bookmarks 表）。
// 注意 status = -1 有两种含义，不能混着数：
//   last_checked = 0 → 真的从来没检测过；last_checked > 0 → 测过但连不上 / 拿不到状态码
// 分类数、回收站数用标量子查询一起取；今日 / 近 7 天点击再单独一条聚合。
$bnBookmarkStat = db_row(
    'SELECT COUNT(*) AS total,'
    . ' SUM(CASE WHEN is_private = 1 THEN 1 ELSE 0 END) AS private,'
    . ' SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS bad,'
    . ' SUM(CASE WHEN last_checked = 0 THEN 1 ELSE 0 END) AS unchecked,'
    . ' SUM(CASE WHEN status = -1 AND last_checked > 0 THEN 1 ELSE 0 END) AS unknown,'
    . ' SUM(CASE WHEN click_count = 0 THEN 1 ELSE 0 END) AS never_clicked,'
    . ' (SELECT COUNT(*) FROM categories) AS categories,'
    . ' (SELECT COUNT(*) FROM bookmarks WHERE deleted_at > 0) AS trash'
    . ' FROM bookmarks WHERE deleted_at = 0'
) ?? [];
// 点击流水是攒批入库的，这里先落一次盘，否则「今日 / 近 7 天点击」会少算最近几分钟
bn_click_spool_flush();
$bnClickStat = db_row(
    'SELECT SUM(CASE WHEN clicked_at >= ? THEN 1 ELSE 0 END) AS today,'
    . ' SUM(CASE WHEN clicked_at >= ? THEN 1 ELSE 0 END) AS week'
    . ' FROM click_log',
    [$bnTodayStart, $bnWeekAgo]
) ?? [];

$bnStat = [
    'total'      => (int) ($bnBookmarkStat['total'] ?? 0),
    'private'    => (int) ($bnBookmarkStat['private'] ?? 0),
    'bad'        => (int) ($bnBookmarkStat['bad'] ?? 0),
    'unchecked'  => (int) ($bnBookmarkStat['unchecked'] ?? 0),
    'unknown'    => (int) ($bnBookmarkStat['unknown'] ?? 0),
    'categories' => (int) ($bnBookmarkStat['categories'] ?? 0),
    'trash'      => (int) ($bnBookmarkStat['trash'] ?? 0),
    'today'      => (int) ($bnClickStat['today'] ?? 0),
    'week'       => (int) ($bnClickStat['week'] ?? 0),
];

$bnNeverClicked = db_fetch_all(db_query(
    'SELECT id, title, url, category_id, created_at, click_count'
    . ' FROM bookmarks WHERE deleted_at = 0 AND click_count = 0'
    . ' ORDER BY created_at DESC LIMIT 10'
));
$bnNeverClickedTotal = (int) ($bnBookmarkStat['never_clicked'] ?? 0);

$bnRecent = db_fetch_all(db_query(
    'SELECT id, title, url, status, created_at FROM bookmarks WHERE deleted_at = 0'
    . ' ORDER BY created_at DESC LIMIT 5'
));
$bnRecentBad = db_fetch_all(db_query(
    'SELECT id, title, url, status, last_checked FROM bookmarks WHERE deleted_at = 0 AND status = 0'
    . ' ORDER BY last_checked DESC LIMIT 5'
));

/** 一张统计卡片（整张都可点） */
function bn_stat_card(string $label, int $value, string $href, string $tone = ''): string
{
    $cls = 'stat-card' . ($tone !== '' ? ' tone-' . $tone : '');
    return '<a class="' . $cls . '" href="' . h($href) . '">'
        . '<span class="stat-value">' . $value . '</span>'
        . '<span class="stat-label">' . h($label) . '</span></a>';
}

admin_header('仪表盘', 'dashboard');
?>

<div class="page-head">
  <h1 class="page-title">仪表盘</h1>
  <div class="page-actions">
    <a class="btn primary" href="admin.php?c=bookmark_edit">＋ 添加书签</a>
    <button class="btn ghost" type="button" id="btnCheckAll">🔍 检测所有链接</button>
    <button class="btn ghost" type="button" id="btnFetchIcons">🖼️ 抓取缺失图标</button>
    <button class="btn ghost" type="button" id="btnBackupNow">💾 立即备份</button>
  </div>
</div>

<!-- ① 统计卡片 -->
<div class="stat-grid">
  <?= bn_stat_card('书签总数', $bnStat['total'], 'admin.php?c=bookmarks') ?>
  <?= bn_stat_card('分类数量', $bnStat['categories'], 'admin.php?c=categories') ?>
  <?= bn_stat_card('私有数量', $bnStat['private'], 'admin.php?c=bookmarks&private=1') ?>
  <?= bn_stat_card('异常链接', $bnStat['bad'], 'admin.php?c=bookmarks&status=0', $bnStat['bad'] > 0 ? 'bad' : '') ?>
  <?= bn_stat_card('从未检测', $bnStat['unchecked'], 'admin.php?c=bookmarks&status=-1') ?>
  <?= bn_stat_card('无法检测', $bnStat['unknown'], 'admin.php?c=bookmarks&status=-1', $bnStat['unknown'] > 0 ? 'warn' : '') ?>
  <?= bn_stat_card('回收站', $bnStat['trash'], 'admin.php?c=trash') ?>
  <?= bn_stat_card('今日点击', $bnStat['today'], 'admin.php?c=stats') ?>
  <?= bn_stat_card('最近 7 天点击', $bnStat['week'], 'admin.php?c=stats') ?>
</div>

<!-- ② 从未点击的书签（显眼位置 + 每条一个删除按钮） -->
<div class="panel">
  <div class="panel-head">
    <h2 class="panel-title">从未点击的书签<span class="panel-sub">共 <?= (int) $bnNeverClickedTotal ?> 条</span></h2>
    <?php if ($bnNeverClickedTotal > 0): ?>
      <a class="btn ghost sm" href="admin.php?c=bookmarks&clicks=0">查看全部</a>
    <?php endif; ?>
  </div>
  <?php if ($bnNeverClicked === []): ?>
    <div class="empty-inline">很好，每个书签都被人点过。</div>
  <?php else: ?>
    <ul class="simple-list">
      <?php foreach ($bnNeverClicked as $bnR): ?>
        <li>
          <span class="sl-title" title="<?= h((string) $bnR['title']) ?>"><?= h((string) $bnR['title']) ?></span>
          <span class="sl-meta"><?= h(bn_url_host((string) $bnR['url'])) ?></span>
          <span class="sl-meta"><?= h(bn_relative_time((int) $bnR['created_at'])) ?></span>
          <button class="btn tiny danger" type="button" data-act="quick-delete"
                  data-id="<?= (int) $bnR['id'] ?>" data-title="<?= h((string) $bnR['title']) ?>">删除</button>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>

<div class="two-col">
  <!-- ③ 最近添加 -->
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">最近添加</h2></div>
    <?php if ($bnRecent === []): ?>
      <div class="empty-inline">还没有书签</div>
    <?php else: ?>
      <ul class="simple-list">
        <?php foreach ($bnRecent as $bnR): ?>
          <li>
            <span class="dot dot-<?= bn_status_key((int) $bnR['status']) ?>"></span>
            <a class="sl-title" href="admin.php?c=bookmark_edit&amp;id=<?= (int) $bnR['id'] ?>" title="<?= h((string) $bnR['title']) ?>"><?= h((string) $bnR['title']) ?></a>
            <span class="sl-meta"><?= h(bn_relative_time((int) $bnR['created_at'])) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>

  <!-- ④ 最近异常 -->
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">最近检测出异常</h2></div>
    <?php if ($bnRecentBad === []): ?>
      <div class="empty-inline">暂时没有异常链接</div>
    <?php else: ?>
      <ul class="simple-list">
        <?php foreach ($bnRecentBad as $bnR): ?>
          <li>
            <span class="dot dot-bad"></span>
            <a class="sl-title" href="admin.php?c=bookmark_edit&amp;id=<?= (int) $bnR['id'] ?>" title="<?= h((string) $bnR['title']) ?>"><?= h((string) $bnR['title']) ?></a>
            <span class="sl-meta"><?= (int) $bnR['last_checked'] > 0 ? h(bn_relative_time((int) $bnR['last_checked'])) : '未检测' ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>

<?php
admin_footer();
