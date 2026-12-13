<?php
// 易支付下单/回调共用函数（epay.php、notify_url.php、return_url.php 使用）

// 商户订单号只允许字母数字下划线横线，不合法返回空串
function epay_clean_trade_no($v)
{
	if (!is_string($v) || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $v)) {
		return '';
	}
	return $v;
}

// 按商户订单号取支付记录，没有返回 null
function epay_get_pay_row($out_trade_no)
{
	global $DB;
	if ($out_trade_no === '') {
		return null;
	}
	$row = $DB->get_row("select * from taixue_wangke_pay where `out_trade_no`='" . daddslashes($out_trade_no) . "' limit 1");
	return $row ? $row : null;
}

// 游客（店铺）订单：type 是 tourist/tourist1，或者记录了店铺（payUser 非空）。代理充值记录两者都没有
function epay_row_is_guest($row)
{
	$t = isset($row['type']) ? (string)$row['type'] : '';
	if ($t === 'tourist' || $t === 'tourist1') {
		return true;
	}
	return isset($row['payUser']) && trim((string)$row['payUser']) !== '';
}

// 这条支付记录该用哪套商户配置：游客订单且店铺不是站长时用店主自己的 payData，其余用站点设置。
// 接口地址、商户ID、密钥任何一项为空都返回 null（密钥为空不能验签，也不能发起支付）
function epay_config_for_row($row)
{
	global $DB, $alipay_config;
	$cfg = array(
		'sign_type' => 'MD5',
		'input_charset' => 'utf-8',
		'transport' => 'http',
		'apiurl' => '',
		'partner' => '',
		'key' => ''
	);
	if (is_array($alipay_config)) {
		foreach (array('transport', 'apiurl', 'partner', 'key') as $k) {
			if (isset($alipay_config[$k]) && is_string($alipay_config[$k])) {
				$cfg[$k] = $alipay_config[$k];
			}
		}
	}
	if (epay_row_is_guest($row) && (int)$row['uid'] !== 1) {
		$u = $DB->get_row("select payData from taixue_wangke_user where uid='" . (int)$row['uid'] . "' limit 1");
		if (!$u) {
			return null;
		}
		$raw = '';
		foreach ($u as $k => $v) {
			if (strcasecmp($k, 'paydata') === 0) {
				$raw = (string)$v;
			}
		}
		$pd = json_decode($raw, true);
		if (!is_array($pd)) {
			return null;
		}
		$cfg['apiurl'] = isset($pd['epay_api']) && is_string($pd['epay_api']) ? $pd['epay_api'] : '';
		$cfg['partner'] = isset($pd['epay_pid']) && is_string($pd['epay_pid']) ? $pd['epay_pid'] : '';
		$cfg['key'] = isset($pd['epay_key']) && is_string($pd['epay_key']) ? $pd['epay_key'] : '';
	}
	$cfg['apiurl'] = trim($cfg['apiurl']);
	$cfg['partner'] = trim($cfg['partner']);
	if ($cfg['apiurl'] === '' || $cfg['partner'] === '' || $cfg['key'] === '') {
		return null;
	}
	if (!preg_match('#^https?://#i', $cfg['apiurl'])) {
		return null;
	}
	if (substr($cfg['apiurl'], -1) !== '/') {
		$cfg['apiurl'] .= '/';
	}
	return $cfg;
}

// 充值赠送：每档 [min, max)，max 为 '' 表示没有上限；取第一个命中的档位。返回赠送金额（不做千分位格式化）
function epay_bonus($money)
{
	global $DB, $conf;
	if (empty($conf['epay_zs_open'])) {
		return 0.0;
	}
	$row = $DB->get_row("select k from taixue_wangke_config where v='epay_zs' limit 1");
	$tiers = json_decode($row && isset($row['k']) ? (string)$row['k'] : '', true);
	if (!is_array($tiers)) {
		return 0.0;
	}
	foreach ($tiers as $t) {
		if (!is_array($t)) {
			continue;
		}
		$min = isset($t['min']) ? (float)$t['min'] : 0.0;
		$max = isset($t['max']) ? $t['max'] : '';
		$unbounded = ($max === '' || $max === null || (is_string($max) && trim($max) === ''));
		if ($money >= $min && ($unbounded || $money < (float)$max)) {
			$zs = isset($t['zsprice']) ? (float)$t['zsprice'] : 0.0;
			return $zs > 0 ? round($money * $zs / 100, 3) : 0.0;
		}
	}
	return 0.0;
}

