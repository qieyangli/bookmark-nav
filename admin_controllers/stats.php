<?php
/**
 * admin_controllers/stats.php —— 后台「使用统计」
 *
 * 内容（需求 20.10）：
 *   1) 最常点击 Top 20（表格）
 *   2) 从来没点过的书签（表格，可多选批量删 → 进回收站）
 *   3) 最近 7 / 30 天点击趋势（纯 SVG 手绘折线图，没有引入任何图表库）
 *   4) 各分类数量分布（纯 CSS 横向条形图）
 *   5) 链接状态分布（三个数字卡）
 *
 * 统计结果缓存 1 小时，存在 settings.stats_cache；点「刷新统计」可以强制重算。
 * 折线图的点是 PHP 算好后直接写进 <svg> 的，前端不需要任何 JS 绘图。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnRange = (isset($_GET['range']) && bn_scalar_int($_GET['range'] ?? 0) === 7) ? 7 : 30;
$bnForce = isset($_GET['refresh']) && bn_scalar_string($_GET['refresh']) === '1';

// ---------------------------------------------------------------------------
// 汇总（带 1 小时缓存）
// ---------------------------------------------------------------------------
function bn_stats_collect(int $range): array
{
    // 先把点击缓冲落库，否则趋势图会少掉「最近这几分钟」的点击
    bn_click_spool_flush();

    $today = strtotime('today');

    $days = [];
    $counts = [];
    for ($i = $range - 1; $i >= 0; $i--) {
        $days[] = date('Y-m-d', $today - $i * 86400);
        $counts[] = 0;
    }
    // 用站点的时区偏移把 Unix 时间戳换算成本地日期。
    // 早先是写死 '+8 hours'，一旦 BN_TIMEZONE 改了统计就会错位；这里按配置实时算（支持半小时时区）。
    $offsetMinutes = intdiv(
        (new DateTimeImmutable('now', new DateTimeZone(BN_TIMEZONE)))->getOffset(),
        60
    );
    $offsetModifier = ($offsetMinutes >= 0 ? '+' : '-') . abs($offsetMinutes) . ' minutes';
    $rows = db_fetch_all(db_query(
        "SELECT date(clicked_at, 'unixepoch', '" . $offsetModifier . "') AS d, COUNT(*) AS c"
        . ' FROM click_log WHERE clicked_at >= ? GROUP BY d',
        [$today - ($range - 1) * 86400]
    ));
    $index = array_flip($days);
    foreach ($rows as $r) {
        $d = (string) ($r['d'] ?? '');
        if (isset($index[$d])) {
            $counts[$index[$d]] = (int) $r['c'];
        }
    }

    $top = db_fetch_all(db_query(
        'SELECT id, title, url, click_count, last_visited FROM bookmarks'
        . ' WHERE deleted_at = 0 AND click_count > 0'
        . ' ORDER BY click_count DESC, id ASC LIMIT 20'
    ));
    $neverClicked = db_fetch_all(db_query(
        'SELECT id, title, url, category_id, created_at FROM bookmarks'
        . ' WHERE deleted_at = 0 AND click_count = 0 ORDER BY created_at DESC LIMIT 200'
    ));

    $catRows = db_fetch_all(db_query(
        'SELECT c.id, c.name, COUNT(b.id) AS cnt'
        . ' FROM categories c LEFT JOIN bookmarks b ON b.category_id = c.id AND b.deleted_at = 0'
        . ' GROUP BY c.id, c.name ORDER BY c.sort_order ASC, c.id ASC'
    ));
    $cats = [];
    foreach ($catRows as $r) {
        $cats[] = ['name' => (string) $r['name'], 'count' => (int) $r['cnt']];
    }
    // 状态分布、从未点击、未分类三项合并成一条聚合（原来要扫 3+1+1 遍）。
    $bookmarkStat = db_row(
        'SELECT'
        . ' SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS ok,'
        . ' SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS bad,'
        . ' SUM(CASE WHEN status = -1 THEN 1 ELSE 0 END) AS unknown,'
        . ' SUM(CASE WHEN click_count = 0 THEN 1 ELSE 0 END) AS never_clicked,'
        . ' SUM(CASE WHEN category_id = 0 OR category_id NOT IN (SELECT id FROM categories)'
        . ' THEN 1 ELSE 0 END) AS uncategorized'
        . ' FROM bookmarks WHERE deleted_at = 0'
    ) ?? [];
    $status = [
        'ok'      => (int) ($bookmarkStat['ok'] ?? 0),
        'bad'     => (int) ($bookmarkStat['bad'] ?? 0),
        'unknown' => (int) ($bookmarkStat['unknown'] ?? 0),
    ];
    $uncat = (int) ($bookmarkStat['uncategorized'] ?? 0);
    if ($uncat > 0) {
        $cats[] = ['name' => '未分类', 'count' => $uncat];
    }

    return [
        'days'         => $days,
        'counts'       => $counts,
        'top'          => $top,
        'neverClicked' => $neverClicked,
        'neverTotal'   => (int) ($bookmarkStat['never_clicked'] ?? 0),
        'cats'         => $cats,
        'status'       => $status,
    ];
}

$bnCacheRaw = setting('stats_cache');
// json_validate()（8.3+）先把坏掉的缓存挡在外面，免得 json_decode 之后再判断类型
$bnCache = ($bnCacheRaw !== '' && json_validate($bnCacheRaw)) ? json_decode($bnCacheRaw, true) : null;
$bnCacheTime = 0;
$bnData = null;

if (!$bnForce && is_array($bnCache) && isset($bnCache['at'], $bnCache['data'][$bnRange])
    && is_array($bnCache['data'][$bnRange]) && is_array($bnCache['data'][$bnRange]['cats'] ?? null)) {
    $bnAge = time() - (int) $bnCache['at'];
    if ($bnAge < 3600) {
        $bnData = $bnCache['data'][$bnRange];
        $bnCacheTime = (int) $bnCache['at'];
    }
}

if ($bnData === null) {
    $bnData = bn_stats_collect($bnRange);
    $bnStore = is_array($bnCache) && isset($bnCache['data']) && is_array($bnCache['data']) ? $bnCache['data'] : [];
    $bnStore[$bnRange] = $bnData;
    set_setting('stats_cache', (string) json_encode(
        ['at' => time(), 'data' => $bnStore],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ));
    $bnCacheTime = time();
}

// ---------------------------------------------------------------------------
// 「从来没点过」批量删除（走服务端表单，进回收站而不是物理删除）
// ---------------------------------------------------------------------------
$bnOkMsg = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && bn_scalar_string($_POST['action'] ?? '') === 'delete_never') {
    if (!bn_verify_csrf()) {
        $bnOkMsg = '';
        $bnErrMsg = '页面已过期，请刷新后重试。';
    } else {
        $bnIds = bn_int_ids($_POST['ids'] ?? []);
        if ($bnIds === []) {
            $bnErrMsg = '请先勾选要删除的书签。';
        } else {
            db_query(
                'UPDATE bookmarks SET deleted_at = ? WHERE deleted_at = 0 AND click_count = 0 AND id IN (' . db_placeholders(count($bnIds)) . ')',
                array_merge([time()], $bnIds)
            );
            bn_forget_tag_counts();
            set_setting('stats_cache', '');
            bn_log_action('batch', 'bookmark', 0, '统计页批量删除（从未点击）' . count($bnIds) . ' 条');
            $bnOkMsg = '已把 ' . count($bnIds) . ' 条从未点击的书签移入回收站。';
        }
    }
    if ($bnOkMsg !== '') {
        bn_redirect('admin.php?c=stats&range=' . $bnRange . '&ok=' . urlencode($bnOkMsg));
    }
}
if (isset($_GET['ok']) && is_string($_GET['ok']) && $_GET['ok'] !== '') {
    $bnOkMsg = bn_str_limit(bn_scalar_string($_GET['ok']), 200);
}
$bnErrMsg = $bnErrMsg ?? (isset($_GET['msg']) && is_string($_GET['msg']) ? bn_str_limit(bn_scalar_string($_GET['msg']), 200) : '');

/**
 * 纯 SVG 折线图（不引入任何图表库）。
 * 网格 3 条横线 + 一条面积填充 + 一条折线 + 首/中/尾三个横轴标签。
 */
