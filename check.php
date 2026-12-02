<?php
/**
 * check.php —— 环境自检 / 故障排查页
 *
 * 用途：
 *   1) 上传完文件后，先开这一页，确认 PHP 版本、扩展、目录权限、数据库都正常；
 *   2) 出问题时看这一页，能直接定位是哪一项不满足。
 *
 * 安全：
 *   - 涉及书签内容的部分（图标诊断、错误日志）只对已登录的管理员显示，
 *     因为这个页面是公开的，不能让游客看到私有书签的标题；
 *   - 清理孤立图标是写操作，要求登录 + CSRF。
 *
 * 上线稳定后可以把这个文件删掉（删了不影响任何功能）。
 */

// 版本守卫必须排在最前：低于 8.4 时后续文件连「解析」都过不了
require_once __DIR__ . '/includes/phpcheck.php';

define('BN_APP', true);

require_once __DIR__ . '/includes/bootstrap.php';

// 本页的第一职责是「数据库坏掉时也能打开」，所以这里用不终止请求的 db_try_connect()
$bnDb = db_try_connect();
$bnDbOk = $bnDb['ok'];
$bnDbError = $bnDb['error'];

// ---------------------------------------------------------------------------
// 安装向导：check.php?c=install
//
// index.php / admin.php 在「尚未安装」时都会跳到这里，controllers/install.php
// 的注释也一直是这么写的 —— 但 check.php 里原来漏了这段分发，导致全新部署时
// 安装入口根本打不开（只会看到环境自检页）。这里只认白名单里的一个值。
// ---------------------------------------------------------------------------
if (isset($_GET['c']) && $_GET['c'] === 'install') {
    require __DIR__ . '/controllers/install.php';
    exit;
}

// 读设置可能失败（比如还没安装），失败就用默认值继续，不能让整页白屏
$bnSiteName = '书签导航';
$bnInstalled = false;
$bnIsAdmin = false;
try {
    $bnSiteName = bn_site_name();
    $bnInstalled = bn_is_installed();
    $bnIsAdmin = bn_is_logged_in();
} catch (Throwable $e) {
    // 没安装时读设置会失败，用默认值继续
}

// 安装完成后，详细环境信息只对管理员显示；游客/攻击者只看到一张提示页。
if ($bnDbOk && $bnInstalled && !$bnIsAdmin) {
    bn_security_headers();
    header('Content-Type: text/html; charset=UTF-8');
    echo bn_error_html('环境自检', '站点已完成安装。详细环境信息只对管理员显示，请先 <a href="index.php?c=login">登录后台</a>。');
    exit;
}

// ---------------------------------------------------------------------------
// POST：清理孤立图标
// ---------------------------------------------------------------------------
$bnFlash = '';
$bnFlashErr = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && bn_scalar_string($_POST['do'] ?? '') === 'clean_icons') {
    if (!$bnIsAdmin) {
        $bnFlashErr = '需要登录后才能清理图标。';
    } elseif (!bn_verify_csrf()) {
        $bnFlashErr = '页面已过期，请刷新后重试。';
    } elseif (!$bnDbOk) {
        $bnFlashErr = '数据库没有连接上，不能清理（怕把还在用的图标删掉）。';
    } else {
        $bnRemoved = bn_clean_orphan_icons();
        $bnFlash = '已清理 ' . (int) $bnRemoved . ' 个孤立图标文件。';
        bn_log_action('settings', 'system', 0, '清理孤立图标 ' . (int) $bnRemoved . ' 个');
    }
}

