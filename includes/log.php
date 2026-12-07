<?php
/**
 * includes/log.php —— 操作日志 + 数据清理（保留期）
 *
 * 一、操作日志（logs 表）
 *   记录时机：登录 / 退出登录、书签增删改（单条与批量）、回收站操作、分类增删改、
 *             导入 / 导出 / 撤销导入、合并重复、修改设置、修改密码、数据备份 / 恢复。
 *   刻意「不」记录：点击跳转、链接可用性检测（需求 20.11 明确要求）。
 *   自动瘦身：写入后如果总数超过 2000 条，删掉最旧的，只保留最近 1000 条。
 *
 * 二、数据清理（回收站 / 点击日志的保留期）
 *   这三个函数会被 trash.php、cron.php、懒惰检测三处调用：
 *     bn_purge_expired_trash()    回收站里超过 trash_retention_days 的书签物理删除（并顺手清理孤立图标）
 *     bn_purge_old_click_logs()   click_log 超过 click_log_retention_days 的记录删除
 *     bn_run_maintenance()        上面两个一起跑，返回清理条数
 *   保留期设为 0 表示「永不自动清理」。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_LOG_LOADED')) {
    return;
}
define('BN_LOG_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

/** 日志总数上限：超过就瘦身 */
const BN_LOG_MAX = 2000;
/** 瘦身后保留的条数 */
const BN_LOG_KEEP = 1000;

/** 操作类型 → 中文名（后台日志页筛选用） */
function bn_log_action_labels(): array
{
    return [
        'login'           => '登录',
        'logout'          => '退出登录',
        'bookmark_add'    => '添加书签',
        'bookmark_edit'   => '编辑书签',
        'bookmark_delete' => '删除书签',
        'batch'           => '批量操作',
        'trash_restore'   => '恢复书签',
        'trash_purge'     => '彻底删除',
        'trash_clear'     => '清空回收站',
        'category_save'   => '保存分类',
        'category_delete' => '删除分类',
        'import'          => '导入书签',
        'import_undo'     => '撤销导入',
        'export'          => '导出书签',
        'merge'           => '合并重复',
        'settings'        => '修改设置',
        'password'        => '修改密码',
        'backup'          => '数据备份',
        'restore'         => '数据恢复',
        'cron'            => '定时任务',
    ];
}

/** 取操作类型的中文名 */
function bn_log_label(string $action): string
{
    return bn_log_action_labels()[$action] ?? $action;
}

/**
 * 写一条操作日志。
 * 注意：本函数内部会调用 bn_log_trim()，因此不要在循环里对同一条记录反复调用。
 */
function bn_log_action(string $action, string $type = '', int $targetId = 0, string $detail = ''): void
{
    try {
        $inserted = db_exec(
            'INSERT INTO logs (action, target_type, target_id, detail, created_at) VALUES (?, ?, ?, ?, ?)',
            [$action, $type, $targetId, bn_str_limit($detail, 255), time()]
        );
        if ($inserted > 0) {
            // 每 50 条才检查一次是否需要瘦身：原来每写一条日志都要 COUNT(*) 一次。
            // 日志表上限 2000，最多多留 49 条再清，代价可以忽略。
            $logId = db_last_insert_id();
            if ($logId > 0 && $logId % 50 === 0) {
                bn_log_trim();
            }
        }
    } catch (Throwable $e) {
        // 日志写不进去绝不能影响主流程
        bn_log_error('日志', '写操作日志失败：' . $e->getMessage());
    }
}

/** 日志瘦身：超过 2000 条时只留最近 1000 条 */
function bn_log_trim(): void
{
    $count = db_int('SELECT COUNT(*) FROM logs');
    if ($count <= BN_LOG_MAX) {
        return;
    }
    // 取「第 1000 新」的那条 id，把它之前的全部删掉
    $keepFrom = db_int('SELECT id FROM logs ORDER BY id DESC LIMIT 1 OFFSET ' . (BN_LOG_KEEP - 1));
    if ($keepFrom > 0) {
        db_exec('DELETE FROM logs WHERE id < ?', [$keepFrom]);
    }
}

/** 日志条数（可按类型筛选） */
function bn_logs_count(string $action = ''): int
{
    if ($action !== '') {
        return db_int('SELECT COUNT(*) FROM logs WHERE action = ?', [$action]);
    }
    return db_int('SELECT COUNT(*) FROM logs');
}

/**
 * 分页取日志（时间倒序）。
 *
 * @return array{rows: array, total: int, page: int, pages: int, per_page: int}
 */
