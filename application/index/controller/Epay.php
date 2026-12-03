<?php
namespace app\index\controller;

use think\Db;
use think\facade\Request;
use app\service\QrcodeServer;

/**
 * 易支付（Epay）协议兼容层
 *
 * 作用：把标准易支付协议的请求翻译成 V免签下单/回调，
 * 让全网支持易支付的发卡、商城程序（独角数卡、CFFK、WordPress 易支付插件等）
 * 可以直接对接本服务端。
 *
 * 对外入口（public/ 下物理文件转发）：
 *   /submit.php  页面跳转模式 → epay/submit
 *   /mapi.php    接口模式（返回JSON）→ epay/mapi
 *   /api.php     订单查询 → epay/api
 *
 * 内部桥接（本服务端 ↔ 商户 格式互转，商户无需感知）：
 *   /index/epay/notify  收到 V免签 appPush 回调 → 转成易支付格式通知商户
 *   /index/epay/back    V免签同步跳转落地 → 转成易支付格式跳回商户
 */
class Epay
{
    /** epay 类型 → V免签 type */
    private function mapType($epayType)
    {
        $map = ['alipay' => 2, 'wxpay' => 1];
        return isset($map[$epayType]) ? $map[$epayType] : 0;
    }

    /** V免签 type → epay 类型 */
    private function epayTypeOf($vmqType)
    {
        return $vmqType == 1 ? 'wxpay' : 'alipay';
    }

    private function getKey()
    {
        $res = Db::name("setting")->where("vkey", "key")->find();
        return $res['vvalue'];
    }

    /** 本站根地址（http(s)://host[:port]） */
    private function selfUrl()
    {
        $req = Request::instance();
        return $req->scheme() . '://' . $req->host();
    }