function bn_stats_line_svg(array $days, array $counts): string
{
    $n = count($days);
    if ($n === 0) {
        return '';
    }
    $w = 720.0;
    $h = 200.0;
    $padL = 42.0;
    $padR = 14.0;
    $padT = 16.0;
    $padB = 28.0;
    $innerW = $w - $padL - $padR;
    $innerH = $h - $padT - $padB;

    $max = 0;
    foreach ($counts as $c) {
        if ($c > $max) {
            $max = $c;
        }
    }
    if ($max <= 0) {
        $max = 1;
    }

    $pts = [];
    foreach ($counts as $i => $c) {
        $x = $n === 1 ? $padL + $innerW / 2 : $padL + $innerW * $i / ($n - 1);
        $y = $padT + $innerH - $innerH * $c / $max;
        $pts[] = round($x, 1) . ',' . round($y, 1);
    }
    $poly = implode(' ', $pts);
    $area = round($padL, 1) . ',' . round($padT + $innerH, 1) . ' ' . $poly . ' '
        . round($padL + $innerW, 1) . ',' . round($padT + $innerH, 1);

    $svg = '<svg class="line-chart" viewBox="0 0 ' . (int) $w . ' ' . (int) $h . '" role="img" aria-label="点击趋势折线图">';
    for ($g = 0; $g <= 2; $g++) {
        $y = $padT + $innerH * $g / 2;
        $val = (int) round($max * (1 - $g / 2));
        $svg .= '<line class="chart-grid" x1="' . round($padL, 1) . '" y1="' . round($y, 1) . '"'
            . ' x2="' . round($padL + $innerW, 1) . '" y2="' . round($y, 1) . '"/>';
        $svg .= '<text class="chart-axis" x="' . round($padL - 8, 1) . '" y="' . round($y + 4, 1) . '" text-anchor="end">' . $val . '</text>';
    }
    $svg .= '<polygon class="chart-area" points="' . $area . '"/>';
    $svg .= '<polyline class="chart-line" points="' . $poly . '"/>';
    foreach ([0, intdiv($n - 1, 2), $n - 1] as $idx) {
        if (!isset($days[$idx])) {
            continue;
        }
        $x = $n === 1 ? $padL + $innerW / 2 : $padL + $innerW * $idx / ($n - 1);
        $svg .= '<text class="chart-axis" x="' . round($x, 1) . '" y="' . round($h - 8, 1) . '" text-anchor="middle">'
            . h(substr((string) $days[$idx], 5)) . '</text>';
    }
    $svg .= '</svg>';
    return $svg;
}