function bn_logs_list(int $page = 1, int $perPage = 50, string $action = ''): array
{
    $perPage = in_array($perPage, [20, 50, 100], true) ? $perPage : 50;
    $total = bn_logs_count($action);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($pages, $page));
    $offset = ($page - 1) * $perPage;

    $sql = 'SELECT * FROM logs';
    $params = [];
    if ($action !== '') {
        $sql .= ' WHERE action = ?';
        $params[] = $action;
    }
    $sql .= ' ORDER BY id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset;

    return [
        'rows'     => db_fetch_all(db_query($sql, $params)),
        'total'    => $total,
        'page'     => $page,
        'pages'    => $pages,
        'per_page' => $perPage,
    ];
}

/** 清空日志（可按类型） */
function bn_logs_clear(string $action = ''): int
{
    if ($action !== '') {
        return db_exec('DELETE FROM logs WHERE action = ?', [$action]);
    }
    return db_exec('DELETE FROM logs');
}

// ===========================================================================
// 点击流水缓冲（click_log 攒批写）
//
// 点击是最高频的写操作：每点一次磁贴就多一行 click_log。原来每次点击都要
// BEGIN + INSERT + COMMIT，一个访客连点十几下就是十几个事务，几个人同时点还会抢写锁。
// 现在改成：点击数仍然立刻写 bookmarks.click_count（首页排序要用它），
// 点击流水先追加到 data/click-spool.log（几十字节的 O_APPEND，不落盘同步），
// 攒够 64KB 或维护任务 / 统计页 / 仪表盘需要读数时，才用一个事务批量 INSERT 进 click_log。
//
// 取舍（明确写在这里）：
//   - 崩溃时可能丢掉缓冲里最后几条点击 —— 只影响趋势图，不影响 click_count 与排序；
//   - 趋势数据最多延迟到下一次 flush，统计页与仪表盘会主动先 flush，所以看到的数字是准的。
// 缓冲文件写不了（目录只读、磁盘满）时自动退回「直连写库」，绝不丢点击。
// ===========================================================================

/** 缓冲文件攒到多大就落库一次（约 3000 行） */
const BN_CLICK_SPOOL_FLUSH_BYTES = 65536;
/** 单次 flush 最多处理多少行，超出的写回文件等下次 */
const BN_CLICK_FLUSH_MAX_ROWS = 2000;
/** 一条 INSERT 带多少行（每行 2 个占位符，400 个远低于 SQLite 的参数上限） */
const BN_CLICK_INSERT_CHUNK = 200;

/** 点击缓冲文件的完整路径（data/ 已被 .htaccess 禁止直接访问） */
function bn_click_spool_file(): string
{
    return BN_DATA_DIR . '/click-spool.log';
}

/**
 * 记一次点击：只追加一行到缓冲文件，攒够体积才落库。
 * 属于「尽力而为」：任何失败都不能影响跳转，所以全程不抛异常。
 */
function bn_click_record(int $bookmarkId, int $ts): void
{
    if ($bookmarkId <= 0 || $ts <= 0) {
        return;
    }
    $path = bn_click_spool_file();
    $line = $bookmarkId . ' ' . $ts . "\n";
    if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
        // 缓冲写不了就直连写库，宁可慢一点也不能少记一次点击
        bn_click_insert_rows([[$bookmarkId, $ts]]);
        return;
    }
    clearstatcache(true, $path);
    if ((int) @filesize($path) >= BN_CLICK_SPOOL_FLUSH_BYTES) {
        bn_click_spool_flush();
    }
}

/**
 * 把缓冲里的点击批量写进 click_log，返回写入条数。
 *
 * 并发安全：写入方用 FILE_APPEND + LOCK_EX，这里用 flock 独占后「读空 + 截断」，
 * 两边串行，不会出现「读到一半被追加」或重复消费。只有「截断后、插入前」进程被杀
 * 才会丢这一批 —— 对趋势统计可以接受（click_count 不受影响）。
 */
function bn_click_spool_flush(): int
{
    $path = bn_click_spool_file();
    if (!is_file($path)) {
        return 0;
    }
    $fp = @fopen($path, 'c+');
    if ($fp === false) {
        return 0;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return 0;
    }

    $raw = (string) stream_get_contents($fp);
    ftruncate($fp, 0);
    rewind($fp);

    $rows = [];
    $leftover = [];
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        // 超过单次上限的行原样写回文件，下次继续处理
        if (count($rows) >= BN_CLICK_FLUSH_MAX_ROWS) {
            $leftover[] = $line;
            continue;
        }
        $sp = strpos($line, ' ');
        if ($sp === false) {
            continue;
        }
        $id = (int) substr($line, 0, $sp);
        $ts = (int) substr($line, $sp + 1);
        if ($id > 0 && $ts > 0) {
            $rows[] = [$id, $ts];
        }
    }
    if ($leftover !== []) {
        fwrite($fp, implode("\n", $leftover) . "\n");
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);

    if ($rows === []) {
        return 0;
    }
    return bn_click_insert_rows($rows);
}

