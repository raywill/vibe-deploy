<?php
// Keep this entry point compatible with older PHP, so it can show a useful error.
if (PHP_VERSION_ID < 80200) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>安装 Vibe Deploy</title><link rel="stylesheet" href="assets/style.css"><main class="wizard"><h1>安装 Vibe Deploy</h1><section class="card"><p class="eyebrow">第 1 步 · 环境检查</p><h2>请切换到 PHP 8.2 或更高版本</h2><p>当前服务此页面的 PHP 版本：'.htmlspecialchars(PHP_VERSION,ENT_QUOTES,'UTF-8').'</p><p>请切换管理站点所连接的 PHP-FPM 版本，重载配置，再刷新本页。不要只修改终端使用的 PHP 版本。</p></section></main></html>';
    exit;
}
require dirname(__DIR__).'/app/install-page.php';
