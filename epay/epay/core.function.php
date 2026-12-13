<?php
// 把数组拼成 key=value&key=value（不转义，签名用）
function createLinkstring($para) {
	$arg  = "";
	foreach ($para as $key => $val) {
		$arg .= $key . "=" . $val . "&";
	}
	// 去掉最后一个 &
	if ($arg !== "") {
		$arg = substr($arg, 0, -1);
	}
	return $arg;
}
// 同上，值做 urlencode
function createLinkstringUrlencode($para) {
	$arg  = "";
	foreach ($para as $key => $val) {
		$arg .= $key . "=" . urlencode($val) . "&";
	}
	if ($arg !== "") {
		$arg = substr($arg, 0, -1);
	}
	return $arg;
}
// 去掉 sign、sign_type 和空值参数
function paraFilter($para) {
	$para_filter = array();
	foreach ($para as $key => $val) {
		if ((string)$key === "sign" || (string)$key === "sign_type" || $val === null || (is_scalar($val) && (string)$val === "")) {
			continue;
		}
		$para_filter[$key] = $val;
	}
	return $para_filter;
}
function argSort($para) {
	ksort($para);
	reset($para);
	return $para;
}
function logResult($word='') {
	$fp = fopen("log.txt","a");
	flock($fp, LOCK_EX) ;
	fwrite($fp,"执行日期：".date("YmdHis", time())."\n".$word."\n");
	flock($fp, LOCK_UN);
	fclose($fp);
}
function getHttpResponsePOST($url, $cacert_url, $para, $input_charset = '') {
	if (trim($input_charset) != '') {
		$url = $url."_input_charset=".$input_charset;
	}
	$curl = curl_init($url);
	curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
	curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
	curl_setopt($curl, CURLOPT_CAINFO,$cacert_url);
	curl_setopt($curl, CURLOPT_HEADER, 0 );
	curl_setopt($curl,CURLOPT_RETURNTRANSFER, 1);
	curl_setopt($curl,CURLOPT_POST,true);
	curl_setopt($curl,CURLOPT_POSTFIELDS,$para);
	$responseText = curl_exec($curl);
	curl_close($curl);
	return $responseText;
}
function getHttpResponseGET($url,$cacert_url) {
	$curl = curl_init($url);
	curl_setopt($curl, CURLOPT_HEADER, 0 );
	curl_setopt($curl,CURLOPT_RETURNTRANSFER, 1);
	curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
	curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
	curl_setopt($curl, CURLOPT_CAINFO,$cacert_url);
	$responseText = curl_exec($curl);
	curl_close($curl);
	return $responseText;
}
function charsetEncode($input,$_output_charset ,$_input_charset) {
	$output = "";
	if(!isset($_output_charset) )$_output_charset  = $_input_charset;
	if($_input_charset == $_output_charset || $input ==null ) {
		$output = $input;
	} elseif (function_exists("mb_convert_encoding")) {
		$output = mb_convert_encoding($input,$_output_charset,$_input_charset);
	} elseif(function_exists("iconv")) {
		$output = iconv($_input_charset,$_output_charset,$input);
	} else die("sorry, you have no libs support for charset change.");
	return $output;
}
function charsetDecode($input,$_input_charset ,$_output_charset) {
	$output = "";
	if(!isset($_input_charset) )$_input_charset  = $_input_charset ;
	if($_input_charset == $_output_charset || $input ==null ) {
		$output = $input;
	} elseif (function_exists("mb_convert_encoding")) {
		$output = mb_convert_encoding($input,$_output_charset,$_input_charset);
	} elseif(function_exists("iconv")) {
		$output = iconv($_input_charset,$_output_charset,$input);
	} else die("sorry, you have no libs support for charset changes.");
	return $output;
}
?>
