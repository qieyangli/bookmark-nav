<?php
/**
 * tests/ua_filter_test.php —— UA 分类器单测
 *
 * 运行：php tests/ua_filter_test.php
 * 退出码：0 全部通过；1 有失败。
 *
 * 覆盖三类：
 *   1) 真实浏览器 UA → true（应计数）
 *   2) 爬虫/脚本/监控/预览/AI UA → false（不计数）
 *   3) UA 缺失、空串、超长、含控制字符、只有 Mozilla 壳子 → false
 */

declare(strict_types=1);
require_once __DIR__ . '/../includes/ua_filter.php';

$cases = [
    // ---------- 真实浏览器 ----------
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', true, 'Chrome 131 / Windows'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15', true, 'Safari / macOS'],
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1', true, 'Safari / iPhone'],
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:130.0) Gecko/20100101 Firefox/130.0', true, 'Firefox / Windows'],
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', true, 'Edge / Windows'],
    ['Mozilla/5.0 (Linux; Android 11; Nokia G50) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.6312.0 Mobile Safari/537.36', true, 'Chrome / Android'],
    ['Mozilla/5.0 (Linux; Android 10; CUBOT X19) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.120 Mobile Safari/537.36', true, '机型名含 CUBOT，不应误判'],
    ['Mozilla/5.0 (Windows NT 6.1; Trident/7.0; rv:11.0) like Gecko', true, 'IE 11'],
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.6099.119 Mobile/15E148 Safari/604.1', true, 'Chrome iOS'],
    ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chromium/120.0.6099.0 Safari/537.36', true, 'Chromium'],

    // ---------- 爬虫 / 脚本 / 监控 ----------
    ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', false, 'Googlebot'],
    ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', false, 'bingbot'],
    ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.4; +https://openai.com/gptbot)', false, 'GPTBot'],
    ['Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', false, 'ClaudeBot'],
    ['curl/8.13.0', false, 'curl'],
    ['python-requests/2.31.0', false, 'python-requests'],
    ['python-httpx/0.28.1', false, 'python-httpx'],
    ['PostmanRuntime/7.36.0', false, 'Postman'],
    ['Wget/1.21.3', false, 'wget'],
    ['UptimeRobot/2.0', false, '监控探针'],
    ['Pingdom.com_bot_version_1.4', false, 'Pingdom'],
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0.0.0 Safari/537.36', false, 'HeadlessChrome'],
    ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', false, '社交预览'],
    ['TelegramBot (like TwitterBot)', false, 'IM 预览'],
    ['Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', false, 'SEO 爬虫'],

    // ---------- 异常 / 缺失 ----------
    ['', false, '空串'],
    ['   ', false, '空白'],
    [null, false, 'null'],
    ['Mozilla/5.0', false, '只有 Mozilla 壳子，无引擎标记'],
    ['Mozilla/5.0 (compatible; SomeRandomClient)', false, '无引擎标记'],
    ["Mozilla/5.0 (Windows NT 10.0)\x01 AppleWebKit/537.36 Chrome/131.0", false, '含控制字符'],
    ['Mozilla/5.0 (' . str_repeat('A', 600) . ') Chrome/131.0', false, '超长 UA'],
];

$pass = 0;
$fail = 0;
$lines = [];
foreach ($cases as $i => [$ua, $expected, $desc]) {
    $actual = bn_ua_is_browser($ua);
    $ok = $actual === $expected;
    if ($ok) {
        $pass++;
        $lines[] = sprintf("  [ OK ] %-2d %-32s 期望 %-5s 实际 %s", $i + 1, $desc, $expected ? 'true' : 'false', $actual ? 'true' : 'false');
    } else {
        $fail++;
        $lines[] = sprintf("  [FAIL] %-2d %-32s 期望 %-5s 实际 %s", $i + 1, $desc, $expected ? 'true' : 'false', $actual ? 'true' : 'false');
    }
}

echo "UA 分类器测试：共 " . count($cases) . " 例，通过 {$pass}，失败 {$fail}\n";
echo implode("\n", $lines) . "\n";

exit($fail === 0 ? 0 : 1);
