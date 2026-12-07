<?php
/**
 * includes/db.php —— 数据库封装层（PDO_SQLite / SQLite3 双路兼容）
 *
 * PHP 8.4 特性：
 *   - 驱动用枚举 BN_DbDriver 表达，不再靠裸字符串；
 *   - 连接状态用「非对称可见性」属性（public private(set)）暴露，外部只读；
 *   - 用 PDO::connect()（8.4 新增的静态构造器）代替 new PDO()；
 *   - 类型化类常量（private const string）集中放 PRAGMA / 超时等字面量。
 *
 * 设计要点（与 1.0 一致，未改变行为）：
 *  1) 探测顺序：extension_loaded('pdo_sqlite') 可用 → 用 PDO 驱动；
 *     否则 extension_loaded('sqlite3') 可用 → 用 SQLite3 驱动；
 *     两者都没有 → 抛出异常，由 ensure() 转成中文友好错误页。
 *     config.php 里的 DB_DRIVER 可强制指定（auto / pdo / sqlite3），强制失败会自动退回另一个。
 *  2) 对外统一暴露 db_query() / db_exec() / db_last_insert_id() / db_begin() / db_commit() /
 *     db_rollback()，并补齐 db_fetch_all() / db_fetch_one() / db_fetch_column() / db_each()，
 *     让业务层完全不感知底层用的是哪个驱动。
 *  3) 参数统一使用位置占位符 ?，全部走 bindValue 绑定，绝不把变量拼进 SQL 字符串。
 *  4) 首次连接自动建表 + 建索引（PDO 与 SQLite3 使用完全相同的 SQL），
 *     并把结构版本写进 PRAGMA user_version 与 settings.schema_version。
 *  5) 所有 SQL 错误只写 data/error.log，绝不输出给用户。
 *  6) 1.3.0 起改用 WAL 日志模式 + synchronous=NORMAL：
 *     点击计数是最高频的写操作，DELETE 模式下每次提交都要建/删 journal 文件并 fsync，
 *     几个访客同时点时写锁会明显排队。WAL 下提交是顺序追加，读不阻塞写，写也不阻塞读。
 *     代价是数据可能短暂停留在 bookmarks.db-wal 里，因此：
 *       - 备份前必须 wal_checkpoint(TRUNCATE)（backup.php 的 copy 兜底路径已加）；
 *       - 恢复数据库前必须把残留的 -wal / -shm 一起删掉，否则旧 WAL 会被回放到新库上；
 *       - close() 会先做一次检查点再断开。
 *     文件系统不支持 WAL（NFS 之类）时 PRAGMA 会失败，这里只记日志、退回原模式，不影响使用。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_DB_LOADED')) {
    return;
}
define('BN_DB_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';

/**
 * 数据库驱动。
 *
 * 用枚举而不是裸字符串：拼错驱动名会在编译期报错，
 * 页脚 / 自检页显示的名字也集中在 label() 里，不会出现三处各写一份中文。
 */
enum BN_DbDriver: string
{
    case Pdo = 'pdo';
    case Sqlite3 = 'sqlite3';

    public function label(): string
    {
        return match ($this) {
            self::Pdo => 'PDO',
            self::Sqlite3 => 'SQLite3',
        };
    }
}

final class BN_DB
{
    /** PDO / SQLite3 共用的 PRAGMA 值 */
    private const string JOURNAL_MODE = 'WAL';
    private const string SYNCHRONOUS = 'NORMAL';
    private const int BUSY_TIMEOUT_MS = 5000;

    private static ?self $inst = null;

    private ?PDO $pdo = null;
    private ?SQLite3 $lite = null;

    /** 当前驱动；null 表示还没连上（外部只读） */
    public private(set) ?BN_DbDriver $driver = null;

    /** 是否已连接（外部只读） */
    public private(set) bool $connected = false;

    private bool $schemaDone = false;

    /** 连不上时是否「抛异常」而不是直接输出友好错误页（只给 check.php 用） */
    private static bool $softFail = false;

    private function __construct()
    {
    }

    public static function inst(): self
    {
        return self::$inst ??= new self();
    }

    /**
     * 只探测扩展是否可用，不连接数据库（check.php 环境自检用得到）
     *
     * @return array{pdo: bool, sqlite3: bool}
     */
    public static function probe(): array
    {
        $pdoOk = class_exists('PDO')
            && extension_loaded('pdo_sqlite')
            && in_array('sqlite', PDO::getAvailableDrivers(), true);
        $liteOk = class_exists('SQLite3') && extension_loaded('sqlite3');
        return ['pdo' => $pdoOk, 'sqlite3' => $liteOk];
    }

    /**
     * 页脚显示用：PDO / SQLite3 / 未连接。
     * 8.4 的属性钩子（property hook）：这是一个只读「虚拟属性」，没有自己的存储，
     * 每次读取都按当前驱动算出来 —— 比多写一个 get 方法更直观。
     */
    public string $driverLabel {
        get => $this->driver?->label() ?? '未连接';
    }

