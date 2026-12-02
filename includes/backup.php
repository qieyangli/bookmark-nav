<?php
/**
 * includes/backup.php —— 数据备份与恢复
 *
 * 备份触发时机（需求 20.12）：
 *   1) 管理员登录成功时（距上次不足 1 小时则跳过，避免频繁写盘）；
 *   2) 执行导入前（文件名带 before-import 标记）；
 *   3) 执行批量删除前；
 *   4) cron.php 被外部定时器调用时。
 *
 * 备份实现：优先用 VACUUM INTO 生成一致快照（老 SQLite 不支持或失败时自动退回 copy()），
 *   并在 data/backup/.last_backup 里写一个 Unix 时间戳。
 *   库里用的是 WAL 日志模式，所以 copy() 兜底路径**必须先做 wal_checkpoint(TRUNCATE)**，
 *   否则新写入的数据还在 bookmarks.db-wal 里，拷出来的 .db 会缺一段。VACUUM INTO 不需要这一步
 *   （它走的是自己的读事务，拿到的本来就是一致快照）。
 *
 * 恢复流程（重要）：
 *   1) 校验来源文件是不是真正的 SQLite 库（文件头 SQLite format 3\0）；
 *   2) **先用当前库自动备份一份**（文件名带 before-restore），备份失败就中止，绝不动当前数据；
 *   3) 关闭所有数据库连接（BN_DB::close() 内部会先做一次检查点）；
 *   4) 删掉残留的 bookmarks.db-wal / -shm —— 否则 SQLite 下次打开会把旧 WAL 回放到刚恢复的
 *      库上，直接写坏数据；
 *   5) 先写成临时文件并再次校验，再用 rename() 一次性替换 data/bookmarks.db ——
 *      中途任何一步失败都保留当前库不动；
 *   6) 调用方负责提示「恢复成功，请重新登录」（因为备份里的 secret 可能和现在的不一样）。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_BACKUP_LOADED')) {
    return;
}
define('BN_BACKUP_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

/**
 * 备份文件名规则（只允许这个形状，杜绝目录穿越）。
 *
 * 末尾的 -N 是「同一秒内重复备份」时自动加的序号（bn_backup_database()），
 * 早先的正则没算这一段，导致带标记的第二次备份 list/find 都看不到
 * （下载、恢复、修剪全部失效），文件会一直堆在 data/backup 里。
 */
function bn_backup_name_pattern(): string
{
    return '/^bookmarks-\d{8}-\d{6}(-[a-z0-9]{1,32})?(-\d{1,3})?\.db$/';
}

/** 确保备份目录存在 */
function bn_backup_dir(): string
{
    $dir = BN_BACKUP_DIR;
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

/** 判断一个文件是不是 SQLite 数据库（文件头 16 字节必须是 SQLite format 3\0） */
function bn_is_sqlite_file(string $path): bool
{
    if (!is_file($path)) {
        return false;
    }
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        return false;
    }
    $head = (string) fread($fp, 16);
    fclose($fp);
    return str_starts_with($head, "SQLite format 3\0");
}

/**
 * 备份当前数据库。
 *
 * @param string $tag 附加标记，比如 before-restore / before-import（只保留字母数字）
 * @return array{ok: bool, file: string, msg: string}
 */
