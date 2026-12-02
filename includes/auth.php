<?php
/**
 * includes/auth.php —— 登录态与鉴权（不使用 PHP session，改用签名 Cookie）
 *
 * Cookie 设计（需求 3.4 / 第 10 章）：
 *   Cookie 名：bn_auth
 *   内容：base64url( username | 时间戳 | HMAC-SHA256(secret, username | 时间戳) )
 *   属性：HttpOnly + SameSite=Lax + Path=/ + 30 天有效期；站点是 https 时追加 Secure
 *   注意：Cookie 里绝不存放密码或密码哈希，只放「被签名过的身份标识」。
 *   验证顺序：base64 解码 → 按 | 切成 3 段 → 重算 HMAC 用 hash_equals 比对
 *             → 检查时间戳是否过期 → 检查 username 是否等于当前管理员名。
 *   恢复备份后 settings.secret 可能变化，旧 Cookie 会自然失效 → 用户重新登录即可。
 *
 * API 鉴权（api.php 用 bn_require_api_auth()）：
 *   1) 浏览器同源请求：走 Cookie 登录态；
 *   2) 脚本 / 外部工具：走 X-Token 请求头，值为 HMAC-SHA256('api-token|' + 管理员用户名, secret)，
 *      也接受 settings.api_token（后台「安全设置」里展示的那个），方便轮换。
 */

if (!defined('BN_APP')) {
    http_response_code(403);
    exit('Forbidden');
}
if (defined('BN_AUTH_LOADED')) {
    return;
}
define('BN_AUTH_LOADED', true);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/settings.php';

/** Cookie 名 */
const BN_AUTH_COOKIE = 'bn_auth';
/** 登录态有效期：30 天 */
const BN_AUTH_TTL = 2592000;

// ===========================================================================
// 基础工具
// ===========================================================================

