<?php
@header('Content-Type: text/html; charset=UTF-8');
include("../confing/common.php");
require_once("epay/notify.class.php");
require_once("epay/pay.function.php");

// 易支付异步通知：只有验签通过并且订单金额一致才落账；落账由 epay_settle 保证只执行一次。
// 处理成功或之前已处理过都输出 success，其余输出 fail
$out_trade_no = epay_clean_trade_no(isset($_GET['out_trade_no']) ? $_GET['out_trade_no'] : '');
$srow = epay_get_pay_row($out_trade_no);
if (!$srow) {
    exit("fail");
}

// 商户配置按支付记录取（游客订单用店主自己的密钥），密钥为空取不到配置，一律不通过
$cfg = epay_config_for_row($srow);
if (!$cfg) {
    exit("fail");
}

$alipayNotify = new AlipayNotify($cfg);
if (!$alipayNotify->verifyNotify()) {
    exit("fail");
}

$trade_no = isset($_GET['trade_no']) && is_string($_GET['trade_no']) ? $_GET['trade_no'] : '';
$trade_status = isset($_GET['trade_status']) && is_string($_GET['trade_status']) ? $_GET['trade_status'] : '';
$money = isset($_GET['money']) && is_string($_GET['money']) ? $_GET['money'] : '';
$pid = isset($_GET['pid']) && is_string($_GET['pid']) ? trim($_GET['pid']) : '';

if ($trade_status !== 'TRADE_FINISHED' && $trade_status !== 'TRADE_SUCCESS') {
    exit("fail");
}
if ($pid !== '' && $pid !== $cfg['partner']) {
    exit("fail");
}

$res = epay_settle($srow, $money, $trade_no);
echo ($res['status'] === 'ok' || $res['status'] === 'already') ? "success" : "fail";
?>
