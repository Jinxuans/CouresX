<?php

$root = $_SERVER['DOCUMENT_ROOT'];
include ($root . '/confing/common.php');

// 安全权限控制
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    exit("你想干啥？-1");
}

$act = isset($_GET['act']) && is_string($_GET['act']) ? $_GET['act'] : '';

// 取 POST 里的标量字符串（数组等一律当空）
function post_str($key)
{
    return isset($_POST[$key]) && is_scalar($_POST[$key]) ? trim((string)$_POST[$key]) : '';
}

// 取 POST 里的数组
function post_arr($key)
{
    return isset($_POST[$key]) && is_array($_POST[$key]) ? $_POST[$key] : array();
}

// 取数组里的标量字符串
function arr_str($arr, $key)
{
    return is_array($arr) && isset($arr[$key]) && is_scalar($arr[$key]) ? trim((string)$arr[$key]) : '';
}

// 按列名（不区分大小写）取数据库行里的值
function row_get($row, $name)
{
    if (!is_array($row)) {
        return null;
    }
    foreach ($row as $k => $v) {
        if (strcasecmp((string)$k, $name) === 0) {
            return $v;
        }
    }
    return null;
}

// SQL 字符串转义（只转义一次，拼进单引号里用）
function t_esc($s)
{
    global $DB;
    return $DB->escape((string)$s);
}

// 截断字符串，并去掉不可见控制字符（保留换行、制表）
function cut_str($s, $len)
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s);
    return function_exists('mb_substr') ? mb_substr($s, 0, $len, 'UTF-8') : substr($s, 0, $len);
}

function tourist_out($arr)
{
    exit(json_encode($arr, JSON_PARTIAL_OUTPUT_ON_ERROR));
}

// 游客UID（店铺）。后台操作会在 is_admin() 里改成当前登录的店主
$touristUID = (int)post_str('uid');
if ($touristUID < 1) {
    $touristUID = 1;
}
$user = $DB->get_row("select * from taixue_wangke_user where uid = '{$touristUID}' limit 1 ");

// 后台请求：必须是已登录的店主，并且只能操作自己的店铺
function is_admin()
{
    global $islogin, $userrow, $touristUID, $user, $DB;
    if ($islogin != 1 || empty($userrow) || empty($userrow['uid'])) {
        return_403();
    }
    $touristUID = (int)$userrow['uid'];
    $user = $DB->get_row("select * from taixue_wangke_user where uid = '{$touristUID}' limit 1 ");
    if (!$user) {
        return_403();
    }
}

// 店铺必须存在并且已初始化（游客请求用）
function shop_must_ready()
{
    global $user;
    if (!$user || empty($user['tourist'])) {
        jsonReturn(-1, "商城不存在或未初始化");
    }
}

// JSON 字符串解码成数组，不是数组返回 null（paydata、touristdata、mall_custom 共用）
function json_array($raw)
{
    $r = json_decode((string)$raw, true);
    return is_array($r) ? $r : null;
}

// 把数组存进用户表的 JSON 列（paydata / touristdata）：编码后只转义一次
function user_json_save($col, $uid, $arr)
{
    global $DB;
    if ($col !== 'paydata' && $col !== 'touristdata') {
        return false;
    }
    $j = json_encode($arr, JSON_UNESCAPED_UNICODE);
    if ($j === false) {
        return false;
    }
    $j = t_esc($j);
    return (bool)$DB->query("UPDATE taixue_wangke_user SET {$col}='{$j}' WHERE uid='" . (int)$uid . "'");
}

function pay_default()
{
    return array(
        "type" => "0",
        "epay_api" => "https://epay.leaderx.cn/", // 易支付API
        "epay_pid" => "", // 商户ID
        "epay_key" => "", // 商户KEY
        "is_alipay" => "1",
        "is_wxpay" => "0",
        "is_qqpay" => "0",
    );
}

function tourist_default($uid, $shop)
{
    global $conf;
    if ((int)$uid === 1) {
        $base = isset($conf['sitename']) ? (string)$conf['sitename'] : '';
    } else {
        $base = (string)row_get($shop, 'name');
    }
    $qq = (string)row_get($shop, 'qq');
    return array(
        "sitename" => $base . '的铺子',
        "notice" => '',
        "qqkefu" => $qq !== '' ? $qq : (string)row_get($shop, 'user'),
    );
}

// 店铺的商城配置：库里不是合法数据时用默认值（$save 为真时同时写库）
function tourist_data_load($uid, $shop, $save)
{
    $td = json_array(row_get($shop, 'touristdata'));
    if ($td === null) {
        $td = tourist_default($uid, $shop);
        if ($save) {
            user_json_save('touristdata', $uid, $td);
        }
    }
    return $td;
}

