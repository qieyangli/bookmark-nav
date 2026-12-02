<?php
/**
 * includes/bookmark.php —— 书签写入（唯一实现）
 *
 * 以前「新增 / 修改一条书签」有两套代码：
 *   api_actions/bookmark_save.php   （前台弹窗、快速添加、外部脚本）
 *   admin_controllers/bookmark_edit.php（后台独立编辑页）
 * 两套的校验、URL 变更后的状态重置、图标清理、事务与标签同步全是复制的，
 * 而且已经出现了规则漂移（标签长度是否报错、颜色非法怎么处理、URL 是否变化怎么判断）。
 *
 * 现在统一走 bn_bookmark_upsert()：调用方只负责取参数、决定成功后的跳转 / 返回 JSON。
 *
 * 约定：
 *   - 只处理「未删除」的书签（deleted_at = 0）；回收站里的记录不能从这两条路改；
 *   - 改网址 → status 回到 -1、last_checked 归零（旧结论对新地址无效）；
 *   - 跨站点改网址 → 清掉旧图标（同站点换路径则保留 favicon 兜底）；
 *   - 主记录与 bookmark_tags 在同一个事务里，提交失败会抛异常并返回错误。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_BOOKMARK_LOADED')) {
    return;
}
define('BN_BOOKMARK_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/tags.php';
require_once __DIR__ . '/fetch_meta.php';

/**
 * 新增或更新一条书签。
 *
 * @param array{
 *   id?: int,                 // 0 / 不传 = 新增
 *   url: string,
 *   title?: string,
 *   tags?: string,
 *   description?: string,
 *   note?: string,
 *   color?: string,
 *   is_private?: int,
 *   category_id?: int|null,   // 不传（或 null）= 更新时保留原分类；传 0 = 明确移到未分类
 *   quick?: bool              // true = 只给了网址，缺的字段用抓取结果补
 * } $in
 * @return array{ok: bool, id: int, created: bool, errors: string[], row: array|null, fatal?: bool}
 *         fatal = true 表示数据库层失败（调用方应回 500，而不是 400）
 */
