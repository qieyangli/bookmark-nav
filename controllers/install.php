<?php
/**
 * controllers/install.php —— 首次设置（安装向导）
 *
 * 入口：check.php?c=install（check.php 通过白名单 require 本文件）。
 * 只有满足「尚未安装」时才会显示表单；已经装过再访问就是一句「已安装完成」。
 *
 * 表单只收三个字段：管理员用户名、密码、确认密码。
 * 提交后把 password_hash() 的结果写入 settings.admin_pass_hash，并写 settings.installed = 1，
 * 然后跳到登录页。**安装完成后这个入口自动关闭**。
 *
 * 安全细节：
 *   - 表单带 CSRF token（避免站点还没装好就被人抢先设密码）；
 *   - 用户名不允许包含竖线 | —— 登录 Cookie 的 token 用 | 做分隔符；
 *   - 密码至少 10 位（由 BN_PASSWORD_MIN 控制），两次必须一致；
 *   - 登录失败时只回填用户名，密码框清空（由前端 autofocus 处理）。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/settings.php';
require_once __DIR__ . '/../includes/auth.php';

// 连接数据库；失败会直接输出中文友好错误页
db_connect();

/** 安装页专用样式（保证 assets/ 还没上传时也能正常看） */
function bn_install_style(): string
{
    return '<style>'
        . '*{box-sizing:border-box}'
        . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f5f6f8;color:#333;'
        . 'font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;font-size:14px;line-height:1.7}'
        . '.card{background:#fff;border-radius:12px;box-shadow:0 4px 24px rgba(0,0,0,.08);padding:28px;width:100%;max-width:420px;margin:16px}'
        . 'h1{font-size:18px;margin:0 0 4px}.sub{color:#8892a4;font-size:13px;margin:0 0 20px}'
        . 'label{display:block;font-size:13px;color:#5a6474;margin:14px 0 6px}'
        . 'input[type=text],input[type=password]{width:100%;padding:10px 12px;border:1px solid #dfe3ea;border-radius:8px;font-size:14px;'
        . 'font-family:inherit;outline:none}'
        . 'input[type=text]:focus,input[type=password]:focus{border-color:#4a7cff;box-shadow:0 0 0 3px rgba(74,124,255,.12)}'
        . 'button{margin-top:22px;width:100%;padding:11px;border:0;border-radius:8px;background:#4a7cff;color:#fff;font-size:15px;'
        . 'font-family:inherit;cursor:pointer}'
        . 'button:hover{opacity:.92}'
        . '.err{background:#fdecec;color:#b91c1c;padding:10px 12px;border-radius:8px;font-size:13px;margin-bottom:6px}'
        . '.err ul{margin:0;padding-left:18px}'
        . '.ok{background:#e9f7ef;color:#166534;padding:10px 12px;border-radius:8px;font-size:13px}'
        . '.foot{margin-top:18px;font-size:12px;color:#98a2b3;text-align:center}'
        . '.foot a{color:#4a7cff;text-decoration:none}'
        . '</style>';
}

/** 输出一个简单页面外壳 */
function bn_install_page(string $title, string $inner): void
{
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
    }
    bn_security_headers();
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($title) . '</title>' . bn_install_style() . '</head><body>'
        . '<div class="card">' . $inner . '</div></body></html>';
}

// ---------------------------------------------------------------------------
// 已经装过了：入口自动关闭
// ---------------------------------------------------------------------------
if (bn_is_installed()) {
    bn_install_page('已安装完成', '<h1>已安装完成</h1>'
        . '<p class="sub">本程序已经完成首次设置，安装入口已自动关闭。</p>'
        . '<div class="ok">如需修改密码，请登录后台 →「系统设置 → 安全设置」。</div>'
        . '<div class="foot"><a href="index.php">返回前台</a> · <a href="index.php?c=login">前往登录</a></div>');
    return;
}

// ---------------------------------------------------------------------------
// 表单提交
// ---------------------------------------------------------------------------
$errors = [];
$username = (string) setting('admin_user', defined('ADMIN_USER') ? (string) ADMIN_USER : 'admin');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $username = mb_trim(bn_scalar_string($_POST['username'] ?? ''));
    $password = bn_scalar_string($_POST['password'] ?? '');
    $password2 = bn_scalar_string($_POST['password2'] ?? '');

    if (!bn_verify_csrf()) {
        $errors[] = '页面已过期，请刷新后重试。';
    }
    $len = mb_strlen($username, 'UTF-8');
    if ($username === '') {
        $errors[] = '请填写管理员用户名。';
    } elseif ($len < 2 || $len > 32) {
        $errors[] = '用户名长度需要在 2–32 个字符之间。';
    } elseif (str_contains($username, '|')) {
        $errors[] = '用户名不能包含竖线字符 | 。';
    } elseif (preg_match('/[\x00-\x1F\x7F]/', $username)) {
        $errors[] = '用户名不能包含控制字符。';
    }
    if (mb_strlen($password, 'UTF-8') < bn_password_min()) {
        $errors[] = '密码至少 ' . bn_password_min() . ' 位。';
    }
    if ($password !== $password2) {
        $errors[] = '两次输入的密码不一致。';
    }

    if ($errors === []) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            $errors[] = '密码加密失败，请联系主机商确认 PHP 的 password_hash 是否可用。';
        } elseif (!bn_complete_install($username, $hash)) {
            $errors[] = '写入设置失败，请检查 data/ 目录权限后重试。';
        } else {
            if (function_exists('bn_log_action')) {
                bn_log_action('settings', 'admin', 0, '完成首次安装，管理员：' . $username);
            }
            // 安装完成 → 去登录页
            bn_redirect('index.php?c=login&installed=1');
        }
    }
}

// ---------------------------------------------------------------------------
// 渲染表单
// ---------------------------------------------------------------------------
$html = '<h1>首次设置</h1>';
$html .= '<p class="sub">设置管理员用户名和密码，完成后即可开始使用。</p>';

if ($errors !== []) {
    $html .= '<div class="err"><ul>';
    foreach ($errors as $e) {
        $html .= '<li>' . h($e) . '</li>';
    }
    $html .= '</ul></div>';
}

$html .= '<form method="post" action="check.php?c=install" autocomplete="off">';
$html .= bn_csrf_field();
$html .= '<label for="username">管理员用户名</label>';
$html .= '<input type="text" id="username" name="username" value="' . h($username) . '" maxlength="32" autofocus required>';
$html .= '<label for="password">密码（至少 ' . (int) bn_password_min() . ' 位）</label>';
$html .= '<input type="password" id="password" name="password" maxlength="128" required>';
$html .= '<label for="password2">确认密码</label>';
$html .= '<input type="password" id="password2" name="password2" maxlength="128" required>';
$html .= '<button type="submit">完成安装</button>';
$html .= '</form>';
$html .= '<div class="foot">数据库驱动：' . h(db_driver_label()) . ' · 密码使用 password_hash 加密存储</div>';

bn_install_page('首次设置', $html);
