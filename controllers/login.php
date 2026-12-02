<?php
/**
 * controllers/login.php —— 登录页 + 退出登录
 *
 * 由 index.php 的 login / logout 两个路由共用。
 *
 * 防死循环规则（需求第 10 章）：
 *   - 登录页自身不做「必须登录」检查；
 *   - 已经登录的人访问登录页 → 直接去后台仪表盘；
 *   - 登录成功后的跳转目标从 redirect 参数来，但一定过 bn_safe_redirect()：
 *     只允许站内路径（以 / 开头、不含 //），且不允许指向 login / logout / api.php，
 *     任何不合法的情况一律回后台仪表盘。
 *
 * 登录页设计（需求 10.1）：居中卡片，PC 约 360px，移动端占满；
 *   用户名 + 密码两个输入框，**没有「记住我」**；
 *   登录失败保留用户名、清空密码并把焦点放回密码框，错误提示显示在表单下方一行红字；
 *   提交按钮占满卡片宽度；底部一行小字「还没有安装？访问 check.php」。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

// ---------------------------------------------------------------------------
// 退出登录
// ---------------------------------------------------------------------------
if (bn_scalar_string($_GET['c'] ?? '') === 'logout') {
    bn_logout();
    bn_redirect('index.php');
}

// ---------------------------------------------------------------------------
// 已登录的人不需要看登录页
// ---------------------------------------------------------------------------
if (bn_is_logged_in()) {
    bn_redirect('admin.php?c=dashboard');
}

$bnRedirect = bn_safe_redirect(isset($_GET['redirect']) && is_string($_GET['redirect']) ? $_GET['redirect'] : null);
$bnUsername = bn_admin_user();
$bnError = '';
$bnNotice = '';
if (isset($_GET['installed'])) {
    $bnNotice = '安装完成，请使用刚才设置的用户名和密码登录。';
} elseif (isset($_GET['restored'])) {
    $bnNotice = '恢复成功，请重新登录。';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $bnUsername = mb_trim(bn_scalar_string($_POST['username'] ?? ''));
    $bnPassword = bn_scalar_string($_POST['password'] ?? '');

    if (!bn_verify_csrf()) {
        $bnError = '页面已过期，请刷新后重试';
    } elseif (bn_login($bnUsername, $bnPassword)) {
        // bn_login() 内部失败时会 sleep(1)，成功后写 Cookie。
        // 登录成功后顺手做一次自动备份（距上次不足 1 小时会自己跳过，见 includes/backup.php）。
        if (function_exists('bn_backup_maybe_on_login')) {
            bn_backup_maybe_on_login();
        }
        bn_redirect($bnRedirect);
    } else {
        $bnError = '用户名或密码不正确';
    }
    // 失败时保留用户名、丢弃密码（密码框在 HTML 里不填 value）
}

// 登录页要跟随「系统设置 → 外观设置 → 主题色」，这里取一次色值
$bnPrimary = '#4a7cff';
foreach (bn_color_items() as $bnCi) {
    if ($bnCi['key'] === bn_theme_color() && preg_match('/^#[0-9a-fA-F]{3,8}$/', $bnCi['hex']) === 1) {
        $bnPrimary = $bnCi['hex'];
        break;
    }
}

if (!headers_sent()) {
    header('Content-Type: text/html; charset=UTF-8');
}
bn_security_headers();
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme-color="<?= h(bn_theme_color()) ?>" data-theme-default="<?= h(bn_default_theme()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<title>登录 · <?= h(bn_site_name()) ?></title>
<?= bn_theme_boot_script(false) ?>
<style>
/* 登录页自带样式：即使 assets/ 还没上传也能正常显示 */
:root{--login-primary:<?= h($bnPrimary) ?>}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f5f6f8;color:#333;
  font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;font-size:14px;line-height:1.7}
.card{background:#fff;border-radius:12px;box-shadow:0 4px 24px rgba(0,0,0,.08);padding:28px;width:100%;max-width:360px;margin:16px}
h1{font-size:17px;margin:0 0 4px}
.sub{color:#8892a4;font-size:13px;margin:0 0 18px}
label{display:block;font-size:13px;color:#5a6474;margin:14px 0 6px}
input[type=text],input[type=password]{width:100%;padding:10px 12px;border:1px solid #dfe3ea;border-radius:8px;font-size:14px;
  font-family:inherit;outline:none}
input[type=text]:focus,input[type=password]:focus{border-color:var(--login-primary,#4a7cff);box-shadow:0 0 0 3px rgba(74,124,255,.12)}
button{margin-top:20px;width:100%;padding:11px;border:0;border-radius:8px;background:var(--login-primary,#4a7cff);color:#fff;
  font-size:15px;font-family:inherit;cursor:pointer}
button:hover{opacity:.92}
.err{margin-top:14px;color:#dc2626;font-size:13px}
.notice{margin-bottom:14px;padding:9px 12px;border-radius:8px;background:#e9f7ef;color:#166534;font-size:13px}
.foot{margin-top:16px;font-size:12px;color:#98a2b3;text-align:center}
.foot a{color:var(--login-primary,#4a7cff);text-decoration:none}
</style>
</head>
<body>
<div class="card">
  <h1><?= h(bn_site_name()) ?></h1>
  <p class="sub">输入密码进入管理</p>

  <?php if ($bnNotice !== ''): ?><div class="notice"><?= h($bnNotice) ?></div><?php endif; ?>

  <form method="post" action="index.php?c=login&amp;redirect=<?= h(rawurlencode($bnRedirect)) ?>" autocomplete="off">
    <?= bn_csrf_field() ?>
    <label for="username">用户名</label>
    <input type="text" id="username" name="username" value="<?= h($bnUsername) ?>" maxlength="32"
           autofocus autocomplete="username" required>
    <label for="password">密码</label>
    <input type="password" id="password" name="password" maxlength="128"
           autocomplete="current-password" <?= $bnError !== '' ? 'autofocus' : '' ?> required>
    <button type="submit">登录</button>
  </form>

  <?php if ($bnError !== ''): ?><div class="err"><?= h($bnError) ?></div><?php endif; ?>

  <div class="foot">还没有安装？访问 <a href="check.php">check.php</a></div>
</div>
</body>
</html>
