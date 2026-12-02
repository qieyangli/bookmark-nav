<?php
/**
 * api_actions/run_check.php —— 分批检测链接可用性
 *
 * 参数：
 *   since    本轮检测的起点时间戳（第一次传 0 或不传，服务端会现取当前时间并回传）
 *   limit    每次最多检测几条（默认 20，服务端夹到 1~30）
 *   budget   本次请求最多花多少秒（默认 12，夹到 5~25）
 *   ids[]    可选：只检测这些书签（后台「批量检测」用；不传 = 全库）
 *   interval 兼容旧调用：没给 since 时，用它算出一个起点（秒）
 *
 * 返回：{total, checked, ok, bad, unknown, failed, remaining, since, elapsed, budgeted, items[]}
 *   items 是这一批每条的结果 [{ok,id,status,http_code,msg}]，前端据此就地更新圆点，
 *   不必为每条书签发一次请求（那正是 1.2.0 之前的做法：勾 100 条 = 100 次请求）。
 *
 * 为什么用 since 而不是「固定 60 秒窗口」：
 *   固定窗口会让「刚点过之后的一分钟内再点」变成什么都不做，可按钮明明写着
 *   「检测所有链接」。用本轮起点就没有这个歧义：第一次请求 since = 现在，
 *   于是全部书签都算「本轮还没测过」；测完的最后检测时间 ≥ since，下一轮自然
 *   被排除，remaining 单调递减到 0。
 *
 * 为什么不能一次全测完：
 *   共享主机一般 30 秒就杀进程，单条链接最坏要 20 秒以上（HEAD 超时 + 跳转 +
 *   405/501 时的 GET 重试）。所以按时间预算分批，前端循环调用。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

// 尽力多争取一点执行时间；主机把 set_time_limit 禁用了也不会报错
@set_time_limit(0);

$limit = api_int('limit', 20);
$limit = max(1, min(30, $limit));

$budget = api_float('budget', 12);
$budget = max(5.0, min(25.0, $budget));

// 本轮起点：第一次调用由服务端取，之后由前端把上一轮回传的值送回来。
// 只要没拿到有效令牌（老版前端、外部脚本、脏值），一律从「现在」重新开一轮 ——
// 这样绝不会出现「点了按钮却无事可做」的情况。
$since = api_int('since', 0);
if ($since <= 0 || $since > time()) {
    $since = time();
}

// 可选：只检测指定的一批书签（后台勾选后调用）
$onlyIds = api_ids('ids');

$started = microtime(true);

// 选候选：条件与「还剩多少」必须完全一致，否则 remaining 会永远减不到 0
$where = 'deleted_at = 0 AND url <> ? AND last_checked < ?';
$params = ['', $since];
if ($onlyIds !== []) {
    $where .= ' AND id IN (' . db_placeholders(count($onlyIds)) . ')';
    $params = array_merge($params, $onlyIds);
}

$rows = db_fetch_all(db_query(
    'SELECT id FROM bookmarks WHERE ' . $where
    . ' ORDER BY last_checked ASC, id ASC LIMIT ' . $limit,
    $params
));

$ids = [];
foreach ($rows as $r) {
    $ids[] = (int) $r['id'];
}

$sum = bn_check_ids($ids, $started + $budget);

$remaining = db_int('SELECT COUNT(*) FROM bookmarks WHERE ' . $where, $params);

// total 只用于展示「本轮共多少条」，口径与上面一致
$totalWhere = 'deleted_at = 0 AND url <> ?';
$totalParams = [''];
if ($onlyIds !== []) {
    $totalWhere .= ' AND id IN (' . db_placeholders(count($onlyIds)) . ')';
    $totalParams = array_merge($totalParams, $onlyIds);
}
$total = db_int('SELECT COUNT(*) FROM bookmarks WHERE ' . $totalWhere, $totalParams);

bn_json_ok([
    'total'     => (int) $total,
    'checked'   => (int) $sum['checked'],
    'ok'        => (int) $sum['ok'],
    'bad'       => (int) $sum['bad'],
    'unknown'   => (int) $sum['unknown'],
    'failed'    => (int) $sum['failed'],
    'remaining' => max(0, $remaining),
    'since'     => $since,
    'elapsed'   => round(microtime(true) - $started, 2),
    'budgeted'  => $sum['checked'] < count($ids),
    'items'     => $sum['items'],
], '检测完成');
