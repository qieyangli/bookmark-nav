<?php
/**
 * includes/tags.php —— 标签统计与缓存
 *
 * 数据来源：bookmarks.tags 字段（逗号分隔的字符串）。
 * 统计口径（需求 15.1）：
 *   - 只统计 deleted_at = 0 的书签；
 *   - 游客口径再额外要求 is_private = 0；
 *   - 按中英文逗号切分 → trim → 去空 → 去重 → 计数；
 *   - 排序规则：数量降序，数量相同按标签名升序（保证每次渲染顺序稳定）。
 *
 * 缓存策略：
 *   - 管理员口径和游客口径分别缓存，key 是 tag_counts_all / tag_counts_public。
 *     这两套必须分开：管理员看过的缓存里带着私有书签的标签和数量，
 *     如果共用一份，游客就会看到"某个只存在于私有书签里的标签"——属于信息泄露。
 *   - 有效期 30 分钟（所有写操作都会立刻清缓存，TTL 只影响直接改库等外部变更）；
 *   - 任何写操作（增删改书签、分类、批量加/去标签、导入、清空回收站……）
 *     都必须调用 bn_forget_tag_counts() 把两套缓存一起清掉。
 *
 * 注意缓存值用 JSON_FORCE_OBJECT 编码：标签名有可能是纯数字（比如 "2024"），
 * 不加这个标志 json_encode 会把它编成 JSON 数组，解回来结构就变了。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_TAGS_LOADED')) {
    return;
}
define('BN_TAGS_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

/** 标签统计缓存有效期（秒）。所有写路径都会主动失效，这里只做兜底。 */
const BN_TAG_CACHE_TTL = 1800;

/** 两套缓存的 key */
function bn_tags_cache_key(bool $includePrivate): string
{
    return $includePrivate ? 'tag_counts_all' : 'tag_counts_public';
}

/**
 * 真实统计一遍（不走缓存）。
 *
 * @return array<string, int> 标签名 => 数量，已按「数量降序 + 名称升序」排好
 */
