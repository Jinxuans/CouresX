<?php
// 公共文件要在任何输出之前引入（里面要开会话、发响应头）
include_once("../confing/common.php");
require_once("epay/submit.class.php");
require_once("epay/pay.function.php");
?>
<!DOCTYPE html>
<html lang="zh-cn">

<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>正在跳转支付界面...</title>
</head>
<body>
<?php
// 提示并结束（输出统一转义）
function epay_stop($msg)
{
    exit("<p>" . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . "</p></body></html>");
}

function get_protocol()
{
    global $conf;
    // 检查当前页面的协议
    // return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    return $conf['epay_protocol'] == 'http' ? "http" : "https";
}

// 支付方式只允许这三种
$type = isset($_GET['type']) && is_string($_GET['type']) ? $_GET['type'] : '';
if (!in_array($type, array('alipay', 'qqpay', 'wxpay'), true)) {
    epay_stop('支付方式不正确');
}
$type0 = isset($_GET['type0']) && $_GET['type0'] === 'tourist' ? 'tourist' : '';
$out_trade_no = epay_clean_trade_no(isset($_GET['out_trade_no']) ? $_GET['out_trade_no'] : '');

$row = epay_get_pay_row($out_trade_no);
if (!$row) {
    epay_stop('订单不存在');
}
if ((int)$row['status'] !== 0) {
    epay_stop('订单已支付或已失效');
}
$guest = epay_row_is_guest($row);

if ($type0 === 'tourist') {
    // 游客下单：订单必须是店铺的在线支付订单，并且属于请求里的店铺
    if (!$guest || (string)$row['type'] === 'tourist1') {
        epay_stop('订单不存在');
    }
    $uid = isset($_GET['uid']) ? (int)$_GET['uid'] : 1;
    if ($uid < 1 || (int)$row['uid'] !== $uid) {
        epay_stop('订单不属于该店铺');
    }
    $shop = $DB->get_row("select uid from taixue_wangke_user where uid='{$uid}' limit 1");
    if (!$shop) {
        epay_stop('店铺不存在');
    }
} else {
    // 代理充值：必须登录，并且订单属于当前账号
    if ($guest) {
        epay_stop('订单不存在');
    }
    if (!$islogin || empty($userrow)) {
        epay_stop('请先登录');
    }
    if ((int)$row['uid'] !== (int)$userrow['uid']) {
        epay_stop('订单不属于当前账号');
    }
    // 记录本次选择的支付方式（type 已白名单）。游客订单的 type 用来标记店铺订单，不改
    $DB->query("update `taixue_wangke_pay` set `type`='{$type}' where `out_trade_no`='" . daddslashes($out_trade_no) . "' and `status`=0");
}

$alipay_config = epay_config_for_row($row);
if (!$alipay_config) {
    epay_stop($guest ? '店铺未配置支付信息，暂时无法支付' : '站点未配置支付信息，暂时无法支付');
}

$domain = (string)$row['domain'];
if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $domain)) {
    epay_stop('订单域名不正确');
}

//构造请求的参数数组
$parameter = array(
    "pid" => $alipay_config['partner'],
    "type" => $type,
    "notify_url"    => get_protocol() . '://' . $domain . '/epay/notify_url.php' . ($guest ? '?type0=tourist' : ''),
    "return_url"    => get_protocol() . '://' . $domain . '/epay/return_url.php' . ($guest ? '?type0=tourist' : ''),
    "out_trade_no"    => $row['out_trade_no'],
    "name"    => $row['name'],
    "money"    => $row['money'],
    "sitename"    => $domain
);

//建立请求
$alipaySubmit = new AlipaySubmit($alipay_config);
$html_text = $alipaySubmit->buildRequestForm($parameter);
echo $html_text;
?>
</body>

</html>