// 店铺的支付配置：缺项补默认值（$save 为真时有变化才写库）
function paydata_load($uid, $shop, $save)
{
    $def = pay_default();
    $pd = json_array(row_get($shop, 'paydata'));
    if ($pd === null || count($pd) <= 0) {
        $pd = $def;
        if ($save) {
            user_json_save('paydata', $uid, $pd);
        }
        return $pd;
    }
    $merged = array_merge($def, $pd);
    if ($save && count($merged) !== count($pd)) {
        user_json_save('paydata', $uid, $merged);
    }
    return $merged;
}

// 商品成本：基础价按代理的加价算
function class_cost($class, $addprice)
{
    $p = (float)(isset($class['price']) ? $class['price'] : 0);
    $a = (float)$addprice;
    if (isset($class['yunsuan']) && $class['yunsuan'] == "+") {
        return round($p + $a, 2);
    }
    return round($p * $a, 2);
}

// 商城默认售价：成本 + 站点设置的默认加价（带 % 按比例）
function shop_add_price($cost)
{
    global $conf;
    $add = isset($conf['onlineStore_add']) ? (string)$conf['onlineStore_add'] : '0';
    $n = (float)$add;
    if (strpos($add, "%") !== false) {
        $r = $cost + $cost * $n / 100;
    } else {
        $r = $cost + $n;
    }
    return round($r, 2);
}

// 在 mall_custom 里找店铺的独立配置，没有返回 -1
function mall_find($mc, $uid)
{
    foreach ($mc as $k => $v) {
        if (is_array($v) && isset($v['uid']) && (int)$v['uid'] === (int)$uid) {
            return $k;
        }
    }
    return -1;
}

// 同步店铺的商品独立配置：补齐新增商品，管理员下架的商品同步下架，售价低于成本的抬到成本。
// 只有内容变化才写库
function cldata_init($uid, $shop)
{
    global $DB;
    $uid = (int)$uid;
    $addprice = row_get($shop, 'addprice');

    $res = $DB->query("select cid,name,price,yunsuan,fenlei,status,mall_custom from taixue_wangke_class order by cid");
    $rows = array();
    while ($row = $DB->fetch($res)) {
        $rows[] = $row;
    }

    foreach ($rows as $value) {
        $mc = json_array($value['mall_custom']);
        if ($mc === null) {
            $mc = array();
        }
        $before = json_encode($mc, JSON_UNESCAPED_UNICODE);

        $cost = class_cost($value, $addprice);
        $duli = array(
            "uid" => $uid,
            "name" => $value['name'],
            "price" => shop_add_price($cost),
            "status" => 0,
            "fenlei" => $value['fenlei'],
        );

        $idx = mall_find($mc, $uid);
        if ($idx < 0) {
            $mc[] = $duli;
        } else {
            $e = $mc[$idx];
            if ((int)$value['status'] === 0) {
                $e['status'] = 0;
            }
            if (!isset($e['price']) || !is_numeric($e['price']) || $cost > (float)$e['price']) {
                $e['price'] = $duli['price'];
            }
            foreach ($duli as $k => $v) {
                if (!array_key_exists($k, $e)) {
                    $e[$k] = $v;
                }
            }
            $mc[$idx] = $e;
        }

        $after = json_encode($mc, JSON_UNESCAPED_UNICODE);
        if ($after !== false && $after !== $before) {
            $DB->query("update taixue_wangke_class set mall_custom='" . t_esc($after) . "' where cid='" . (int)$value['cid'] . "' ");
        }
    }
}

// 同步店铺的分类独立配置：补齐新增分类，管理员下架的分类同步下架。只有内容变化才写库
function fldata_init($uid)
{
    global $DB;
    $uid = (int)$uid;

    $res = $DB->query("select id,name,status,mall_custom from taixue_wangke_fenlei order by id");
    $rows = array();
    while ($row = $DB->fetch($res)) {
        $rows[] = $row;
    }

    foreach ($rows as $value) {
        $mc = json_array($value['mall_custom']);
        if ($mc === null) {
            $mc = array();
        }
        $before = json_encode($mc, JSON_UNESCAPED_UNICODE);

        $duli = array(
            "uid" => $uid,
            "name" => $value['name'],
            "status" => 1,
        );

        $idx = mall_find($mc, $uid);
        if ($idx < 0) {
            $mc[] = $duli;
        } else {
            $e = $mc[$idx];
            if ((int)$value['status'] === 0) {
                $e['status'] = 0;
            }
            foreach ($duli as $k => $v) {
                if (!array_key_exists($k, $e)) {
                    $e[$k] = $v;
                }
            }
            $mc[$idx] = $e;
        }

        $after = json_encode($mc, JSON_UNESCAPED_UNICODE);
        if ($after !== false && $after !== $before) {
            $DB->query("update taixue_wangke_fenlei set mall_custom='" . t_esc($after) . "' where id='" . (int)$value['id'] . "' ");
        }
    }
}

$now = date('Y-m-d H:i:s');

