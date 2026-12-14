<?php
header('Content-Type: text/html; charset=UTF-8');
$root = $_SERVER['DOCUMENT_ROOT'];
include($root . '/confing/common.php');
date_default_timezone_set('Asia/Shanghai');

// 安全权限控制
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($userrow)) {
    exit("你想干啥？");
}

function is_admin()
{
    global $userrow;
    if (empty($userrow["uid"]) || (string) $userrow["uid"] !== '1') {
        http_response_code(403);
        header("Content-Type: text/plain; charset=utf-8");
        exit("403 Forbidden - Permission Denied");
    }
}

// 时间范围条件：addtime 是 'Y-m-d H:i:s' 字符串（老数据可能带 '--微秒' 后缀），
// 不对列套函数，用字符串半开区间比较，带不带后缀都能落进正确的范围
function xc_range($col, $from, $to)
{
    return "($col >= '$from' AND $col < '$to')";
}

$act = isset($_GET['act']) ? daddslashes($_GET['act']) : null;

switch ($act) {
    case 'XChartsData':
        is_admin();
        $data = [
            "template" => [
                "v" => isset($conf["version"]) ? $conf["version"] : '',
                "n" => "CourseX",
            ],
            // 代理相关
            "dl" => [],
            // 订单相关
            "dd" => [],
            // 商品相关
            "class" => [],
            // 分类相关
            "fenlei" => [],
            // 充值相关
            "cz" => [],
        ];

        // 各统计区间的边界（北京时间；周一 00:00 为一周起点，月初 00:00 为一月起点）
        $dayStart = strtotime(date('Y-m-d') . ' 00:00:00');
        $dow = (int)date('N', $dayStart); // 1=周一 … 7=周日
        $t = [];
        $t['tomorrow'] = date('Y-m-d H:i:s', strtotime('+1 day', $dayStart));
        $t['today'] = date('Y-m-d H:i:s', $dayStart);
        $t['yesterday'] = date('Y-m-d H:i:s', strtotime('-1 day', $dayStart));
        $weekStart = strtotime('-' . ($dow - 1) . ' day', $dayStart);
        $t['week'] = date('Y-m-d H:i:s', $weekStart);
        $t['nextweek'] = date('Y-m-d H:i:s', strtotime('+7 day', $weekStart));
        $t['lastweek'] = date('Y-m-d H:i:s', strtotime('-7 day', $weekStart));
        $monthStart = strtotime(date('Y-m-01', $dayStart) . ' 00:00:00');
        $t['month'] = date('Y-m-d H:i:s', $monthStart);
        $t['nextmonth'] = date('Y-m-d H:i:s', strtotime('+1 month', $monthStart));
        $t['lastmonth'] = date('Y-m-d H:i:s', strtotime('-1 month', $monthStart));
        // 各区间：今日/昨日/本周/上周/本月/上月
        $ranges = [
            'day' => [$t['today'], $t['tomorrow']],
            'lastday' => [$t['yesterday'], $t['today']],
            'week' => [$t['week'], $t['nextweek']],
            'lastweek' => [$t['lastweek'], $t['week']],
            'month' => [$t['month'], $t['nextmonth']],
            'lastmonth' => [$t['lastmonth'], $t['month']],
        ];
        // 所有区间的最早起点：订单区间统计只需要扫这之后的行
        $minFrom = min($t['lastweek'], $t['lastmonth']);

        // 代理统计：一次扫描出总余额、总数、未封禁数、已开通接单商城数（不含管理员 uid=1）
        $dl = $DB->get_row("
            select
                sum(money) as dl_money_all,
                count(uid) as dl_count,
                sum(active=1) as dl_active_count,
                sum(case when JSON_VALID(touristdata) then JSON_LENGTH(touristdata) > 0 else 0 end) as dl_touristdata_count
            from taixue_wangke_user where uid != 1
        ");
        $data["dl"]["dl_money_all"] = (float)$dl["dl_money_all"];
        $data["dl"]["dl_count"] = (float)$dl["dl_count"];
        $data["dl"]["dl_active_count"] = (float)$dl["dl_active_count"];
        $data["dl"]["dl_touristdata_count"] = (float)$dl["dl_touristdata_count"];

        // 订单：总量、对接状态、总金额一次全表聚合
        $dd = $DB->get_row("
            select
                count(*) as dd_count,
                sum(dockstatus=0) as dd_wait_count,
                sum(dockstatus=1) as dd_ok_count,
                sum(dockstatus=2) as dd_error_count,
                sum(fees) as dd_money_all
            from taixue_wangke_order
        ");
        // 订单：今日/昨日/本周/上周/本月/上月，只扫 addtime >= 最早起点 的行（走 addtime 索引范围）
        $sel = [];
        foreach ($ranges as $k => $r) {
            $sel[] = "sum(" . xc_range('addtime', $r[0], $r[1]) . ") as dd_{$k}_count";
        }
        $ddr = $DB->get_row("select " . implode(',', $sel) . " from taixue_wangke_order where addtime >= '$minFrom'");

        // 订单总数
        $data["dd"]["dd_count"] = (float)$dd["dd_count"];
        // 今天订单总数
        $data["dd"]["dd_day_count"] = (float)$ddr["dd_day_count"];
        // 昨天订单总数
        $data["dd"]["dd_lastday_count"] = (float)$ddr["dd_lastday_count"];
        // 本周订单总数
        $data["dd"]["dd_week_count"] = (float)$ddr["dd_week_count"];
        // 上周订单数
        $data["dd"]["dd_lastweek_count"] = (float)$ddr["dd_lastweek_count"];
        // 本月订单总数
        $data["dd"]["dd_month_count"] = (float)$ddr["dd_month_count"];
        // 上个月订单总数
        $data["dd"]["dd_lastmonth_count"] = (float)$ddr["dd_lastmonth_count"];

        // 等待处理订单数量
        $data["dd"]["dd_wait_count"] = (float)$dd["dd_wait_count"];
        // 处理成功订单数量
        $data["dd"]["dd_ok_count"] = (float)$dd["dd_ok_count"];
        // 处理失败订单数量
        $data["dd"]["dd_error_count"] = (float)$dd["dd_error_count"];
        // 所有订单的总金额
        $data["dd"]["dd_money_all"] = (float)$dd["dd_money_all"];

        // 商品统计：按 (fenlei,status) 分组走覆盖索引（fenlei,status,sort,cid），得到各分类商品数、总数、上架数
        $class_total = 0;
        $class_ok = 0;
        $fenlei_cnum = [];
        $class_return = $DB->query("select fenlei, status, count(*) as n from taixue_wangke_class group by fenlei, status");
        while ($class_return && ($row = $DB->fetch($class_return))) {
            $class_total += (int)$row['n'];
            if ((int)$row['status'] === 1) {
                $class_ok += (int)$row['n'];
            }
            // fenlei 是字符串列，旧写法是 fenlei=数字 的数值比较，这里同样按整数归并
            $fid = (int)$row['fenlei'];
            $fenlei_cnum[$fid] = (isset($fenlei_cnum[$fid]) ? $fenlei_cnum[$fid] : 0) + (int)$row['n'];
        }
        // 无查下单、改密开关数：一次扫描
        $class_flags = $DB->get_row("select sum(nocheck=1) as nc, sum(changepass=1) as cp from taixue_wangke_class");
        $class_nocheck = (int)$class_flags['nc'];
        $class_changepass = (int)$class_flags['cp'];
        // 商品数量
        $data["class"]["class_count"] = (float)$class_total;
        // 已上架的商品数量
        $data["class"]["class_ok_count"] = (float)$class_ok;
        // 已开启无查下单的商品数量
        $data["class"]["class_nocheck_count"] = (float)$class_nocheck;
        // 已开启修改密码功能的商品数量
        $data["class"]["class_changepass_count"] = (float)$class_changepass;

        // 分类数据：只返回各分类的商品数（饼图用），不再带出全部商品名
        $fenlei_list_return = $DB->query("select id,name,status from taixue_wangke_fenlei");
        $fenlei_list = [];
        while ($fenlei_list_return && ($row = $DB->fetch($fenlei_list_return))) {
            $fid = (int)$row['id'];
            $row["cnum"] = isset($fenlei_cnum[$fid]) ? $fenlei_cnum[$fid] : 0;
            $fenlei_list[] = $row;
        }
        $data["fenlei"]["fenlei_list"] = $fenlei_list;

        // 充值统计：只统计 status=1，总额和各区间一次扫描
        $sel = ["sum(money) as cz_money_all"];
        foreach ($ranges as $k => $r) {
            $sel[] = "sum(case when " . xc_range('addtime', $r[0], $r[1]) . " then money else 0 end) as cz_{$k}_money";
        }
        $cz = $DB->get_row("select " . implode(',', $sel) . " from taixue_wangke_pay where status=1");
        // 总充值
        $data["cz"]["cz_money_all"] = (float)$cz["cz_money_all"];
        // 今日充值
        $data["cz"]["cz_day_money"] = (float)$cz["cz_day_money"];
        // 昨日充值
        $data["cz"]["cz_lastday_money"] = (float)$cz["cz_lastday_money"];
        // 本周充值
        $data["cz"]["cz_week_money"] = (float)$cz["cz_week_money"];
        // 上周充值
        $data["cz"]["cz_lastweek_money"] = (float)$cz["cz_lastweek_money"];
        // 本月充值
        $data["cz"]["cz_month_money"] = (float)$cz["cz_month_money"];
        // 上月充值
        $data["cz"]["cz_lastmonth_money"] = (float)$cz["cz_lastmonth_money"];


        $json_flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
        exit(json_encode(["code" => 1, "data" => $data], $json_flags));
        break;
    default:
        // code...
        exit("你想干啥？");
        break;
}