    /**
     * 关闭连接并重置状态。
     * 恢复备份前必须调用，确保 PDO / SQLite3 的文件句柄全部释放；
     * schemaDone 一并重置，这样恢复回来的旧库会被重新补齐缺失的表和索引。
     *
     * WAL 模式下先做一次 TRUNCATE 检查点：把 -wal 里的数据并回主库文件，
     * 这样紧接着的 copy() / rename() 拿到的是完整数据，不会留下一堆 -wal 残留。
     */
    public function close(): void
    {
        if ($this->connected) {
            $this->walCheckpoint();
        }
        $this->pdo = null;
        $this->lite = null;
        $this->driver = null;
        $this->connected = false;
        $this->schemaDone = false;
    }

    /**
     * 把 WAL 里的已提交事务并回主库文件（TRUNCATE 模式会顺带把 -wal 清空）。
     * 失败只记日志：检查点不是关键路径，SQLite 下次打开会自己恢复 WAL。
     */
    public function walCheckpoint(): void
    {
        if (!$this->connected) {
            return;
        }
        try {
            if ($this->driver === BN_DbDriver::Pdo) {
                $this->pdo?->exec('PRAGMA wal_checkpoint(TRUNCATE)');
                return;
            }
            $this->lite?->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (Throwable $e) {
            bn_log_error('数据库', 'WAL 检查点失败：' . $e->getMessage());
        }
    }

    /**
     * 建立连接并初始化表结构。
     * 失败时抛 RuntimeException，消息是可以直接给用户看的中文。
     */
    public function connect(): bool
    {
        if ($this->connected) {
            return true;
        }

        $probe = self::probe();
        $forced = strtolower(trim((string) DB_DRIVER));

        // 按优先级排候选驱动：强制指定时优先它，失败再自动退回另一个
        $order = match ($forced) {
            'pdo' => [BN_DbDriver::Pdo, BN_DbDriver::Sqlite3],
            'sqlite3' => [BN_DbDriver::Sqlite3, BN_DbDriver::Pdo],
            default => $probe['pdo']
                ? [BN_DbDriver::Pdo, BN_DbDriver::Sqlite3]
                : [BN_DbDriver::Sqlite3, BN_DbDriver::Pdo],
        };

        // ---- data 目录准备（首次安装时目录可能还不存在）----
        $dir = dirname(DB_FILE);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建数据目录 data/，请检查主机上的目录权限。');
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('目录 data/ 不可写。请在 FTP 或文件管理器里把它的权限改为 755（必要时 777）。');
        }

        $lastError = '';
        foreach ($order as $drv) {
            $usable = match ($drv) {
                BN_DbDriver::Pdo => $probe['pdo'],
                BN_DbDriver::Sqlite3 => $probe['sqlite3'],
            };
            if (!$usable) {
                continue;
            }
            try {
                match ($drv) {
                    BN_DbDriver::Pdo => $this->openPdo(),
                    BN_DbDriver::Sqlite3 => $this->openSqlite3(),
                };
                $this->driver = $drv;
                $this->connected = true;
                $this->initSchema();
                return true;
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                bn_log_error('数据库', '连接失败（' . $drv->value . '）：' . $lastError);
                $this->pdo = null;
                $this->lite = null;
                $this->driver = null;
                $this->connected = false;
                // 换另一个驱动重试时必须重新跑一遍建表，
                // 否则 initSchema() 会被 schemaDone 直接挡掉，连表都没有。
                $this->schemaDone = false;
            }
        }

        if (!$probe['pdo'] && !$probe['sqlite3']) {
            throw new RuntimeException(
                '当前 PHP 既没有启用 pdo_sqlite，也没有启用 sqlite3 扩展。'
                . '请在主机控制面板的 PHP 设置里启用其中之一（推荐 pdo_sqlite），或联系主机商开启。'
            );
        }
        throw new RuntimeException('数据文件 data/bookmarks.db 无法打开：' . ($lastError !== '' ? $lastError : '未知原因'));
    }

    /**
     * 连不上时是否改成「抛异常」。
     *
     * 默认 false：业务代码连不上库就该停下来，给用户一张中文错误页。
     * check.php 是唯一的例外 —— 它的职责就是在库坏掉时把原因显示出来，
     * 所以由 db_try_connect() 打开软失败模式，让异常一路抛到调用方的 try/catch。
     */
    public static function setSoftFail(bool $on): void
    {
        self::$softFail = $on;
    }

    /** 业务层调用前的守护：连不上就输出友好错误页并终止，不抛异常给用户 */
    private function ensure(): void
    {
        if ($this->connected) {
            return;
        }
        try {
            $this->connect();
        } catch (Throwable $e) {
            if (self::$softFail) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
            bn_fatal('数据库不可用', nl2br(h($e->getMessage())), 500);
        }
    }

