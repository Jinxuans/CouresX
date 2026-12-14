<?php

// 错误报告
error_reporting(E_ALL);

$root = $_SERVER['DOCUMENT_ROOT']?$_SERVER['DOCUMENT_ROOT']:dirname(dirname(__FILE__)).'/';
if (!isset($port)){
    $port = '3306';
}

define('IN_CRONLITE', true);
// define('ROOT', dirname(__FILE__) . '/');
define('ROOT', __DIR__ . DIRECTORY_SEPARATOR);

// 设置时区
date_default_timezone_set("Asia/Shanghai");

// 当前时间，写库和显示统一用这个格式（上面已设北京时间）
$date = date('Y-m-d H:i:s');

// 今天
$jtdate = date("Y-m-d");
// 昨天
$ztdate = date("Y-m-d", strtotime("-1 day"));

session_start();

function return_403($t="无法访问"){
    header("HTTP/1.1 403 Forbidden");
    exit('<meta name="viewport" content="width=device-width, initial-scale=1.0, minimum-scale=1.0, maximum-scale=1.0, user-scalable=0">403 '.$t);
}

$scriptpath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
$sitepath = substr($scriptpath, 0, strrpos($scriptpath, '/'));
$siteurl = (($_SERVER['SERVER_PORT'] ?? '') == '443' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . $sitepath . '/';

include_once(ROOT . "config.php");

// 登录 cookie 的加密密钥：安装器随机生成并写进 config.php 的 $syskey；
// config.php 里没有时由数据库连接信息派生，每个站点不同
define('SYS_KEY', !empty($syskey) ? $syskey : hash('sha256', "coursex|{$host}|{$port}|{$user}|{$pwd}|{$dbname}"));

// 数据库
$DB = new DB($host, $user, $pwd, $dbname, $port);

$conf = array();
$confReturn = $DB->query("SELECT * FROM `taixue_wangke_config`");
while ($row = $DB->fetch($confReturn)) {
	$conf[$row['v']] = $row['k'];
}
// 程序版本以代码里的 version.php 为准（库里的 version 只是安装/升级时记下的值）
require_once ROOT . 'version.php';
$conf['version'] = APP_VERSION;

// 是否已跑路（命令行下的后台任务不跳转；登录页、网站设置和后台接口照常可用，站长才能登录后关闭）
if(PHP_SAPI !== 'cli' && $conf['paolu'] == '1' && !in_array(basename($_SERVER['PHP_SELF']), ["paolu.php", "login.php", "wzsz.php", "apiadmin.php", "runner.php"], true)){
    header("Location: http://".$_SERVER['HTTP_HOST'].'/'.$conf["paolu_u"]);
    exit();
}

if (is_file(ROOT . '360safe/360webscan.php')) {
    require_once($root.'/confing/360safe/360webscan.php');
}

$password_hash = '!@#%!s?';
include_once ROOT . "../Checkorder/configuration.php";

// 当前请求的客户端 IP（wlog、支付记录等用）
$clientip = PHP_SAPI === 'cli' ? '' : real_ip();

// 支付
$alipay_config['sign_type'] = strtoupper('MD5');
$alipay_config['input_charset'] = strtolower('utf-8');
$alipay_config['transport'] = 'http';
$alipay_config['apiurl'] = $conf['epay_api'];
$alipay_config['partner'] = $conf['epay_pid'];
$alipay_config['key'] = $conf['epay_key'];
if (!defined('IN_CRONLITE'))
	exit();

// 登录态：cookie 解密并且账号密码哈希校验通过后才有 $userrow，否则 $userrow 为空、$islogin 为 0
$islogin = 0;
$userrow = null;
if (isset($_COOKIE["admin_tokens"]) && is_string($_COOKIE["admin_tokens"])) {
	$authToken = explode("\t", authcode($_COOKIE['admin_tokens'], 'DECODE', SYS_KEY), 2);
	if (count($authToken) === 2 && preg_match('/^[1-9]\d*$/', $authToken[0])) {
		$authRow = $DB->get_row("SELECT * FROM taixue_wangke_user WHERE uid='" . (int)$authToken[0] . "' limit 1");
		if ($authRow && hash_equals(md5($authRow['user'] . $authRow['pass'] . $password_hash), (string)$authToken[1])) {
			if ($authRow['active'] == 0) {
				setcookie("admin_tokens", "", time() - 216000, '/');
				exit('您的账号已被封禁！');
			}
			$userrow = $authRow;
			$islogin = 1;
		}
	}
	unset($authToken, $authRow);
}

session_write_close();

// 后台任务（redis/supervisor.php）没在运行时由网页请求拉起
if (PHP_SAPI !== 'cli') {
    include_once dirname(__DIR__) . '/redis/supervisorctl.php';
    svctl_keepalive();
}

?>