// 测试本机能不能访问外网 —— 用来区分「代码问题」和「主机封了出站连接」
$bnNetLines = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && bn_scalar_string($_POST['do'] ?? '') === 'test_net') {
    if (!$bnIsAdmin) {
        $bnFlashErr = '需要登录后才能测试。';
    } elseif (!bn_verify_csrf()) {
        $bnFlashErr = '页面已过期，请刷新后重试。';
    } else {
        $bnNetLines = [];
        foreach (['https://www.baidu.com/', 'https://github.com/', 'https://www.qq.com/'] as $bnTarget) {
            $bnR = check_url($bnTarget);
            $bnNetLines[] = [
                'url'   => $bnTarget,
                'code'  => (int) $bnR['http_code'],
                'msg'   => (string) $bnR['msg'],
                'good'  => (int) $bnR['status'] === 1,
            ];
        }
    }
}

// ---------------------------------------------------------------------------
// 自检项
// ---------------------------------------------------------------------------
/** 组装一条自检结果：level = ok / warn / bad */
function bn_ck_item(string $name, string $level, string $detail, string $fix = ''): array
{
    return ['name' => $name, 'level' => $level, 'detail' => $detail, 'fix' => $fix];
}

$bnChecks = [];

// PHP 版本（1.1.0 起硬性要求 8.4+，低于此版本程序会直接给出说明页）
$bnChecks[] = version_compare(PHP_VERSION, BN_MIN_PHP_VERSION, '>=')
    ? bn_ck_item('PHP 版本', 'ok', PHP_VERSION . '（要求 ' . BN_MIN_PHP_VERSION . '+）')
    : bn_ck_item('PHP 版本', 'bad', PHP_VERSION . '，需要 ' . BN_MIN_PHP_VERSION . ' 或更高', '把主机的 PHP 版本切到 8.4 以上');

// HTML5 解析器（PHP 8.4 新增 Dom\HTMLDocument，抓取标题/图标时优先用它）
$bnChecks[] = class_exists('Dom\HTMLDocument')
    ? bn_ck_item('HTML5 解析器', 'ok', 'Dom\HTMLDocument 可用')
    : bn_ck_item('HTML5 解析器', 'warn', 'ext-dom 未开启，抓取元信息会退回正则解析', '在主机面板启用 dom 扩展（推荐）');

// SQLite 扩展
$bnHasPdo = extension_loaded('pdo_sqlite');
$bnHasSqlite3 = extension_loaded('sqlite3');
if ($bnHasPdo || $bnHasSqlite3) {
    $bnChecks[] = bn_ck_item('SQLite 扩展', 'ok', ($bnHasPdo ? 'pdo_sqlite' : '') . ($bnHasPdo && $bnHasSqlite3 ? ' + ' : '') . ($bnHasSqlite3 ? 'sqlite3' : ''));
} else {
    $bnChecks[] = bn_ck_item('SQLite 扩展', 'bad', '都没开启', '在主机面板里启用 pdo_sqlite 或 sqlite3');
}

// 抓取网页用的 HTTP 能力
$bnCanFetch = function_exists('curl_init') || (bool) ini_get('allow_url_fopen');
$bnChecks[] = $bnCanFetch
    ? bn_ck_item('抓取网站信息', 'ok', function_exists('curl_init') ? 'curl' : 'allow_url_fopen')
    : bn_ck_item('抓取网站信息', 'warn', '都没有，抓取标题/图标会失败', '开启 curl 或 allow_url_fopen');

// 多字节字符串：1.1.0 起是硬性依赖（不再提供 polyfill）
$bnChecks[] = extension_loaded('mbstring')
    ? bn_ck_item('mbstring 扩展', 'ok', '已开启')
    : bn_ck_item('mbstring 扩展', 'bad', '未开启，程序无法运行', '在主机面板的 PHP 扩展里勾选 mbstring');

// 目录可写
foreach ([['data', BN_DATA_DIR], ['data/backup', BN_BACKUP_DIR], ['assets/icons', BN_ICON_DIR]] as $bnDir) {
    [$bnLabel, $bnPath] = $bnDir;
    if (!is_dir($bnPath)) {
        $bnChecks[] = bn_ck_item($bnLabel . ' 目录', 'bad', '不存在', '手动建一个空目录，权限 755');
    } elseif (!is_writable($bnPath)) {
        $bnChecks[] = bn_ck_item($bnLabel . ' 目录', 'bad', '不可写', '把权限改成 755（部分主机需要 777）');
    } else {
        $bnChecks[] = bn_ck_item($bnLabel . ' 目录', 'ok', '可写');
    }
}

