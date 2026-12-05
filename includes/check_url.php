<?php
/**
 * includes/check_url.php —— 链接可用性检测
 *
 * 检测顺序（需求第十八章）：
 *   1) 先发 HEAD（单条超时 4 秒，最多 3 跳）；
 *   2) 如果状态码是 405 / 501（不少站点明确拒绝 HEAD），改用 GET + Range 重试一次；
 *   3) 拿不到状态码 → 结论是「无法检测」，状态记为 -1，
 *      **绝不把「检测不了」误标成「链接异常」**，避免整站链接被误判成红的。
 *
 * 网络层（curl / 流封装 / 逐跳 SSRF 校验）统一在 includes/http.php：
 * 本文件只关心「拿到的状态码意味着什么」，不再重复一遍跳转与安全校验。
 *
 * 判定规则：
 *   200–399 → 正常（status = 1）
 *   400 及以上 → 异常（status = 0），其中 403 / 429 / 503 额外备注「可能反爬」
 *   拿不到状态码 → 无法检测（status = -1）
 *
 * 注意：检测过程不写操作日志（需求 20.11 明确要求不记录链接检测）。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_CHECK_URL_LOADED')) {
    return;
}
define('BN_CHECK_URL_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/http.php';

/** 按 HTTP 状态码给出统一结论 */
function bn_judge_http_code(int $code): array
{
    if ($code <= 0) {
        return ['status' => -1, 'http_code' => 0, 'msg' => '无法检测'];
    }
    if ($code >= 200 && $code <= 399) {
        return ['status' => 1, 'http_code' => $code, 'msg' => '正常'];
    }
    // 403 / 429 / 503 多半是对方在防爬，单独标注，方便人工判断要不要删
    if (in_array($code, [403, 429, 503], true)) {
        return ['status' => 0, 'http_code' => $code, 'msg' => '异常（可能反爬）'];
    }
    return ['status' => 0, 'http_code' => $code, 'msg' => '异常'];
}

/**
 * 取一个 URL 的最终状态码（跳转由 bn_http_request() 逐跳跟随并逐跳校验）。
 * 失败返回 0。
 */
function bn_url_http_code(string $url, bool $head = true): int
{
    $r = bn_http_request($url, [
        'method'   => $head ? 'HEAD' : 'GET',
        'timeout'  => 4,
        'wantBody' => false,
    ]);
    return (int) $r['code'];
}

/**
 * 检测一个 URL 是否可访问。
 *
 * @return array{status: int, http_code: int, msg: string}
 *         status：1 正常 / 0 异常 / -1 无法检测
 */
function check_url(string $url): array
{
    $url = mb_trim($url);
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return ['status' => -1, 'http_code' => 0, 'msg' => '无法检测'];
    }
    // 内网 / 本机地址不做检测（防 SSRF），结论仍然是「无法检测」而不是「异常」
    if (!bn_url_is_safe($url)) {
        return ['status' => -1, 'http_code' => 0, 'msg' => '无法检测'];
    }

    $code = bn_url_http_code($url, true);
    // 只有对方明确拒绝 HEAD 时才改用 GET。超时/连不上再试一次 GET，
    // 等于把超时翻倍，懒惰检测会被严重拖慢。
    if ($code === 405 || $code === 501) {
        $alt = bn_url_http_code($url, false);
        if ($alt > 0) {
            $code = $alt;
        }
    }

    if ($code <= 0) {
        return ['status' => -1, 'http_code' => 0, 'msg' => '无法检测'];
    }
    return bn_judge_http_code($code);
}

/**
 * 检测一条书签并写回数据库（status + last_checked）。
 *
 * @return array{ok: bool, id: int, status: int, http_code: int, msg: string}
 */
function bn_check_bookmark(int $id): array
{
    $bm = db_row('SELECT id, url FROM bookmarks WHERE id = ? AND deleted_at = 0', [$id]);
    if ($bm === null) {
        return ['ok' => false, 'id' => $id, 'status' => -1, 'http_code' => 0, 'msg' => '书签不存在'];
    }
    $r = check_url((string) $bm['url']);
    db_exec(
        'UPDATE bookmarks SET status = ?, last_checked = ? WHERE id = ?',
        [$r['status'], time(), $id]
    );
    return [
        'ok'        => true,
        'id'        => $id,
        'status'    => $r['status'],
        'http_code' => $r['http_code'],
        'msg'       => $r['msg'],
    ];
}

/**
 * 批量检测（跳过不存在的 id，最后用 failed 计数反映出来）
 *
 * @param float|null $deadline microtime(true) 形式的截止时间。到了就停手，
 *                             剩下的留到下一轮 —— 共享主机一般 30 秒就杀进程，
 *                             不设预算的话链接一多必然 500。
 */
function bn_check_ids(array $ids, ?float $deadline = null, ?callable $tick = null): array
{
    $clean = array_values(array_filter(array_map('intval', $ids), static fn(int $v): bool => $v > 0));
    $summary = ['checked' => 0, 'ok' => 0, 'bad' => 0, 'unknown' => 0, 'failed' => 0, 'items' => []];

    // 进度文件：每检测一条前追加「时间 + id + URL」，每批开始时清空。
    // 进程被 FastCGI 杀掉时，这里最后一行就是卡住的那条链接。
    $progress = BN_DATA_DIR . '/check-progress.log';
    @file_put_contents($progress, '');

    foreach ($clean as $id) {
        if ($deadline !== null && microtime(true) >= $deadline) {
            break;
        }
        $row = db_fetch_one(db_query('SELECT url FROM bookmarks WHERE id = ?', [$id]));
        $url = (string) ($row['url'] ?? '');
        @file_put_contents($progress, date('H:i:s') . "\t" . $id . "\t" . $url . "\n", FILE_APPEND | LOCK_EX);

        $t0 = microtime(true);
        $r = bn_check_bookmark($id);
        $cost = microtime(true) - $t0;
        if ($cost >= 3.0) {
            bn_log_error('检测', '慢链接 id=' . $id . ' 用时 ' . round($cost, 1) . ' 秒：' . $url);
        }

        $summary['items'][] = $r;
        if (!$r['ok']) {
            $summary['failed']++;
        } else {
            $summary['checked']++;
            if ($r['status'] === 1) {
                $summary['ok']++;
            } elseif ($r['status'] === 0) {
                $summary['bad']++;
            } else {
                $summary['unknown']++;
            }
        }
        // 每检测完一条就回调一次：cron 用它 flush 一个字节，
        // 避免 FastCGI 在「长时间没有任何输出」时把请求杀掉。
        if ($tick !== null) {
            $tick();
        }
    }
    @file_put_contents($progress, "DONE\t" . $summary['checked'] . "\n", FILE_APPEND | LOCK_EX);
    return $summary;
}

/**
 * 检测全部书签（后台「立即检测所有链接」和 cron.php 用；$limit > 0 时只检测最旧的一批）。
 *
 * @param float|null    $deadline 传给 bn_check_ids() 的时间预算（cron 用）
 * @param callable|null $tick     每检测完一条后的回调（cron 用来 flush 心跳）
 */
function bn_check_all(int $limit = 0, ?float $deadline = null, ?callable $tick = null): array
{
    $sql = 'SELECT id FROM bookmarks WHERE deleted_at = 0 AND url <> \'\' ORDER BY last_checked ASC, id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . max(1, min(2000, $limit));
    }
    $rows = db_fetch_all(db_query($sql));
    $ids = [];
    foreach ($rows as $r) {
        $ids[] = (int) $r['id'];
    }
    return bn_check_ids($ids, $deadline, $tick);
}
