<?php
/**
 * controllers/click.php —— 点击计数与跳转（?c=go&id=xx）
 *
 * 需求第十七章。这个页面「绝不能白屏或吐数据库错误」，所以所有异常分支统一回主页：
 *   - id 不是纯数字（含 ?id[]=1 这种数组、负数、空值）→ 跳主页；
 *   - id 是数字但书签不存在、或 deleted_at > 0（已进回收站）→ 跳主页；
 *   - 书签存在但是私有、且当前没登录 → 跳主页（不允许通过 URL 参数越权访问私有书签）；
 *   - 书签的 url 不是 http/https → 跳主页（防止历史脏数据或导入的 javascript: 造成跳转注入）。
 * 只有全部通过，且 User-Agent 是真实浏览器，才：点击数 +1、更新 last_visited、写一条 click_log，
 * 然后 302 到原始地址。非浏览器 UA（爬虫/脚本/监控/UA 缺失）只跳转，不计数。
 *
 * 按需求 20.11，点击跳转**不写操作日志**（只在 click_log 里留痕），
 * 因为高频写入会把 logs 表撑爆。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnRawId = $_GET['id'] ?? '';
if (!is_scalar($bnRawId) || !ctype_digit((string) $bnRawId)) {
    bn_redirect('index.php');
}
$bnId = (int) $bnRawId;
if ($bnId <= 0) {
    bn_redirect('index.php');
}

$bnBm = db_row('SELECT id, url, is_private, deleted_at FROM bookmarks WHERE id = ?', [$bnId]);
if ($bnBm === null) {
    bn_redirect('index.php');
}
if ((int) $bnBm['deleted_at'] > 0) {
    bn_redirect('index.php');
}
if ((int) $bnBm['is_private'] === 1 && !bn_is_logged_in()) {
    bn_redirect('index.php');
}

$bnUrl = trim((string) $bnBm['url']);
if ($bnUrl === '' || !preg_match('#^https?://#i', $bnUrl)) {
    bn_redirect('index.php');
}

$bnNow = time();

// 点击统计口径：只有真实浏览器 UA 才计数。
// 爬虫、脚本、监控探针、社交预览、AI 抓取，以及 UA 缺失/格式异常 —— 一律不计 click_count，
// 也不写 click_log；跳转本身照常执行（上面所有权限与有效性校验已经跑完）。
$bnUa = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
    ? (string) $_SERVER['HTTP_USER_AGENT']
    : '';
if (!bn_ua_is_browser($bnUa)) {
    bn_redirect($bnUrl, 302);
}

// 点击数立刻写库：首页排序（is_pinned DESC, click_count DESC）要用它，而且只有一条语句，
// 不需要包事务 —— 单条 UPDATE 本身就是原子的。
// 用 db_exec_retry：并发点击/备份/维护撞上 SQLite 写锁时退避重试，避免计数被静默丢弃。
$bnTouched = db_exec_retry(
    'UPDATE bookmarks SET click_count = click_count + 1, last_visited = ? WHERE id = ?',
    [$bnNow, $bnId],
    3,
    800
);
// 点击流水进缓冲文件，攒批再落 click_log（见 includes/log.php）。
// 原来这里是 BEGIN + UPDATE + INSERT + COMMIT，一次点击一个事务；现在写库只剩一条 UPDATE。
// 只有 UPDATE 真的改到了行才记流水：万一这条书签在 SELECT 之后被删了，别往趋势图里塞幽灵点击
if ($bnTouched > 0) {
    bn_click_record($bnId, $bnNow);
}

// 302 跳转到原始地址（bn_redirect 会去掉换行，防止响应头注入）
bn_redirect($bnUrl, 302);