function bn_tag_counts_compute(bool $includePrivate): array
{
    // 迁移还没完成时关联表可能为空或只写了一部分：退回旧的逐条统计，
    // 保证侧边栏不会突然变成空白。
    $tagged = db_int("SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0 AND tags <> ''");
    $linked = db_int(
        'SELECT COUNT(DISTINCT bt.bookmark_id) FROM bookmark_tags bt'
        . ' JOIN bookmarks b ON b.id = bt.bookmark_id WHERE b.deleted_at = 0'
    );
    if ($tagged > 0 && $linked < $tagged) {
        $sql = 'SELECT tags FROM bookmarks WHERE deleted_at = 0';
        if (!$includePrivate) {
            $sql .= ' AND is_private = 0';
        }
        $counts = [];
        foreach (db_fetch_all(db_query($sql)) as $row) {
            foreach (bn_tags_array((string) ($row['tags'] ?? '')) as $tag) {
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }
        return bn_tag_counts_sort($counts);
    }

    $sql = 'SELECT bt.tag, COUNT(*) AS cnt'
        . ' FROM bookmark_tags bt'
        . ' JOIN bookmarks b ON b.id = bt.bookmark_id'
        . ' WHERE b.deleted_at = 0';
    if (!$includePrivate) {
        $sql .= ' AND b.is_private = 0';
    }
    $sql .= ' GROUP BY bt.tag';
    $counts = [];
    foreach (db_fetch_all(db_query($sql)) as $row) {
        $tag = (string) ($row['tag'] ?? '');
        if ($tag !== '') {
            $counts[$tag] = (int) ($row['cnt'] ?? 0);
        }
    }
    return bn_tag_counts_sort($counts);
}

/** 数量降序 + 名称升序（保证每次渲染顺序稳定） */
function bn_tag_counts_sort(array $counts): array
{
    if ($counts === []) {
        return [];
    }
    uksort($counts, static function (string $a, string $b) use ($counts): int {
        if ($counts[$a] !== $counts[$b]) {
            return $counts[$b] <=> $counts[$a];   // 数量多的在前
        }
        return strcmp($a, $b);                    // 数量相同按名字排
    });
    return $counts;
}

/**
 * 取标签统计（带 30 分钟缓存，所有写路径都会主动失效）。
 *
 * @param bool $includePrivate true = 管理员口径（含私有书签）；false = 游客口径
 * @param bool $force          忽略缓存强制重算
 * @return array<string, int>
 */
function bn_tag_counts(bool $includePrivate = false, bool $force = false): array
{
    $key = bn_tags_cache_key($includePrivate);
    if (!$force) {
        $raw = setting($key);
        if ($raw !== '' && json_validate($raw)) {
            $cache = json_decode($raw, true);
            if (is_array($cache) && isset($cache['at'], $cache['tags'])
                && is_array($cache['tags']) && (time() - (int) $cache['at']) < BN_TAG_CACHE_TTL) {
                return $cache['tags'];
            }
        }
    }

    $tags = bn_tag_counts_compute($includePrivate);
    set_setting($key, (string) json_encode(
        ['at' => time(), 'tags' => $tags],
        JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT
    ));
    return $tags;
}

/**
 * 清空两套标签缓存。
 * 所有会改动 bookmarks.tags / bookmarks.is_private / bookmarks.deleted_at / categories 的地方，
 * 以及批量加标签、批量去标签、导入、导入撤销、回收站彻底删除，都必须调用它。
 */
function bn_forget_tag_counts(): void
{
    // 两套缓存一次事务写掉：原来两次 set_setting 会各清一次 settings 内存缓存，
    // 并发请求下也多一次写放大。
    set_settings([
        bn_tags_cache_key(true)  => '',
        bn_tags_cache_key(false) => '',
    ]);
}

/**
 * 用标签串覆盖某个书签的标签关联。
 * 输入串会再走一次 bn_clean_tags()，避免脏数据进关联表。
 *
 * 失败时抛异常（而不是静默吞掉）：否则 bookmarks.tags 已更新、bookmark_tags 没跟上，
 * 标签统计和 ?tag= 筛选会悄悄不一致。调用方应把它和主记录的 UPDATE/INSERT 放进同一个事务，
 * 失败一起回滚。对于已经在事务里的调用方（导入、合并重复），异常会自然触发外层回滚。
 */
function bn_tags_sync(int $bookmarkId, string $tagsRaw): void
{
    if ($bookmarkId <= 0) {
        return;
    }
    if (db_query('DELETE FROM bookmark_tags WHERE bookmark_id = ?', [$bookmarkId]) === false) {
        throw new RuntimeException('清理标签关联失败：书签 #' . $bookmarkId);
    }

    $tags = bn_tags_array(bn_clean_tags($tagsRaw));
    if ($tags === []) {
        return;
    }

    // 一条多值 INSERT 写完整条书签的标签：原来每个标签一次 prepare + execute，
    // 导入一万条书签（平均 3 个标签）就是三万次语句，现在一万次。
    // 占位符数量完全由标签个数决定，标签值一律走绑定参数，不拼进 SQL。
    $params = [];
    foreach ($tags as $tag) {
        $params[] = $bookmarkId;
        $params[] = $tag;
    }
    if (db_query(
        'INSERT OR IGNORE INTO bookmark_tags (bookmark_id, tag) VALUES '
        . implode(',', array_fill(0, count($tags), '(?, ?)')),
        $params
    ) === false) {
        throw new RuntimeException('写入标签关联失败：书签 #' . $bookmarkId);
    }
}

/** 物理删除书签时清掉它们的标签关联（软删除保留，恢复后标签还在） */
function bn_tags_delete_for_bookmarks(array $ids): void
{
    $ids = bn_int_ids($ids);
    if ($ids === []) {
        return;
    }
    $ph = db_placeholders(count($ids));
    db_exec('DELETE FROM bookmark_tags WHERE bookmark_id IN (' . $ph . ')', $ids);
}