// 配置文件
if (!is_file(BN_ROOT . '/config/config.php') || !is_readable(BN_ROOT . '/config/config.php')) {
    $bnChecks[] = bn_ck_item('config/config.php', 'bad', '不存在或不可读', '重新上传 config/config.php');
} else {
    $bnChecks[] = bn_ck_item('config/config.php', 'ok', '可读');
}

// 管理员密码
// 注意：真正的哈希在 settings.admin_pass_hash 里（安装时写进去的），
// config.php 里的 ADMIN_PASS_HASH 只是个 __NOT_SET__ 占位符，
// 直接看常量会永远判成「还没设置」。
$bnHasPass = false;
try {
    $bnHasPass = bn_admin_pass_hash() !== '';
} catch (Throwable $e) {
    $bnHasPass = false;
}
$bnChecks[] = $bnHasPass
    ? bn_ck_item('管理员密码', 'ok', '已设置')
    : bn_ck_item('管理员密码', 'warn', '还没设置', '打开首页完成初始设置');

// 数据库
if (!$bnDbOk) {
    $bnChecks[] = bn_ck_item('数据库连接', 'bad', $bnDbError !== '' ? $bnDbError : '连接失败', '检查 data/ 目录权限');
} else {
    $bnChecks[] = bn_ck_item('数据库连接', 'ok', db_driver_label());
}

// 安装状态
$bnChecks[] = $bnInstalled
    ? bn_ck_item('站点安装', 'ok', '已完成')
    : bn_ck_item('站点安装', 'warn', '未完成', '访问首页按提示完成安装');

// 数据库保护
if (is_file(BN_ROOT . '/data/.htaccess')) {
    $bnChecks[] = bn_ck_item('data/ 目录保护', 'ok', '.htaccess 已就位');
} else {
    $bnChecks[] = bn_ck_item('data/ 目录保护', 'bad', '缺少 data/.htaccess', '重新上传 data/.htaccess，否则数据库可能被直接下载');
}

// HTTPS
$bnHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
$bnChecks[] = $bnHttps
    ? bn_ck_item('HTTPS', 'ok', '已启用')
    : bn_ck_item('HTTPS', 'warn', '当前是 HTTP', '登录用的 Cookie 在 HTTPS 下才会带 Secure 标记');

// 上传与环境信息
$bnChecks[] = bn_ck_item('上传上限', 'ok', (string) ini_get('upload_max_filesize') . ' / 单次 ' . (string) ini_get('post_max_size'));
$bnChecks[] = bn_ck_item('时区', 'ok', date_default_timezone_get() . '（站点设置：' . BN_TIMEZONE . '）');
$bnChecks[] = bn_ck_item('服务器', 'ok', (string) ($_SERVER['SERVER_SOFTWARE'] ?? '未知') . ' / ' . PHP_SAPI);

// ---------------------------------------------------------------------------
// 数据库概况
// ---------------------------------------------------------------------------
$bnDbInfo = [];
if ($bnDbOk && $bnInstalled) {
    $bnDbInfo = [
        '驱动'      => db_driver_label(),
        // WAL 模式下未落盘的数据在 -wal 里，两个都要算才接近真实占用
        '文件大小'  => is_file(DB_FILE)
            ? bn_human_size((int) @filesize(DB_FILE) + (int) @filesize(DB_FILE . '-wal'))
            : '—',
        // 用来确认 WAL 到底有没有在这台主机上生效（NFS 之类会静默失败，退回 DELETE）
        '日志模式'  => strtoupper((string) db_val('PRAGMA journal_mode', [], '?')),
        '书签'      => db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0'),
        '回收站'    => db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at > 0'),
        '分类'      => db_int('SELECT COUNT(*) FROM categories'),
        '操作日志'  => db_int('SELECT COUNT(*) FROM logs'),
        '点击记录'  => db_int('SELECT COUNT(*) FROM click_log'),
    ];
}

