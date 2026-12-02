<?php
/**
 * controllers/home.php —— 前台主页
 *
 * 数据规则（需求 11.2 / 15.3 / 16）：
 *   - 游客只能看到 is_private = 0 AND deleted_at = 0 的书签；
 *   - 排序统一为 is_pinned DESC, click_count DESC, created_at DESC；
 *   - ?category=xx → 只渲染该分类一个区块；
 *   - ?tag=xx      → 不按分类分组，所有带该标签的书签合成一个区块，标题「标签：xxx（N）」；
 *   - ?q=xx        → 在当前筛选结果之上再做一次关键词过滤（标签/分类筛选依然生效）；
 *   - 分类和标签互斥（前端点一个会清掉另一个），关键词叠加在任何筛选之上。
 *
 * 页面结构：横幅搜索条 → 今日宜忌 + 今天吃什么两张卡 → 书签磁贴区 →（仅管理员）底部工具栏。
 * 磁贴全部由服务端直出，不依赖 JS 才可见（骨架屏已在 1.2.1 移除：
 * 它只会把首屏推迟到脚本执行之后，服务端渲染的页面并不需要它）。
 *
 * 懒惰检测 / 黄历补拉 / 保留期清理不在这里：它们由 index.php 在响应交付后调用
 * bn_after_render_tasks()，这样「游客命中 304」的请求也不会让维护任务饿死。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnIsAdmin = bn_is_logged_in();
$bnCurCat = isset($_GET['category']) ? bn_scalar_int($_GET['category'] ?? 0)  : 0;
$bnCurTag = isset($_GET['tag']) ? mb_trim(bn_scalar_string($_GET['tag'])) : '';
$bnCurQ = isset($_GET['q']) ? mb_trim(bn_scalar_string($_GET['q'])) : '';
if (mb_strlen($bnCurTag, 'UTF-8') > 30) {
    $bnCurTag = mb_substr($bnCurTag, 0, 30, 'UTF-8');
}
if (mb_strlen($bnCurQ, 'UTF-8') > 100) {
    $bnCurQ = mb_substr($bnCurQ, 0, 100, 'UTF-8');
}

// ---------------------------------------------------------------------------
// 取数据
// ---------------------------------------------------------------------------
$bnWhere = ['b.deleted_at = 0'];
$bnParams = [];
$bnLikeEscape = "ESCAPE '\\'";
if (!$bnIsAdmin) {
    $bnWhere[] = 'b.is_private = 0';
}
if ($bnCurCat > 0) {
    $bnWhere[] = 'b.category_id = ?';
    $bnParams[] = $bnCurCat;
}

// 标签筛选下沉到关联表，命中 idx_bookmark_tags_tag；不再把全部书签读进 PHP。
// 迁移未完成（表还不存在/为空）时退回逗号串精确匹配，保证功能不空白。
if ($bnCurTag !== '') {
    $bnHasTagRows = db_int('SELECT 1 FROM bookmark_tags LIMIT 1') === 1;
    if ($bnHasTagRows) {
        $bnWhere[] = 'b.id IN (SELECT bookmark_id FROM bookmark_tags WHERE tag = ?)';
        $bnParams[] = $bnCurTag;
    } else {
        $bnWhere[] = "(',' || REPLACE(b.tags, '，', ',') || ',') LIKE ? $bnLikeEscape";
        $bnParams[] = '%,' . bn_like_escape($bnCurTag) . ',%';
    }
}

// 关键词也在 SQL 里先缩范围；%、_、\ 按字面量匹配。
if ($bnCurQ !== '') {
    $bnLike = '%' . bn_like_escape($bnCurQ) . '%';
    $bnWhere[] = "(b.title LIKE ? $bnLikeEscape OR b.url LIKE ? $bnLikeEscape"
        . " OR b.description LIKE ? $bnLikeEscape OR b.tags LIKE ? $bnLikeEscape"
        . " OR c.name LIKE ? $bnLikeEscape)";
    array_push($bnParams, $bnLike, $bnLike, $bnLike, $bnLike, $bnLike);
}

// 只取磁贴渲染需要的列：游客不需要 note（最长 1000 字），一万条能省很多内存。
// 默认不 JOIN categories：分组用的是 bn_layout_data() 已经取回的 $bnKnownCat，
// 多选一个 category_name 只会让每行多一次 join 探测（那个列在首页从来没人读）。
// 唯一的例外是关键词搜索 —— 它要匹配分类名，这时才把 categories 接进来。
$bnCols = 'b.id, b.title, b.url, b.category_id, b.tags, b.description,'
    . ' b.is_private, b.is_pinned, b.status, b.last_checked,'
    . ' b.icon_url, b.icon_local, b.color';
if ($bnIsAdmin) {
    $bnCols .= ', b.note';
}
$bnJoin = $bnCurQ !== '' ? ' LEFT JOIN categories c ON c.id = b.category_id' : '';
$bnRows = db_fetch_all(db_query(
    'SELECT ' . $bnCols
    . ' FROM bookmarks b' . $bnJoin
    . ' WHERE ' . implode(' AND ', $bnWhere)
    . ' ORDER BY b.is_pinned DESC, b.click_count DESC, b.created_at DESC',
    $bnParams
));

$bnNav = bn_layout_data($bnIsAdmin);
$bnKnownCat = [];
foreach ($bnNav['categories'] as $bnC) {
    $bnKnownCat[$bnC['id']] = $bnC['name'];
}

// ---------------------------------------------------------------------------
// 分组
// ---------------------------------------------------------------------------
$bnGroups = [];
if ($bnRows !== []) {
    if ($bnCurTag !== '') {
        // 标签视图：不分组，合成一个区块
        $bnGroups[] = [
            'title' => '标签：' . $bnCurTag . '（' . count($bnRows) . '）',
            'cat'   => -1,
            'rows'  => $bnRows,
        ];
    } elseif ($bnCurCat > 0) {
        $bnGroups[] = [
            'title' => $bnKnownCat[$bnCurCat] ?? '未分类',
            'cat'   => $bnCurCat,
            'rows'  => $bnRows,
        ];
    } else {
        // 默认：按分类分组，未分类永远排最后，空分类不显示
        $bnBucket = [];
        foreach ($bnRows as $bnR) {
            $bnCid = (int) $bnR['category_id'];
            if (!isset($bnKnownCat[$bnCid])) {
                $bnCid = 0;
            }
            $bnBucket[$bnCid][] = $bnR;
        }
        foreach ($bnNav['categories'] as $bnC) {
            $bnId = $bnC['id'];
            if (!empty($bnBucket[$bnId])) {
                $bnGroups[] = ['title' => $bnC['name'], 'cat' => $bnId, 'rows' => $bnBucket[$bnId]];
            }
        }
        if (!empty($bnBucket[0])) {
            $bnGroups[] = ['title' => '未分类', 'cat' => 0, 'rows' => $bnBucket[0]];
        }
    }
}

$bnTotal = count($bnRows);
$bnEngines = bn_search_engines();
$bnFoods = bn_food_list();
$bnFood = $bnFoods === [] ? '' : $bnFoods[array_rand($bnFoods)];

// ---------------------------------------------------------------------------
// 输出
// ---------------------------------------------------------------------------
page_header($bnCurTag !== '' ? '标签：' . $bnCurTag : ($bnCurCat > 0 ? ($bnKnownCat[$bnCurCat] ?? '未分类') : ''));
?>
  <!-- 顶部一行：搜索 + 今日宜忌 + 今天吃什么，尽量少占下方磁贴的空间 -->
  <div class="top-grid">

  <!-- ① 搜索条 -->
  <div class="searchbar">
    <select id="engineSel" class="engine-sel" aria-label="搜索引擎">
      <?php foreach ($bnEngines as $bnI => $bnE): ?>
        <option value="<?= (int) $bnI ?>"><?= h($bnE['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <div class="search-field">
      <input type="text" id="searchInput" class="search-input" autocomplete="off"
             value="<?= h($bnCurQ) ?>"
             placeholder="输入关键词过滤书签，回车用搜索引擎搜索">
      <button type="button" class="search-clear" id="searchClear" aria-label="清空" hidden>×</button>
    </div>
    <div class="view-actions view-actions-pc">
      <div class="layout-switch" role="group" aria-label="布局切换">
        <button type="button" data-layout="grid" title="网格布局">▦</button>
        <button type="button" data-layout="compact" title="紧凑布局">≣</button>
      </div>
      <button class="icon-btn" type="button" data-act="theme" aria-label="切换主题" title="切换主题">☾</button>
    </div>
  </div>

  <!-- ② 今日宜忌 -->
    <?php $bnAlmanac = get_almanac(); ?>
    <section class="card almanac-card">
      <h2 class="card-title">今日宜忌</h2>
      <?php if (!$bnAlmanac['ok']): ?>
        <div class="almanac-fail">
          <div class="fail-main">今日宜忌获取失败</div>
          <div class="fail-sub">
            <?php
            if ($bnAlmanac['reason'] === 'no_key') {
                echo '还没有配置黄历 API Key，请在后台「系统设置 → 今日宜忌」里填写';
            } elseif ($bnAlmanac['reason'] === 'pending') {
                echo '数据加载中，稍后自动刷新';
            } else {
                echo '请检查 API Key 或稍后重试';
            }
            ?>
          </div>
        </div>
      <?php else: ?>
        <div class="almanac-date">
          <?php if ($bnAlmanac['lunar'] !== ''): ?><span class="lunar"><?= h($bnAlmanac['lunar']) ?></span><?php endif; ?>
          <?php if ($bnAlmanac['ganzhi'] !== ''): ?><span class="ganzhi"><?= h($bnAlmanac['ganzhi']) ?></span><?php endif; ?>
        </div>
        <div class="almanac-item">
          <span class="yi-tag">宜</span>
          <span class="yi-text" title="<?= h($bnAlmanac['yi']) ?>"><?= $bnAlmanac['yi'] !== '' ? h($bnAlmanac['yi']) : '—' ?></span>
        </div>
        <div class="almanac-item">
          <span class="ji-tag">忌</span>
          <span class="ji-text" title="<?= h($bnAlmanac['ji']) ?>"><?= $bnAlmanac['ji'] !== '' ? h($bnAlmanac['ji']) : '—' ?></span>
        </div>
        <?php if ($bnAlmanac['stale']): ?>
          <div class="almanac-stale">（<?= h(bn_almanac_stale_label($bnAlmanac['date'])) ?>）</div>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="card food-card">
      <h2 class="card-title">今天吃什么</h2>
      <?php if ($bnFood === ''): ?>
        <div class="food-empty">还没有菜品，去后台「系统设置 → 站点设置」里添加</div>
      <?php else: ?>
        <div class="food-name" id="foodName"><?= h($bnFood) ?></div>
        <button type="button" class="btn ghost sm" id="foodRefresh">换一个</button>
      <?php endif; ?>
    </section>
  </div>

  <!-- ③ 书签磁贴区 -->
  <div class="tiles-area" id="tilesArea">
    <?php if ($bnRows === []): ?>
      <!-- 空状态 -->
      <?php if ($bnCurQ !== ''): ?>
        <div class="empty-state">
          <div class="empty-main">没有找到与「<?= h($bnCurQ) ?>」匹配的书签</div>
          <div class="empty-sub">标题、网址、简介、标签、分类名都会被搜索；也可以按回车用搜索引擎搜</div>
          <a class="btn ghost" href="index.php">清空搜索</a>
        </div>
      <?php elseif ($bnCurTag !== ''): ?>
        <div class="empty-state">
          <div class="empty-main">「<?= h($bnCurTag) ?>」这个标签下还没有书签</div>
          <div class="empty-sub">换个标签看看，或者清空筛选条件</div>
          <a class="btn ghost" href="index.php">清空筛选</a>
        </div>
      <?php elseif ($bnCurCat > 0): ?>
        <div class="empty-state">
          <div class="empty-main">这个分类还没有书签</div>
          <div class="empty-sub">可以在书签管理里把书签移动到这个分类</div>
          <?php if ($bnIsAdmin): ?>
            <button type="button" class="btn primary" data-act="quick-add">添加书签</button>
          <?php endif; ?>
          <a class="btn ghost" href="index.php">返回全部</a>
        </div>
      <?php elseif (!$bnIsAdmin): ?>
        <div class="empty-state">
          <div class="empty-main">本站暂未公开书签，请联系管理员</div>
        </div>
      <?php else: ?>
        <div class="empty-state">
          <div class="empty-main">还没有书签，点底部工具栏添加</div>
          <div class="empty-sub">也可以先批量导入浏览器里的书签</div>
          <div class="empty-actions">
            <button type="button" class="btn primary" data-act="quick-add">添加书签</button>
            <a class="btn ghost" href="admin.php?c=import">导入书签</a>
          </div>
        </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="tiles-wrap" id="tilesWrap">
        <?php foreach ($bnGroups as $bnG): ?>
          <section class="tile-group" data-cat="<?= (int) $bnG['cat'] ?>">
            <h2 class="group-title" data-group-title="<?= h($bnG['title']) ?>">
              <?= h($bnG['title']) ?><span class="group-count"><?= count($bnG['rows']) ?></span>
            </h2>
            <div class="tiles">
              <?php foreach ($bnG['rows'] as $bnB): ?>
                <?= bn_render_tile($bnB, $bnIsAdmin) ?>
              <?php endforeach; ?>
            </div>
          </section>
        <?php endforeach; ?>
      </div>

      <!-- 搜索无结果时由 script.js 显示 -->
      <div class="empty-state" id="noResult" hidden>
        <div class="empty-main" id="noResultText"></div>
        <div class="empty-sub">站内没找到匹配的书签，可以按回车用搜索引擎搜索</div>
      </div>
    <?php endif; ?>
  </div>
<?php
page_footer();
