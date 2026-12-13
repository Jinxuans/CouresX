<?php
/**
 * 快捷登录
**/

include("confing/common.php");
include("confing/Oauth.config.php");
include("confing/Oauth.class.php");
$type = isset($_POST['type']) && is_string($_POST['type']) ? $_POST['type'] : '';
$Oauth=new Oauth($Oauth_config);
$arr = $Oauth->login($type);
header('Content-Type: application/json; charset=utf-8');
if(isset($arr['code']) && $arr['code']==0){
	exit(json_encode(['code' => 1, 'url' => isset($arr['url']) ? $arr['url'] : ''], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}elseif(isset($arr['code'])){
    exit(json_encode(['code' => 0, 'msg' => isset($arr['msg']) ? $arr['msg'] : '获取登录地址失败'], JSON_UNESCAPED_UNICODE));
}else{
    exit('{"code":0,"msg":"获取登录地址失败"}');
}