// ---------------------------------------------------------------------------
// 关键文件版本检查：用来确认「上传的是不是最新代码」
// ---------------------------------------------------------------------------
$bnFileChecks = [
    ['config/config.php', '配置文件'],
    ['includes/bootstrap.php', '统一引导'],
    ['includes/db.php', '数据库层'],
    ['includes/bookmark.php', '书签写入'],
    ['includes/http.php', 'HTTP 请求（逐跳 SSRF 校验）'],
    ['includes/maintenance.php', '收尾任务'],
    ['controllers/home.php', '首页控制器'],
    ['assets/style.css', '前台样式'],
    ['assets/script.js', '前台脚本'],
    ['admin_controllers/dashboard.php', '后台仪表盘'],
    ['api_actions/run_check.php', '链接检测接口'],
    ['api_actions/enrich_one.php', '补图标接口'],
];

// 上传包的「版本戳」：程序版本 + 结构版本 + 关键文件的最新修改时间。
// 比逐个文件找特征字符串可靠：重构改了变量名不会误报，旧文件残留也看得出来。
$bnStamps = [];
foreach ($bnFileChecks as $bnF) {
    $bnFull = BN_ROOT . '/' . $bnF[0];
    $bnStamps[] = [
        'rel'   => $bnF[0],
        'label' => $bnF[1],
        'ok'    => is_file($bnFull) && (int) @filesize($bnFull) > 0,
        'size'  => is_file($bnFull) ? (int) @filesize($bnFull) : 0,
        'time'  => is_file($bnFull) ? (int) @filemtime($bnFull) : 0,
    ];
}
$bnNewestStamp = 0;
foreach ($bnStamps as $bnS) {
    if ($bnS['time'] > $bnNewestStamp) {
        $bnNewestStamp = $bnS['time'];
    }
}

// ---------------------------------------------------------------------------
// 图标诊断（只给管理员看：会查出书签标题）
// ---------------------------------------------------------------------------
$bnIconDiag = [];
$bnIconSamples = [];
if ($bnDbOk && $bnInstalled && $bnIsAdmin) {
    $bnTotal = db_int('SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0');
    $bnLocal = db_int("SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0 AND icon_local <> ''");
    $bnRemote = db_int("SELECT COUNT(*) FROM bookmarks WHERE deleted_at = 0 AND icon_local = '' AND icon_url <> ''");
    $bnIconDiag = [
        'total'  => $bnTotal,
        'local'  => $bnLocal,
        'remote' => $bnRemote,
        'none'   => max(0, $bnTotal - $bnLocal - $bnRemote),
    ];
    // 直接列出「还没有图标」的那些，比列最近 5 条有用得多 ——
    // 一眼就能看到是哪几条、以及它们最终会去请求哪个地址
    $bnIconSamples = db_fetch_all(db_query(
        "SELECT id, title, url, icon_local, icon_url FROM bookmarks"
        . " WHERE deleted_at = 0 AND icon_local = '' AND icon_url = ''"
        . " ORDER BY id DESC LIMIT 15"
    ));
}

// 图标缓存
$bnIconStats = bn_icon_stats();

// 最近错误日志（只给管理员看）
$bnRecentLogs = $bnIsAdmin ? bn_read_recent_logs(5) : [];