// 金额转成不带多余 0 的字符串（展示用）
function epay_fmt($n)
{
	$s = sprintf('%.3F', (float)$n);
	if (strpos($s, '.') !== false) {
		$s = rtrim(rtrim($s, '0'), '.');
	}
	return $s;
}

// 回调页给父页面的脚本：$guest 为店铺（游客）页面
function epay_js_return($guest, $code, $msg)
{
	$m = json_encode((string)$msg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	if ($m === false) {
		$m = '""';
	}
	$code = (int)$code;
	if ($guest) {
		return "<script>top.window.touristPageVue.returnMethod({$code},{$m});</script>";
	}
	return "<script>Array.from(top.window).find(item=> typeof item.touristPageVue === 'object' ).touristPageVue.returnMethod({$code},{$m});</script>";
}

function epay_result($status, $msg, $guest, $recharge = 0, $bonus = 0)
{
	return array('status' => $status, 'msg' => $msg, 'guest' => $guest, 'recharge' => $recharge, 'bonus' => $bonus);
}

// 已验过签名的支付成功通知，落账。notify 和 return 两个入口都走这里。
// 幂等：先 UPDATE pay SET status=1 ... WHERE out_trade_no=? AND status=0，影响行数为 1 的那一个请求才执行加款/扣款，
// 其余请求（并发的、重放的）得到 'already'，什么都不做。
// 返回 status：ok=本次落账成功，already=之前已处理过，fail=不能落账（msg 为原因）
function epay_settle($srow, $money_get, $trade_no)
{
	global $DB, $conf;
	if (!$srow) {
		return epay_result('fail', '订单不存在', false);
	}
	$guest = epay_row_is_guest($srow);
	if ((string)$srow['type'] === 'tourist1') {
		return epay_result('fail', '该订单为审核模式订单，无需支付', $guest);
	}
	if ((int)$srow['status'] === 1) {
		return epay_result('already', '订单已支付过', $guest);
	}
	if ((int)$srow['status'] !== 0) {
		return epay_result('fail', '订单状态不正确', $guest);
	}
	if (!is_numeric($money_get)) {
		return epay_result('fail', '金额不正确', $guest);
	}
	$paid = (float)$srow['money'];
	if ($paid <= 0 || abs($paid - (float)$money_get) > 0.00001) {
		return epay_result('fail', '支付金额与订单不一致', $guest);
	}

	$now = date('Y-m-d H:i:s');
	$tn = daddslashes(substr((string)$trade_no, 0, 100));
	$otn = daddslashes((string)$srow['out_trade_no']);
	$uid = (int)$srow['uid'];
	$owner = $DB->get_row("select * from taixue_wangke_user where uid='{$uid}' limit 1");
	if (!$owner) {
		return epay_result('fail', '用户不存在', $guest);
	}
	$claim_sql = "UPDATE `taixue_wangke_pay` SET `status`=1, `endtime`='{$now}', `trade_no`='{$tn}' WHERE `out_trade_no`='{$otn}' AND `status`=0";
	$revert_sql = "UPDATE `taixue_wangke_pay` SET `status`=0, `endtime`=NULL, `trade_no`='' WHERE `out_trade_no`='{$otn}' AND `status`=1 AND `trade_no`='{$tn}'";
	$uname = daddslashes((string)$owner['user']);

	if ($guest) {
		// 店铺订单：订单必须还在待支付
		$ord = $DB->get_row("select hid from taixue_wangke_order where `out_trade_no`='{$otn}' and `type`='tourist' and `status`='待支付' limit 1");
		if (!$ord) {
			return epay_result('fail', '订单状态不正确', true);
		}
		if (!$DB->query($claim_sql)) {
			return epay_result('fail', '系统繁忙，请稍后重试', true);
		}
		if ($DB->affected() != 1) {
			return epay_result('already', '订单已支付过', true);
		}
		// 以下只有抢到支付状态的这一个请求会执行：先扣店主成本，再放行订单
		$cost = (float)$srow['money2'];
		if ($cost < 0) {
			$cost = 0;
		}
		if (!money_deduct($uid, $cost)) {
			$DB->query($revert_sql);
			wlog($uid, "游客下单", "商铺 " . $uid . " | 游客已付款但店铺余额不足，订单暂未提交（需扣成本" . epay_fmt($cost) . "）", 0);
			return epay_result('fail', '店铺余额不足，订单暂未提交，请联系店主', true);
		}
		$ds = order_dockstatus($ord['hid']);
		$DB->query("UPDATE `taixue_wangke_order` SET `status`='待处理', `dockstatus`='{$ds}', `paytime`='{$now}' WHERE `out_trade_no`='{$otn}' AND `type`='tourist' AND `status`='待支付'");
		if ($DB->affected() < 1) {
			// 订单已不在待支付（例如被取消），把刚扣的成本退回店主
			if ($cost > 0) {
				$DB->query("UPDATE `taixue_wangke_user` SET `money`=`money`+" . sprintf('%.3F', $cost) . " WHERE `uid`='{$uid}'");
			}
			wlog($uid, "游客下单", "商铺 " . $uid . " | 游客付款时订单状态已变化，已退回店铺成本" . epay_fmt($cost), $cost);
			return epay_result('fail', '订单状态已变化，请联系店主', true);
		}
		wlog($uid, "游客下单", "商铺 " . $uid . " | 游客成功下单,售价：" . epay_fmt($paid) . "，扣除店铺成本：" . epay_fmt($cost), -$cost);
		return epay_result('ok', '下单成功!', true, $paid, 0);
	}

	// 代理充值
	if (!$DB->query($claim_sql)) {
		return epay_result('fail', '系统繁忙，请稍后重试', false);
	}
	if ($DB->affected() != 1) {
		return epay_result('already', '订单已支付过', false);
	}
	$bonus = epay_bonus($paid);
	$total = $paid + $bonus;
	// 相对加款：余额加（充值+赠送），累计充值只加充值金额
	$ok = $DB->query("UPDATE `taixue_wangke_user` SET `money`=`money`+" . sprintf('%.3F', $total) . ", `zcz`=`zcz`+" . sprintf('%.3F', $paid) . " WHERE `uid`='{$uid}'");
	if (!$ok || $DB->affected() != 1) {
		$DB->query($revert_sql);
		return epay_result('fail', '充值入账失败，请稍后重试', false);
	}
	wlog($uid, "在线充值", "用户[{$uname}]成功充值" . epay_fmt($paid), $paid);
	if ($bonus != 0) {
		wlog($uid, "在线充值", "用户[{$uname}]充值金额达标赠送" . epay_fmt($bonus), $bonus);
	}
	if (!empty($conf["smtp_open_cz"])) {
		$host = isset($_SERVER["HTTP_HOST"]) ? htmlspecialchars($_SERVER["HTTP_HOST"], ENT_QUOTES, 'UTF-8') : '';
		emailGo($uid, $conf["smtp_user"], "💰【UID:" . $uid . "】在线充值成功", "充值金额：" . epay_fmt($paid) . "<br />支付方式：" . htmlspecialchars((string)$srow['type'], ENT_QUOTES, 'UTF-8') . "<hr />充值时间：" . $now . "<br />来源：" . $host, (empty($owner['qq']) ? $owner['user'] : $owner['qq']) . '@qq.com', "在线充值");
	}
	return epay_result('ok', '成功充值', false, $paid, $bonus);
}
?>
