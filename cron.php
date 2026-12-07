<?php
/**
 * cron.php —— 外部定时器入口（Byethost 免费套餐没有 cron，用 cron-job.org 之类的外部服务来打）
 *
 * 用法：https://你的域名/cron.php?key=密钥
 *   密钥在后台「系统设置 → 安全设置」里查看/重新生成，存在 settings.cron_key。
 *
 * 安全：密钥不对、没填、或者数据库连不上 —— 一律直接返回 403，**不输出任何内容**。
 *       这是需求 18 方案 B 与第二十一章的硬性要求，避免这个入口变成探测工具。
 *
 * 执行内容：
 *   1) 清理过期的回收站书签（trash_retention_days）
 *   2) 清理过期的点击日志（click_log_retention_days）
 *   3) 批量检测链接（条数后台可配，20 秒硬预算，避免超时）
 *   4) 自动备份数据库（并按 backup_keep_count 修剪旧备份）
 */

// 版本守卫必须排在最前：低于 8.4 时后续文件连「解析」都过不了
require_once __DIR__ . '/includes/phpcheck.php';

define('BN_APP', true);

require_once __DIR__ . '/includes/bootstrap.php';

// ---------------------------------------------------------------------------
// 密钥校验：任何一步不通过都 403 且无输出
// ---------------------------------------------------------------------------
try {
    BN_DB::inst()->connect();
} catch (Throwable $e) {
    http_response_code(403);
    exit;
}

if (!bn_is_installed()) {
    http_response_code(403);
    exit;
}

$bnKey = isset($_GET['key']) && is_string($_GET['key']) ? (string) $_GET['key'] : '';
$bnStored = (string) setting('cron_key');

if ($bnKey === '' || $bnStored === '' || !hash_equals($bnStored, $bnKey)) {
    http_response_code(403);
    exit;
}

// ---------------------------------------------------------------------------
// 正式开始
//
// 执行顺序与输出顺序是刻意分开的：
//   - **执行**顺序把备份放最前。链接检测是最不可控的一步（每条最长 20 秒），
//     排在它后面的任务可能永远等不到执行 —— 备份不能赌这个。
//   - **输出**顺序保持原样（回收站清理 / 点击日志清理 / 链接检测 / 数据库备份 / 耗时），
//     外部定时器与运维脚本可能按行解析这段纯文本。
// ---------------------------------------------------------------------------
ignore_user_abort(true);
@set_time_limit(40);

header('Content-Type: text/plain; charset=UTF-8');

// 同一时刻只允许一个实例：多个外部定时器同时打进来会抢 SQLite 写锁，
// 容易 database is locked 直接 500。拿不到锁就安静退出。
$bnLockPath = BN_DATA_DIR . '/cron.lock';
$bnLock = @fopen($bnLockPath, 'c');
if ($bnLock === false || !flock($bnLock, LOCK_EX | LOCK_NB)) {
    echo "SKIP\n另一个 cron 实例正在运行\n";
    exit;
}

// 先把首行发出去并 flush：mod_fcgid 的 45 秒是「等不到任何输出」的超时，
// 一旦开始输出就不会再把请求杀掉。后续步骤出错会追加 ERROR 行，不会变成 Apache 500 页。
echo "OK\n";
@ob_flush();
@flush();

// 心跳：每完成一步/一条就输出一个空格并 flush。mod_fcgid 的超时是
// 「连续 45 秒读不到任何数据」，有心跳就不会被误杀。
$bnBeat = static function (): void {
    echo ' ';
    @ob_flush();
    @flush();
};

$bnStarted = microtime(true);
$bnDeadline = $bnStarted + 20;   // 检测硬预算；单条最多 12 秒（3 跳 × 4 秒），总时长压在 35 秒内

try {
    // 1) 自动备份（最关键，先做）
    bn_log_error('cron', '步骤 1/3：备份开始');
    $bnBackup = bn_backup_database('cron');
    bn_log_error('cron', '备份结束（' . round(microtime(true) - $bnStarted, 2) . ' 秒）：' . ($bnBackup['ok'] ? '成功' : '失败 ' . $bnBackup['msg']));
    $bnBeat();

    // 2) 保留期清理
    bn_log_error('cron', '步骤 2/3：清理开始');
    $bnMaint = bn_run_maintenance();
    bn_log_error('cron', '清理结束（' . round(microtime(true) - $bnStarted, 2) . ' 秒）');
    $bnBeat();

    // 3) 批量检测（条数可在后台「检测设置」调整）
    $bnCheckCount = max(1, min(200, setting_int('cron_check_count', 30)));
    bn_log_error('cron', '步骤 3/3：检测开始（上限 ' . $bnCheckCount . ' 条）');
    $bnSummary = bn_check_all($bnCheckCount, $bnDeadline, $bnBeat);
    bn_log_error('cron', '检测结束：实际 ' . (int) $bnSummary['checked'] . ' 条，耗时 ' . round(microtime(true) - $bnStarted, 2) . ' 秒');

    $bnLines = [];
    $bnLines[] = '回收站清理：' . (int) $bnMaint['trash'] . ' 条';
    $bnLines[] = '点击日志清理：' . (int) $bnMaint['click_log'] . ' 条';
    $bnLines[] = '链接检测：共 ' . (int) $bnSummary['checked'] . ' 条'
        . '（正常 ' . (int) $bnSummary['ok']
        . '，异常 ' . (int) $bnSummary['bad']
        . '，无法检测 ' . (int) $bnSummary['unknown']
        . '，失败 ' . (int) $bnSummary['failed'] . '）'
        . ((int) ($bnSummary['skipped'] ?? 0) > 0 ? '，跳过 ' . (int) $bnSummary['skipped'] . ' 条（历史超时域名）' : '');
    $bnLines[] = $bnBackup['ok']
        ? '数据库备份：' . $bnBackup['file']
        : '数据库备份失败：' . $bnBackup['msg'];
    $bnLines[] = '耗时：' . round(microtime(true) - $bnStarted, 2) . ' 秒';

    bn_log_action('cron', 'system', 0, implode('；', $bnLines));

    echo implode("\n", $bnLines) . "\n";
} catch (Throwable $e) {
    // 响应头与首行已发出，这里不能再改状态码，只在正文追加错误行
    echo "ERROR\n" . $e->getMessage() . "\n";
    if (function_exists('bn_log_error')) {
        bn_log_error('cron', 'cron 执行失败：' . $e->getMessage());
    }
} finally {
    if (is_resource($bnLock)) {
        flock($bnLock, LOCK_UN);
        fclose($bnLock);
    }
}
