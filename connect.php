<?php
/**
 * 快捷登录
**/

include("confing/common.php");
include("confing/Oauth.config.php");
include("confing/Oauth.class.php");

// 把一段提示文字安全地放进内联脚本的 alert()
function connect_js_alert($msg){
	return json_encode((string)$msg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

if(!empty($_GET['code']) && !empty($_GET['type'])){
	// state 必须存在，且与发起登录时保存在会话里的值严格一致，用完即废
	$getState = isset($_GET['state']) && is_string($_GET['state']) ? $_GET['state'] : '';
	$sessState = isset($_SESSION['Oauth_state']) && is_string($_SESSION['Oauth_state']) ? $_SESSION['Oauth_state'] : '';
	if($getState === '' || $sessState === '' || !hash_equals($sessState, $getState)){
		exit("<h2>The state does not match. You may be a victim of CSRF.</h2>");
	}
	// common.php 已经 session_write_close()，要清掉 state 需重新打开会话
	if(session_status() !== PHP_SESSION_ACTIVE && @session_start()){
		unset($_SESSION['Oauth_state']);
		session_write_close();
	}
	$Oauth=new Oauth($Oauth_config);
	$arr = $Oauth->callback();
	if(isset($arr['code']) && $arr['code']==0){
		$openid=isset($arr['social_uid']) ? (string)$arr['social_uid'] : '';
		$access_token=isset($arr['access_token']) ? (string)$arr['access_token'] : '';
		$nickname=isset($arr['nickname']) ? (string)$arr['nickname'] : '';
		$faceimg=isset($arr['faceimg']) ? (string)$arr['faceimg'] : '';
	}elseif(isset($arr['code'])){
		$errcode = isset($arr['errcode']) ? $arr['errcode'] : '';
		$errmsg = isset($arr['msg']) ? $arr['msg'] : '';
		exit('<h3>error:</h3>'.htmlspecialchars((string)$errcode, ENT_QUOTES, 'UTF-8').'<h3>msg  :</h3>'.htmlspecialchars((string)$errmsg, ENT_QUOTES, 'UTF-8'));
	}else{
		exit('获取登录数据失败');
	}
	// openid 为空会匹配到所有未绑定 QQ 的账号，必须拒绝
	if($openid === ''){
		exit('获取登录数据失败');
	}

	// 写库前统一转义（来自聚合登录接口的内容也不可信）
	$openid_sql = $DB->escape($openid);
	$nickname_sql = $DB->escape($nickname);
	$faceimg_sql = $DB->escape($faceimg);

	$row=$DB->get_row("SELECT * FROM `taixue_wangke_user` WHERE `qq_openid`='{$openid_sql}' limit 1");
	if($row){
		$user=$row['user'];
		$pass=$row['pass'];
		if($islogin==1){
			@header('Content-Type: text/html; charset=UTF-8');
			exit("<script language='javascript'>alert(".connect_js_alert("当前QQ已绑定用户:{$user}，请勿重复绑定！").");window.location.href='./index.php';</script>");
		}
		if($row['active'] == 0){
			exit('您的账号已被封禁！');
		}
		// token 里放数字 uid，common.php 按 uid 取用户并校验账号密码哈希
		$session=md5($user.$pass.$password_hash);
		$token=authcode("{$row['uid']}\t{$session}", 'ENCODE', SYS_KEY);
		set_login_cookie($token, time() + 7200*3000);
		wlog((int)$row['uid'],"QQ登录",daddslashes("使用QQ登录成功-{$conf['sitename']}"),'0');
		//$DB->query("UPDATE taixue_wangke_user SET endtime='$date' WHERE uid='{$row['uid']}'");
		exit("<script language='javascript'>window.location.href='/index.php';</script>");
	}elseif($islogin==1){
		$sds=$DB->query("update `taixue_wangke_user` set `qq_openid` ='{$openid_sql}',`nickname`='{$nickname_sql}',`faceimg`='{$faceimg_sql}' where `uid`='".(int)$userrow['uid']."'");
		@header('Content-Type: text/html; charset=UTF-8');
		if(!$sds){
			exit("<script language='javascript'>alert('绑定QQ失败，请稍后重试！');window.location.href='./index.php';</script>");
		}
		wlog((int)$userrow['uid'],"绑定QQ",daddslashes("{$userrow['name']}绑定QQ成功，QQ昵称为{$nickname}"),'0');
		exit("<script language='javascript'>alert('已成功绑定QQ！');window.location.href='./index.php';</script>");
	}else{
		// 重新打开会话，才能把 QQ 信息真正写进去
		if(session_status() !== PHP_SESSION_ACTIVE && !@session_start()){
			exit('会话启动失败，请稍后重试');
		}
		$_SESSION['Oauth_qq_openid']=$openid;
		$_SESSION['Oauth_qq_token']=$access_token;
		$_SESSION['Oauth_qq_nickname']=$nickname;
		$_SESSION['Oauth_qq_faceimg']=$faceimg;
		$back = isset($_SESSION['Oauth_back']) && is_string($_SESSION['Oauth_back']) ? $_SESSION['Oauth_back'] : '';
		session_write_close();
		@header('Content-Type: text/html; charset=UTF-8');
		$addstr = $back !== '' ? '?back='.rawurlencode($back) : '';
		exit("<script language='javascript'>window.location.href='./connect.php{$addstr}';</script>");
	}
}elseif($islogin==1){
	@header('Content-Type: text/html; charset=UTF-8');
	exit("<script language='javascript'>alert('您已登陆！');window.location.href='./index.php';</script>");
}elseif(empty($_SESSION['Oauth_qq_openid']) || empty($_SESSION['Oauth_qq_token'])){
	exit("<script language='javascript'>window.location.href='./index.php';</script>");
}else{
	exit("<script language='javascript'>alert('该QQ还未绑定账号哦！请先绑定之后在使用QQ登录');window.location.href='./index.php';</script>");
}

?>
