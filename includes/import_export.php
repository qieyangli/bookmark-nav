<?php
/**
 * includes/import_export.php —— 书签导入与导出
 *
 * 一、支持格式
 *   JSON      {"version":1,"exported_at":"...","bookmarks":[...]}，也接受直接是数组
 *   HTML      Netscape 书签格式（Chrome / Edge / Firefox 导出的就是这个）
 *   Markdown  "## 分类" + "- [标题](网址) - 简介"
 *   CSV       表头 title,url,category,tags,description,note,is_private,click_count,created_at
 *   纯文本    每行一个 http/https 地址
 *   格式识别：先看扩展名；扩展名认不出来时再看内容特征。
 *
 * 二、导入原子性（需求 20.8 的重点）
 *   - 少于 500 条：整批放在一个事务里，要么全成功要么全回滚；
 *   - 500 条及以上：每 100 条提交一次，但这批记录全部打上同一个 import_batch_id；
 *   - 全部成功后清空本次的 import_batch_id；
 *   - 中途失败则保留 import_batch_id，用户可以在导入页点「撤销上次导入」按批次一键删除。
 *   - 导入前一定会先自动备份数据库。
 *
 * 三、导出
 *   JSON 保留完整字段；HTML 用 Netscape 格式且私有书签标题加 "[私有] "；
 *   Markdown 按分类分组；CSV 带 UTF-8 BOM、\r\n 换行，并做公式注入防护（= + - @ 开头加单引号前缀）。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_IMPORT_EXPORT_LOADED')) {
    return;
}
define('BN_IMPORT_EXPORT_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/normalize_url.php';
require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/tags.php';

/** 少于这个条数就用单事务导入 */
const BN_IMPORT_ATOMIC_LIMIT = 500;
/** 大文件导入时每多少条提交一次 */
const BN_IMPORT_CHUNK = 100;

// ===========================================================================
// 1. 格式识别
// ===========================================================================

/** 支持的导入格式 */
function bn_import_formats(): array
{
    return [
        'json'     => 'JSON',
        'html'     => 'HTML（Netscape 书签）',
        'markdown' => 'Markdown',
        'csv'      => 'CSV',
        'text'     => '纯文本（每行一个网址）',
    ];
}

/** 按内容特征嗅探格式，认不出来返回空串 */
function bn_sniff_format(string $content): string
{
    $head = ltrim(substr($content, 0, 4096));
    if ($head === '') {
        return '';
    }
    if (str_starts_with($head, '{') || str_starts_with($head, '[')) {
        return 'json';
    }
    if (stripos($content, 'NETSCAPE-Bookmark-file') !== false) {
        return 'html';
    }
    if (preg_match('#<a\s+[^>]*href\s*=#i', $content)) {
        return 'html';
    }
    // CSV：第一行同时有分隔符和英文列名
    $firstLine = (string) strtok($content, "\n");
    if ((str_contains($firstLine, ',') || str_contains($firstLine, ';'))
        && preg_match('/title|url|category|tags|description/i', $firstLine)) {
        return 'csv';
    }
    // Markdown
    if (str_contains($content, '](http')) {
        return 'markdown';
    }
    // 注意：这里必须用 '~' 当分隔符。'#' 分隔符会和 Markdown 标题里的 # 撞车，
    // 导致 preg_match 报 "Unknown modifier '{'"，永远认不出 Markdown。
    if (preg_match('~^##\s+~m', $content) && preg_match('~^[-*+]\s*\[~m', $content)) {
        return 'markdown';
    }
    // 纯文本：抽查前 20 行，六成以上以 http 开头就算
    $lines = [];
    foreach (preg_split('/\r\n|\r|\n/', trim($content)) ?: [] as $l) {
        $l = trim($l);
        if ($l !== '') {
            $lines[] = $l;
        }
        if (count($lines) >= 20) {
            break;
        }
    }
    if ($lines !== []) {
        $http = 0;
        foreach ($lines as $l) {
            if (preg_match('#^https?://#i', $l)) {
                $http++;
            }
        }
        if ($http >= max(1, (int) ceil(count($lines) * 0.6))) {
            return 'text';
        }
    }
    return '';
}

/** 综合扩展名和内容特征判定格式 */
function bn_detect_format(string $filename, string $content): string
{
    $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
    $byExt = [
        'json' => 'json', 'html' => 'html', 'htm' => 'html',
        'md' => 'markdown', 'markdown' => 'markdown',
        'csv' => 'csv', 'txt' => 'text',
    ][$ext] ?? '';
    $byContent = bn_sniff_format($content);

    if ($byExt === '') {
        return $byContent !== '' ? $byContent : 'text';
    }
    // 扩展名和内容都能认出来但互相矛盾时，以内容为准（用户改过后缀也不会导错）
    if ($byContent !== '' && $byContent !== $byExt) {
        return $byContent;
    }
    return $byExt;
}

