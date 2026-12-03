<?php
namespace app\admin\controller;

use think\App;
use think\Db;
use think\facade\Session;
use app\service\QrcodeServer;
use Zxing\QrReader;

class Index
{
    public function index()
    {
        return '小罗斯监控';
    }

    public function getReturn($code = 1,$msg = "成功",$data = null){
        return array("code"=>$code,"msg"=>$msg,"data"=>$data);
    }



    public function getMain(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $today = strtotime(date("Y-m-d"),time());

        $todayOrder = Db::name("pay_order")
            ->where("create_date >=".$today)
            ->where("create_date <=".($today+86400))
            ->count();


        $todaySuccessOrder = Db::name("pay_order")
            ->where("state >=1")
            ->where("create_date >=".$today)
            ->where("create_date <=".($today+86400))
            ->count();



        $todayCloseOrder = Db::name("pay_order")
            ->where("state",-1)
            ->where("create_date >=".$today)
            ->where("create_date <=".($today+86400))
            ->count();

        $todayMoney = Db::name("pay_order")
            ->where("state >=1")
            ->where("create_date >=".$today)
            ->where("create_date <=".($today+86400))
            ->sum("price");


        $countOrder = Db::name("pay_order")
            ->count();
        $countMoney = Db::name("pay_order")
            ->where("state >=1")
            ->sum("price");

        $v = Db::query("SELECT VERSION();");
        $v=$v[0]['VERSION()'];

        if(function_exists("gd_info")) {
            $gd_info = @gd_info();
            $gd = $gd_info["GD Version"];
        }else{
            $gd = '<font color="red">GD库未开启！</font>';
        }

        return json($this->getReturn(1,"成功",array(
            "todayOrder"=>$todayOrder,
            "todaySuccessOrder"=>$todaySuccessOrder,
            "todayCloseOrder"=>$todayCloseOrder,
            "todayMoney"=>round($todayMoney,2),
            "countOrder"=>$countOrder,
            "countMoney"=>round($countMoney),

            "PHP_VERSION"=>PHP_VERSION,
            "PHP_OS"=>PHP_OS,
            "SERVER"=>$_SERVER ['SERVER_SOFTWARE'],
            "MySql"=>$v,
            "Thinkphp"=>"v".App::VERSION,
            "RunTime"=>$this->sys_uptime(),
            "ver"=>"v".config("ver"),
            "gd"=>$gd,
        )));

    }
    /**
     * 可视化数据：近7天收款趋势 + 支付方式占比 + 订单状态分布
     * 只读统计，不影响任何现有业务逻辑
     */
    public function getChartData(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }

        // 近 7 天收款趋势（按成功订单 state>=1 统计金额与笔数）
        $trend = array();
        for ($d = 6; $d >= 0; $d--) {
            $dayStart = strtotime(date("Y-m-d", strtotime("-".$d." day")));
            $dayEnd   = $dayStart + 86400;
            $money = Db::name("pay_order")
                ->where("state >= 1")
                ->where("pay_date >=".$dayStart)
                ->where("pay_date <".$dayEnd)
                ->sum("price");
            $cnt = Db::name("pay_order")
                ->where("state >= 1")
                ->where("pay_date >=".$dayStart)
                ->where("pay_date <".$dayEnd)
                ->count();
            $trend[] = array(
                "date"  => date("m-d", $dayStart),
                "money" => round($money, 2),
                "count" => $cnt
            );
        }

        // 支付方式占比（成功订单）
        $wxCount = Db::name("pay_order")->where("state >= 1")->where("type", 1)->count();
        $zfbCount = Db::name("pay_order")->where("state >= 1")->where("type", 2)->count();

        // 订单状态分布
        $done = Db::name("pay_order")->where("state", 1)->count();
        $wait = Db::name("pay_order")->where("state", 0)->count();
        $fail = Db::name("pay_order")->where("state", 2)->count();
        $expired = Db::name("pay_order")->where("state", -1)->count();

