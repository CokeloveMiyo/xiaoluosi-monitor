<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | 改造说明：增加根路径返回静态登录页，模拟 Nginx「默认文档 index.html 优先」
// | 仅在 php -S 内置服务器下使用，不影响真实 Nginx/Apache 部署
// +----------------------------------------------------------------------

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = rtrim($uri, '/');
if ($uri === '') {
    $uri = '/';
}

// 根路径 → 静态登录页（等价于默认文档 index.html 优先）
if ($uri === '/') {
    $indexHtml = __DIR__ . '/index.html';
    if (is_file($indexHtml)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($indexHtml);
        return true;
    }
}

// 真实存在的静态文件直接返回
if (is_file($_SERVER["DOCUMENT_ROOT"] . $_SERVER["SCRIPT_NAME"])) {
    return false;
}

require __DIR__ . "/index.php";
