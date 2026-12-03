<?php
error_reporting(0);

ini_set ('memory_limit', '256M');
header("Content-type:text/html;charset=utf-8");

session_start();

if(!isset($_SESSION['think'])){
    echo "error";
    exit();
}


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
    // 注：原项目此处硬编码了第三方小程序 AppID 作 Referer，已移除（无实际作用且属他人凭据）
    $klsf[] = 'Referer:https://servicewechat.com/';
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



try{
    if (isset($_POST['base64'])){
        $b64 = $_POST['base64'];
        $s = base64_decode($b64);
        $img_path = './image/'.md5($s).'.jpg';
        file_put_contents($img_path, $s,LOCK_EX);
    }else{
        $s = file_get_contents($_FILES["file"]["tmp_name"]);
        $img_path = './image/'.md5($s).'.jpg';
        file_put_contents($img_path, $s,LOCK_EX);
    }

    // ===== 本地识别优先（快，不依赖外网/公网可访问）=====
    include_once('./lib/QrReader.php');
    $text = "";
    try{
        $qrcode = new QrReader($s, QrReader::SOURCE_TYPE_BLOB);
        $text = (string)$qrcode->text();
    }catch (Exception $e){
        $text = "";
    }

    if ($text != ""){
        echo json_encode(array("code"=>1,"msg"=>"识别成功","data"=>$text));
    }else{
        // ===== 本地失败再走远程识别（草料，需要图片可公网访问，仅公网部署时有效）=====
        $url='http://'.$_SERVER['SERVER_NAME'].str_replace("/test.php","",$_SERVER["REQUEST_URI"]).str_replace("./","/",$img_path);
        $text = "";
        try{
            $res = getCurl("https://cli.im/apis/up/deqrimg","img=".urlencode($url));
            $obj = json_decode($res);
            $text = isset($obj->info->data[0]) ? (string)$obj->info->data[0] : "";
        }catch (Exception $e){
            $text = "";
        }
        if ($text != ""){
            echo json_encode(array("code"=>1,"msg"=>"识别成功","data"=>$text));
        }else{
            echo json_encode(array("code"=>-1,"msg"=>"识别失败","data"=>"二维码识别失败，请尝试更清晰的截图（不要缩放/裁剪掉码的边缘），或用草料识别出内容后重新生成二维码图片上传"));
        }
    }

}catch (Exception $e){
    echo json_encode(array("code"=>-1,"msg"=>"处理异常","data"=>"处理失败，请重试或更换图片"));

}finally{
    if (isset($img_path) && file_exists($img_path)){
        unlink($img_path);
    }
}