function bn_backup_database(string $tag = ''): array
{
    if (!is_file(DB_FILE)) {
        return ['ok' => false, 'file' => '', 'msg' => '数据库文件还不存在，无需备份'];
    }
    $dir = bn_backup_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return ['ok' => false, 'file' => '', 'msg' => '备份目录 data/backup/ 不可写，请检查权限'];
    }

    $suffix = '';
    if ($tag !== '') {
        $clean = preg_replace('/[^a-z0-9]/i', '', $tag);
        $clean = is_string($clean) ? strtolower(substr($clean, 0, 32)) : '';
        if ($clean !== '') {
            $suffix = '-' . $clean;
        }
    }

    // 同一秒内可能触发两次备份，这里自动加序号避免互相覆盖
    $base = 'bookmarks-' . date('Ymd-His') . $suffix;
    $name = $base . '.db';
    $i = 2;
    while (is_file($dir . '/' . $name)) {
        $name = $base . '-' . $i . '.db';
        $i++;
        if ($i > 50) {
            break;
        }
    }
    $path = $dir . '/' . $name;

    // 优先用 VACUUM INTO 生成一致快照：它走 SQLite 自己的读事务，
    // 不会像 copy() 那样在并发写入时拿到半页数据。
    // 老版本 SQLite（< 3.27）不支持 VACUUM INTO，失败时自动退回 copy()。
    // 用 db_raw_exec 直接执行：VACUUM 是 SQLite 特殊语句，不该被 prepare。
    $made = false;
    $quotedPath = "'" . str_replace("'", "''", $path) . "'";
    try {
        db_raw_exec('VACUUM INTO ' . $quotedPath);
        $made = is_file($path) && (int) @filesize($path) > 0 && bn_is_sqlite_file($path);
    } catch (Throwable $e) {
        $made = false;
    }
    if (!$made) {
        @unlink($path);
        // WAL 下 copy 之前必须先把 -wal 并回主库，否则拷出来的文件缺最后一批写入。
        // 检查点失败也继续：最坏情况是这份备份少几条最新数据，比「备份直接失败」好。
        try {
            db_wal_checkpoint();
        } catch (Throwable $e) {
            bn_log_error('备份', 'copy 前检查点失败：' . $e->getMessage());
        }
        $made = @copy(DB_FILE, $path);
    }
    // 生成完立刻校验：磁盘写满 / 被并发写坏 / 只写了一半，都不能当成「备份成功」交差
    if (!$made || !bn_is_sqlite_file($path) || (int) @filesize($path) <= 0) {
        @unlink($path);
        return ['ok' => false, 'file' => '', 'msg' => '生成备份失败（不完整的 SQLite 文件），请重试或检查 data/backup/ 的写权限'];
    }
    @chmod($path, 0644);
    @file_put_contents($dir . '/.last_backup', (string) time(), LOCK_EX);
    bn_backup_prune(setting_int('backup_keep_count', 10));

    return ['ok' => true, 'file' => $name, 'msg' => '备份成功'];
}

/** 上次备份时间（Unix 时间戳，0 表示从未备份） */
function bn_last_backup_time(): int
{
    $dir = bn_backup_dir();
    $stampFile = $dir . '/.last_backup';
    if (is_file($stampFile)) {
        $v = (int) trim((string) @file_get_contents($stampFile));
        if ($v > 0) {
            return $v;
        }
    }
    // 没有时间戳文件就退回到最新备份文件的修改时间
    $list = bn_backup_list();
    return $list === [] ? 0 : (int) $list[0]['time'];
}

/** 管理员登录成功后调用：距上次备份不足 1 小时就跳过 */
function bn_backup_maybe_on_login(): void
{
    $last = bn_last_backup_time();
    if ($last > 0 && time() - $last < 3600) {
        return;
    }
    $r = bn_backup_database();
    if ($r['ok'] && function_exists('bn_log_action')) {
        bn_log_action('backup', 'database', 0, '登录时自动备份：' . $r['file']);
    }
}

/**
 * 备份文件列表（按修改时间倒序，最新在前）。
 *
 * @return array<int, array{name: string, path: string, size: int, time: int}>
 */
