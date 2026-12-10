<?php
/**
 * includes/ua_filter.php —— 判断 User-Agent 是否来自真实浏览器
 *
 * 只服务于「点击计数」：只有真实浏览器的点击才递增 bookmarks.click_count。
 * 爬虫、脚本、监控探针、社交预览抓取、AI 抓取，以及 UA 缺失/异常，一律不计。
 *
 * 判定顺序（先排后认）：
 *   1) 空值、超长、含控制字符 → 不是浏览器
 *   2) 命中已知爬虫/工具/监控关键词 → 不是浏览器
 *   3) 必须同时满足：以 Mozilla/ 开头，且带浏览器引擎标记
 *
 * 说明：这不是安全边界，只是统计口径。UA 可以伪造，因此这里只做「明显不是浏览器」的排除，
 * 不做「一定可信」的保证。私有书签、鉴权、跳转等逻辑不依赖本函数。
 *
 * 本文件不依赖数据库/配置，CLI 下单测友好（tests/ua_filter_test.php）。
 */

if (!defined('BN_APP') && PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

/**
 * 已知非浏览器 UA 的关键词（全部小写）。
 * 命中任意一个即判定为非浏览器：宁可少计，也不要把爬虫算成读者。
 */
function bn_ua_bot_keywords(): array
{
    static $kw = [
        // 通用爬虫 / 抓取框架
        'googlebot', 'bingbot', 'baiduspider', 'yandex', 'sogou web spider', '360spider', 'bytespider',
        'applebot', 'duckduckbot', 'slurp', 'teoma', 'exabot', 'ia_archiver', 'archive.org_bot',
        'crawler', 'spider', 'scraper', 'scrapy', 'heritrix', 'nutch',
        // AI 抓取
        'gptbot', 'chatgpt-user', 'oai-searchbot', 'claudebot', 'anthropic-ai', 'perplexitybot',
        'ccbot', 'petalbot', 'amazonbot', 'google-extended', 'meta-externalagent', 'cohere',
        // 命令行 / HTTP 客户端 / 自动化
        'curl/', 'wget/', 'python', 'aiohttp', 'httpx', 'python-requests', 'requests/',
        'go-http-client', 'okhttp', 'java/', 'libwww-perl', 'apache-httpclient', 'httpclient',
        'axios', 'node-fetch', 'postman', 'insomnia', 'powershell', 'winhttp', 'aria2',
        'headlesschrome', 'headless', 'phantomjs', 'selenium', 'puppeteer', 'playwright',
        'lighthouse', 'pagespeed', 'chrome-lighthouse',
        // 监控 / 探针
        'uptimerobot', 'pingdom', 'statuscake', 'site24x7', 'datadog', 'zabbix', 'nagios',
        'freshping', 'better uptime', 'betteruptime', 'monitis', 'check_http', 'nagios-plugins',
        // 社交 / 预览 / 校验
        'facebookexternalhit', 'twitterbot', 'telegrambot', 'slackbot', 'discordbot',
        'linkedinbot', 'embedly', 'quora link preview', 'outbrain',
        'vkshare', 'w3c_validator', 'feedfetcher', 'feedly',
        // SEO 审计
        'ahrefs', 'semrush', 'mj12', 'dotbot', 'screaming frog', 'dataforseo', 'serpstat',
        // 安全扫描
        'sqlmap', 'nikto', 'nmap', 'masscan', 'zgrab', 'nuclei', 'acunetix', 'nessus',
    ];
    return $kw;
}

/** 真实浏览器至少要有其中一个引擎/产品标记 */
function bn_ua_browser_tokens(): array
{
    static $tokens = [
        'chrome/', 'crios/', 'chromium/', 'safari/', 'firefox/', 'fxios/',
        'edg/', 'edga/', 'edgios/', 'opr/', 'opera', 'msie', 'trident/', 'gecko/',
    ];
    return $tokens;
}

/**
 * UA 是否来自真实浏览器（点击计数用）。
 */
function bn_ua_is_browser(?string $ua): bool
{
    $ua = trim((string) $ua);

    // 1) 空 / 超长 / 控制字符：格式异常，不计
    if ($ua === '' || strlen($ua) > 512) {
        return false;
    }
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $ua) === 1) {
        return false;
    }

    $low = strtolower($ua);

    // 2) 已知爬虫/工具关键词
    foreach (bn_ua_bot_keywords() as $kw) {
        if (str_contains($low, $kw)) {
            return false;
        }
    }
    // 单词级 bot/crawler/spider：避免把 CUBOT 之类机型名误判
    if (preg_match('/(?:^|[^a-z])(bot|crawler|spider|slurp|scraper)(?:[^a-z]|$)/', $low) === 1) {
        return false;
    }

    // 3) 必须是 Mozilla/ 开头，并带浏览器引擎标记
    if (!str_starts_with($low, 'mozilla/')) {
        return false;
    }
    foreach (bn_ua_browser_tokens() as $token) {
        if (str_contains($low, $token)) {
            return true;
        }
    }
    return false;
}