    private function openPdo(): void
    {
        // PDO::connect() 是 8.4 新增的静态构造器，会按 DSN 返回驱动专属子类（这里是 Pdo\Sqlite）。
        $pdo = PDO::connect('sqlite:' . DB_FILE, options: [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('PDO 连接 SQLite 失败');
        }
        $this->pdo = $pdo;
        // 顺序有意义：先定日志模式，再定同步级别，最后是锁等待时间（见文件头第 6 条）
        $this->applyPragma($pdo, 'PRAGMA journal_mode = ' . self::JOURNAL_MODE);
        $this->applyPragma($pdo, 'PRAGMA synchronous = ' . self::SYNCHRONOUS);
        $this->applyPragma($pdo, 'PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);
    }

    private function openSqlite3(): void
    {
        $this->lite = new SQLite3(DB_FILE, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $this->lite->enableExceptions(true);
        $this->lite->busyTimeout(self::BUSY_TIMEOUT_MS);
        $this->applyPragma($this->lite, 'PRAGMA journal_mode = ' . self::JOURNAL_MODE);
        $this->applyPragma($this->lite, 'PRAGMA synchronous = ' . self::SYNCHRONOUS);
    }

    /**
     * 执行一条连接级 PRAGMA，失败只记日志、不中断连接。
     *
     * 为什么单独包一层：journal_mode=WAL 在 NFS / 某些网络盘上会失败
     * （"database is locked" 或 "disk I/O error"）。如果让异常冒到 connect()，
     * 整站会从「只是慢一点」变成「打不开」——降级到原日志模式才是对的。
     */
    private function applyPragma(PDO|SQLite3 $db, string $sql): void
    {
        try {
            $db->exec($sql);
        } catch (Throwable $e) {
            bn_log_error('数据库', 'PRAGMA 执行失败（已忽略）：' . $sql . '：' . $e->getMessage());
        }
    }

    /** 建表 + 建索引，PDO 与 SQLite3 用同一套 SQL */
    private function initSchema(): void
    {
        if ($this->schemaDone) {
            return;
        }
        $this->schemaDone = true;

        // 结构版本已经是最新：整段 DDL 直接跳过。
        // SQLite 下 CREATE TABLE/INDEX IF NOT EXISTS 仍然要查 schema，并可能拿写锁；
        // 共享主机上每个请求都跑一遍完全是浪费。只有首次安装或版本升级才需要建表。
        $current = $this->schemaVersion();
        if ($current === (int) BN_SCHEMA_VERSION) {
            return;
        }

        $ddl = [
            "CREATE TABLE IF NOT EXISTS categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE IF NOT EXISTS bookmarks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL DEFAULT '',
                url TEXT NOT NULL DEFAULT '',
                url_key TEXT NOT NULL DEFAULT '',
                category_id INTEGER NOT NULL DEFAULT 0,
                tags TEXT NOT NULL DEFAULT '',
                description TEXT NOT NULL DEFAULT '',
                note TEXT NOT NULL DEFAULT '',
                is_private INTEGER NOT NULL DEFAULT 0,
                is_pinned INTEGER NOT NULL DEFAULT 0,
                status INTEGER NOT NULL DEFAULT -1,
                last_checked INTEGER NOT NULL DEFAULT 0,
                last_visited INTEGER NOT NULL DEFAULT 0,
                click_count INTEGER NOT NULL DEFAULT 0,
                icon_url TEXT NOT NULL DEFAULT '',
                icon_local TEXT NOT NULL DEFAULT '',
                color TEXT NOT NULL DEFAULT '',
                deleted_at INTEGER NOT NULL DEFAULT 0,
                import_batch_id TEXT NOT NULL DEFAULT '',
                created_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE IF NOT EXISTS settings (
                \"key\" TEXT PRIMARY KEY,
                \"value\" TEXT NOT NULL DEFAULT ''
            )",
            "CREATE TABLE IF NOT EXISTS logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                action TEXT NOT NULL DEFAULT '',
                target_type TEXT NOT NULL DEFAULT '',
                target_id INTEGER NOT NULL DEFAULT 0,
                detail TEXT NOT NULL DEFAULT '',
                created_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE IF NOT EXISTS click_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bookmark_id INTEGER NOT NULL DEFAULT 0,
                clicked_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE IF NOT EXISTS bookmark_tags (
                bookmark_id INTEGER NOT NULL,
                tag TEXT NOT NULL,
                PRIMARY KEY (bookmark_id, tag)
            )",
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_cat ON bookmarks(category_id)",
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_private ON bookmarks(is_private)",
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_status ON bookmarks(status)",
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_click ON bookmarks(click_count)",
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_deleted ON bookmarks(deleted_at)",
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_import ON bookmarks(import_batch_id)",
            // 懒惰检测 / 批量检测都按 last_checked 升序取最旧的一条，建个索引免得每次全表排序
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_checked ON bookmarks(last_checked)",
            // 主页与后台列表默认按 created_at 倒序
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_created ON bookmarks(created_at)",
            // 首页默认视图：deleted_at = 0 AND is_private = 0，再按
            // is_pinned DESC, click_count DESC, created_at DESC 排序。
            // 复合索引与查询的过滤列、排序方向完全对齐，SQLite 可以按索引顺序直接读出，
            // 不再为每次请求建临时 B 树（书签越多收益越大）。
            "CREATE INDEX IF NOT EXISTS idx_bookmarks_home ON bookmarks(deleted_at, is_private, is_pinned DESC, click_count DESC, created_at DESC)",
            "CREATE INDEX IF NOT EXISTS idx_click_log_time ON click_log(clicked_at)",
            "CREATE INDEX IF NOT EXISTS idx_logs_time ON logs(created_at)",
            // 标签统计按 tag 分组，筛选按 tag 找 bookmark_id，复合索引两边都覆盖
            "CREATE INDEX IF NOT EXISTS idx_bookmark_tags_tag ON bookmark_tags(tag, bookmark_id)",
        ];
        foreach ($ddl as $sql) {
            try {
                $this->rawExec($sql);
            } catch (Throwable $e) {
                bn_log_error('数据库', '建表失败：' . $e->getMessage(), ['sql' => $sql]);
            }
        }

        // 结构升级：url_key 列 + bookmark_tags 关联表 + 历史数据回填。
        // 失败就不升版本，下次请求会重试；旧逻辑仍然可以兜底。
        try {
            // 只有从 5 之前的版本升级才需要按「当前」归一化规则重算全部指纹。
            // 5 -> 6 只是加了一条索引，不能顺手把全表 url_key 重算一遍（万条库上那是一次
            // 全表重写 + 一个大事务写锁，纯粹白干）。
            if ($current < 5) {
                // 归一化规则可能变化（例如 1.2.0 保留 t/si），强制清空后重算全部指纹
                $this->migrateUrlKeys(true);
                $this->migrateBookmarkTags();
            }
        } catch (Throwable $e) {
            bn_log_error('数据库', '结构迁移失败，下次请求重试：' . $e->getMessage());
            return;
        }

        // 记录结构版本：PRAGMA user_version 是 SQLite 原生的整数标记（不占表空间），
        // settings.schema_version 则是给后台 / 自检页看的可读值。
        //
        // 注意：PRAGMA user_version = N 是一次写操作，不能每次请求都无条件执行
        // （共享主机的 SQLite 会因此多一次写事务，还容易和别的请求抢锁）。
        // 上面已经读过一次，值不同才写。
        try {
            if ($current !== (int) BN_SCHEMA_VERSION) {
                $this->rawExec('PRAGMA user_version = ' . (int) BN_SCHEMA_VERSION);
            }
            $stored = db_val('SELECT "value" FROM settings WHERE "key" = ?', ['schema_version'], '');
            if ((string) $stored !== (string) BN_SCHEMA_VERSION) {
                $this->exec(
                    'INSERT OR REPLACE INTO settings("key", "value") VALUES(?, ?)',
                    ['schema_version', (string) BN_SCHEMA_VERSION]
                );
            }
        } catch (Throwable $e) {
            bn_log_error('数据库', '写入 schema_version 失败：' . $e->getMessage());
        }
    }

    /** 读取 SQLite 的 PRAGMA user_version（读失败当 0，让迁移逻辑照常走） */
    private function schemaVersion(): int
    {
        try {
            $res = $this->query('PRAGMA user_version');
            return $res === false ? 0 : (int) db_fetch_column($res);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * 确保 bookmarks.url_key 列、索引存在，并把历史数据回填。
     * 只在结构版本低于 BN_SCHEMA_VERSION 时执行（由 initSchema 调用）。
     */
    private function migrateUrlKeys(bool $rebuild = false): void
    {
        if (!$this->columnExists('bookmarks', 'url_key')) {
            try {
                $this->rawExec("ALTER TABLE bookmarks ADD COLUMN url_key TEXT NOT NULL DEFAULT ''");
            } catch (Throwable $e) {
                // 首次升级时可能有并发请求同时加列；确认列已经存在就继续，
                // 只有列确实还没加上才把异常抛出去。
                if (!$this->columnExists('bookmarks', 'url_key')) {
                    throw $e;
                }
            }
        }
        // 复合索引：判重查询固定带 deleted_at = 0，把两列都放进索引后能走覆盖索引，
        // 不会退化成先按 deleted_at 扫再逐行比对。
        $this->rawExec('CREATE INDEX IF NOT EXISTS idx_bookmarks_url_key ON bookmarks(url_key, deleted_at)');

        // 回填需要 normalize_url()，按需加载，避免 db.php 顶层依赖业务层。
        require_once __DIR__ . '/normalize_url.php';

        if (!$rebuild) {
            $countRes = $this->query("SELECT COUNT(*) FROM bookmarks WHERE url_key = ''");
            if ($countRes === false) {
                throw new RuntimeException('读取待回填 url_key 数量失败');
            }
            if ((int) $this->fetchColumn($countRes) === 0) {
                return;
            }
        }

        if (!$this->begin()) {
            throw new RuntimeException('无法开启 url_key 迁移事务');
        }
        try {
            if ($rebuild) {
                // 归一化规则变化后旧指纹全部失效：清空后按当前规则重算。
                // 清空也在事务里，失败时旧指纹会一起回滚。
                if ($this->query("UPDATE bookmarks SET url_key = ''") === false) {
                    throw new RuntimeException('清空旧 url_key 失败');
                }
            }
            $select = $this->query('SELECT id, url FROM bookmarks WHERE url_key = \'\'');
            if ($select === false) {
                throw new RuntimeException('读取待回填书签失败');
            }
            foreach ($this->fetchAll($select) as $row) {
                $ok = $this->query(
                    'UPDATE bookmarks SET url_key = ? WHERE id = ?',
                    [bn_url_key((string) ($row['url'] ?? '')), (int) $row['id']]
                );
                if ($ok === false) {
                    throw new RuntimeException('写入 url_key 失败：书签 #' . (int) $row['id']);
                }
            }
            if (!$this->commit()) {
                throw new RuntimeException('提交 url_key 迁移事务失败');
            }
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * 按 bookmarks.tags 重建 bookmark_tags 关联表。
     * 事务内先清空再插入；失败则回滚，版本号不升级，下次请求重试。
     */
    private function migrateBookmarkTags(): void
    {
        if (!$this->begin()) {
            throw new RuntimeException('无法开启 bookmark_tags 迁移事务');
        }
        try {
            if ($this->query('DELETE FROM bookmark_tags') === false) {
                throw new RuntimeException('清空 bookmark_tags 失败');
            }
            // 在事务内（拿到写锁之后）再读，避免和并发写入抢跑导致漏回填
            $select = $this->query('SELECT id, tags FROM bookmarks');
            if ($select === false) {
                throw new RuntimeException('读取书签标签失败');
            }
            foreach ($this->fetchAll($select) as $row) {
                $id = (int) $row['id'];
                // 兼容历史数据里可能出现的全角逗号
                $raw = str_replace('，', ',', (string) ($row['tags'] ?? ''));
                foreach (bn_tags_array($raw) as $tag) {
                    if ($tag !== '') {
                        $ok = $this->query(
                            'INSERT OR IGNORE INTO bookmark_tags (bookmark_id, tag) VALUES (?, ?)',
                            [$id, $tag]
                        );
                        if ($ok === false) {
                            throw new RuntimeException('写入 bookmark_tags 失败：书签 #' . $id);
                        }
                    }
                }
            }
            if (!$this->commit()) {
                throw new RuntimeException('提交 bookmark_tags 迁移事务失败');
            }
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /** 表里有没有这一列（SQLite 没有 ADD COLUMN IF NOT EXISTS） */
    private function columnExists(string $table, string $column): bool
    {
        $rows = db_fetch_all($this->query('PRAGMA table_info("' . $table . '")'));
        foreach ($rows as $row) {
            if (isset($row['name']) && (string) $row['name'] === $column) {
                return true;
            }
        }
        return false;
    }

    /**
     * 直接执行一条「不含用户输入、由程序内部拼接」的 SQL（不走 prepare）。
     * 用途：DDL、PRAGMA、VACUUM INTO 这类 SQLite 特殊语句——它们无法或不该被 prepare。
     * 绝不要用它执行带外部输入的语句；带参数的查询一律走 query()。
     */
    public function rawExec(string $sql): void
    {
        if ($this->driver === BN_DbDriver::Pdo) {
            $this->pdo?->exec($sql);
            return;
        }
        $ok = $this->lite?->exec($sql);
        if ($ok === false) {
            throw new RuntimeException($this->lite?->lastErrorMsg() ?? 'SQLite3 未连接');
        }
    }

    /**
     * 执行 SQL 并返回结果句柄（PDOStatement 或 SQLite3Result）。
     * 失败返回 false 并写日志，调用方用 db_fetch_* 取数据时会得到空结果。
     */
    public function query(string $sql, array $params = []): PDOStatement|SQLite3Result|false
    {
        $this->ensure();
        $params = array_values($params);
        try {
            if ($this->driver === BN_DbDriver::Pdo) {
                $pdo = $this->pdo;
                if ($pdo === null) {
                    throw new RuntimeException('PDO 连接已关闭');
                }
                $stmt = $pdo->prepare($sql);
                $this->bindPdo($stmt, $params);
                $stmt->execute();
                return $stmt;
            }
            $lite = $this->lite;
            if ($lite === null) {
                throw new RuntimeException('SQLite3 连接已关闭');
            }
            $stmt = $lite->prepare($sql);
            if ($stmt === false) {
                throw new RuntimeException($lite->lastErrorMsg());
            }
            $this->bindLite($stmt, $params);
            $res = $stmt->execute();
            if ($res === false) {
                throw new RuntimeException($lite->lastErrorMsg());
            }
            return $res;
        } catch (Throwable $e) {
            bn_log_error('数据库', 'SQL 执行失败：' . $e->getMessage(), ['sql' => $sql]);
            return false;
        }
    }

    /** 参数绑定：PDO 版，按 PHP 变量真实类型映射成 SQLite 类型，避免整型被当字符串比较 */
    private function bindPdo(PDOStatement $stmt, array $params): void
    {
        foreach ($params as $i => $v) {
            $n = $i + 1;
            if ($v === null) {
                $stmt->bindValue($n, null, PDO::PARAM_NULL);
            } elseif (is_bool($v)) {
                $stmt->bindValue($n, $v ? 1 : 0, PDO::PARAM_INT);
            } elseif (is_int($v)) {
                $stmt->bindValue($n, $v, PDO::PARAM_INT);
            } elseif (is_float($v)) {
                $stmt->bindValue($n, $v);
            } else {
                $stmt->bindValue($n, (string) $v, PDO::PARAM_STR);
            }
        }
    }

    /** 参数绑定：SQLite3 版 */
    private function bindLite(SQLite3Stmt $stmt, array $params): void
    {
        foreach ($params as $i => $v) {
            $n = $i + 1;
            if ($v === null) {
                $stmt->bindValue($n, null, SQLITE3_NULL);
            } elseif (is_bool($v)) {
                $stmt->bindValue($n, $v ? 1 : 0, SQLITE3_INTEGER);
            } elseif (is_int($v)) {
                $stmt->bindValue($n, $v, SQLITE3_INTEGER);
            } elseif (is_float($v)) {
                $stmt->bindValue($n, $v, SQLITE3_FLOAT);
            } else {
                $stmt->bindValue($n, (string) $v, SQLITE3_TEXT);
            }
        }
    }

    /** 执行写操作，返回受影响行数 */
    public function exec(string $sql, array $params = []): int
    {
        $res = $this->query($sql, $params);
        if ($res === false) {
            return 0;
        }
        if ($this->driver === BN_DbDriver::Pdo) {
            return (int) $res->rowCount();
        }
        return (int) ($this->lite?->changes() ?? 0);
    }

    /** 判断异常是否 SQLite 写锁冲突（可重试） */
    private function isBusyError(Throwable $e): bool
    {
        $m = strtolower($e->getMessage());
        return str_contains($m, 'database is locked')
            || str_contains($m, 'database table is locked')
            || str_contains($m, 'sqlstate[hy000]: general error: 5');
    }

    /**
     * 带重试的写操作：遇到 SQLite 写锁冲突时退避重试，其余错误直接放弃。
     * 返回受影响行数；最终失败返回 0，并只写一条日志（不再逐次刷屏）。
     *
     * @param int|null $busyMs 本次调用临时把 busy_timeout 改为该毫秒数，结束后恢复。
     *                         点击跳转这类要求低延迟的路径应传小值，避免一次点击卡 5 秒。
     */
    public function execWithRetry(string $sql, array $params = [], int $tries = 3, ?int $busyMs = null): int
    {
        $this->ensure();
        $params = array_values($params);
        $restore = null;
        if ($busyMs !== null) {
            try {
                $this->rawExec('PRAGMA busy_timeout = ' . max(100, $busyMs));
                $restore = self::BUSY_TIMEOUT_MS;
            } catch (Throwable $e) {
                $restore = null;
            }
        }
        $last = null;
        try {
            for ($i = 0; $i < $tries; $i++) {
                try {
                    if ($this->driver === BN_DbDriver::Pdo) {
                        $pdo = $this->pdo;
                        if ($pdo === null) {
                            throw new RuntimeException('PDO 连接已关闭');
                        }
                        $stmt = $pdo->prepare($sql);
                        $this->bindPdo($stmt, $params);
                        $stmt->execute();
                        return (int) $stmt->rowCount();
                    }
                    $lite = $this->lite;
                    if ($lite === null) {
                        throw new RuntimeException('SQLite3 连接已关闭');
                    }
                    $stmt = $lite->prepare($sql);
                    if ($stmt === false) {
                        throw new RuntimeException($lite->lastErrorMsg());
                    }
                    $this->bindLite($stmt, $params);
                    if ($stmt->execute() === false) {
                        throw new RuntimeException($lite->lastErrorMsg());
                    }
                    return (int) ($lite->changes() ?? 0);
                } catch (Throwable $e) {
                    $last = $e;
                    if (!$this->isBusyError($e) || $i === $tries - 1) {
                        break;
                    }
                    usleep($i === 0 ? 150000 : 400000);
                }
            }
            bn_log_error(
                '数据库',
                'SQL 执行失败（重试 ' . $tries . ' 次后）：' . ($last !== null ? $last->getMessage() : '未知错误'),
                ['sql' => $sql]
            );
            return 0;
        } finally {
            if ($restore !== null) {
                try {
                    $this->rawExec('PRAGMA busy_timeout = ' . $restore);
                } catch (Throwable $e) {
                    // 恢复失败不影响结果，连接关闭时会重新应用默认值
                }
            }
        }
    }

    public function lastId(): int
    {
        $this->ensure();
        if ($this->driver === BN_DbDriver::Pdo) {
            return (int) ($this->pdo?->lastInsertId() ?? 0);
        }
        return (int) ($this->lite?->lastInsertRowID() ?? 0);
    }

    public function begin(): bool
    {
        $this->ensure();
        try {
            if ($this->driver === BN_DbDriver::Pdo) {
                $pdo = $this->pdo;
                if ($pdo === null) {
                    return false;
                }
                if ($pdo->inTransaction()) {
                    return true;
                }
                return $pdo->beginTransaction();
            }
            return ($this->lite?->exec('BEGIN') ?? false) !== false;
        } catch (Throwable $e) {
            bn_log_error('数据库', '开启事务失败：' . $e->getMessage());
            return false;
        }
    }

    public function commit(): bool
    {
        if (!$this->connected) {
            return false;
        }
        try {
            if ($this->driver === BN_DbDriver::Pdo) {
                $pdo = $this->pdo;
                if ($pdo === null) {
                    return false;
                }
                return $pdo->inTransaction() ? $pdo->commit() : true;
            }
            return ($this->lite?->exec('COMMIT') ?? false) !== false;
        } catch (Throwable $e) {
            bn_log_error('数据库', '提交事务失败：' . $e->getMessage());
            return false;
        }
    }

    public function rollback(): bool
    {
        if (!$this->connected) {
            return false;
        }
        try {
            if ($this->driver === BN_DbDriver::Pdo) {
                $pdo = $this->pdo;
                if ($pdo === null) {
                    return false;
                }
                return $pdo->inTransaction() ? $pdo->rollBack() : true;
            }
            return ($this->lite?->exec('ROLLBACK') ?? false) !== false;
        } catch (Throwable $e) {
            bn_log_error('数据库', '回滚事务失败：' . $e->getMessage());
            return false;
        }
    }

    /** 结果集 → 二维关联数组 */
    public function fetchAll(PDOStatement|SQLite3Result|false $res): array
    {
        if ($res instanceof PDOStatement) {
            $rows = $res->fetchAll(PDO::FETCH_ASSOC);
            return is_array($rows) ? $rows : [];
        }
        if ($res instanceof SQLite3Result) {
            $rows = [];
            while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[] = $row;
            }
            return $rows;
        }
        return [];
    }

    /** 结果集 → 第一行（关联数组），没有则 null */
    public function fetchOne(PDOStatement|SQLite3Result|false $res): ?array
    {
        if ($res instanceof PDOStatement) {
            $row = $res->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        }
        if ($res instanceof SQLite3Result) {
            $row = $res->fetchArray(SQLITE3_ASSOC);
            return is_array($row) ? $row : null;
        }
        return null;
    }

    /** 结果集 → 第一行的第 N 列 */
    public function fetchColumn(PDOStatement|SQLite3Result|false $res, int $col = 0): mixed
    {
        if ($res instanceof PDOStatement) {
            $v = $res->fetchColumn($col);
            return $v === false ? null : $v;
        }
        if ($res instanceof SQLite3Result) {
            $row = $res->fetchArray(SQLITE3_NUM);
            if (!is_array($row)) {
                return null;
            }
            return $row[$col] ?? null;
        }
        return null;
    }
}

// ===========================================================================
// 以下全局函数是业务层实际调用的入口（入口文件 / 控制器 / API 都用这些）
// ===========================================================================

/** 取封装层实例 */
function db(): BN_DB
{
    return BN_DB::inst();
}

/** 连接数据库；失败时输出中文友好错误页并终止 */
function db_connect(): bool
{
    try {
        return BN_DB::inst()->connect();
    } catch (Throwable $e) {
        bn_fatal('数据库不可用', nl2br(h($e->getMessage())), 500);
    }
    return false;
}

/**
 * 尝试连接，但**不终止请求**：返回 ['ok' => bool, 'error' => string]。
 * 只给 check.php 这类「必须在数据库坏掉时也能打开」的页面用；
 * 业务代码一律用 db_connect()（连不上就该停下来）。
 */
function db_try_connect(): array
{
    // 软失败：连不上 / 后续查询失败都抛异常，交给调用方（check.php）自己展示
    BN_DB::setSoftFail(true);
    try {
        return ['ok' => BN_DB::inst()->connect(), 'error' => ''];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** 关闭数据库连接（恢复备份前调用） */
function db_close(): void
{
    BN_DB::inst()->close();
}

/**
 * 把 WAL 里已提交的事务并回主库文件。
 * 备份走 copy() 兜底、恢复前关闭连接时都要用 —— 否则拷出来的 .db 会缺最后一段时间的数据。
 */
function db_wal_checkpoint(): void
{
    BN_DB::inst()->walCheckpoint();
}

/** 页脚显示用：PDO / SQLite3 */
function db_driver_label(): string
{
    return BN_DB::inst()->driverLabel;
}

/** 执行查询，返回结果句柄（配合 db_fetch_all / db_fetch_one / db_fetch_column 使用） */
function db_query(string $sql, array $params = []): PDOStatement|SQLite3Result|false
{
    return BN_DB::inst()->query($sql, $params);
}

/** 执行写操作，返回受影响行数 */
function db_exec(string $sql, array $params = []): int
{
    return BN_DB::inst()->exec($sql, $params);
}

/**
 * 带写锁重试的写操作（点击计数等高频短写用）。
 * 遇 database is locked 会退避重试；$busyMs 可临时压低单次锁等待，避免拖慢跳转。
 */
function db_exec_retry(string $sql, array $params = [], int $tries = 3, ?int $busyMs = null): int
{
    return BN_DB::inst()->execWithRetry($sql, $params, $tries, $busyMs);
}

function db_last_insert_id(): int
{
    return BN_DB::inst()->lastId();
}

function db_begin(): bool
{
    return BN_DB::inst()->begin();
}

function db_commit(): bool
{
    return BN_DB::inst()->commit();
}

/**
 * 提交事务，失败则回滚并抛异常。
 *
 * BN_DB::commit() 内部会把异常吞成 return false（并写日志），所以调用方如果只写
 * `db_commit();` 就无从知道「到底提交成功没有」——磁盘满、SQLITE_BUSY、文件被锁时
 * 接口会照样回「已保存」，用户刷新后数据没了。写路径一律用这个函数。
 */
function db_commit_or_fail(string $what = '保存'): void
{
    if (BN_DB::inst()->commit()) {
        return;
    }
    BN_DB::inst()->rollback();
    throw new RuntimeException($what . '失败：事务提交未成功');
}

function db_rollback(): bool
{
    return BN_DB::inst()->rollback();
}

function db_fetch_all(PDOStatement|SQLite3Result|false $res): array
{
    return BN_DB::inst()->fetchAll($res);
}

function db_fetch_one(PDOStatement|SQLite3Result|false $res): ?array
{
    return BN_DB::inst()->fetchOne($res);
}

function db_fetch_column(PDOStatement|SQLite3Result|false $res, int $col = 0): mixed
{
    return BN_DB::inst()->fetchColumn($res, $col);
}

/**
 * 直接执行一条「不含用户输入、由程序内部拼接」的 SQL（不走 prepare）。
 * 只给 DDL / PRAGMA / VACUUM INTO 这类 SQLite 特殊语句用，失败会抛 RuntimeException。
 */
function db_raw_exec(string $sql): void
{
    BN_DB::inst()->rawExec($sql);
}

// ---------------------------------------------------------------------------
// 便利函数：一行拿到结果，控制器里最常用
// ---------------------------------------------------------------------------

/** 取一行：db_row('SELECT * FROM bookmarks WHERE id = ?', [$id]) */
function db_row(string $sql, array $params = []): ?array
{
    return db_fetch_one(db_query($sql, $params));
}

/** 取一个标量：db_val('SELECT COUNT(*) FROM bookmarks') */
function db_val(string $sql, array $params = [], mixed $default = null): mixed
{
    $v = db_fetch_column(db_query($sql, $params));
    return $v === null ? $default : $v;
}

/** 取一个整型标量（统计处最常用） */
function db_int(string $sql, array $params = [], int $default = 0): int
{
    $v = db_fetch_column(db_query($sql, $params));
    return $v === null ? $default : (int) $v;
}

/** 生成 n 个位置占位符：3 => "?,?,?"（批量操作拼 IN 用，绝不把 ID 本身拼进 SQL） */
function db_placeholders(int $n): string
{
    return $n > 0 ? implode(',', array_fill(0, $n, '?')) : '';
}

/**
 * 逐行遍历查询结果（不把整表读进内存）。
 * 只用于导出这类「行数可能很大、每行处理完就能丢掉」的场景。
 *
 * @return Generator<int, array>
 */
function db_each(string $sql, array $params = []): Generator
{
    $res = db_query($sql, $params);
    if ($res === false) {
        return;
    }
    if ($res instanceof PDOStatement) {
        while (($row = $res->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield $row;
        }
        return;
    }
    if ($res instanceof SQLite3Result) {
        while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            yield $row;
        }
    }
}
