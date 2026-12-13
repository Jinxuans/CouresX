<?php

// 安装页还在且没有安装锁（install/install.lock）时进入安装
if (file_exists("install/index.php") && !file_exists("install/install.lock")) {
	echo "准备安装程序，请稍等...";
	echo "<meta http-equiv='refresh' content='1;url=/install'>";
	exit();
}

// 引入公共文件之前不能有任何输出，否则会话和响应头都会失效
include 'confing/common.php';
// 首页组件路径来自站点设置，只允许 index/ 目录内已存在的文件
$homeRel = (string)($conf["onlineStore_open"] == '1' ? $conf['storePath'] : $conf['f_homePath']);
$homeInclude = $root.'/index/'.$homeRel;
if(strpos($homeRel, '..') !== false || !is_file($homeInclude)){
    http_response_code(404);
    exit('404 Not Found');
}
include_once($homeInclude);