function bn_bookmark_upsert(array $in): array
{
    $fail = static fn(string $msg, bool $fatal = false): array
        => ['ok' => false, 'id' => 0, 'created' => false, 'errors' => [$msg], 'row' => null, 'fatal' => $fatal];

    $id = (int) ($in['id'] ?? 0);
    $quick = !empty($in['quick']);
    $created = $id <= 0;

    $url = bn_normalize_input_url((string) ($in['url'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return $fail('请填写正确的网址（要带 http:// 或 https://）');
    }
    $urlKey = bn_url_key($url);

    $title = mb_trim((string) ($in['title'] ?? ''));
    $description = mb_trim((string) ($in['description'] ?? ''));
    $note = mb_trim((string) ($in['note'] ?? ''));
    $tags = bn_clean_tags((string) ($in['tags'] ?? ''));
    $color = trim((string) ($in['color'] ?? ''));
    $isPrivate = ((int) ($in['is_private'] ?? 0)) === 1 ? 1 : 0;

    // 非法颜色一律置空，不报错：后台的颜色来自固定色板，外部脚本传脏值时
    // 让它落回「无自定义颜色」比整条保存失败更合理（这也是原 API 的既有行为）。
    if ($color !== '' && !bn_color_valid($color)) {
        $color = '';
    }

    // 分类：区分「没传」和「传了 0」
    $categoryProvided = array_key_exists('category_id', $in) && $in['category_id'] !== null;
    $categoryId = $categoryProvided ? (int) $in['category_id'] : 0;

    $lenErrors = bn_validate_lengths([
        'url'         => $url,
        'title'       => $title,
        'description' => $description,
        'note'        => $note,
        'tags'        => $tags,
    ]);
    if ($lenErrors !== []) {
        return $fail($lenErrors[0]);
    }

    // 分类不存在就落到「未分类」，避免留下指向空分类的脏数据
    if ($categoryId > 0 && db_int('SELECT COUNT(*) FROM categories WHERE id = ?', [$categoryId]) === 0) {
        $categoryId = 0;
    }

    $old = null;
    $iconUrl = '';
    $iconLocal = '';
    if (!$created) {
        $old = db_row('SELECT * FROM bookmarks WHERE id = ? AND deleted_at = 0', [$id]);
        if ($old === null) {
            return $fail('书签不存在或已删除');
        }
        $iconUrl = (string) $old['icon_url'];
        $iconLocal = (string) $old['icon_local'];
        if (!$categoryProvided && (int) $old['category_id'] > 0) {
            $categoryId = (int) $old['category_id'];
        }
    }

    // 快速添加：只给了网址，抓一次元信息把标题 / 简介 / 图标 / 标签补上。
    // 抓取失败（超时、被限速）不算错误，用域名当标题继续保存。
    if ($quick && $title === '') {
        $meta = fetch_meta($url);
        if (!empty($meta['ok'])) {
            $title = (string) $meta['title'];
            if ($description === '') {
                $description = (string) $meta['description'];
            }
            if ($tags === '' && !empty($meta['tags'])) {
                $tags = bn_clean_tags(implode(',', (array) $meta['tags']));
            }
            $iconUrl = (string) $meta['icon_url'];
            $iconLocal = (string) $meta['icon_local'];
        }
        if ($title === '') {
            $title = bn_url_host($url);
        }
    }

    if ($title === '') {
        return $fail('请填写标题');
    }

    $now = time();
    $oldIcon = $old !== null ? (string) $old['icon_local'] : '';
    $urlChanged = $old !== null && (string) $old['url'] !== $url;
    $hostChanged = $urlChanged && bn_url_host((string) $old['url']) !== bn_url_host($url);

    db_begin();
    try {
        if ($created) {
            db_exec(
                'INSERT INTO bookmarks (title, url, url_key, category_id, tags, description, note, is_private,'
                . ' color, icon_url, icon_local, status, last_checked, created_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, -1, 0, ?)',
                [$title, $url, $urlKey, $categoryId, $tags, $description, $note, $isPrivate, $color, $iconUrl, $iconLocal, $now]
            );
            $id = (int) db_last_insert_id();
            if ($id <= 0) {
                throw new RuntimeException('插入书签后没有拿到自增 id');
            }
        } else {
            $set = 'title = ?, url = ?, url_key = ?, category_id = ?, tags = ?, description = ?,'
                . ' note = ?, is_private = ?, color = ?';
            $params = [$title, $url, $urlKey, $categoryId, $tags, $description, $note, $isPrivate, $color];
            if ($urlChanged) {
                // 旧地址的检测结论与图标都不再可信
                $set .= ', status = -1, last_checked = 0';
                if ($hostChanged) {
                    $set .= ", icon_url = '', icon_local = ''";
                }
            }
            $set .= ' WHERE id = ? AND deleted_at = 0';
            $params[] = $id;
            db_exec('UPDATE bookmarks SET ' . $set, $params);
        }

        // 标签关联表同步（bookmarks.tags 继续保留给展示/导出）
        bn_tags_sync($id, $tags);
        db_commit_or_fail($created ? '添加书签' : '保存书签');
    } catch (Throwable $e) {
        db_rollback();
        bn_log_error('书签', ($created ? '添加' : '保存') . '书签失败：' . $e->getMessage());
        return $fail('保存失败，请稍后重试', true);
    }

    // 提交成功之后再做文件操作：万一删图标失败，也不能把已经写好的记录回滚掉
    if ($hostChanged && $oldIcon !== '') {
        bn_delete_icon_if_orphan($oldIcon);
    }
    bn_forget_tag_counts();

    return [
        'ok'      => true,
        'id'      => $id,
        'created' => $created,
        'errors'  => [],
        'row'     => db_row('SELECT * FROM bookmarks WHERE id = ?', [$id]),
        'fatal'   => false,
    ];
}

// ===========================================================================
// 回收站写操作（唯一实现）
//
// 后台「回收站」页面（直接 POST）和 api.php?action=trash 原来是两份独立的 SQL，
// 三条语句（清 click_log → 清 bookmark_tags → 删 bookmarks）各写了一遍。
// 这类散落的复制最容易漂移：只要有一处忘了清关联表，就会留下永久孤儿行。
// 现在两边都调用下面三个函数，各自只负责鉴权、日志和提示文案。
// ===========================================================================

/** 从回收站恢复：只动 deleted_at > 0 的记录，返回实际恢复条数 */
function bn_trash_restore_ids(array $ids): int
{
    $ids = bn_int_ids($ids);
    if ($ids === []) {
        return 0;
    }
    return (int) db_exec(
        'UPDATE bookmarks SET deleted_at = 0 WHERE deleted_at > 0 AND id IN (' . db_placeholders(count($ids)) . ')',
        $ids
    );
}

/**
 * 彻底删除指定的回收站记录，返回实际删除条数。
 *
 * 只删「已经在回收站里」的 id：构造请求把正常书签的 id 混进来也不会绕过回收站。
 * 关联的点击日志和标签一并清掉，最后统一扫一遍孤儿图标（比逐条查引用快一个量级）。
 */
function bn_trash_purge_ids(array $ids): int
{
    $ids = bn_int_ids($ids);
    if ($ids === []) {
        return 0;
    }
    $ph = db_placeholders(count($ids));
    $inTrash = 'SELECT id FROM bookmarks WHERE deleted_at > 0 AND id IN (' . $ph . ')';
    db_query('DELETE FROM click_log WHERE bookmark_id IN (' . $inTrash . ')', $ids);
    db_query('DELETE FROM bookmark_tags WHERE bookmark_id IN (' . $inTrash . ')', $ids);
    $deleted = (int) db_exec('DELETE FROM bookmarks WHERE deleted_at > 0 AND id IN (' . $ph . ')', $ids);
    bn_clean_orphan_icons();
    return $deleted;
}

/** 清空回收站，返回实际删除条数 */
function bn_trash_clear(): int
{
    $inTrash = 'SELECT id FROM bookmarks WHERE deleted_at > 0';
    db_query('DELETE FROM click_log WHERE bookmark_id IN (' . $inTrash . ')');
    db_query('DELETE FROM bookmark_tags WHERE bookmark_id IN (' . $inTrash . ')');
    $deleted = (int) db_exec('DELETE FROM bookmarks WHERE deleted_at > 0');
    bn_clean_orphan_icons();
    return $deleted;
}
