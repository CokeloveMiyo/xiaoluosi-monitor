<?php
// 易支付兼容层入口：submit.php（页面跳转模式）
// 参数与标准易支付一致：pid/type/out_trade_no/notify_url/return_url/name/money/sitename/sign/sign_type
// 密钥使用本服务端的通讯密钥。下单成功后跳转到自带收银台。
$_GET['s'] = '/index/epay/submit';
require __DIR__ . '/index.php';