$bnCatMax = 1;
foreach ($bnData['cats'] as $bnC) {
    if ($bnC['count'] > $bnCatMax) {
        $bnCatMax = $bnC['count'];
    }
}
$bnStatusTotal = $bnData['status']['ok'] + $bnData['status']['bad'] + $bnData['status']['unknown'];
$bnTrendTotal = array_sum($bnData['counts']);

admin_header('使用统计', 'stats');
?>

<div class="page-head">
  <h1 class="page-title">使用统计</h1>
  <div class="page-actions">
    <a class="btn ghost<?= $bnRange === 7 ? ' active' : '' ?>" href="admin.php?c=stats&amp;range=7">最近 7 天</a>
    <a class="btn ghost<?= $bnRange === 30 ? ' active' : '' ?>" href="admin.php?c=stats&amp;range=30">最近 30 天</a>
    <a class="btn ghost" href="admin.php?c=stats&amp;range=<?= $bnRange ?>&amp;refresh=1">刷新统计</a>
  </div>
</div>

<?php if ($bnErrMsg !== ''): ?><div class="notice error"><?= h($bnErrMsg) ?></div><?php endif; ?>
<?php if ($bnOkMsg !== ''): ?><div class="notice ok"><?= h($bnOkMsg) ?></div><?php endif; ?>

<div class="info-line">统计结果缓存 1 小时（缓存于 <?= h(bn_relative_time($bnCacheTime)) ?>），点「刷新统计」可以立即重算。</div>

<!-- ① 点击趋势 -->
<div class="panel">
  <div class="panel-head">
    <h2 class="panel-title">最近 <?= $bnRange ?> 天点击趋势<span class="panel-sub">合计 <?= (int) $bnTrendTotal ?> 次</span></h2>
  </div>
  <?= bn_stats_line_svg($bnData['days'], $bnData['counts']) ?>
</div>

