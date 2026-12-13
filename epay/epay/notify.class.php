<?php
require_once("core.function.php");
require_once("md5.function.php");
class AlipayNotify {
	var $alipay_config;
	var $http_verify_url;
	var $https_verify_url;
	function __construct($alipay_config){
		$this->alipay_config = $alipay_config;
		$apiurl = isset($this->alipay_config['apiurl']) ? $this->alipay_config['apiurl'] : '';
		$this->http_verify_url = $apiurl.'api.php?';
		$this->https_verify_url = $apiurl.'api.php?';
	}
    function AlipayNotify($alipay_config) {
    	$this->__construct($alipay_config);
    }
	// 异步通知验签（只校验签名；金额、状态、订单归属由调用方校验）
	function verifyNotify(){
		return $this->verifyParams($_GET);
	}
	// 同步跳转验签
	function verifyReturn(){
		return $this->verifyParams($_GET);
	}
	// type0、uid 是本站自己带的参数，不在签名里
	function verifyParams($para){
		unset($para['type0']);
		unset($para['uid']);
		if(empty($para) || !isset($para['sign']) || !is_string($para['sign'])) {
			return false;
		}
		foreach ($para as $val) {
			if (!is_scalar($val)) {
				return false;
			}
		}
		return $this->getSignVeryfy($para, $para['sign']);
	}
	function getSignVeryfy($para_temp, $sign) {
		$para_filter = paraFilter($para_temp);
		$para_sort = argSort($para_filter);
		$prestr = createLinkstring($para_sort);
		$key = isset($this->alipay_config['key']) ? $this->alipay_config['key'] : '';
		return md5Verify($prestr, $sign, $key);
	}
	function getResponse($notify_id) {
		$transport = strtolower(trim($this->alipay_config['transport']));
		$partner = trim($this->alipay_config['partner']);
		$veryfy_url = '';
		if($transport == 'https') {
			$veryfy_url = $this->https_verify_url;
		}
		else {
			$veryfy_url = $this->http_verify_url;
		}
		$veryfy_url = $veryfy_url."partner=" . $partner . "&notify_id=" . $notify_id;
		$responseTxt = getHttpResponseGET($veryfy_url, $this->alipay_config['cacert']);
		return $responseTxt;
	}
}
?>