/** 把任意文本统一转成 UTF-8（导入文件可能是 GBK 导出的） */
function bn_text_to_utf8(string $content): string
{
    if ($content === '') {
        return '';
    }
    if (str_starts_with($content, "\xEF\xBB\xBF")) {
        $content = substr($content, 3);
    }
    if (mb_check_encoding($content, 'UTF-8')) {
        return $content;
    }
    // 不是合法 UTF-8，按最常见的 GB18030（兼容 GBK / GB2312）转一次
    $r = @mb_convert_encoding($content, 'UTF-8', 'GB18030');
    return is_string($r) && $r !== '' ? $r : $content;
}

// ===========================================================================
// 2. 各格式解析器（统一返回 [{title,url,category,tags,description,note,is_private,created_at}, ...]）
// ===========================================================================

/** 把不同来源的字段名归一到统一结构 */
function bn_import_normalize_fields(array $item): array
{
    $pick = static function (array $a, array $keys): string {
        // array_find_key()（8.4）：返回第一个满足条件的 key，找不到返回 null
        $k = array_find_key($keys, static fn(string $candidate): bool => isset($a[$candidate]));
        if ($k !== null) {
            $v = $a[$keys[$k]];   // 找到第一个非空字段就收工
            if (is_array($v)) {
                $v = implode(',', array_map(
                    static fn($x): string => bn_scalar_string($x),
                    $v
                ));
            }
            if (is_bool($v)) {
                return $v ? '1' : '0';
            }
            return mb_trim((string) $v);
        }
        return '';
    };
    return [
        'title'       => $pick($item, ['title', 'name']),
        'url'         => $pick($item, ['url', 'href', 'link', 'uri', 'address']),
        'category'    => $pick($item, ['category', 'category_name', 'folder', 'group']),
        'tags'        => $pick($item, ['tags', 'tag', 'keywords']),
        'description' => $pick($item, ['description', 'desc', 'intro']),
        'note'        => $pick($item, ['note', 'remark']),
        'is_private'  => (int) $pick($item, ['is_private', 'private', 'secret']) === 1 ? 1 : 0,
        'created_at'  => (int) $pick($item, ['created_at', 'add_date', 'created', 'time']),
        'icon_url'    => $pick($item, ['icon_url', 'icon', 'favicon']),
    ];
}

/** JSON */
function bn_parse_json(string $content): array
{
    $data = json_decode($content, true);
    if (!is_array($data)) {
        return [];
    }
    $list = [];
    if (isset($data['bookmarks']) && is_array($data['bookmarks'])) {
        $list = $data['bookmarks'];
    } elseif (array_is_list($data)) {
        $list = $data;
    } else {
        foreach ($data as $v) {
            if (is_array($v) && array_is_list($v)) {
                $list = $v;
                break;
            }
        }
    }
    $out = [];
    foreach ($list as $item) {
        if (is_array($item)) {
            $out[] = bn_import_normalize_fields($item);
        } elseif (is_string($item)) {
            $out[] = bn_import_normalize_fields(['url' => $item]);
        }
    }
    return $out;
}

