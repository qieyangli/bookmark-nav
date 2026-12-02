<?php
/**
 * api_actions/enrich_one.php —— 批量补图标：每次只处理一条
 *
 * 参数：after_id —— 游标，只找 id 比它大的；从 0 开始
 * 返回：{processed, title, icon_url, icon_local, ok_fetch, msg, remaining, done}
 *   processed 是这次处理的书签 id，前端拿它当新游标；
 *   done=true 表示后面没有待处理的了。
 *
 * 之所以一次只做一条：抓取要发 HTTP 请求，一次做多了必然超时，
 * 交给前端循环调用，中途关页面也不会把一条做成半截。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

api_require_auth(true);

// 抓取功能被后台关掉时直接结束，别让前端循环把每条缺失图标都空跑一遍。
if (!setting_bool('fetch_meta_enabled', true)) {
    bn_json_ok([
        'processed' => 0,
        'done'      => true,
        'remaining' => 0,
        'ok_fetch'  => false,
        'msg'       => '管理员已关闭「自动获取网站信息」功能',
    ], '已关闭抓取');
}

$afterId = api_int('after_id', 0);

// 「缺图标」的判定要包含两类：
//   1) icon_url 和 icon_local 都空 —— 压根没抓到过；
//   2) icon_url 指向 .svg —— 早期解析把 rel="mask-icon" 误当成网站图标写进去的，
//      那些基本都是单色遮罩图，浏览器当 favicon 显示会是一块黑，等于没有。
// 只判空的话第 2 类会永远卡在那儿，再怎么点「抓取缺失图标」都轮不到。
$bnMissingCond = 'deleted_at = 0 AND icon_local = \'\''
    . ' AND (icon_url = \'\' OR icon_url LIKE \'%.svg\' OR icon_url LIKE \'%.svg?%\')';

$sql = 'SELECT id, url, title, description FROM bookmarks'
    . ' WHERE ' . $bnMissingCond . ' AND id > ?'
    . ' ORDER BY id ASC LIMIT 1';
$row = db_row($sql, [$afterId]);

if ($row === null) {
    bn_json_ok([
        'processed'  => 0,
        'done'       => true,
        'remaining'  => 0,
        'ok_fetch'   => false,
        'msg'        => '没有待处理的书签了',
    ], '全部处理完');
}

$id = (int) $row['id'];
$url = (string) $row['url'];

$meta = fetch_meta($url);
$okFetch = !empty($meta['ok']);

$iconUrl = (string) ($meta['icon_url'] ?? '');
$iconLocal = (string) ($meta['icon_local'] ?? '');
$title = (string) $row['title'];
$desc = (string) $row['description'];

// 只补空白字段，绝不覆盖用户自己写的标题和简介
if ($okFetch) {
    if ($title === '' && (string) ($meta['title'] ?? '') !== '') {
        $title = (string) $meta['title'];
    }
    if ($desc === '' && (string) ($meta['description'] ?? '') !== '') {
        $desc = (string) $meta['description'];
    }
}

db_exec(
    'UPDATE bookmarks SET icon_url = ?, icon_local = ?, title = ?, description = ? WHERE id = ?',
    [$iconUrl, $iconLocal, $title, $desc, $id]
);

// 只数「游标之后」还剩多少：前端是逐条向后遍历的，重算全表既慢又没意义。
// 原来这里是 COUNT(*) 全表（还带 LIKE '%.svg'），补 1000 条就会跑 1000 次全表扫描。
$remaining = db_int('SELECT COUNT(*) FROM bookmarks WHERE ' . $bnMissingCond . ' AND id > ?', [$id]);

bn_json_ok([
    'processed'  => $id,
    'title'      => $title,
    'icon_url'   => $iconUrl,
    'icon_local' => $iconLocal,
    'ok_fetch'   => $okFetch,
    'msg'        => (string) ($meta['msg'] ?? ''),
    'remaining'  => max(0, $remaining),
    'done'       => $remaining === 0,
], $okFetch ? '已抓取' : '抓取失败，已跳过');