        return json($this->getReturn(1, "成功", array(
            "trend" => $trend,
            "channel" => array("wx" => $wxCount, "zfb" => $zfbCount),
            "status" => array("done" => $done, "wait" => $wait, "fail" => $fail, "expired" => $expired)
        )));
    }

    private function sys_uptime() {
        $output = '';
        $sec = null;

        // Linux / 类 Unix：读 /proc/uptime
        if (@is_readable('/proc/uptime') && false !== ($str = @file("/proc/uptime"))) {
            $arr = explode(" ", implode("", $str));
            $sec = (float) trim($arr[0]);
        } elseif (stripos(PHP_OS, 'WIN') === 0) {
            // Windows：从系统启动时间推算
            $cmd = 'powershell -NoProfile -Command "[int]((Get-Date) - (Get-CimInstance Win32_OperatingSystem).LastBootUpTime).TotalSeconds"';
            $out = @shell_exec($cmd);
            if ($out !== null && is_numeric(trim($out))) {
                $sec = (float) trim($out);
            }
        }

        // 取不到就显示占位符，避免前端出现 false
        if ($sec === null || $sec < 0) return '—';

        $min   = floor($sec / 60);
        $hours = floor($min / 60);
        $days  = (int) floor($hours / 24);
        $hours = (int) floor($hours - ($days * 24));
        $min   = (int) floor($min - ($days * 60 * 24) - ($hours * 60));

        if ($days !== 0) $output .= $days . "天";
        if ($hours !== 0) $output .= $hours . "小时";
        if ($min !== 0) $output .= $min . "分钟";
        return $output === '' ? '刚刚启动' : $output;
    }
    public function checkUpdate(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        // 小罗斯监控独立发行，不再检查上游仓库更新
        return json($this->getReturn(0,"程序是最新版"));
    }

    public function getSettings(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $user = Db::name("setting")->where("vkey","user")->find();
        $pass = Db::name("setting")->where("vkey","pass")->find();
        $notifyUrl = Db::name("setting")->where("vkey","notifyUrl")->find();
        $returnUrl = Db::name("setting")->where("vkey","returnUrl")->find();
        $key = Db::name("setting")->where("vkey","key")->find();
        $lastheart = Db::name("setting")->where("vkey","lastheart")->find();
        $lastpay = Db::name("setting")->where("vkey","lastpay")->find();
        $jkstate = Db::name("setting")->where("vkey","jkstate")->find();
        $close = Db::name("setting")->where("vkey","close")->find();
        $payQf = Db::name("setting")->where("vkey","payQf")->find();
        $wxpay = Db::name("setting")->where("vkey","wxpay")->find();
        $zfbpay = Db::name("setting")->where("vkey","zfbpay")->find();
        if ($key['vvalue']==""){
            $key['vvalue'] = md5(time());
            Db::name("setting")->where("vkey","key")->update(array(
                "vvalue"=>$key['vvalue']
            ));
        }

        return json($this->getReturn(1,"成功",array(
            "user"=>$user['vvalue'],
            "pass"=>$pass['vvalue'],
            "notifyUrl"=>$notifyUrl['vvalue'],
            "returnUrl"=>$returnUrl['vvalue'],
            "key"=>$key['vvalue'],
            "lastheart"=>$lastheart['vvalue'],
            "lastpay"=>$lastpay['vvalue'],
            "jkstate"=>$jkstate['vvalue'],
            "close"=>$close['vvalue'],
            "payQf"=>$payQf['vvalue'],
            "wxpay"=>$wxpay['vvalue'],
            "zfbpay"=>$zfbpay['vvalue'],

        )));


    }
    public function saveSetting(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        Db::name("setting")->where("vkey","user")->update(array("vvalue"=>input("user")));
        Db::name("setting")->where("vkey","pass")->update(array("vvalue"=>input("pass")));
        Db::name("setting")->where("vkey","notifyUrl")->update(array("vvalue"=>input("notifyUrl")));
        Db::name("setting")->where("vkey","returnUrl")->update(array("vvalue"=>input("returnUrl")));
        Db::name("setting")->where("vkey","key")->update(array("vvalue"=>input("key")));
        Db::name("setting")->where("vkey","close")->update(array("vvalue"=>input("close")));
        Db::name("setting")->where("vkey","payQf")->update(array("vvalue"=>input("payQf")));
        Db::name("setting")->where("vkey","wxpay")->update(array("vvalue"=>input("wxpay")));
        Db::name("setting")->where("vkey","zfbpay")->update(array("vvalue"=>input("zfbpay")));


        return json($this->getReturn());


    }


    public function addPayQrcode(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $db = Db::name("pay_qrcode")->insert(array(
            "type"=>input("type"),
            "pay_url"=>input("pay_url"),
            "price"=>input("price"),
        ));
        return json($this->getReturn());

    }

    public function getPayQrcodes(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $page = input("page");
        $size = input("limit");

        $obj = Db::table('pay_qrcode')->page($page,$size);

        $obj = $obj->where("type",input("type"));

        $array = $obj->order("id","desc")->select();

        //echo $obj->getLastSql();
        return json(array(
            "code"=>0,
            "msg"=>"获取成功",
            "data"=>$array,
            "count"=> $obj->count()
        ));
    }
    public function delPayQrcode(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        Db::name("pay_qrcode")->where("id",input("id"))->delete();
        return json($this->getReturn());

    }

    public function getOrders(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $page = input("page");
        $size = input("limit");

        $obj = Db::table('pay_order')->page($page,$size);
        if (input("type")){
            $obj = $obj->where("type",input("type"));
        }
        if (input("state")){
            $obj = $obj->where("state",input("state"));
        }


        $array = $obj->order("id","desc")->select();

        //echo $obj->getLastSql();
        return json(array(
            "code"=>0,
            "msg"=>"获取成功",
            "data"=>$array,
            "count"=> $obj->count()
        ));
    }
    public function delOrder(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $res = Db::name("pay_order")->where("id",input("id"))->find();

        Db::name("pay_order")->where("id",input("id"))->delete();
        if ($res['state']==0){
            Db::name("tmp_price")
                ->where("oid",$res['order_id'])
                ->delete();
        }

        return json($this->getReturn());

    }

    public function setBd(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }

        $res = Db::name("pay_order")->where("id",input("id"))->find();

        if ($res){

            $url = $res['notify_url'];

            $res2 = Db::name("setting")->where("vkey","key")->find();
            $key = $res2['vvalue'];

            $p = "payId=".$res['pay_id']."&param=".$res['param']."&type=".$res['type']."&price=".$res['price']."&reallyPrice=".$res['really_price'];

            $sign = $res['pay_id'].$res['param'].$res['type'].$res['price'].$res['really_price'].$key;
            $p = $p . "&sign=".md5($sign);
            if (strpos($url,"?")===false){
                $url = $url."?".$p;
            }else{
                $url = $url."&".$p;
            }

            $re = $this->getCurl($url);

            if ($re=="success"){
                if ($res['state']==0){
                    Db::name("tmp_price")
                        ->where("oid",$res['order_id'])
                        ->delete();
                }

                Db::name("pay_order")->where("id",$res['id'])->update(array("state"=>1));

                return json($this->getReturn());
            }else{
                return json($this->getReturn(-2,"补单失败",$re));
            }
        }else{
            return json($this->getReturn(-1,"订单不存在"));

        }


    }

    public function delGqOrder(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        Db::name("pay_order")->where("state","-1")->delete();
        return json($this->getReturn());
    }
    public function delLastOrder(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }

        Db::name("pay_order")->where("create_date <".(time()-604800))->delete();
        return json($this->getReturn());
    }

    // ==================== 通道配置（支付界面设置 + 收银台模板） ====================

    // 通道配置键及默认值
    private $channelKeys = array(
        "ch_voice"            => "0",            // 语音提醒
        "ch_popup"            => "0",            // 付款弹窗（支付成功提示弹层）
        "ch_autojump"         => "1",            // 跳转按钮/自动跳转
        "ch_hide_goods"       => "0",            // 隐藏商品名称
        "ch_notify_rm_goods"  => "0",            // 回调去除商品名称
        "ch_timeout_jump"     => "src",          // 超时跳转方式 src|custom
        "ch_timeout_url"      => "/",            // 超时跳转地址
        "ch_zfb_cash_mode"    => "mode1",        // 支付宝收银模式 mode1|mode2
        "ch_zfb_jump_mode"    => "mode1",        // 支付宝跳转模式 mode1|mode2
        "ch_cash_tip"         => "",             // 收银提示
        "ch_float_amount"     => "",             // 收款浮动金额（逗号分隔）
        "pay_template"        => "classic",      // 当前收银台模板
    );

    private function ensureChannelKeys(){
        foreach ($this->channelKeys as $k => $default) {
            $row = Db::name("setting")->where("vkey", $k)->find();
            if (!$row) {
                Db::name("setting")->insert(array("vkey" => $k, "vvalue" => $default));
            }
        }
    }

    private function fieldOf($k){
        return ($k === "pay_template") ? $k : substr($k, 3);
    }

    // 订单超时时间复用原有 close 键
    public function getChannelSettings(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $this->ensureChannelKeys();
        $data = array();
        foreach ($this->channelKeys as $k => $default) {
            $row = Db::name("setting")->where("vkey", $k)->find();
            $data[$this->fieldOf($k)] = $row ? $row["vvalue"] : $default;
        }
        $close = Db::name("setting")->where("vkey", "close")->find();
        $data["orderTimeout"] = $close ? $close["vvalue"] : "180";
        $data["template"] = isset($data["pay_template"]) ? $data["pay_template"] : "classic";
        unset($data["pay_template"]);
        return json($this->getReturn(1, "成功", $data));
    }

    public function saveChannelSettings(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $this->ensureChannelKeys();
        foreach ($this->channelKeys as $k => $default) {
            $v = input($this->fieldOf($k));
            if ($v === null) continue;
            Db::name("setting")->where("vkey", $k)->update(array("vvalue" => $v));
        }
        if (input("orderTimeout") !== null && input("orderTimeout") !== "") {
            Db::name("setting")->where("vkey", "close")->update(array("vvalue" => input("orderTimeout")));
        }
        return json($this->getReturn());
    }

    // 切换收银台模板
    public function setPayTemplate(){
        if (!Session::has("admin")){
            return json($this->getReturn(-1,"没有登录"));
        }
        $tpl = input("tpl");
        $allow = array("classic","modern","official","uxpay");
        if (!in_array($tpl, $allow)) {
            return json($this->getReturn(-1, "模板不存在"));
        }
        $this->ensureChannelKeys();
        Db::name("setting")->where("vkey", "pay_template")->update(array("vvalue" => $tpl));
        return json($this->getReturn());
    }




    public function enQrcode($url){

        $qr_code = new QrcodeServer(['generate'=>"display","size",200]);
        $content = $qr_code->createServer($url);

        return response($content,200,['Content-Length'=>strlen($content)])->contentType('image/png');

    }


























    //获取客户IP
    public function ip() {

        return $_SERVER['REMOTE_ADDR'];
    }
    //发送Http请求
    function getCurl($url, $post = 0, $cookie = 0, $header = 0, $nobaody = 0)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $klsf[] = 'Accept:*/*';
        $klsf[] = 'Accept-Language:zh-cn';
        //$klsf[] = 'Content-Type:application/json';
        $klsf[] = 'User-Agent:Mozilla/5.0 (iPhone; CPU iPhone OS 11_2_1 like Mac OS X) AppleWebKit/604.4.7 (KHTML, like Gecko) Mobile/15C153 MicroMessenger/6.6.1 NetType/WIFI Language/zh_CN';
        $klsf[] = 'Referer:'.$url;
        curl_setopt($ch, CURLOPT_HTTPHEADER, $klsf);
        if ($post) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        if ($header) {
            curl_setopt($ch, CURLOPT_HEADER, true);
        }
        if ($cookie) {
            curl_setopt($ch, CURLOPT_COOKIE, $cookie);
        }
        if ($nobaody) {
            curl_setopt($ch, CURLOPT_NOBODY, 1);
        }
        curl_setopt($ch, CURLOPT_TIMEOUT,60);
        curl_setopt($ch, CURLOPT_ENCODING, 'gzip');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        $ret = curl_exec($ch);
        curl_close($ch);
        return $ret;
    }
}
