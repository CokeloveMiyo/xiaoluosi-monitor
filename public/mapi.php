<?php
// 易支付兼容层入口：mapi.php（接口模式）
// 参数与 submit.php 一致，返回 JSON：{code, trade_no, payurl, img, qrcode, urlscheme, ...}
$_GET['s'] = '/index/epay/mapi';
require __DIR__ . '/index.php';