function bn_backup_list(): array
{
    $dir = BN_BACKUP_DIR;
    if (!is_dir($dir)) {
        return [];
    }
    $items = [];
    $dh = @opendir($dir);
    if ($dh === false) {
        return [];
    }
    $pattern = bn_backup_name_pattern();
    while (($f = readdir($dh)) !== false) {
        if (!preg_match($pattern, $f)) {
            continue;
        }
        $path = $dir . '/' . $f;
        if (!is_file($path)) {
            continue;
        }
        $items[] = [
            'name' => $f,
            'path' => $path,
            'size' => (int) @filesize($path),
            'time' => (int) @filemtime($path),
        ];
    }
    closedir($dh);
    usort($items, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
    return $items;
}

/** 按文件名取一个备份的完整信息；名字不合法或文件不存在返回 null */
function bn_backup_find(string $name): ?array
{
    if (!preg_match(bn_backup_name_pattern(), $name)) {
        return null;
    }
    $path = BN_BACKUP_DIR . '/' . $name;
    if (!is_file($path)) {
        return null;
    }
    return [
        'name' => $name,
        'path' => $path,
        'size' => (int) @filesize($path),
        'time' => (int) @filemtime($path),
    ];
}

/** 删除一个备份文件 */
function bn_backup_delete(string $name): bool
{
    $item = bn_backup_find($name);
    if ($item === null) {
        return false;
    }
    return @unlink($item['path']);
}

/** 只保留最近 N 份备份，多余的删掉（文件名不匹配规则的不会被碰） */
function bn_backup_prune(int $keep): int
{
    $keep = max(1, min(200, $keep));
    $list = bn_backup_list();
    $removed = 0;
    foreach (array_slice($list, $keep) as $item) {
        if (@unlink($item['path'])) {
            $removed++;
        }
    }
    return $removed;
}

/**
 * 用指定文件恢复数据库。
 *
 * @param string $sourcePath 已经是本地路径（上传的临时文件或 data/backup/ 里的备份）
 * @return array{ok: bool, msg: string, backup: string}
 */
function bn_restore_from_path(string $sourcePath): array
{
    if (!is_file($sourcePath)) {
        return ['ok' => false, 'msg' => '备份文件不存在', 'backup' => ''];
    }
    if (!bn_is_sqlite_file($sourcePath)) {
        return ['ok' => false, 'msg' => '这不是有效的 SQLite 数据库文件（文件头校验失败）', 'backup' => ''];
    }

    // 第 1 步：先用当前库做一份「恢复前」备份，失败就中止
    $pre = bn_backup_database('before-restore');
    if (!$pre['ok']) {
        return ['ok' => false, 'msg' => '恢复前的自动备份失败，已中止：' . $pre['msg'], 'backup' => ''];
    }

    // 第 2 步：关闭所有数据库连接，释放文件句柄
    db_close();

    // 第 3 步：先落到临时文件再校验，最后 rename 替换，避免写一半把当前库写坏
    $tmp = DB_FILE . '.restore.tmp';
    @unlink($tmp);
    if (!@copy($sourcePath, $tmp)) {
        @unlink($tmp);
        return ['ok' => false, 'msg' => '写入临时文件失败，当前数据未被改动', 'backup' => $pre['file']];
    }
    if (!bn_is_sqlite_file($tmp)) {
        @unlink($tmp);
        return ['ok' => false, 'msg' => '临时文件校验失败，当前数据未被改动', 'backup' => $pre['file']];
    }

    // 第 4 步：清掉旧库残留的 WAL 附属文件。
    // 恢复进来的 .db 是单文件完整快照，而旁边的 -wal / -shm 属于**被替换掉的旧库**。
    // 不删的后果是实测过的：SQLite 下次打开会把旧 WAL 里的页回放到新库上，
    // 新库的第 1 页（schema）直接被旧库覆盖 —— integrity_check 仍然返回 ok，
    // 但表已经变回旧库的那套，等于恢复了个寂寞。
    // 放在这里而不是更早：前面的写入 / 校验失败时会原样返回，不留任何改动。
    foreach ([DB_FILE . '-wal', DB_FILE . '-shm'] as $bnSidecar) {
        if (is_file($bnSidecar)) {
            @unlink($bnSidecar);
        }
    }

    $ok = @rename($tmp, DB_FILE);
    $old = DB_FILE . '.restore.old';
    if (!$ok) {
        // 某些环境（尤其 Windows）不允许 rename 覆盖已存在文件。
        // 这里绝不「先删当前库再拷」——万一拷贝失败就彻底没数据了；
        // 改为：旧库先改名留档 → 新库就位 → 成功后再删留档，失败则把旧库改回来。
        @unlink($old);
        if (@rename(DB_FILE, $old)) {
            if (@rename($tmp, DB_FILE)) {
                @unlink($old);
                $ok = true;
            } else {
                @rename($old, DB_FILE);   // 回滚：把原库恢复原位
                @unlink($tmp);
            }
        } else {
            @unlink($tmp);
        }
    }
    if (!$ok) {
        $detail = is_file($old)
            ? '原数据库已留档为 data/' . basename($old) . '，请手动改回 bookmarks.db'
            : '当前数据未被改动';
        bn_log_error('备份', '替换数据库文件失败：' . $detail);
        return ['ok' => false, 'msg' => '替换数据库文件失败（' . $detail . '），请检查 data/ 目录权限后再试', 'backup' => $pre['file']];
    }
    @chmod(DB_FILE, 0644);

    return ['ok' => true, 'msg' => '恢复成功', 'backup' => $pre['file']];
}
