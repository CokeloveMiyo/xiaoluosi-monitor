<?php
// 易支付兼容层入口：api.php（订单状态查询）
// 用法：/api.php?act=order&out_trade_no=商户订单号&key=通讯密钥
// 返回 JSON：{code, msg, trade_no, out_trade_no, paytime, status, money, type}
// status：1 已支付 / 0 未支付 / -1 已过期
$_GET['s'] = '/index/epay/api';
require __DIR__ . '/index.php';
