<?php
@header('Content-Type: text/html; charset=UTF-8');
include("../confing/common.php");
require_once("epay/notify.class.php");
require_once("epay/pay.function.php");

// 易支付同步跳转：验签方式和落账逻辑与 notify_url.php 相同（epay_settle 保证只落账一次），
// 刷新或重放这个链接只会提示"已支付过"，不会再加款/扣款
$type0 = isset($_GET['type0']) && $_GET['type0'] === 'tourist' ? 'tourist' : '';
$out_trade_no = epay_clean_trade_no(isset($_GET['out_trade_no']) ? $_GET['out_trade_no'] : '');
$srow = epay_get_pay_row($out_trade_no);

$cfg = $srow ? epay_config_for_row($srow) : null;
$guest = $srow ? epay_row_is_guest($srow) : ($type0 === 'tourist');

// 商户配置按支付记录取（游客订单用店主自己的密钥），密钥为空取不到配置，一律不通过
if (!$cfg) {
    exit(epay_js_return($guest, 0, $guest ? '充值失败1' : '充值失败2'));
}
$alipayNotify = new AlipayNotify($cfg);
if (!$alipayNotify->verifyReturn()) {
    exit(epay_js_return($guest, 0, $guest ? '充值失败1' : '充值失败2'));
}

$trade_no = isset($_GET['trade_no']) && is_string($_GET['trade_no']) ? $_GET['trade_no'] : '';
$trade_status = isset($_GET['trade_status']) && is_string($_GET['trade_status']) ? $_GET['trade_status'] : '';
$money = isset($_GET['money']) && is_string($_GET['money']) ? $_GET['money'] : '';
$pid = isset($_GET['pid']) && is_string($_GET['pid']) ? trim($_GET['pid']) : '';

if ($trade_status !== 'TRADE_FINISHED' && $trade_status !== 'TRADE_SUCCESS') {
    exit(epay_js_return($guest, 0, $guest ? '交易状态出错' : '交易状态不正确'));
}
if ($pid !== '' && $pid !== $cfg['partner']) {
    exit(epay_js_return($guest, 0, '商户信息不匹配'));
}

$res = epay_settle($srow, $money, $trade_no);
if ($res['status'] === 'ok') {
    if ($guest) {
        exit(epay_js_return(true, 1, '下单成功!'));
    }
    $cg = "成功充值" . epay_fmt($res['recharge']);
    if ($res['bonus'] != 0) {
        $cg .= "；本次赠送" . epay_fmt($res['bonus']) . "！";
    }
    exit(epay_js_return(false, 1, $cg));
}
if ($res['status'] === 'already') {
    exit(epay_js_return($guest, 1, $guest ? '订单已支付过!' : epay_fmt($srow['money']) . '已充值，请勿重复刷新'));
}
exit(epay_js_return($guest, 0, $res['msg']));
?>
