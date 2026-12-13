<?php
function md5Sign($prestr, $key) {
	$prestr = $prestr . $key;
	return md5($prestr);
}
// 验签：密钥为空一律不通过，比较用 hash_equals
function md5Verify($prestr, $sign, $key) {
	if (!is_string($key) || $key === '' || !is_string($sign)) {
		return false;
	}
	return hash_equals(md5($prestr . $key), $sign);
}
?>