/** Netscape HTML 书签 */
function bn_parse_netscape(string $content): array
{
    $out = [];
    $category = '';
    $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
    $lastIndex = -1;

    foreach ($lines as $line) {
        // 目录名
        if (preg_match('#<H3[^>]*>(.*?)</H3>#is', $line, $m)) {
            $category = bn_clean_text(strip_tags($m[1]));
            continue;
        }
        // 描述行紧跟在 <A> 后面
        if ($lastIndex >= 0 && preg_match('#<DD>(.*)$#is', $line, $m)) {
            $dd = bn_clean_text(strip_tags($m[1]));
            if ($dd !== '' && $out[$lastIndex]['description'] === '') {
                $out[$lastIndex]['description'] = $dd;
            }
            continue;
        }
        if (!preg_match('#<A\s+([^>]*)>(.*?)</A>#is', $line, $m)) {
            continue;
        }
        $attrs = $m[1];
        $title = bn_clean_text(strip_tags(preg_replace('#<[^>]+>#', '', $m[2]) ?? $m[2]));
        $url = '';
        if (preg_match('#HREF\s*=\s*[\x22\x27]([^\x22\x27]*)[\x22\x27]#i', $attrs, $h)) {
            $url = html_entity_decode($h[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } elseif (preg_match('#HREF\s*=\s*([^\s>]+)#i', $attrs, $h)) {
            $url = html_entity_decode($h[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if ($url === '') {
            continue;
        }
        $tags = '';
        if (preg_match('#TAGS\s*=\s*[\x22\x27]([^\x22\x27]*)[\x22\x27]#i', $attrs, $t)) {
            $tags = $t[1];
        }
        $created = 0;
        if (preg_match('#ADD_DATE\s*=\s*[\x22\x27]?(\d{9,11})#i', $attrs, $d)) {
            $created = (int) $d[1];
        }
        // 我们自己导出的 HTML 会给私有书签加 [私有] 前缀，这里还原
        $private = 0;
        if (str_starts_with($title, '[私有]')) {
            $private = 1;
            $title = mb_trim((string) preg_replace('#^\[私有\]\s*#u', '', $title));
        }
        $out[] = [
            'title'       => $title,
            'url'         => $url,
            'category'    => $category,
            'tags'        => $tags,
            'description' => '',
            'note'        => '',
            'is_private'  => $private,
            'created_at'  => $created,
            'icon_url'    => '',
        ];
        $lastIndex = count($out) - 1;
    }
    return $out;
}

/** Markdown */
function bn_parse_markdown(string $content): array
{
    $out = [];
    $category = '';
    foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
        $trim = trim($line);
        if ($trim === '') {
            continue;
        }
        if (preg_match('~^#{1,4}\s*(.+)$~u', $trim, $m)) {
            $name = mb_trim($m[1]);
            // 跳过文档大标题
            if ($name !== '' && !preg_match('#^(书签|bookmarks|导出)#iu', $name)) {
                $category = $name;
            }
            continue;
        }
        if (preg_match('#^[-*+]\s*\[(.+?)\]\((https?://[^)\s]+)\)\s*(?:[-–—]\s*(.*))?$#u', $trim, $m)) {
            $title = mb_trim($m[1]);
            $private = 0;
            if (str_starts_with($title, '[私有]')) {
                $private = 1;
                $title = mb_trim((string) preg_replace('#^\[私有\]\s*#u', '', $title));
            }
            $out[] = [
                'title'       => $title,
                'url'         => mb_trim($m[2]),
                'category'    => $category,
                'tags'        => '',
                'description' => isset($m[3]) ? mb_trim($m[3]) : '',
                'note'        => '',
                'is_private'  => $private,
                'created_at'  => 0,
                'icon_url'    => '',
            ];
        }
    }
    return $out;
}

/**
 * CSV。
 *
 * 用 php://temp + fgetcsv() 按记录流式读取，而不是按行 str_getcsv()：
 * Excel 导出的 CSV 里，带逗号/换行的单元格是被双引号包起来、可以跨行的，
 * 按行切会把一条记录劈成两半。fgetcsv() 能正确处理引号内的换行。
 * PHP 8.4 起 fgetcsv() 的 escape 必须显式传，这里传 ''（标准 RFC4180）。
 */
function bn_parse_csv(string $content): array
{
    $content = ltrim($content, "\xEF\xBB\xBF");
    if (trim($content) === '') {
        return [];
    }
    // 分隔符只看表头第一行：分号比逗号多就用分号（欧洲区 Excel 的习惯）
    $headerLine = (string) strtok($content, "\n");
    $delim = (substr_count($headerLine, ';') > substr_count($headerLine, ',')) ? ';' : ',';

    $fp = fopen('php://temp', 'r+');
    if ($fp === false) {
        return [];
    }
    fwrite($fp, $content);
    rewind($fp);

    $header = fgetcsv($fp, null, $delim, '"', '');
    if (!is_array($header) || $header === [null]) {
        fclose($fp);
        return [];
    }
    $header = array_map(
        static fn($v): string => strtolower(mb_trim((string) $v)),
        $header
    );

    $out = [];
    while (($cells = fgetcsv($fp, null, $delim, '"', '')) !== false) {
        if (!is_array($cells) || $cells === [] || $cells === [null]) {
            continue;
        }
        $row = [];
        foreach ($header as $i => $key) {
            if ($key === '') {
                continue;
            }
            $row[$key] = $cells[$i] ?? '';
        }
        if (mb_trim((string) ($row['url'] ?? '')) === '') {
            continue;
        }
        $out[] = bn_import_normalize_fields($row);
    }
    fclose($fp);
    return $out;
}

/** 纯文本：每行一个地址 */
function bn_parse_text(string $content): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        // 允许 "标题 https://..." 这种一行带标题的写法
        if (preg_match('#https?://\S+#i', $line, $m)) {
            $url = rtrim($m[0], ".,;:!?)<>\"'");
            $title = trim(str_replace($m[0], '', $line));
            $out[] = bn_import_normalize_fields(['url' => $url, 'title' => $title]);
        }
    }
    return $out;
}

/** 按格式解析文件内容 */
function bn_import_parse_content(string $content, string $format): array
{
    $content = bn_text_to_utf8($content);
    return match ($format) {
        'json'     => bn_parse_json($content),
        'html'     => bn_parse_netscape($content),
        'markdown' => bn_parse_markdown($content),
        'csv'      => bn_parse_csv($content),
        default    => bn_parse_text($content),
    };
}

// ===========================================================================
// 3. 分类处理 + 记录清洗
// ===========================================================================

/** 分类名 → id 的映射表 */
function bn_category_name_map(): array
{
    $map = [];
    foreach (db_fetch_all(db_query('SELECT id, name FROM categories')) as $r) {
        $map[(string) $r['name']] = (int) $r['id'];
    }
    return $map;
}

/** 找到或新建一个分类，返回 id（失败返回 0 = 未分类） */
function bn_ensure_category(string $name, ?array &$map = null): int
{
    $name = mb_trim($name);
    if ($name === '') {
        return 0;
    }
    if ($map === null) {
        $map = bn_category_name_map();
    }
    if (isset($map[$name])) {
        return (int) $map[$name];
    }
    $row = db_row('SELECT id FROM categories WHERE name = ?', [$name]);
    if ($row !== null) {
        $map[$name] = (int) $row['id'];
        return (int) $row['id'];
    }
    if (db_query('INSERT INTO categories (name, sort_order, created_at) VALUES (?, 0, ?)', [$name, time()]) === false) {
        // 并发导入时可能刚好被另一个请求抢先插入（name 是 UNIQUE），再查一次即可
        $row = db_row('SELECT id FROM categories WHERE name = ?', [$name]);
        if ($row !== null) {
            $map[$name] = (int) $row['id'];
            return (int) $row['id'];
        }
        return 0;
    }
    $id = db_last_insert_id();
    $map[$name] = $id;
    return $id;
}

/**
 * 把一条原始记录清洗成可以直接入库的结构；URL 不合法返回 null（计入「失败」）。
 */
function bn_prepare_import_record(array $raw, array &$catMap): ?array
{
    $url = bn_normalize_input_url(bn_scalar_string($raw['url'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return null;
    }
    $url = bn_str_limit($url, 2000);

    $title = bn_str_limit(bn_clean_text(bn_scalar_string($raw['title'] ?? '')), 255);
    if ($title === '') {
        $title = bn_url_host($url);
        if ($title === '') {
            $title = $url;
        }
    }

    $catName = bn_str_limit(bn_clean_text(bn_scalar_string($raw['category'] ?? '')), 50);
    $catId = 0;
    if ($catName !== '' && !in_array($catName, ['未分类', 'Uncategorized', 'unfiled', 'Unfiled'], true)) {
        $catId = bn_ensure_category($catName, $catMap);
    }

    $created = (int) bn_scalar_string($raw['created_at'] ?? '0');
    if ($created <= 0 || $created > time() + 86400) {
        $created = time();
    }

    // 图标只接受 http/https 绝对地址：导入文件是外部输入，不能把 javascript:/data: 之类
    // 的伪协议带进数据库，再被模板拼到 <img src> 里。
    $iconUrl = bn_str_limit(mb_trim(bn_scalar_string($raw['icon_url'] ?? '')), 500);
    if ($iconUrl !== '' && !preg_match('#^https?://#i', $iconUrl)) {
        $iconUrl = '';
    }

    return [
        'title'       => $title,
        'url'         => $url,
        'url_key'     => bn_url_key($url),
        'category_id' => $catId,
        'tags'        => bn_clean_tags(bn_scalar_string($raw['tags'] ?? '')),
        'description' => bn_str_limit(bn_clean_text(bn_scalar_string($raw['description'] ?? '')), 500),
        'note'        => bn_str_limit(bn_clean_text(bn_scalar_string($raw['note'] ?? '')), 1000),
        'is_private'  => ((int) bn_scalar_string($raw['is_private'] ?? '0')) === 1 ? 1 : 0,
        'icon_url'    => $iconUrl,
        'created_at'  => $created,
    ];
}

/** 插入一条导入记录，返回新 id（失败返回 0） */
function bn_import_insert(array $r, string $batchId): int
{
    $res = db_query(
        'INSERT INTO bookmarks (title, url, url_key, category_id, tags, description, note, is_private, is_pinned,'
        . ' status, last_checked, last_visited, click_count, icon_url, icon_local, color, deleted_at,'
        . ' import_batch_id, created_at)'
        . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [
            $r['title'], $r['url'], $r['url_key'], $r['category_id'], $r['tags'], $r['description'], $r['note'],
            $r['is_private'], 0, -1, 0, 0, 0, $r['icon_url'], '', '', 0, $batchId, $r['created_at'],
        ]
    );
    if ($res === false) {
        return 0;
    }
    $id = db_last_insert_id();
    bn_tags_sync($id, (string) ($r['tags'] ?? ''));
    return $id;
}

// ===========================================================================
// 4. 导入执行 / 撤销
// ===========================================================================

/**
 * 执行导入。
 *
 * @param array  $records 已经解析出来的原始记录数组
 * @param string $dupMode skip（跳过）/ update（更新已有）/ keep（都导入）
 * @return array 统计信息：total / success / skipped / failed / duplicate / batch_id / atomic / backup / error
 */
function bn_import_run(array $records, string $dupMode = 'skip'): array
{
    $dupMode = in_array($dupMode, ['skip', 'update', 'keep'], true) ? $dupMode : 'skip';
    $total = count($records);
    $batchId = 'imp-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
    $atomic = $total < BN_IMPORT_ATOMIC_LIMIT;

    $stat = [
        'total'     => $total,
        'success'   => 0,
        'skipped'   => 0,
        'failed'    => 0,
        'duplicate' => 0,
        'batch_id'  => $batchId,
        'atomic'    => $atomic,
        'backup'    => '',
        'error'     => '',
    ];
    if ($total === 0) {
        $stat['error'] = '没有解析到任何书签';
        return $stat;
    }

    // 导入前先备份
    $backup = bn_backup_database('before-import');
    $stat['backup'] = $backup['ok'] ? $backup['file'] : '';

    // 现有书签的重复判断表：新数据直接用 url_key；
    // 迁移未完成 / 历史空 key 的行再按 URL 补算一次，保证不漏判。
    // 用 db_each() 流式读：原来 db_fetch_all() 会把整表（十万级时几十 MB）先物化成数组，
    // 再拼一份同样大的映射表，导入还没开始内存就先顶上去一半。
    $catMap = bn_category_name_map();
    $urlMap = [];
    foreach (db_each(
        'SELECT id, url_key FROM bookmarks WHERE deleted_at = 0 AND url_key <> \'\''
    ) as $row) {
        $key = (string) $row['url_key'];
        if ($key !== '' && !isset($urlMap[$key])) {
            $urlMap[$key] = (int) $row['id'];
        }
    }
    foreach (db_each(
        'SELECT id, url FROM bookmarks WHERE deleted_at = 0 AND url_key = \'\' AND url <> \'\''
    ) as $row) {
        $key = bn_url_key((string) $row['url']);
        if ($key !== '' && !isset($urlMap[$key])) {
            $urlMap[$key] = (int) $row['id'];
        }
    }

    $inTx = 0;
    db_begin();
    try {
        foreach ($records as $rec) {
            // 大文件分批提交：每 100 条落一次盘（小文件走单事务，不会进这里）
            if (!$atomic && $inTx > 0 && $inTx % BN_IMPORT_CHUNK === 0) {
                db_commit_or_fail('导入书签');
                db_begin();
            }
            $inTx++;

            $prepared = bn_prepare_import_record($rec, $catMap);
            if ($prepared === null) {
                $stat['failed']++;
                continue;
            }
            $key = (string) ($prepared['url_key'] ?? '');

            if ($key !== '' && isset($urlMap[$key])) {
                $stat['duplicate']++;
                if ($dupMode === 'skip') {
                    $stat['skipped']++;
                    continue;
                }
                if ($dupMode === 'update') {
                    // 与手动编辑保持同一套规则：改网址 → 旧检测结论作废；
                    // 跨站点 → 连旧站点的本地图标一起清掉（否则新站点会显示旧图标）。
                    $targetId = (int) $urlMap[$key];
                    $oldUrl = (string) db_val('SELECT url FROM bookmarks WHERE id = ?', [$targetId], '');
                    $newUrl = (string) $prepared['url'];
                    $urlChanged = $oldUrl !== '' && $oldUrl !== $newUrl;
                    $hostChanged = $urlChanged && bn_url_host($oldUrl) !== bn_url_host($newUrl);

                    $sql = 'UPDATE bookmarks SET title = ?, url = ?, url_key = ?, category_id = ?, tags = ?, description = ?,'
                        . ' note = ?, is_private = ?, icon_url = ?'
                        . ($urlChanged ? ', status = -1, last_checked = 0' : '')
                        . ($hostChanged ? ", icon_local = ''" : '')
                        . ' WHERE id = ?';
                    $ok = db_query($sql, [
                        $prepared['title'], $newUrl, $prepared['url_key'],
                        $prepared['category_id'], $prepared['tags'],
                        $prepared['description'], $prepared['note'], $prepared['is_private'],
                        $prepared['icon_url'], $targetId,
                    ]);
                    if ($ok !== false) {
                        bn_tags_sync($targetId, (string) ($prepared['tags'] ?? ''));
                        $stat['success']++;
                    } else {
                        $stat['failed']++;
                    }
                    continue;
                }
                // keep 模式：落到下面当新记录插入
            }

            $newId = bn_import_insert($prepared, $batchId);
            if ($newId > 0) {
                $stat['success']++;
                if ($key !== '') {
                    $urlMap[$key] = $newId;
                }
            } else {
                $stat['failed']++;
            }
        }
        db_commit_or_fail('导入书签');
    } catch (Throwable $e) {
        db_rollback();
        $stat['error'] = $e->getMessage();
        bn_log_error('导入', '导入失败：' . $e->getMessage(), ['batch' => $batchId]);
        // 分批提交时前面可能已经写入了部分标签，缓存也要失效
        bn_forget_tag_counts();
        // 保留 import_batch_id，用户可以「撤销上次导入」把这一批删掉
        return $stat;
    }

    // 全部成功：清空本批的批次标记
    db_exec('UPDATE bookmarks SET import_batch_id = \'\' WHERE import_batch_id = ?', [$batchId]);
    if (function_exists('bn_forget_tag_counts')) {
        bn_forget_tag_counts();
    }
    return $stat;
}

/** 按批次号撤销一次导入，返回删除条数 */
function bn_import_undo(string $batchId): int
{
    if (!preg_match('#^imp-[0-9]{14}-[a-f0-9]{8}$#', $batchId)) {
        return 0;
    }
    $ids = [];
    foreach (db_fetch_all(db_query('SELECT id FROM bookmarks WHERE import_batch_id = ?', [$batchId])) as $row) {
        $ids[] = (int) $row['id'];
    }
    if ($ids === []) {
        return 0;
    }

    $removed = 0;
    db_begin();
    try {
        // 一条 DELETE 删完整批。原来是先取出 id 再逐条 DELETE：撤销一次 5000 条的
        // 失败导入就是 5000 次 prepare + execute（还在同一个事务里）。
        $removed = (int) db_exec('DELETE FROM bookmarks WHERE import_batch_id = ?', [$batchId]);
        db_commit_or_fail('撤销导入');
    } catch (Throwable $e) {
        db_rollback();
        bn_log_error('导入', '撤销导入失败：' . $e->getMessage());
        return 0;
    }

    if ($removed > 0) {
        // 标签关联按 id 批量清（这批记录已经不在 bookmarks 里了，留着就是孤儿行）
        bn_tags_delete_for_bookmarks($ids);
        // 一次扫目录 + 一次查引用，比逐条 bn_delete_icon_if_orphan() 快一个量级
        bn_clean_orphan_icons();
        bn_forget_tag_counts();
    }
    return $removed;
}

/** 当前还残留的导入批次号（导入中途失败才会有，用于展示「撤销上次导入」按钮） */
function bn_last_import_batch(): string
{
    $v = db_val('SELECT import_batch_id FROM bookmarks WHERE import_batch_id <> \'\' ORDER BY id DESC LIMIT 1', [], '');
    return is_string($v) ? $v : '';
}

/**
 * 处理一次完整的上传导入：校验上传 → 读内容 → 删临时文件 → 识别格式 → 解析 → 执行。
 *
 * @return array{ok: bool, msg: string, stat: array}
 */
function bn_import_from_upload(string $field, string $format, string $dupMode): array
{
    $empty = ['total' => 0, 'success' => 0, 'skipped' => 0, 'failed' => 0, 'duplicate' => 0,
              'batch_id' => '', 'atomic' => true, 'backup' => '', 'error' => ''];

    [$tmp, $err] = bn_check_upload($field, bn_upload_max_bytes());
    if ($tmp === null) {
        return ['ok' => false, 'msg' => $err, 'stat' => $empty];
    }
    $filename = bn_scalar_string($_FILES[$field]['name'] ?? '');
    $content = (string) @file_get_contents($tmp);
    @unlink($tmp);   // 临时文件用完即删，绝不留到磁盘上

    if ($content === '') {
        return ['ok' => false, 'msg' => '文件内容为空，或者超出了服务器允许的上传大小', 'stat' => $empty];
    }

    $format = in_array($format, array_keys(bn_import_formats()), true)
        ? $format
        : bn_detect_format($filename, $content);

    $records = bn_import_parse_content($content, $format);
    if ($records === []) {
        return ['ok' => false, 'msg' => '没有从文件里解析出任何书签，请确认格式是否选对', 'stat' => $empty];
    }

    $stat = bn_import_run($records, $dupMode);
    if ($stat['error'] !== '') {
        return ['ok' => false, 'msg' => '导入失败：' . $stat['error'], 'stat' => $stat];
    }
    return ['ok' => true, 'msg' => '导入完成', 'stat' => $stat];
}

// ===========================================================================
// 5. 导出
// ===========================================================================

/** 取出所有未删除的书签（带分类名），按主页同样的排序规则 */
function bn_export_rows(): array
{
    // 和流式导出共用同一条 SQL：原来这里把整段 SELECT / JOIN / ORDER BY 又抄了一遍，
    // 改排序规则时必须记得改两处。
    return db_fetch_all(db_query(bn_export_sql()));
}

/** 按分类分组（未分类排最后） */
function bn_export_group(array $rows): array
{
    $groups = [];
    foreach ($rows as $r) {
        $cat = mb_trim((string) $r['category_name']);
        if ($cat === '') {
            $cat = '未分类';
        }
        $groups[$cat][] = $r;
    }
    // 把「未分类」挪到末尾
    if (isset($groups['未分类'])) {
        $uncat = $groups['未分类'];
        unset($groups['未分类']);
        $groups['未分类'] = $uncat;
    }
    return $groups;
}

/**
 * 导出的公共 SQL：未删除的书签，按主页同样的排序规则。
 * 流式导出逐行取，不把整表读进内存。
 */
function bn_export_sql(): string
{
    return 'SELECT b.*, COALESCE(c.name, \'\') AS category_name'
        . ' FROM bookmarks b LEFT JOIN categories c ON c.id = b.category_id'
        . ' WHERE b.deleted_at = 0'
        . ' ORDER BY b.is_pinned DESC, b.click_count DESC, b.created_at DESC';
}

/**
 * JSON 导出（含私有书签，页面会提醒注意保管）。
 * 逐条 json_encode 后直接输出，不再拼一个几十 MB 的大字符串。
 */
function bn_export_stream_json(): void
{
    $count = db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0');
    echo '{"version":1,"exported_at":"' . date('c') . '","count":' . $count . ',"bookmarks":[';
    $first = true;
    foreach (db_each(bn_export_sql()) as $r) {
        if (!$first) {
            echo ',';
        }
        $first = false;
        echo (string) json_encode([
            'title'        => (string) $r['title'],
            'url'          => (string) $r['url'],
            'category'     => (string) $r['category_name'],
            'tags'         => (string) $r['tags'],
            'description'  => (string) $r['description'],
            'note'         => (string) $r['note'],
            'is_private'   => (int) $r['is_private'],
            'is_pinned'    => (int) $r['is_pinned'],
            'status'       => (int) $r['status'],
            'click_count'  => (int) $r['click_count'],
            'icon_url'     => (string) $r['icon_url'],
            'color'        => (string) $r['color'],
            'last_visited' => (int) $r['last_visited'],
            'created_at'   => (int) $r['created_at'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    echo ']}';
}

/** HTML（Netscape）导出，私有书签标题加 [私有] 前缀 */
function bn_export_html(): string
{
    $lines = [];
    $lines[] = '<!DOCTYPE NETSCAPE-Bookmark-file-1>';
    $lines[] = '<!-- 由书签导航导出，时间：' . date('Y-m-d H:i:s') . '。标题带 [私有] 前缀的是私有书签，重新导入时会自动识别。 -->';
    $lines[] = '<META HTTP-EQUIV="Content-Type" CONTENT="text/html; charset=UTF-8">';
    $lines[] = '<TITLE>Bookmarks</TITLE>';
    $lines[] = '<H1>Bookmarks</H1>';
    $lines[] = '<DL><p>';
    foreach (bn_export_group(bn_export_rows()) as $cat => $items) {
        $lines[] = '    <DT><H3>' . h($cat) . '</H3>';
        $lines[] = '    <DL><p>';
        foreach ($items as $r) {
            $title = ((int) $r['is_private'] === 1 ? '[私有] ' : '') . (string) $r['title'];
            $attr = ' ADD_DATE="' . (int) $r['created_at'] . '"';
            if ((int) $r['last_visited'] > 0) {
                $attr .= ' LAST_VISIT="' . (int) $r['last_visited'] . '"';
            }
            if ((string) $r['tags'] !== '') {
                $attr .= ' TAGS="' . h((string) $r['tags']) . '"';
            }
            $lines[] = '        <DT><A HREF="' . h((string) $r['url']) . '"' . $attr . '>' . h($title) . '</A>';
            if ((string) $r['description'] !== '') {
                $lines[] = '        <DD>' . h((string) $r['description']);
            }
        }
        $lines[] = '    </DL><p>';
    }
    $lines[] = '</DL><p>';
    return implode("\n", $lines) . "\n";
}

/** Markdown 导出（按分类分组） */
function bn_export_markdown(): string
{
    $out = [];
    $out[] = '# 书签导出';
    $out[] = '';
    $out[] = '> 导出时间：' . date('Y-m-d H:i:s');
    $out[] = '';
    foreach (bn_export_group(bn_export_rows()) as $cat => $items) {
        $out[] = '## ' . $cat;
        $out[] = '';
        foreach ($items as $r) {
            $line = '- [' . (string) $r['title'] . '](' . (string) $r['url'] . ')';
            if ((string) $r['description'] !== '') {
                $line .= ' - ' . (string) $r['description'];
            }
            $out[] = $line;
        }
        $out[] = '';
    }
    return implode("\n", $out);
}

/** CSV 单元格：公式注入防护 + RFC4180 引号转义 */
function bn_csv_cell(string $v): string
{
    // Excel 除了 = + - @ 之外，把以 Tab / CR / LF 开头的内容也可能当作公式/特殊内容，
    // 统一加单引号前缀；引号与换行的转义交给下面的 RFC4180 分支。
    if ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
        $v = "'" . $v;
    }
    if (str_contains($v, ',') || str_contains($v, '"') || str_contains($v, "\n") || str_contains($v, "\r")) {
        return '"' . str_replace('"', '""', $v) . '"';
    }
    return $v;
}

/** CSV 导出：必须带 UTF-8 BOM，换行必须是 \r\n，否则 Excel 打开中文会乱码 */
function bn_export_stream_csv(): void
{
    $head = ['title', 'url', 'category', 'tags', 'description', 'note', 'is_private', 'click_count', 'created_at'];
    echo "\xEF\xBB\xBF" . implode(',', $head) . "\r\n";
    foreach (db_each(bn_export_sql()) as $r) {
        echo implode(',', array_map('bn_csv_cell', [
            (string) $r['title'],
            (string) $r['url'],
            (string) $r['category_name'],
            (string) $r['tags'],
            (string) $r['description'],
            (string) $r['note'],
            (string) (int) $r['is_private'],
            (string) (int) $r['click_count'],
            date('Y-m-d H:i:s', (int) $r['created_at']),
        ])) . "\r\n";
    }
}

/**
 * 直接输出下载响应并结束请求。
 * 调用它之前不能有任何输出，否则 Content-Disposition 头会发不出去。
 *
 * 注意：不再计算 Content-Length（流式输出做不到），浏览器会按 chunked 接收。
 * 也正因为流式，几十 MB 的导出不会再撞 memory_limit。
 */
function bn_export_download(string $format): void
{
    $map = [
        'json'     => ['json', 'application/json'],
        'html'     => ['html', 'text/html'],
        'markdown' => ['md', 'text/markdown'],
        'csv'      => ['csv', 'text/csv'],
    ];
    if (!isset($map[$format])) {
        $format = 'json';
    }
    [$ext, $mime] = $map[$format];

    if (!headers_sent()) {
        header('Content-Type: ' . $mime . '; charset=UTF-8');
        header('Content-Disposition: attachment; filename="bookmarks-' . date('Ymd') . '.' . $ext . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
    }

    match ($format) {
        'csv'      => bn_export_stream_csv(),
        'html'     => print(bn_export_html()),
        'markdown' => print(bn_export_markdown()),
        default    => bn_export_stream_json(),
    };
    exit;
}