    /** 易支付签名：参数去掉 sign/sign_type/空值，ksort 后拼 k=v&k=v，再拼密钥 md5 */
    private function epaySign($params, $key)
    {
        unset($params['sign'], $params['sign_type']);
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null) {
                unset($params[$k]);
            }
        }
        ksort($params);
        $str = '';
        foreach ($params as $k => $v) {
            $str .= ($str === '' ? '' : '&') . $k . '=' . $v;
        }
        return md5($str . $key);
    }

    /** 通知/跳转用的 URL 查询串（值做 urlencode，sign 在外部追加） */
    private function buildQuery($params)
    {
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = $k . '=' . urlencode($v);
        }
        return implode('&', $pairs);
    }

    /** epay_orders 映射表（幂等建表 + 清理 7 天前的旧记录） */
    private function ensureTable()
    {
        Db::execute("CREATE TABLE IF NOT EXISTS epay_orders (
            id INT AUTO_INCREMENT PRIMARY KEY,
            out_trade_no VARCHAR(64) NOT NULL UNIQUE,
            pid VARCHAR(32) DEFAULT '',
            name VARCHAR(191) DEFAULT '',
            money VARCHAR(16) DEFAULT '',
            epay_type VARCHAR(16) DEFAULT '',
            param VARCHAR(191) DEFAULT '',
            notify_url VARCHAR(999) DEFAULT '',
            return_url VARCHAR(999) DEFAULT '',
            create_date INT DEFAULT 0,
            KEY idx_create (create_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        Db::execute("DELETE FROM epay_orders WHERE create_date < ?", [time() - 86400 * 7]);
    }

    // ==================== 对外标准易支付入口 ====================

    /** submit.php：页面跳转模式，下单后跳转自带收银台 */
    public function submit()
    {
        $this->ensureTable();
        $out = $this->doCreate();
        if (!$out['ok']) {
            exit('下单失败：' . htmlspecialchars($out['msg'], ENT_QUOTES, 'UTF-8'));
        }
        header('Location: payPage/pay.html?orderId=' . urlencode($out['order']['orderId']));
        exit;
    }

    /** mapi.php：接口模式，返回 JSON（含二维码内容与二维码图片） */
    public function mapi()
    {
        $this->ensureTable();
        $out = $this->doCreate();
        if (!$out['ok']) {
            return json(['code' => -1, 'msg' => $out['msg']]);
        }
        $order = $out['order'];
        $img = '';
        try {
            $qr = new QrcodeServer(['generate' => 'display', 'size', 200]);
            $img = 'data:image/png;base64,' . base64_encode($qr->createServer($order['payUrl']));
        } catch (\Exception $e) {
            $img = '';
        }
        return json([
            'code' => 1,
            'msg' => '',
            'trade_no' => $order['orderId'],
            'payurl' => $order['payUrl'],
            'img' => $img,
            'qrcode' => $order['payUrl'],
            'urlscheme' => '',
            // 附加字段：实际支付金额与有效期（标准易支付没有，供对接程序参考）
            'reallyprice' => $order['reallyPrice'],
            'timeout' => $order['timeOut'],
        ]);
    }

    /** api.php：订单状态查询（act=order / act=query） */
    public function api()
    {
        $act = input('act', 'order');
        if ($act != 'order' && $act != 'query') {
            return json(['code' => -1, 'msg' => 'act 参数错误']);
        }

        $outTradeNo = trim(input('out_trade_no', ''));
        if ($outTradeNo === '') {
            return json(['code' => -1, 'msg' => '缺少 out_trade_no']);
        }

        $key = $this->getKey();

        // 鉴权：优先直接传 key；也可以传 sign=md5(pid+key+out_trade_no)
        $directKey = trim(input('key', ''));
        $checkPass = false;
        if ($directKey !== '') {
            $checkPass = ($directKey === $key);
        } else {
            $sign = trim(input('sign', ''));
            $pid = trim(input('pid', ''));
            if ($sign !== '') {
                $checkPass = (strtolower($sign) === strtolower(md5($pid . $key . $outTradeNo)));
            }
        }
        if (!$checkPass) {
            return json(['code' => -1, 'msg' => '鉴权失败，请传入正确的 key 或 sign']);
        }

        $order = Db::name('pay_order')->where('pay_id', $outTradeNo)->find();
        if (!$order) {
            return json(['code' => -1, 'msg' => '订单不存在']);
        }

        // 状态映射：state 0待支付 1已支付 2通知失败(实际已付款) -1过期
        $status = 0;
        if ($order['state'] == 1 || $order['state'] == 2) {
            $status = 1;
        } elseif ($order['state'] == -1) {
            $status = -1;
        }

        return json([
            'code' => 1,
            'msg' => '查询订单号成功！',
            'trade_no' => $order['order_id'],
            'out_trade_no' => $order['pay_id'],
            'paytime' => $order['pay_date'] > 0 ? date('Y-m-d H:i:s', $order['pay_date']) : '',
            'status' => $status,
            'money' => $order['price'],
            'type' => $this->epayTypeOf($order['type']),
            'error' => -1,
        ]);
    }

    // ==================== 下单（内部） ====================

    /** 校验易支付请求并内部调用 V免签下单 */
    private function doCreate()
    {
        $pid        = trim(input('pid', ''));
        $type       = trim(input('type', ''));
        $outTradeNo = trim(input('out_trade_no', ''));
        $notifyUrl  = trim(input('notify_url', ''));
        $returnUrl  = trim(input('return_url', ''));
        $name       = trim(input('name', ''));
        $money      = trim(input('money', ''));
        $param      = trim(input('param', ''));
        $sign       = trim(input('sign', ''));
        $signType   = strtoupper(trim(input('sign_type', 'MD5')));

        if ($outTradeNo === '') {
            return ['ok' => false, 'msg' => '缺少商户订单号 out_trade_no'];
        }
        if ($money === '' || !is_numeric($money) || $money <= 0) {
            return ['ok' => false, 'msg' => '订单金额 money 不正确'];
        }
        if ($notifyUrl === '') {
            return ['ok' => false, 'msg' => '缺少异步通知地址 notify_url'];
        }
        $vmqType = $this->mapType($type);
        if (!$vmqType) {
            return ['ok' => false, 'msg' => '支付方式 type 仅支持 alipay / wxpay'];
        }
        if ($sign === '' || $signType !== 'MD5') {
            return ['ok' => false, 'msg' => '签名方式 sign_type 错误'];
        }

        $key = $this->getKey();

        // 验签（与商户侧同一算法：参与签名的参数去掉 sign/sign_type/空值）
        $signSource = [
            'pid'         => $pid,
            'type'        => $type,
            'out_trade_no' => $outTradeNo,
            'notify_url'  => $notifyUrl,
            'return_url'  => $returnUrl,
            'name'        => $name,
            'money'       => $money,
            'param'       => $param,
            'sitename'    => trim(input('sitename', '')),
        ];
        if (strtolower($sign) !== strtolower($this->epaySign($signSource, $key))) {
            return ['ok' => false, 'msg' => '签名校验失败，请检查商户密钥（通讯密钥）'];
        }

        if (Db::name('pay_order')->where('pay_id', $outTradeNo)->find()
            || Db::name('epay_orders')->where('out_trade_no', $outTradeNo)->find()) {
            return ['ok' => false, 'msg' => '商户订单号已存在，请勿重复提交'];
        }

        $money = number_format($money + 0, 2, '.', '');

        // 内部调用 V免签下单（金额浮动、收款码匹配等逻辑与 createOrder 完全一致）
        $self = $this->selfUrl();
        $index = new Index();
        $res = $index->buildOrder(
            $outTradeNo,
            $vmqType,
            $money,
            '',
            $self . '/index/epay/notify',
            $self . '/index/epay/back'
        );
        if ($res['code'] != 1) {
            return ['ok' => false, 'msg' => $res['msg']];
        }

        Db::name('epay_orders')->insert([
            'out_trade_no' => $outTradeNo,
            'pid'          => $pid,
            'name'         => $name !== '' ? $name : '商品',
            'money'        => $money,
            'epay_type'    => $type,
            'param'        => $param,
            'notify_url'   => $notifyUrl,
            'return_url'   => $returnUrl,
            'create_date'  => time(),
        ]);

        return ['ok' => true, 'order' => $res['data']];
    }

    // ==================== 内部桥接 ====================

    /** 异步通知桥：V免签 appPush 回调 → 转易支付格式 → 通知商户 */
    public function notify()
    {
        $payId       = input('payId');
        $param       = input('param');
        $type        = input('type');
        $price       = input('price');
        $reallyPrice = input('reallyPrice');
        $sign        = input('sign');

        $key = $this->getKey();
        $_sign = md5($payId . $param . $type . $price . $reallyPrice . $key);
        if ($sign != $_sign) {
            exit('error_sign');
        }

        exit($this->forwardNotify($payId));
    }

    /**
     * 转发易支付格式异步通知到商户（notify 接口与 appPush 内部直调共用）
     * 返回 'success' 或失败原因字符串
     */
    public function forwardNotify($payId)
    {
        $row = Db::name('epay_orders')->where('out_trade_no', $payId)->find();
        if (!$row) {
            return 'epay_mapping_lost';
        }

        $vmqOrder = Db::name('pay_order')->where('pay_id', $payId)->find();
        $tradeNo = $vmqOrder ? $vmqOrder['order_id'] : $payId;

        $key = $this->getKey();
        $epayParams = [
            'pid'          => $row['pid'],
            'name'         => $row['name'],
            'money'        => $row['money'],
            'out_trade_no' => $payId,
            'param'        => $row['param'],
            'trade_no'     => $tradeNo,
            'trade_status' => 'TRADE_SUCCESS',
            'type'         => $row['epay_type'],
        ];
        $sign2 = $this->epaySign($epayParams, $key);
        $query = $this->buildQuery($epayParams) . '&sign=' . $sign2 . '&sign_type=MD5';

        $url = $row['notify_url'];
        $url .= (strpos($url, '?') === false ? '?' : '&') . $query;

        $re = $this->httpGet($url);
        if ($re !== false && stripos($re, 'success') !== false) {
            return 'success';
        }
        return 'epay_notify_fail';
    }

    /** 同步跳转桥：V免签 checkOrder 跳转落地 → 转易支付格式 → 跳回商户 */
    public function back()
    {
        $payId       = input('payId');
        $param       = input('param');
        $type        = input('type');
        $price       = input('price');
        $reallyPrice = input('reallyPrice');
        $sign        = input('sign');

        $key = $this->getKey();
        $_sign = md5($payId . $param . $type . $price . $reallyPrice . $key);
        if ($sign != $_sign) {
            exit('跳转校验失败');
        }

        $row = Db::name('epay_orders')->where('out_trade_no', $payId)->find();
        if (!$row || trim($row['return_url']) === '') {
            exit('支付成功，但商户未配置同步跳转地址。订单号：' . htmlspecialchars($payId, ENT_QUOTES, 'UTF-8'));
        }

        $vmqOrder = Db::name('pay_order')->where('pay_id', $payId)->find();
        $tradeNo = $vmqOrder ? $vmqOrder['order_id'] : $payId;

        $epayParams = [
            'pid'          => $row['pid'],
            'name'         => $row['name'],
            'money'        => $row['money'],
            'out_trade_no' => $payId,
            'param'        => $row['param'],
            'trade_no'     => $tradeNo,
            'trade_status' => 'TRADE_SUCCESS',
            'type'         => $row['epay_type'],
        ];
        $sign2 = $this->epaySign($epayParams, $key);
        $query = $this->buildQuery($epayParams) . '&sign=' . $sign2 . '&sign_type=MD5';

        $url = $row['return_url'];
        $url .= (strpos($url, '?') === false ? '?' : '&') . $query;

        header('Location: ' . $url);
        exit;
    }

    /** GET 请求（通知商户用，关 SSL 校验，与主服务端 getCurl 行为一致） */
    private function httpGet($url)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_ENCODING, 'gzip');
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; vmqphp-epay)');
        $ret = curl_exec($ch);
        curl_close($ch);
        return $ret;
    }
}