switch ($act) {
    // 前台

    case 'v_ok':
        // 检测是否需要初始化
        if (!$user) {
            jsonReturn(-1, "商城不存在");
        }
        if (empty($user["tourist"])) {
            tourist_out(array("code" => 1, "msg" => "未初始化", "ok" => 0, "uid" => $touristUID));
        }
        // 游客只读：库里没有合法配置时用默认值，不写库
        $touristdata = tourist_data_load($touristUID, $user, false);
        tourist_out(array("code" => 1, "msg" => "已初始化", "ok" => 1, "uid" => $touristUID, "webConfig" => $touristdata));

        break;
    // 进行初始化（店主在后台操作）
    case "dataInit":
        is_admin();

        // 初始化商品、分类
        cldata_init($touristUID, $user);
        fldata_init($touristUID);

        // 支付配置只补缺项，不覆盖已有配置
        paydata_load($touristUID, $user, true);
        tourist_data_load($touristUID, $user, true);

        // 更新初始化状态
        $DB->query("update taixue_wangke_user set tourist=1 where uid='{$touristUID}'");

        tourist_out(array("code" => 1, "msg" => "完成"));

        break;
    case "getfenlei":
        shop_must_ready();
        fldata_init($touristUID);

        $fenlei_result = $DB->query("select * from taixue_wangke_fenlei where status=1 order by time desc");
        $fenlei_data = array();
        while ($row = $DB->fetch($fenlei_result)) {
            $fenlei_data[] = $row;
        }
        $data = array();
        foreach ($fenlei_data as $value) {
            $mall_custom = json_array($value["mall_custom"]);
            if ($mall_custom === null) {
                continue;
            }
            $idx = mall_find($mall_custom, $touristUID);
            if ($idx >= 0 && isset($mall_custom[$idx]["status"]) && $mall_custom[$idx]["status"] == 1) {
                $data[] = array(
                    "id" => $value["id"],
                    "name" => isset($mall_custom[$idx]["name"]) ? $mall_custom[$idx]["name"] : $value["name"],
                );
            }
        }

        tourist_out(array('code' => 1, 'data' => $data, 'count' => count($data)));

        break;
    case "getclass":
        shop_must_ready();
        cldata_init($touristUID, $user);
        $fenlei = post_str('fenlei');

        $class_result = $DB->query("select * from taixue_wangke_class where status=1 order by addtime desc ");
        $class_data = array();
        while ($row = $DB->fetch($class_result)) {
            $class_data[] = $row;
        }

        $data = array();
        foreach ($class_data as $value) {
            $mall_custom = json_array($value["mall_custom"]);
            if ($mall_custom === null) {
                continue;
            }
            $idx = mall_find($mall_custom, $touristUID);
            if ($idx < 0) {
                continue;
            }
            $e = $mall_custom[$idx];
            if (!isset($e["status"]) || $e["status"] != 1) {
                continue;
            }
            if ($fenlei !== '' && (!isset($e["fenlei"]) || (string)$fenlei !== (string)$e["fenlei"])) {
                continue;
            }
            $data[] = array(
                "cid" => $value["cid"],
                "name" => isset($e["name"]) ? $e["name"] : $value["name"],
                "price" => isset($e["price"]) ? $e["price"] : '',
                "getnoun" => $value["getnoun"],
                "content" => $value["content"],
            );
        }

        tourist_out(array('code' => 1, 'data' => $data, 'count' => count($data)));

        break;
    case "get":
        shop_must_ready();
        $cid = (int)post_str('cid');
        $rs = $DB->get_row("select * from taixue_wangke_class where cid='{$cid}' limit 1 ");
        if (!$rs || (int)$rs['status'] !== 1) {
            jsonReturn(-1, "商品不存在或已下架");
        }
        $mall_custom = json_array($rs["mall_custom"]);
        $idx = $mall_custom === null ? -1 : mall_find($mall_custom, $touristUID);
        if ($idx < 0 || !isset($mall_custom[$idx]["status"]) || $mall_custom[$idx]["status"] != 1) {
            jsonReturn(-1, "商品未上架");
        }

        // 一次请求只查第一行账号
        $kms = str_replace(array("\r\n", "\r", "\n"), "[br]", post_str('userinfo'));
        $info = explode("[br]", $kms);
        $str = merge_spaces(trim($info[0]));
        $userinfo2 = $str === '' ? array() : explode(" ", $str);
        if (count($userinfo2) < 1) {
            jsonReturn(-1, "请完善账号");
        }

        $result = getWk($rs, $userinfo2);
        $userinfo3 = implode(" ", array_slice($userinfo2, 0, 3));
        // 日志里不记密码
        $logname = count($userinfo2) > 2 ? $userinfo2[0] . " " . $userinfo2[1] : $userinfo2[0];
        wlog($touristUID, "查课", daddslashes($rs['name'] . "-查课信息：" . $logname), 0);

        // 查课失败（含网络失败）统一成 code -1，不带 data
        if (!is_array($result) || !isset($result['code']) || $result['code'] != 1) {
            $msg = is_array($result) && isset($result['msg']) ? $result['msg'] : "查课失败";
            tourist_out(array("code" => -1, "msg" => $msg, "userinfo" => $userinfo3));
        }
        $result['userinfo'] = $userinfo3;
        tourist_out($result);
        break;
    case "add":
        shop_must_ready();
        $cid = (int)post_str('cid');
        $data = post_arr('data');
        if (count($data) <= 0 || count($data) > 200) {
            tourist_out(array("code" => -1, "msg" => "提交不合法！"));
        }
        $n = count($data);

        $payData = json_array(row_get($user, 'paydata'));
        if ($payData === null) {
            $payData = array();
        }
        // 审核模式：游客不付款，店主在后台审核
        $review = isset($payData['type']) && (string)$payData['type'] === '1';
        if (!$review) {
            // 在线支付：店铺必须配好易支付，没配好不生成可支付的订单（站长的店铺用站点设置）
            if ($touristUID === 1) {
                $pk = array(
                    isset($conf['epay_api']) ? $conf['epay_api'] : '',
                    isset($conf['epay_pid']) ? $conf['epay_pid'] : '',
                    isset($conf['epay_key']) ? $conf['epay_key'] : '',
                );
            } else {
                $pk = array(
                    arr_str($payData, 'epay_api'),
                    arr_str($payData, 'epay_pid'),
                    arr_str($payData, 'epay_key'),
                );
            }
            if (trim((string)$pk[0]) === '' || trim((string)$pk[1]) === '' || trim((string)$pk[2]) === '') {
                tourist_out(array("code" => -1, "msg" => "店铺未配置支付信息，暂时无法下单"));
            }
        }

        $domain = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '';
        if (strlen($domain) > 64 || !preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $domain)) {
            tourist_out(array("code" => -1, "msg" => "访问域名不正确"));
        }

        $class_result = $DB->get_row("select * from taixue_wangke_class where cid='{$cid}' limit 1 ");
        if (!$class_result || (int)$class_result['status'] !== 1) {
            tourist_out(array("code" => -1, "msg" => "商品不存在或已下架"));
        }
        $mall_custom = json_array($class_result["mall_custom"]);
        $idx = $mall_custom === null ? -1 : mall_find($mall_custom, $touristUID);
        if ($idx < 0 || !isset($mall_custom[$idx]["status"]) || $mall_custom[$idx]["status"] != 1) {
            tourist_out(array("code" => -1, "msg" => "商品未上架"));
        }

        // 价格：cost 是店主的成本，sale 是游客支付的售价
        $cost = class_cost($class_result, $user['addprice']);
        $sale = round((float)(isset($mall_custom[$idx]["price"]) ? $mall_custom[$idx]["price"] : 0), 2);
        if ($sale <= 0 || $sale < $cost) {
            tourist_out(array("code" => -1, "msg" => "商品价格异常，暂不可下单"));
        }
        $cost_total = number_format($cost * $n, 2, '.', '');
        $sale_total = number_format($sale * $n, 2, '.', '');

        // 判定代理余额是否充足
        if ((float)$user["money"] < (float)$cost_total) {
            tourist_out(array("code" => -1, "msg" => "商家余额不足，无法下单！", "need" => $cost_total));
        }

        // 整理要提交的订单
        $items = array();
        foreach ($data as $row) {
            if (!is_array($row)) {
                tourist_out(array("code" => -1, "msg" => "提交不合法！"));
            }
            $parts = preg_split('/\s+/', arr_str($row, 'userinfo'), -1, PREG_SPLIT_NO_EMPTY);
            if (count($parts) > 2) {
                $school = $parts[0];
                $u = $parts[1];
                $pass = $parts[2];
            } else {
                $school = "自动识别";
                $u = isset($parts[0]) ? $parts[0] : '';
                $pass = isset($parts[1]) ? $parts[1] : '';
            }
            if ($u === '') {
                tourist_out(array("code" => -1, "msg" => "账号不能为空"));
            }
            $inf = isset($row['data']) && is_array($row['data']) ? $row['data'] : array();
            $items[] = array(
                'school' => cut_str($school, 255),
                'user' => cut_str($u, 255),
                'pass' => cut_str($pass, 255),
                'name' => cut_str(arr_str($row, 'userName'), 255),
                'kcid' => cut_str(arr_str($inf, 'id'), 255),
                'kcname' => cut_str(arr_str($inf, 'name'), 255),
                'kcjs' => cut_str(arr_str($inf, 'kcjs'), 255),
            );
        }

        // 生成本地订单号（字母数字，随机部分防碰撞）
        $out_trade_no = '';
        for ($try = 0; $try < 5; $try++) {
            $cand = date("YmdHis") . bin2hex(random_bytes(5));
            if (!$DB->get_row("select oid from taixue_wangke_pay where out_trade_no='{$cand}' limit 1 ")) {
                $out_trade_no = $cand;
                break;
            }
        }
        if ($out_trade_no === '') {
            tourist_out(array("code" => -1, "msg" => "生成订单失败，请重试"));
        }

        $otype = $review ? 'tourist1' : 'tourist';
        $ostatus = $review ? '待审核' : '待支付';
        $ip = t_esc($clientip);
        $dom = t_esc($domain);
        $pname = t_esc("游客下单-" . $sale_total);
        $ptname = t_esc($class_result['name']);
        $noun = t_esc($class_result['noun']);
        $hid = (int)$class_result['docking'];
        $fee = number_format($cost, 2, '.', '');
        $shoujia = number_format($sale, 2, '.', '');

        // 先写支付记录，再写订单；任何一步失败都撤掉这次写进去的记录
        $ok = true;
        try {
            $ok = (bool)$DB->query("insert into taixue_wangke_pay (type,out_trade_no,uid,num,name,money,money2,ip,addtime,domain,status,payUser) values ('{$otype}','{$out_trade_no}','{$touristUID}','{$cost_total}','{$pname}','{$sale_total}','{$cost_total}','{$ip}','{$now}','{$dom}','0','{$touristUID}') ");
            if ($ok) {
                foreach ($items as $it) {
                    $sql = "insert into taixue_wangke_order (type,status,uid,cid,hid,ptname,school,name,user,pass,kcid,kcname,courseEndTime,fees,shoujia,noun,miaoshua,addtime,ip,dockstatus,qg,out_trade_no,payUser) values ('{$otype}','{$ostatus}','{$touristUID}','{$cid}','{$hid}','{$ptname}','" . t_esc($it['school']) . "','" . t_esc($it['name']) . "','" . t_esc($it['user']) . "','" . t_esc($it['pass']) . "','" . t_esc($it['kcid']) . "','" . t_esc($it['kcname']) . "','" . t_esc($it['kcjs']) . "','{$fee}','{$shoujia}','{$noun}','0','{$now}','{$ip}','-9','','{$out_trade_no}','{$touristUID}') ";
                    if (!$DB->query($sql)) {
                        $ok = false;
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            try {
                $DB->query("delete from taixue_wangke_order where out_trade_no='{$out_trade_no}' and type='{$otype}' and status='{$ostatus}'");
                $DB->query("delete from taixue_wangke_pay where out_trade_no='{$out_trade_no}' and status=0");
            } catch (Throwable $e) {
            }
            tourist_out(array("code" => -1, "msg" => "生成订单失败，请稍后重试"));
        }

        if ($review) {
            tourist_out(array("code" => 2, "money" => $cost_total));
        }
        tourist_out(array("code" => 1, "msg" => $now, "out_trade_no" => $out_trade_no, "need" => $sale_total));

        break;
    // 后台
    case "t_classlist":
        is_admin();
        cldata_init($touristUID, $user);

        $cx = post_arr('cx');
        $page = (int)post_str('page');
        if ($page < 1) {
            $page = 1;
        }
        $pagesize = (int)arr_str($cx, 'pagesize');
        if ($pagesize < 1) {
            $pagesize = 15;
        }
        if ($pagesize > 200) {
            $pagesize = 200;
        }
        $pageu = ($page - 1) * $pagesize; //当前界面

        $name = arr_str($cx, 'name');
        $sql = " where cid != 0 ";
        if ($name !== '') {
            $sql .= " and (name like '%" . t_esc($name) . "%' ) ";
        }
        $count1 = (int)$DB->count("select count(*) from taixue_wangke_class {$sql} ");
        $class_result = $DB->query("select cid,name,price,yunsuan,fenlei,uptime,mall_custom from taixue_wangke_class {$sql} limit $pageu,$pagesize ");
        $class_data = array();
        while ($row = $DB->fetch($class_result)) {
            $class_data[] = $row;
        }

        $list = array();
        foreach ($class_data as $value) {
            $mall_custom = json_array($value["mall_custom"]);
            if ($mall_custom === null) {
                continue;
            }
            $idx = mall_find($mall_custom, $touristUID);
            if ($idx < 0) {
                continue;
            }
            $e = $mall_custom[$idx];
            $list[] = array(
                "cid" => $value["cid"],
                "name" => isset($e["name"]) ? $e["name"] : $value["name"],
                "name2" => $value["name"],
                "price2" => class_cost($value, $user['addprice']),
                "price" => isset($e["price"]) ? $e["price"] : '',
                "fenlei" => isset($e["fenlei"]) ? $e["fenlei"] : '',
                "uptime" => $value["uptime"],
                "status" => isset($e["status"]) ? $e["status"] : 0,
            );
        }

        $last_page = ceil($count1 / $pagesize); //取最大页数
        tourist_out(array('code' => 1, 'data' => $list, 'count' => $count1, "current_page" => $page, "last_page" => $last_page, "pagesize" => $pagesize));

        break;
    case "t_class":
        is_admin();
        $cid = (int)post_str('cid');
        $data = post_arr('data');

        $class_result = $DB->get_row("select mall_custom,status,price,yunsuan from taixue_wangke_class where cid = '{$cid}' limit 1 ");
        if (!$class_result) {
            jsonReturn(-1, "商品不存在");
        }
        $mall_custom = json_array($class_result["mall_custom"]);
        $idx = $mall_custom === null ? -1 : mall_find($mall_custom, $touristUID);
        if ($idx < 0) {
            jsonReturn(-1, "请先初始化商城");
        }

        // 只允许改这几项
        $e = $mall_custom[$idx];
        $changed = 0;
        foreach ($data as $key2 => $value2) {
            if (!is_scalar($value2)) {
                continue;
            }
            $value2 = trim((string)$value2);
            if ($key2 === 'status') {
                if ((int)$class_result["status"] === 0) {
                    jsonReturn(-1, "管理员已下架，禁止修改");
                }
                $e['status'] = $value2 === '1' ? 1 : 0;
            } elseif ($key2 === 'price') {
                if (!is_numeric($value2) || (float)$value2 < 0) {
                    jsonReturn(-1, "请输入正确的价格！");
                }
                // 价格不得低于成本：用提交的售价和该店主的成本比
                $cost = class_cost($class_result, $user['addprice']);
                if (round((float)$value2, 2) < $cost) {
                    jsonReturn(-1, "不可低于成本！");
                }
                $e['price'] = round((float)$value2, 2);
            } elseif ($key2 === 'name') {
                $value2 = cut_str($value2, 100);
                if ($value2 === '') {
                    jsonReturn(-1, "请输入正确的名称！");
                }
                $e['name'] = $value2;
            } elseif ($key2 === 'fenlei') {
                $fid = (int)$value2;
                if (!$DB->get_row("select id from taixue_wangke_fenlei where id='{$fid}' limit 1 ")) {
                    jsonReturn(-1, "分类不存在");
                }
                $e['fenlei'] = (string)$fid;
            } else {
                continue;
            }
            $changed++;
        }
        if ($changed < 1) {
            jsonReturn(-1, "没有可修改的内容");
        }
        $mall_custom[$idx] = $e;
        $j = json_encode($mall_custom, JSON_UNESCAPED_UNICODE);
        if ($j === false) {
            jsonReturn(-1, "内容包含不合法字符");
        }
        $result = $DB->query("update taixue_wangke_class set mall_custom='" . t_esc($j) . "' where cid = '{$cid}' ");
        if ($result) {
            jsonReturn(1, '修改成功');
        } else {
            jsonReturn(-1, '修改失败');
        }

        break;
    case 't_fllist':
        is_admin();
        fldata_init($touristUID);

        $fenlei_result = $DB->query("select id,name,status,uptime,time,mall_custom from taixue_wangke_fenlei ");
        $fenlei_data = array();
        while ($row = $DB->fetch($fenlei_result)) {
            $fenlei_data[] = $row;
        }

        // 每个分类下的商品数
        $cnum = array();
        $cres = $DB->query("select fenlei, count(*) as c from taixue_wangke_class group by fenlei");
        while ($row = $DB->fetch($cres)) {
            $cnum[(string)$row['fenlei']] = (int)$row['c'];
        }

        $list = array();
        foreach ($fenlei_data as $value) {
            $mall_custom = json_array($value["mall_custom"]);
            if ($mall_custom === null) {
                continue;
            }
            $idx = mall_find($mall_custom, $touristUID);
            if ($idx < 0) {
                continue;
            }
            $e = $mall_custom[$idx];
            $list[] = array(
                "id" => $value["id"],
                "name" => isset($e["name"]) ? $e["name"] : $value["name"],
                "name2" => $value["name"],
                "status" => isset($e["status"]) ? $e["status"] : 0,
                "uptime" => $value["uptime"],
                "time" => $value["time"],
                "cnum" => isset($cnum[(string)$value['id']]) ? $cnum[(string)$value['id']] : 0,
            );
        }

        $count1 = count($list);
        tourist_out(array('code' => 1, 'data' => $list, 'count' => $count1, "current_page" => 1, "last_page" => 1, "pagesize" => $count1));

        break;
    case 't_fl':
        is_admin();
        $id = (int)post_str('id');
        $data = post_arr('data');

        $fenlei_result = $DB->get_row("select mall_custom,status from taixue_wangke_fenlei where id = '{$id}' limit 1 ");
        if (!$fenlei_result) {
            jsonReturn(-1, "分类不存在");
        }
        $mall_custom = json_array($fenlei_result["mall_custom"]);
        $idx = $mall_custom === null ? -1 : mall_find($mall_custom, $touristUID);
        if ($idx < 0) {
            jsonReturn(-1, "请先初始化商城");
        }

        // 只允许改名称和显示状态
        $e = $mall_custom[$idx];
        $changed = 0;
        foreach ($data as $key2 => $value2) {
            if (!is_scalar($value2)) {
                continue;
            }
            $value2 = trim((string)$value2);
            if ($key2 === 'status') {
                if ((int)$fenlei_result["status"] === 0) {
                    jsonReturn(-1, "管理员已下架，禁止修改");
                }
                $e['status'] = $value2 === '1' ? 1 : 0;
            } elseif ($key2 === 'name') {
                $value2 = cut_str($value2, 100);
                if ($value2 === '') {
                    jsonReturn(-1, "请输入正确的名称！");
                }
                $e['name'] = $value2;
            } else {
                continue;
            }
            $changed++;
        }
        if ($changed < 1) {
            jsonReturn(-1, "没有可修改的内容");
        }
        $mall_custom[$idx] = $e;
        $j = json_encode($mall_custom, JSON_UNESCAPED_UNICODE);
        if ($j === false) {
            jsonReturn(-1, "内容包含不合法字符");
        }
        $result = $DB->query("update taixue_wangke_fenlei set mall_custom='" . t_esc($j) . "' where id = '{$id}' ");
        if ($result) {
            jsonReturn(1, '修改成功');
        } else {
            jsonReturn(-1, '修改失败');
        }

        break;
    case "payConfig":
        is_admin();
        // 只返回店主自己的支付配置
        $payData = paydata_load($touristUID, $user, true);
        tourist_out(array("code" => 1, "msg" => "成功", "data" => $payData));

        break;
    case "payConfig_up":
        is_admin();
        $data = post_arr('data');

        $pd = paydata_load($touristUID, $user, false);
        foreach ($data as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $value = cut_str(trim((string)$value), 255);
            switch ($key) {
                case 'type':
                    $pd['type'] = $value === '1' ? '1' : '0';
                    break;
                case 'is_alipay':
                case 'is_wxpay':
                case 'is_qqpay':
                    $pd[$key] = $value === '1' ? '1' : '0';
                    break;
                case 'epay_api':
                    if ($value !== '' && !preg_match('#^https?://[^\s]+$#i', $value)) {
                        jsonReturn(-1, "易支付API地址不正确");
                    }
                    $pd['epay_api'] = $value;
                    break;
                case 'epay_pid':
                case 'epay_key':
                    $pd[$key] = $value;
                    break;
                default:
                    break;
            }
        }
        if (user_json_save('paydata', $touristUID, $pd)) {
            jsonReturn(1, '修改成功');
        } else {
            jsonReturn(-1, '修改失败');
        }
        break;
    case "t_orderlist":
        is_admin();

        $cx = post_arr('cx');
        $page = (int)post_str('page');
        if ($page < 1) {
            $page = 1;
        }
        $pagesize = (int)arr_str($cx, 'pagesize');
        if ($pagesize < 1) {
            $pagesize = 15;
        }
        if ($pagesize > 200) {
            $pagesize = 200;
        }
        $pageu = ($page - 1) * $pagesize; //当前界面

        $qq = arr_str($cx, 'qq');
        $status_text = arr_str($cx, 'status_text');
        $dock = arr_str($cx, 'dock');
        $cid = arr_str($cx, 'cid');
        $oid = arr_str($cx, 'oid');
        $kcname = arr_str($cx, 'kcname');
        $ptname = arr_str($cx, 'ptname');
        $school = arr_str($cx, 'school');
        $type = arr_str($cx, 'type');

        // 只查自己店铺的游客订单
        $w = array("uid='{$touristUID}'", "(type='tourist' or type='tourist1')", "out_trade_no IS NOT NULL");
        if ($kcname !== '') {
            $w[] = "kcname like '%" . t_esc($kcname) . "%'";
        }
        if ($cid !== '') {
            $w[] = "cid='" . (int)$cid . "'";
        }
        if ($qq !== '') {
            $w[] = "user='" . t_esc($qq) . "'";
        }
        if ($oid !== '') {
            $w[] = "oid='" . (int)$oid . "'";
        }
        if ($status_text !== '') {
            $w[] = "status like '%" . t_esc($status_text) . "%'";
        }
        if ($dock !== '') {
            $w[] = "dockstatus='" . t_esc($dock) . "'";
        }
        if ($school !== '') {
            $w[] = "school like '%" . t_esc($school) . "%'";
        }
        if ($ptname !== '') {
            $ids = array();
            $ptnameA = $DB->query("select cid from taixue_wangke_class where name like '%" . t_esc($ptname) . "%'");
            while ($row = $DB->fetch($ptnameA)) {
                $ids[] = (int)$row['cid'];
            }
            $w[] = $ids ? "cid in (" . implode(',', $ids) . ")" : "0";
        }
        if ($type !== '') {
            if ($type !== 'tourist' && $type !== 'tourist1') {
                $w[] = "0";
            } else {
                $w[] = "type='{$type}' and status='待审核'";
            }
        }
        $sql = " where " . implode(" and ", $w);

        $a = $DB->query("select oid,uid,cid,type,status,dockstatus,fees,shoujia,ptname,school,name,user,pass,kcname,out_trade_no,paytime,addtime from taixue_wangke_order {$sql} order by oid desc limit $pageu,$pagesize ");

        $count1 = (int)$DB->count("select count(*) from taixue_wangke_order {$sql} ");
        $data = array();
        while ($row = $DB->fetch($a)) {
            if ($row['name'] == '' || $row['name'] == 'undefined') {
                $row['name'] = 'null';
            }
            $data[] = $row;
        }

        $last_page = ceil($count1 / $pagesize); //取最大页数
        tourist_out(array('code' => 1, 'data' => $data, "current_page" => $page, "last_page" => $last_page, "uid" => $touristUID, 'count' => $count1, "pagesize" => $pagesize));
        break;
    case "touristData":
        is_admin();
        $touristdata = tourist_data_load($touristUID, $user, true);

        $type = post_str('type');
        if ($type == "save") {
            // 修改数据：只改这三项，写库时编码后只转义一次
            $data = post_arr('data');
            $limits = array('sitename' => 50, 'qqkefu' => 100, 'notice' => 2000);
            foreach ($limits as $key => $len) {
                if (isset($data[$key]) && is_scalar($data[$key])) {
                    $touristdata[$key] = cut_str(trim((string)$data[$key]), $len);
                }
            }
            if (user_json_save('touristdata', $touristUID, $touristdata)) {
                tourist_out(array("code" => 1, "data" => $touristdata));
            } else {
                tourist_out(array("code" => -1, "msg" => "保存失败", "data" => array()));
            }
        } else {
            tourist_out(array("code" => 1, "data" => $touristdata));
        }

        break;
    // 审核订单
    case "shenhe_piliang":
        is_admin();
        $sex = post_arr('sex');
        $cancel = post_str('type') !== '' && post_str('type') !== '0';

        // 订单号去重取整，一次最多处理 200 个
        $oids = array();
        foreach ($sex as $v) {
            if (is_scalar($v) && (int)$v > 0) {
                $oids[(int)$v] = (int)$v;
            }
        }
        $oids = array_slice(array_values($oids), 0, 200);
        if (!$oids) {
            jsonReturn(-1, "请选择订单");
        }

        $money = 0;
        $done = 0;
        $skip = 0;
        $nomoney = false;
        foreach ($oids as $oid) {
            // 只处理自己店铺里待审核的审核模式订单
            $order = $DB->get_row("select oid,fees,hid from taixue_wangke_order where oid='{$oid}' and uid='{$touristUID}' and type='tourist1' and status='待审核' limit 1 ");
            if (!$order) {
                $skip++;
                continue;
            }
            if ($cancel) {
                // 取消打回
                $DB->query("update taixue_wangke_order set status='已取消', dockstatus='4' where oid='{$oid}' and uid='{$touristUID}' and type='tourist1' and status='待审核' ");
                if ($DB->affected() == 1) {
                    $done++;
                    wlog($touristUID, "审核订单", "商城订单 -> ID:" . $oid . " -> 打回取消", 0);
                } else {
                    $skip++;
                }
                continue;
            }

            $fees = round((float)$order['fees'], 3);
            // 先原子扣店主成本，扣成功再放行订单（状态 待审核→待处理 只有一个请求能成功）
            if (!money_deduct($touristUID, $fees)) {
                $nomoney = true;
                break;
            }
            $ds = order_dockstatus($order['hid']);
            $DB->query("update taixue_wangke_order set status='待处理', dockstatus='{$ds}', paytime='{$now}' where oid='{$oid}' and uid='{$touristUID}' and type='tourist1' and status='待审核' ");
            if ($DB->affected() != 1) {
                // 订单已被别的请求处理，把刚扣的成本退回
                if ($fees > 0) {
                    $DB->query("update taixue_wangke_user set money=money+" . sprintf('%.3F', $fees) . " where uid='{$touristUID}' ");
                }
                $skip++;
                continue;
            }
            $money += $fees;
            $done++;
            wlog($touristUID, "审核订单", "商城订单 -> ID:" . $oid . " -> 审核通过 | 扣除成本：" . $fees, '-' . number_format($fees, 3, '.', ''));
        }

        if ($nomoney) {
            tourist_out(array("code" => $done > 0 ? 1 : -1, "money" => $money, "msg" => "余额不足，已通过 " . $done . " 个订单，扣除：" . $money));
        }
        if ($done < 1 && $skip > 0) {
            tourist_out(array("code" => -1, "msg" => "所选订单不是待审核状态"));
        }
        tourist_out(array("code" => 1, "money" => $money));
        break;
    default:
        jsonReturn(-1, "未知操作");
        break;
}
