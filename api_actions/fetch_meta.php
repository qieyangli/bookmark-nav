<?php
/**
 * api_actions/fetch_meta.php —— 获取网站元信息（API 入口）
 *
 * 直接复用前台那个控制器，保证 index.php?c=fetch_meta 和 api.php?action=fetch_meta
 * 两条路的行为（登录校验 / CSRF / 限速 / 防 SSRF / 返回结构）一模一样，不会各写一套跑偏。
 * 控制器内部会自己调用 bn_json_ok() 输出并结束请求。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

// 注意路径层级：__DIR__ 是 htdocs/api_actions，往上一级才是 htdocs。
// 早先这里写成了往上两级，路径跑到了站点根目录之外，被 open_basedir 直接拦掉，
// 表现为每次点「抓取」都报 open_basedir restriction in effect。
// 现在优先用 config.php 里算好的 BN_ROOT（绝对路径，不含任何回退段）。
$bnFetchController = (defined('BN_ROOT') ? BN_ROOT : dirname(__DIR__)) . '/controllers/fetch_meta.php';
if (!is_file($bnFetchController)) {
    bn_json(false, '抓取接口不完整：缺少 controllers/fetch_meta.php', null, 500);
}
require $bnFetchController;
