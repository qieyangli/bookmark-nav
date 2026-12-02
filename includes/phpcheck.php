<?php
/**
 * includes/phpcheck.php —— PHP 版本前置守卫
 *
 * 为什么需要这个文件：includes/db.php 用了属性钩子、非对称可见性、类型化常量等 8.4 语法，
 * PHP 8.1–8.3 在**解析阶段**就会失败（Parse Error），根本执行不到 functions.php 里那段
 * 「版本过低就给中文说明页」的代码。结果就是空白页 / 500，而文档承诺的是友好提示。
 *
 * 所以守卫必须满足两个条件：
 *   1) 在 require 任何 8.4 文件**之前**执行；
 *   2) 自己只能用 PHP 5 就能解析的语法（不能有 ??、类型声明、箭头函数、match……）。
 *
 * 所有入口（index / admin / api / check / cron）的第一行都 require 本文件。
 */

if (PHP_VERSION_ID < 80400) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>PHP 版本过低</title></head>'
        . '<body style="margin:0;padding:40px 20px;font:15px/1.8 -apple-system,Segoe UI,Microsoft YaHei,sans-serif;color:#1f2430;background:#f5f6f8">'
        . '<div style="max-width:640px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:24px 28px">'
        . '<h1 style="font-size:19px;margin:0 0 10px">PHP 版本过低，站点无法运行</h1>'
        . '<p style="margin:0 0 8px">本程序需要 <strong>PHP 8.4 或更高版本</strong>，当前运行的是 <code>PHP ' . PHP_VERSION . '</code>。</p>'
        . '<p style="margin:0 0 8px">请在主机控制面板（如 Byethost vPanel → PHP Configuration）把 PHP 版本切换到 8.4，然后刷新本页。</p>'
        . '<p style="margin:0;color:#6b7280;font-size:13px">提示：低于 8.4 时程序无法给出更详细的环境自检，这是语言层面的限制。</p>'
        . '</div></body></html>';
    exit;
}