/** 当前是不是 https（决定 Cookie 要不要加 Secure） */
function bn_is_https(): bool
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off' && $https !== '0') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** Cookie 属性（集中一处，避免各处参数不一致） */
function bn_cookie_options(int $expires): array
{
    return [
        'expires'  => $expires,
        'path'     => '/',
        'domain'   => '',
        'secure'   => bn_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

/** base64url 编码（去掉 + / = ，保证 cookie 值安全） */
function bn_b64url_encode(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/** base64url 解码；失败返回 null */
function bn_b64url_decode(string $s): ?string
{
    if ($s === '' || !preg_match('#^[A-Za-z0-9\-_]+$#', $s)) {
        return null;
    }
    $std = strtr($s, '-_', '+/');
    $pad = strlen($std) % 4;
    if ($pad > 0) {
        $std .= str_repeat('=', 4 - $pad);
    }
    $raw = base64_decode($std, true);
    return is_string($raw) ? $raw : null;
}

// ===========================================================================
// Token 生成 / 校验
// ===========================================================================

/**
 * 当前认证代际。改密码 / 退出登录时递增，旧 Cookie 的签名立即失效。
 * 代际不放进 token 明文，只混进 HMAC 输入，token 结构保持 user|ts|sig。
 */
function bn_auth_epoch(): int
{
    return setting_int('auth_epoch', 0);
}

/** 生成登录 token：username|时间戳|签名 */
function bn_auth_token(string $user, int $ts): string
{
    $payload = $user . '|' . $ts;
    $sig = hash_hmac('sha256', $payload . '|' . bn_auth_epoch(), bn_secret());
    return bn_b64url_encode($payload . '|' . $sig);
}

/**
 * 校验 token，成功返回 ['user' => ..., 'ts' => ...]，失败返回 null。
 * 五道关卡：可解码 / 三段齐 / 签名对 / 没过期 / 用户名是当前管理员。
 */
function bn_auth_validate(string $token): ?array
{
    $raw = bn_b64url_decode($token);
    if ($raw === null) {
        return null;
    }
    $parts = explode('|', $raw);
    if (count($parts) !== 3) {
        return null;
    }
    [$user, $ts, $sig] = $parts;
    if (!ctype_digit($ts) || $user === '') {
        return null;
    }
    // 签名校验（hash_equals 防时序攻击）；auth_epoch 变化后旧签名自然失效
    $expect = hash_hmac('sha256', $user . '|' . $ts . '|' . bn_auth_epoch(), bn_secret());
    if (!hash_equals($expect, $sig)) {
        return null;
    }
    // 过期校验
    $time = (int) $ts;
    if ($time <= 0 || $time + BN_AUTH_TTL < time()) {
        return null;
    }
    // 用户名必须与当前管理员一致（改过用户名后旧 Cookie 立即失效）
    if (!hash_equals(bn_admin_user(), $user)) {
        return null;
    }
    return ['user' => $user, 'ts' => $time];
}

// ===========================================================================
// 登录态读写
// ===========================================================================

/** 当前登录的管理员用户名；未登录返回空串（同一请求内只算一次） */
function bn_current_user(): string
{
    static $user = null;
    if ($user !== null) {
        return $user;
    }
    $user = '';
    $token = $_COOKIE[BN_AUTH_COOKIE] ?? '';
    if (is_string($token) && $token !== '') {
        $data = bn_auth_validate($token);
        if ($data !== null) {
            $user = $data['user'];
        }
    }
    return $user;
}

/** 是否已登录 */
function bn_is_logged_in(): bool
{
    return bn_current_user() !== '';
}

/** 写登录 Cookie */
function bn_set_auth_cookie(string $token): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(BN_AUTH_COOKIE, $token, bn_cookie_options(time() + BN_AUTH_TTL));
}

/** 清除登录 Cookie（过期时间设到过去） */
function bn_clear_auth_cookie(): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(BN_AUTH_COOKIE, '', bn_cookie_options(time() - 3600));
    unset($_COOKIE[BN_AUTH_COOKIE]);
}

/**
 * 验证密码是否正确。
 * #[SensitiveParameter]：万一抛出异常，栈回溯里这个参数会被替换成 [SensitiveParameter]，
 * 不会把明文密码写进 data/error.log。
 */
function bn_verify_password(#[SensitiveParameter] string $pass): bool
{
    $hash = bn_admin_pass_hash();
    if ($hash === '' || $pass === '') {
        return false;
    }
    return password_verify($pass, $hash);
}

/**
 * 登录。成功后写 Cookie 并记日志。
 * 说明：这里不做失败次数统计、不做 IP 锁定（已按要求移除）。
 * 保留固定 1 秒延迟，只是为了别让登录接口变成不限速的密码爆破靶子。
 * 注意：用户名和密码任一不对都返回 false，且不告诉调用方是哪一项错了。
 */
function bn_login(string $user, #[SensitiveParameter] string $pass): bool
{
    $user = mb_trim($user);
    if ($user === '' || $pass === '' || !bn_is_installed()) {
        sleep(1);
        return false;
    }
    if (!hash_equals(bn_admin_user(), $user) || !bn_verify_password($pass)) {
        sleep(1);
        return false;
    }
    bn_set_auth_cookie(bn_auth_token($user, time()));
    // PHP 默认算法/参数变化时，登录成功顺手升级旧哈希
    $hash = bn_admin_pass_hash();
    if ($hash !== '' && password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        $newHash = password_hash($pass, PASSWORD_DEFAULT);
        if (is_string($newHash) && $newHash !== '') {
            if (!set_setting('admin_pass_hash', $newHash)) {
                bn_log_error('认证', '登录时自动升级密码哈希失败');
            }
        }
    }
    if (function_exists('bn_log_action')) {
        bn_log_action('login', 'admin', 0, '管理员登录成功');
    }
    return true;
}

/** 退出登录：清除当前 Cookie，并递增 auth_epoch 让所有旧 Cookie 失效 */
function bn_logout(): void
{
    $was = bn_current_user();
    bn_clear_auth_cookie();
    if ($was !== '') {
        if (!set_setting('auth_epoch', (string) (bn_auth_epoch() + 1))) {
            bn_log_error('认证', '退出登录时递增 auth_epoch 失败');
        }
        if (function_exists('bn_log_action')) {
            bn_log_action('logout', 'admin', 0, '管理员退出登录（所有旧 Cookie 已失效）');
        }
    }
}

/**
 * 修改密码：只写 settings.admin_pass_hash，不碰 config.php。
 * 同时递增 auth_epoch，让其他设备上的旧 Cookie 立即失效；
 * 当前浏览器会拿到一张新 Cookie，所以不用重新登录。
 */
function bn_change_password(#[SensitiveParameter] string $newPass): bool
{
    if (mb_strlen($newPass, 'UTF-8') < bn_password_min()) {
        return false;
    }
    $hash = password_hash($newPass, PASSWORD_DEFAULT);
    if (!is_string($hash) || $hash === '') {
        return false;
    }
    $currentUser = bn_current_user();
    $ok = set_settings([
        'admin_pass_hash' => $hash,
        'auth_epoch'      => (string) (bn_auth_epoch() + 1),
    ]);
    if ($ok && $currentUser !== '') {
        bn_set_auth_cookie(bn_auth_token($currentUser, time()));
    }
    return $ok;
}

// ===========================================================================
// 鉴权守卫（后台页面 / 前台管理操作 / API 都用这三个）
// ===========================================================================

/**
 * 后台页面守卫：未登录 → HTML 请求跳登录页（带站内 redirect），JSON 请求返回 401。
 * 注意：登录页本身不做登录检查，避免死循环。
 */
function bn_require_admin(): void
{
    if (bn_is_logged_in()) {
        return;
    }
    if (bn_wants_json()) {
        bn_json(false, '请先登录', null, 401);
    }
    $here = (string) ($_SERVER['REQUEST_URI'] ?? '/admin.php');
    // redirect 参数只带站内路径，登录页会用 bn_safe_redirect() 再清洗一遍
    bn_redirect('index.php?c=login&redirect=' . urlencode($here));
}

/** API 鉴权：Cookie 登录态 或 X-Token，二者之一即可；都没有则 401 */
function bn_require_api_auth(): void
{
    if (bn_is_logged_in() || bn_verify_api_token()) {
        return;
    }
    bn_json(false, '请先登录', null, 401);
}

/** 校验 X-Token（两种都接受：HMAC-SHA256 派生值、settings.api_token） */
function bn_verify_api_token(): bool
{
    $token = $_SERVER['HTTP_X_TOKEN'] ?? $_POST['token'] ?? $_GET['token'] ?? '';
    if (!is_string($token) || $token === '') {
        return false;
    }
    $expect = bn_api_token_display();
    if (hash_equals($expect, $token)) {
        return true;
    }
    $stored = (string) setting('api_token');
    return $stored !== '' && hash_equals($stored, $token);
}

/** 供后台设置页展示的 X-Token 值 */
function bn_api_token_display(): string
{
    // 1.2.0 起用 HMAC-SHA256，不再用 md5；固定前缀避免和别的用途混用
    return hash_hmac('sha256', 'api-token|' . bn_admin_user(), bn_secret());
}

/**
 * 仅管理员可见的写操作守卫（前台弹窗、右键菜单等 AJAX 用）：
 * 未登录 401，登录了但 CSRF 不对 403。
 */
function bn_require_admin_api(): void
{
    bn_require_api_auth();
    if (!bn_is_logged_in()) {
        // 用 X-Token 调用时没有浏览器 Cookie，也就不需要 CSRF
        return;
    }
    bn_require_csrf();
}