/**
 * 用尽量少的语句把一个批次写进 click_log。
 *
 * @param array<int, array{0: int, 1: int}> $rows [bookmark_id, clicked_at] 列表
 * @return int 成功写入的行数（失败返回 0，调用方不需要区分）
 */
function bn_click_insert_rows(array $rows): int
{
    if ($rows === []) {
        return 0;
    }

    // 整批事务最多尝试 3 轮：撞上写锁就回滚、退避后整批重来，
    // 避免「插了一半失败」或把整批点击丢掉。
    $tries = 3;
    for ($try = 0; $try < $tries; $try++) {
        if (!db_begin()) {
            bn_log_error('点击', '写入 click_log 失败：无法开启事务');
            return 0;
        }
        $inserted = 0;
        try {
            foreach (array_chunk($rows, BN_CLICK_INSERT_CHUNK) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '(?, ?)'));
                $params = [];
                foreach ($chunk as $row) {
                    $params[] = (int) $row[0];
                    $params[] = (int) $row[1];
                }
                $n = db_exec_retry(
                    'INSERT INTO click_log (bookmark_id, clicked_at) VALUES ' . $ph,
                    $params,
                    1,
                    1500
                );
                if ($n <= 0) {
                    throw new RuntimeException('写入 click_log 失败（可能遇到写锁）');
                }
                $inserted += count($chunk);
            }
            db_commit_or_fail('记录点击');
            return $inserted;
        } catch (Throwable $e) {
            db_rollback();
            // 失败一律重试：写锁、磁盘抖动、提交失败都值得再来一轮；只记最后一次
            if ($try < $tries - 1) {
                usleep($try === 0 ? 200000 : 500000);
                continue;
            }
            bn_log_error('点击', '批量写入 click_log 失败：' . $e->getMessage());
            return 0;
        }
    }
    return 0;
}

// ===========================================================================
// 数据清理（保留期）
// ===========================================================================

/**
 * 物理删除回收站里超过保留期的书签，并顺手清理孤立图标。
 * settings.trash_retention_days = 0 表示永不自动清理。
 *
 * @return int 实际物理删除的条数
 */
function bn_purge_expired_trash(int $days = -1): int
{
    if ($days < 0) {
        $days = setting_int('trash_retention_days', 30);
    }
    $days = max(0, min(3650, $days));
    if ($days === 0) {
        return 0;
    }
    $cutoff = time() - $days * 86400;
    // 彻底删除的连带清掉点击日志，和后台回收站的「彻底删除」保持同一口径。
    db_exec(
        'DELETE FROM click_log WHERE bookmark_id IN ('
        . 'SELECT id FROM bookmarks WHERE deleted_at > 0 AND deleted_at < ?)',
        [$cutoff]
    );
    // 标签关联表也跟着清，避免物理删除后留下孤儿行
    db_exec(
        'DELETE FROM bookmark_tags WHERE bookmark_id IN ('
        . 'SELECT id FROM bookmarks WHERE deleted_at > 0 AND deleted_at < ?)',
        [$cutoff]
    );
    // 一条 DELETE 搞定：原来先 SELECT 全部 id，再逐条 DELETE，回收站一多就是 N 次写。
    // 图标仍然在下面统一扫一遍。
    $removed = (int) db_exec(
        'DELETE FROM bookmarks WHERE deleted_at > 0 AND deleted_at < ?',
        [$cutoff]
    );
    if ($removed > 0) {
        bn_clean_orphan_icons();
        bn_forget_tag_counts();
    }
    return $removed;
}

/**
 * 删除超出保留期的点击日志。
 * settings.click_log_retention_days = 0 表示永不自动清理。
 */
function bn_purge_old_click_logs(int $days = -1): int
{
    if ($days < 0) {
        $days = setting_int('click_log_retention_days', 90);
    }
    $days = max(0, min(3650, $days));
    if ($days === 0) {
        return 0;
    }
    return db_exec('DELETE FROM click_log WHERE clicked_at < ?', [time() - $days * 86400]);
}

/** 一次性跑完所有清理（cron.php / 懒惰检测调用） */
function bn_run_maintenance(): array
{
    $result = [
        // 先把缓冲里的点击落库，再做保留期清理：顺序反了会把「刚写进来又被判过期」的行留在缓冲里
        'clicks'    => bn_click_spool_flush(),
        'trash'     => bn_purge_expired_trash(),
        'click_log' => bn_purge_old_click_logs(),
    ];
    // 回收站里被彻底删掉的记录会让标签统计失真，这里再清一次缓存
    if ($result['trash'] > 0 && function_exists('bn_forget_tag_counts')) {
        bn_forget_tag_counts();
    }
    return $result;
}