$bnLevelText = ['ok' => '正常', 'warn' => '注意', 'bad' => '异常'];
$bnBadCount = 0;
$bnWarnCount = 0;
foreach ($bnChecks as $bnC) {
    if ($bnC['level'] === 'bad') {
        $bnBadCount++;
    } elseif ($bnC['level'] === 'warn') {
        $bnWarnCount++;
    }
}
bn_security_headers();
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>环境自检 - <?= h($bnSiteName) ?></title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; padding: 18px 12px 40px; background: #f5f6f8; color: #1f2430;
         font: 14px/1.65 -apple-system, "Segoe UI", "Microsoft YaHei", sans-serif; }
  .wrap { max-width: 900px; margin: 0 auto; }
  h1 { font-size: 20px; margin: 0 0 4px; }
  .sub { color: #6b7280; font-size: 13px; margin-bottom: 16px; }
  .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 14px 16px; margin-bottom: 14px; }
  .card h2 { font-size: 15px; margin: 0 0 10px; }
  table { width: 100%; border-collapse: collapse; }
  th, td { text-align: left; padding: 7px 8px; border-bottom: 1px solid #f0f1f3; vertical-align: top; font-size: 13px; }
  th { color: #6b7280; font-weight: 600; }
  tr:last-child td { border-bottom: 0; }
  .tag { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; white-space: nowrap; }
  .ok   { background: #e8f7ee; color: #17794a; }
  .warn { background: #fff5e5; color: #9a6100; }
  .bad  { background: #fdecec; color: #b42318; }
  .fix { color: #b42318; font-size: 12px; }
  .muted { color: #9ca3af; }
  .sum { padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; font-weight: 600; }
  .sum.good { background: #e8f7ee; color: #17794a; }
  .sum.warn { background: #fff5e5; color: #9a6100; }
  .sum.bad  { background: #fdecec; color: #b42318; }
  .flash { padding: 10px 14px; border-radius: 8px; margin-bottom: 14px; }
  .flash.ok  { background: #e8f7ee; color: #17794a; }
  .flash.err { background: #fdecec; color: #b42318; }
  .btn { display: inline-block; padding: 6px 14px; border: 1px solid #d0d5dd; border-radius: 8px;
         background: #fff; cursor: pointer; font-size: 13px; }
  .btn:hover { background: #f9fafb; }
  code { background: #f3f4f6; padding: 1px 5px; border-radius: 4px; font-size: 12px; }
  pre { background: #f8f9fa; border: 1px solid #eef0f2; border-radius: 8px; padding: 10px; overflow: auto;
        font-size: 12px; line-height: 1.5; margin: 0; }
  .preview { width: 18px; height: 18px; object-fit: contain; vertical-align: middle; }
  .nowrap { white-space: nowrap; }
</style>
</head>
<body>
<div class="wrap">

  <h1>环境自检</h1>
  <div class="sub"><?= h($bnSiteName) ?> · v<?= h(BN_VERSION) ?> · PHP <?= h(PHP_VERSION) ?> · <?= h(date('Y-m-d H:i:s')) ?></div>

  <?php if ($bnFlash !== ''): ?><div class="flash ok"><?= h($bnFlash) ?></div><?php endif; ?>
  <?php if ($bnFlashErr !== ''): ?><div class="flash err"><?= h($bnFlashErr) ?></div><?php endif; ?>

  <?php if ($bnBadCount > 0): ?>
    <div class="sum bad">发现 <?= (int) $bnBadCount ?> 项异常，站点可能无法正常工作，请看下面标红的行。</div>
  <?php elseif ($bnWarnCount > 0): ?>
    <div class="sum warn">全部关键项正常，有 <?= (int) $bnWarnCount ?> 项可以优化。</div>
  <?php else: ?>
    <div class="sum good">全部检查通过，站点运行环境没有问题。</div>
  <?php endif; ?>

  <div class="card">
    <h2>运行环境</h2>
    <table>
      <thead><tr><th style="width:180px">检查项</th><th style="width:70px">状态</th><th>详情</th></tr></thead>
      <tbody>
      <?php foreach ($bnChecks as $bnC): ?>
        <tr>
          <td><?= h($bnC['name']) ?></td>
          <td class="nowrap"><span class="tag <?= h($bnC['level']) ?>"><?= h($bnLevelText[$bnC['level']] ?? '') ?></span></td>
          <td>
            <?= h($bnC['detail']) ?>
            <?php if ($bnC['level'] === 'bad' && $bnC['fix'] !== ''): ?>
              <div class="fix">处理办法：<?= h($bnC['fix']) ?></div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($bnDbInfo !== []): ?>
  <div class="card">
    <h2>数据库概况</h2>
    <table>
      <tbody>
      <?php foreach ($bnDbInfo as $bnK => $bnV): ?>
        <tr><th style="width:180px"><?= h((string) $bnK) ?></th><td><?= h((string) $bnV) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>版本与文件完整性</h2>
    <table>
      <tbody>
        <tr><th style="width:180px">程序版本</th><td><code><?= h(BN_VERSION) ?></code></td></tr>
        <tr><th>数据库结构版本</th><td><code><?= (int) BN_SCHEMA_VERSION ?></code><?= $bnDbOk && $bnInstalled ? '（库内：<code>' . (int) db_int('PRAGMA user_version') . '</code>）' : '' ?></td></tr>
        <tr><th>关键文件最新时间</th><td><?= $bnNewestStamp > 0 ? h(date('Y-m-d H:i:s', $bnNewestStamp)) : '—' ?></td></tr>
      </tbody>
    </table>
    <p class="muted" style="margin:10px 0 8px">下面只检查「文件在不在、是不是空的」。有缺失的说明上传不完整，重新传那个文件即可。</p>
    <table>
      <tbody>
      <?php foreach ($bnStamps as $bnS): ?>
        <tr>
          <td style="width:70px"><span class="tag <?= $bnS['ok'] ? 'ok' : 'bad' ?>"><?= $bnS['ok'] ? '正常' : '缺失' ?></span></td>
          <td>
            <?= h($bnS['label']) ?>
            <div class="muted"><code><?= h($bnS['rel']) ?></code><?php if ($bnS['ok']): ?> · <?= h(bn_human_size($bnS['size'])) ?> · <?= h(date('Y-m-d H:i', $bnS['time'])) ?><?php else: ?>（文件不存在或为空）<?php endif; ?></div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <h2>图标缓存</h2>
    <p style="margin:0 0 10px">
      目录 <code>assets/icons</code>：
      <?= (int) $bnIconStats['count'] ?> 个文件，共 <?= h(bn_human_size((int) $bnIconStats['bytes'])) ?>。
      <?php if (!$bnIconStats['exists']): ?><span class="tag bad">目录不存在</span><?php endif; ?>
    </p>
    <?php if ($bnIsAdmin): ?>
      <form method="post" action="check.php">
        <?= bn_csrf_field() ?>
        <input type="hidden" name="do" value="clean_icons">
        <button type="submit" class="btn">清理孤立图标</button>
        <span class="muted" style="margin-left:8px">删除没有任何书签在用的图标文件</span>
      </form>
    <?php else: ?>
      <p class="muted" style="margin:0">登录后才能清理。</p>
    <?php endif; ?>
  </div>

  <?php if ($bnIsAdmin && $bnIconDiag !== []): ?>
  <div class="card">
    <h2>磁贴图标诊断</h2>
    <table>
      <tbody>
        <tr><th style="width:220px">未删除书签</th><td><?= (int) $bnIconDiag['total'] ?> 条</td></tr>
        <tr><th>有本地图标</th><td><?= (int) $bnIconDiag['local'] ?> 条</td></tr>
        <tr><th>有远程图标地址</th><td><?= (int) $bnIconDiag['remote'] ?> 条</td></tr>
        <tr><th>两者都没有（靠站点 favicon 兜底）</th><td><?= (int) $bnIconDiag['none'] ?> 条</td></tr>
      </tbody>
    </table>
    <?php if ($bnIconSamples !== []): ?>
      <h2 style="margin-top:16px">还没有图标的书签（最多 15 条）</h2>
      <p class="muted" style="margin:0 0 8px">
        这些书签既没有抓到 &lt;link rel="icon"&gt;，本地也没有存图标，只能靠站点根目录的 /favicon.ico 兜底。
        预览是浏览器真实加载的结果 —— 打不开就说明那个站点确实没给。
      </p>
      <table>
        <thead><tr><th style="width:60px">预览</th><th>编号 / 标题 / 地址</th><th style="width:240px">会去请求的图标</th></tr></thead>
        <tbody>
        <?php foreach ($bnIconSamples as $bnS): ?>
          <?php
          $bnSUrl = (string) $bnS['url'];
          $bnSLocal = (string) $bnS['icon_local'];
          $bnSRemote = (string) $bnS['icon_url'];
          $bnSFav = bn_site_favicon($bnSUrl);
          $bnSPrimary = $bnSLocal !== '' ? bn_icon_url($bnSLocal) : ($bnSRemote !== '' ? $bnSRemote : $bnSFav);
          ?>
          <tr>
            <td><?php if ($bnSPrimary !== ''): ?><img class="preview" src="<?= h($bnSPrimary) ?>" alt="" referrerpolicy="no-referrer" loading="lazy"><?php else: ?><span class="muted">🔗</span><?php endif; ?></td>
            <td>
              <span class="muted">#<?= (int) $bnS['id'] ?></span>
              <?= h((string) $bnS['title']) ?>
              <div class="muted" style="word-break:break-all"><?= h($bnSUrl) ?></div>
            </td>
            <td class="muted" style="word-break:break-all">
              <?= $bnSLocal !== '' ? '本地：' . h($bnSLocal) : ($bnSRemote !== '' ? '远程：' . h($bnSRemote) : '兜底：' . h($bnSFav)) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($bnIsAdmin): ?>
  <div class="card">
    <h2>最近错误日志</h2>
    <?php if ($bnRecentLogs === []): ?>
      <p class="muted" style="margin:0">还没有错误记录，很好。</p>
    <?php else: ?>
      <pre><?= h(implode("\n", $bnRecentLogs)) ?></pre>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($bnIsAdmin): ?>
  <div class="card">
    <h2>外网连通性测试</h2>
    <p class="muted" style="margin:0 0 10px">
      用后台「检测所有链接」同一套逻辑，测试几个大站能不能连通。<br>
      如果这里全是「无法检测」，说明是主机封了出站 HTTP 请求，不是代码问题 —— 那种情况下链接检测功能在你这台机器上没法用。
    </p>
    <form method="post" action="check.php">
      <?= bn_csrf_field() ?>
      <input type="hidden" name="do" value="test_net">
      <button type="submit" class="btn">开始测试</button>
    </form>
    <?php if (is_array($bnNetLines)): ?>
      <table style="margin-top:12px">
        <tbody>
        <?php foreach ($bnNetLines as $bnN): ?>
          <tr>
            <td style="width:70px"><span class="tag <?= $bnN['good'] ? 'ok' : 'bad' ?>"><?= $bnN['good'] ? '通' : '不通' ?></span></td>
            <td><?= h($bnN['url']) ?></td>
            <td class="nowrap"><?= h($bnN['msg']) ?>（HTTP <?= (int) $bnN['code'] ?>）</td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>下一步</h2>
    <p style="margin:0 0 8px">
      环境没问题的话，<a href="index.php">回到首页</a>，或者 <a href="admin.php">进入后台</a>。
      <?php if (!$bnInstalled): ?>站点还没安装，<a href="check.php?c=install">去完成首次安装</a>。<?php endif; ?>
    </p>
    <p class="muted" style="margin:0">这个页面是公开的（书签相关内容只有登录后才显示）。站点稳定运行后可以直接删掉 check.php。</p>
  </div>

</div>
</body>
</html>