<!-- ② 链接状态分布 + ③ 分类分布 -->
<div class="two-col">
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">链接状态分布<span class="panel-sub">共 <?= (int) $bnStatusTotal ?> 条</span></h2></div>
    <div class="status-cards">
      <a class="status-card" href="admin.php?c=bookmarks&amp;status=1">
        <span class="sc-value dot-ok-text"><?= (int) $bnData['status']['ok'] ?></span>
        <span class="sc-label">正常</span>
      </a>
      <a class="status-card" href="admin.php?c=bookmarks&amp;status=0">
        <span class="sc-value dot-bad-text"><?= (int) $bnData['status']['bad'] ?></span>
        <span class="sc-label">异常</span>
      </a>
      <a class="status-card" href="admin.php?c=bookmarks&amp;status=-1">
        <span class="sc-value dot-unknown-text"><?= (int) $bnData['status']['unknown'] ?></span>
        <span class="sc-label">从未检测</span>
      </a>
    </div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">各分类数量分布</h2></div>
    <?php if ($bnData['cats'] === []): ?>
      <div class="empty-inline">还没有分类</div>
    <?php else: ?>
      <div class="bar-chart">
        <?php foreach ($bnData['cats'] as $bnC): ?>
          <div class="bar-row">
            <span class="bar-name" title="<?= h($bnC['name']) ?>"><?= h($bnC['name']) ?></span>
            <span class="bar-track"><span class="bar-fill" style="width: <?= (int) round($bnC['count'] * 100 / $bnCatMax) ?>%"></span></span>
            <span class="bar-value"><?= (int) $bnC['count'] ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- ④ 最常点击 Top 20 -->
<div class="panel">
  <div class="panel-head"><h2 class="panel-title">最常点击 Top 20</h2></div>
  <?php if ($bnData['top'] === []): ?>
    <div class="empty-inline">还没有任何点击记录</div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th class="col-num">#</th><th>标题</th><th>域名</th><th class="col-num">点击次数</th><th>最后访问</th></tr></thead>
        <tbody>
          <?php foreach ($bnData['top'] as $bnI => $bnR): ?>
            <tr>
              <td class="col-num"><?= $bnI + 1 ?></td>
              <td class="col-title"><a href="admin.php?c=bookmark_edit&amp;id=<?= (int) $bnR['id'] ?>"><?= h((string) $bnR['title']) ?></a></td>
              <td class="col-domain"><?= h(bn_url_host((string) $bnR['url'])) ?></td>
              <td class="col-num"><?= (int) $bnR['click_count'] ?></td>
              <td><?= (int) $bnR['last_visited'] > 0 ? h(bn_relative_time((int) $bnR['last_visited'])) : '<span class="muted">—</span>' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- ⑤ 从来没点过的书签（可多选批量删） -->
<form class="panel" method="post" action="admin.php?c=stats&amp;range=<?= $bnRange ?>">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="action" value="delete_never">
  <div class="panel-head">
    <h2 class="panel-title">从来没点过的书签<span class="panel-sub">共 <?= (int) $bnData['neverTotal'] ?> 条</span></h2>
    <div class="panel-actions">
      <button type="button" class="btn ghost sm" data-select="all">全选</button>
      <button type="button" class="btn ghost sm" data-select="none">取消</button>
      <button type="submit" class="btn tiny danger">删除选中（移入回收站）</button>
    </div>
  </div>
  <?php if ($bnData['neverClicked'] === []): ?>
    <div class="empty-inline">很好，每个书签都被人点过。</div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="data-table" id="statsNeverTable">
        <thead><tr><th class="col-check"><input type="checkbox" id="checkAll" aria-label="全选"></th><th>标题</th><th>域名</th><th>创建时间</th></tr></thead>
        <tbody>
          <?php foreach ($bnData['neverClicked'] as $bnR): ?>
            <tr data-id="<?= (int) $bnR['id'] ?>">
              <td class="col-check"><input type="checkbox" class="row-check" name="ids[]" value="<?= (int) $bnR['id'] ?>" aria-label="选择此条"></td>
              <td class="col-title"><a href="admin.php?c=bookmark_edit&amp;id=<?= (int) $bnR['id'] ?>"><?= h((string) $bnR['title']) ?></a></td>
              <td class="col-domain"><?= h(bn_url_host((string) $bnR['url'])) ?></td>
              <td><span title="<?= h(bn_date((int) $bnR['created_at'])) ?>"><?= h(bn_relative_time((int) $bnR['created_at'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ((int) $bnData['neverTotal'] > count($bnData['neverClicked'])): ?>
      <div class="info-line">只列出了最近创建的最多 200 条，共 <?= (int) $bnData['neverTotal'] ?> 条从未点击。</div>
    <?php endif; ?>
  <?php endif; ?>
</form>

<?php
admin_footer();
