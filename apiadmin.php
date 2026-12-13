<?php

include_once('confing/common.php');
include_once('ayconfig.php');
date_default_timezone_set('Asia/Shanghai');

// 货源是否原生 /api/v1/open 接口（看货源里配的接口路径）
function huoyuan_is_native($hy)
{
    $paths = (string)(isset($hy['ckjk']) ? $hy['ckjk'] : '') . ' ' . (string)(isset($hy['xdjk']) ? $hy['xdjk'] : '');
    return strpos($paths, '/api/v1/open') !== false;
}

// 上游提示文案：原生接口把动作结果放在 data.msg，错误放在 msg / message；
// 返回 "success" 这类空话当作没文案，让调用方用自己的默认提示
function api_result_msg($result)
{
    if (!is_array($result)) {
        return '';
    }
    $cands = [];
    if (isset($result['data']['msg']) && is_scalar($result['data']['msg'])) {
        $cands[] = $result['data']['msg'];
    }
    if (isset($result['msg']) && is_scalar($result['msg'])) {
        $cands[] = $result['msg'];
    }
    if (isset($result['message']) && is_scalar($result['message'])) {
        $cands[] = $result['message'];
    }
    foreach ($cands as $v) {
        $text = trim((string)$v);
        if ($text !== '' && strtolower($text) !== 'success') {
            return $text;
        }
    }
    return '';
}

// 查货源余额：原生货源直接走 /api/v1/open/balance，老货源走 29 兼容 api.php?act=getmoney
// 返回 ['ok' => bool, 'money' => float, 'msg' => string]
function huoyuan_money($hy, $cookie, $header, $data)
{
    $base = isset($hy['url']) ? $hy['url'] : '';
    if (huoyuan_is_native($hy)) {
        // 原生 /balance 只接受 GET（POST 一律 404）；凭据按文档走请求头，避免进 URL 日志
        $nativeHeader = is_array($header) ? $header : [];
        $nativeHeader[] = 'X-API-UID: ' . trim((string)(isset($hy['user']) ? $hy['user'] : ''));
        $nativeHeader[] = 'X-API-Key: ' . trim((string)(isset($hy['pass']) ? $hy['pass'] : ''));
        $body = get_url(jk_url($base, 'api/v1/open/balance'), false, $cookie, $nativeHeader, 5);
        $json = json_decode($body, true);
        if (is_array($json) && isset($json['code']) && $json['code'] == 0 && isset($json['data']['money']) && is_numeric($json['data']['money'])) {
            return ['ok' => true, 'money' => (float)$json['data']['money'], 'msg' => ''];
        }
        if (!is_array($json)) {
            // 没拿到 JSON：区分网络失败和服务端拒绝（如只收 GET 却走了 POST 会是 404 页）
            return ['ok' => false, 'money' => 0.0, 'msg' => '余额接口无有效响应，请检查货源网址与服务器出网'];
        }
        $msg = (string)(isset($json['message']) ? $json['message'] : (isset($json['msg']) ? $json['msg'] : ''));
        return ['ok' => false, 'money' => 0.0, 'msg' => $msg];
    }

    $json = json_decode(get_url(jk_url($base, 'api.php?act=getmoney'), $data, $cookie, $header, 5), true);
    if (is_array($json) && ((isset($json['code']) && $json['code'] == 1) || preg_match("/成功/", (string)(isset($json['msg']) ? $json['msg'] : '')))) {
        return ['ok' => true, 'money' => isset($json['money']) && is_numeric($json['money']) ? (float)$json['money'] : 0.0, 'msg' => ''];
    }
    $msg = is_array($json) ? (string)(isset($json['msg']) && $json['msg'] !== '' ? $json['msg'] : (isset($json['message']) ? $json['message'] : '')) : '';
    return ['ok' => false, 'money' => 0.0, 'msg' => $msg];
}



if (empty($conf) || empty($userrow)) {
    http_response_code(403);
    header("Content-Type: text/plain; charset=utf-8");
    exit("403 Forbidden - 干啥呢");
}

// 检测是否为管理员，若不是，输出403
function is_admin()
{
    global $userrow;
    if (empty($userrow["uid"]) || (string)$userrow["uid"] !== '1') {
        http_response_code(403);
        header("Content-Type: text/plain; charset=utf-8");
        exit("403 Forbidden - Permission Denied1");
    }
}

$host = $_SERVER['HTTP_HOST'];

$date = DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format("Y-m-d H:i:s--u");
function ensure_fenlei_table()
{
    global $DB, $date;
    $exists = $DB->get_row("SHOW TABLES LIKE 'taixue_wangke_fenlei'");
    if (!empty($exists)) {
        return true;
    }

    $sql = "CREATE TABLE IF NOT EXISTS taixue_wangke_fenlei (
        id INT(11) AUTO_INCREMENT PRIMARY KEY,
        status VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT '' ,
        sort INT(11) COLLATE utf8mb4_unicode_ci DEFAULT 0,
        name VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        time VARCHAR(32) COLLATE utf8mb4_unicode_ci DEFAULT '' ,
        mall_custom MEDIUMTEXT COLLATE utf8mb4_unicode_ci
    )";

    return (bool)$DB->query($sql);
}

function ensure_class_table()
{
    global $DB;
    $exists = $DB->get_row("SHOW TABLES LIKE 'taixue_wangke_class'");
    if (!empty($exists)) {
        return true;
    }

    $sql = "CREATE TABLE IF NOT EXISTS taixue_wangke_class (
        cid INT(11) AUTO_INCREMENT PRIMARY KEY,
        sort INT(50) DEFAULT 10,
        name VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        getnoun VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        noun VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        nocheck INT(11) DEFAULT 0,
        changePass INT(11) DEFAULT 0,
        price VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        queryplat VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        docking VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        yunsuan VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT '*',
        content VARCHAR(1000) COLLATE utf8mb4_unicode_ci,
        addtime VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        uptime VARCHAR(255) COLLATE utf8mb4_unicode_ci,
        status INT(11) DEFAULT 1,
        fenlei VARCHAR(11) COLLATE utf8mb4_unicode_ci,
        mall_custom MEDIUMTEXT COLLATE utf8mb4_unicode_ci,
        runner_platform VARCHAR(50) COLLATE utf8mb4_unicode_ci DEFAULT ''
    )";

    return (bool)$DB->query($sql);
}

// 执行一条写库语句并返回是否成功（mysqli 在 PHP 8.1+ 默认抛异常，这里统一转成 false）
function db_try($sql)
{
    global $DB;
    try {
        return (bool)$DB->query($sql);
    } catch (Throwable $e) {
        return false;
    }
}

// 分页参数：页码至少为 1；每页条数限制在 1~1000 之间，传不进来时用默认值
function page_params($page, $pagesize, $default = 25)
{
    $page = (int)$page;
    if ($page < 1) {
        $page = 1;
    }
    $pagesize = (int)$pagesize;
    if ($pagesize < 1) {
        $pagesize = (int)$default;
    }
    if ($pagesize > 1000) {
        $pagesize = 1000;
    }
    return [$page, $pagesize, ($page - 1) * $pagesize];
}

// 公告/帮助文档的上下移：按 sort 从大到小的展示顺序整表重新编号（大的在前、编号不重复），
// 再把目标项与相邻一项互换。找不到该 id 返回 false，已经在顶部/底部时顺序不变
function sort_move($table, $id, $type)
{
    global $DB;
    if (!in_array($table, ['taixue_wangke_help', 'taixue_wangke_homenotice'], true)) {
        return false;
    }
    $id = (int)$id;
    $rs = $DB->query("SELECT id, sort FROM {$table} ORDER BY CAST(sort AS UNSIGNED) DESC, id DESC");
    if (!$rs) {
        return false;
    }
    $ids = [];
    $old = [];
    while ($r = $DB->fetch($rs)) {
        $ids[] = (int)$r['id'];
        $old[(int)$r['id']] = (int)$r['sort'];
    }
    $pos = array_search($id, $ids, true);
    if ($pos === false) {
        return false;
    }
    $other = null;
    if ($type === 'up' && $pos > 0) {
        $other = $pos - 1;
    } elseif ($type === 'down' && $pos < count($ids) - 1) {
        $other = $pos + 1;
    }
    if ($other !== null) {
        $tmp = $ids[$pos];
        $ids[$pos] = $ids[$other];
        $ids[$other] = $tmp;
    }
    $total = count($ids);
    foreach ($ids as $i => $rid) {
        $newSort = $total - $i;
        if ($old[$rid] !== $newSort) {
            $DB->query("UPDATE {$table} SET sort={$newSort} WHERE id={$rid}");
        }
    }
    return true;
}

$php_Self = substr($_SERVER['PHP_SELF'], strripos($_SERVER['PHP_SELF'], "/") + 1);
if ($php_Self != "apiadmin.php") {
    $msg = '%E6%96%87%E4%BB%B6%E9%94%99%E8%AF%AF';
    $msg = urldecode($msg);
    exit(json_encode(['code' => -1, 'msg' => $msg]));
}
switch ($act) {
        // 获取服务器内存、负载等
    case "osIfno":
        $data = [];

        // 负载状态
        $fz = sys_getloadavg();
        $fz = isset($fz[0]) ? round($fz[0] * 10, 3) : 'N/A';
        $data["fz"] = $fz;

        // CPU使用率
        $cpu = 'N/A';
        exec('top -bn1 | grep "Cpu(s)"', $cpuOutput);
        if (!empty($cpuOutput)) {
            if (preg_match('/(\d+\.\d+)\s*id/', $cpuOutput[0], $matches)) {
                $cpu = 100 - (float)$matches[1];
            }
        }

        // 取不到（没有 top 命令或输出格式不同）时和负载一样返回 N/A；PHP 8 下 round('N/A') 会抛 TypeError
        $data["cpu"] = is_numeric($cpu) ? round($cpu, 3) : 'N/A';

        // 内存使用率
        $nc = 'N/A';
        exec('free -m | grep Mem', $memOutput);
        if (!empty($memOutput)) {
            $memInfo = preg_split('/\s+/', $memOutput[0]);
            if (count($memInfo) >= 7 && (float)$memInfo[1] > 0) {
                $memTotal = (float)$memInfo[1];
                $memUsed = (float)$memInfo[2];
                $nc = ($memUsed / $memTotal) * 100;
            }
        }
        $data["nc"] = is_numeric($nc) ? round($nc, 3) : 'N/A';

        $userInfoReturn = $DB->get_row("select money from taixue_wangke_user where uid='{$userrow['uid']}' ");
        $userInfo = [
            "money" => (float)$userInfoReturn["money"],
            "orderNum" => 0,
        ];

        $sql_orderNum = '';
        if ($userrow['uid'] != 1) {
            $sql_orderNum = "where uid='{$userrow['uid']}'";
        }
        $orderNum = $DB->count("select count(*) from taixue_wangke_order {$sql_orderNum} ");
        $userInfo["orderNum"] = (float)$orderNum;
        exit(json_encode(["code" => 1, "data" => $data, "userInfo" => $userInfo]));
        break;
    case "messageBox_data":
        $data = [];

        // 获取需要回复的工单数量
        $data["gongdan"] = [];
        $data["gongdan"]["href"] = "gongdan";
        $data["gongdan"]["text"] = "提交工单";
        if ($userrow["uid"] == 1) {
            $need_gongdan_sql = "select count(*) from taixue_wangke_gongdan where state='待回复' ";
        } else {
            $need_gongdan_sql = "select count(*) from taixue_wangke_gongdan where state='待回复' and uid={$userrow['uid']} ";
        }
        $need_gongdan = $DB->count($need_gongdan_sql);
        $data["gongdan"]["need"] = (float)$need_gongdan > 0 ? 1 : 0;
        $data["gongdan"]["num"] = (float)$need_gongdan > 99 ? 99 : (float)$need_gongdan;
        $data["gongdan"]["abnormal_t"] = "有待回复的工单";
        $data["gongdan"]["normal_t"] = "";

        //余额是否不足15
        $data["money"] = [];
        $data["money"]["href"] = "gongdan";
        $data["money"]["text"] = "提交工单";
        $need_money = $DB->get_row("select money from taixue_wangke_user where uid={$userrow['uid']} ")["money"];
        $data["money"]["need"] = (float)$need_money < 15 ? 1 : 0;
        $data["money"]["num"] = (float)$need_money;
        $data["money"]["abnormal_t"] = "余额不足 <15";
        $data["money"]["normal_t"] = "";

        // 对接处理失败的订单
        $data["djOrder"] = [];
        $data["djOrder"]["href"] = "list";
        $data["djOrder"]["text"] = "订单管理";
        $djOrderOwn = $userrow["uid"] == 1 ? '' : " and uid='" . (int)$userrow['uid'] . "' ";
        $need_djOrder = $DB->count("select count(*) from taixue_wangke_order where dockstatus='2' {$djOrderOwn}");
        $data["djOrder"]["need"] = (float)$need_djOrder > 0 ? 1 : 0;
        $data["djOrder"]["num"] = (float)$need_djOrder > 99 ? 99 : (float)$need_djOrder;
        $data["djOrder"]["abnormal_t"] = "有订单对接处理失败";
        $data["djOrder"]["normal_t"] = "";

        exit(json_encode(["code" => 1, "data" => $data]));
        break;
    case 'mailtest':
        is_admin();
        $DB->query("update taixue_wangke_config set k='[]' where v = 'emails' ");
        $result = emailGo("1", $conf["smtp_user"], "测试邮件发送", "恭喜你，已成功配置邮件！", $conf["smtp_cuser"], "发送测试");
        exit(json_encode(["code" => 1, "status" => "已尝试发送,请查看邮箱!", "ok" => $result]));
        break;
        // 邮件队列获取
    case "emailsListGet":
        is_admin();
        $type = isset($_POST['type']) ? trim(strip_tags(daddslashes($_POST['type']))) : '';

        // 清理
        if ($type === 'clean') {
            $result = $DB->query("update taixue_wangke_emails set status=1,status_t='' ");
            if ($result) {
                exit(json_encode(["code" => 1]));
            } else {
                exit(json_encode(["code" => -1]));
            }
        }

        $emailsResult = $DB->query("SELECT * FROM taixue_wangke_emails where status!=1 order by eid desc ");
        $data = [];
        while ($row = $DB->fetch($emailsResult)) {
            $data[] = $row;
        }

        if ($emailsResult) {
            exit(json_encode(["code" => 1, "data" => $data]));
        } else {
            exit(json_encode(["code" => -1, "data" => []]));
        }
        break;
        // 任务状态、处理状态操作
    case 'status_order':
        is_admin();
        $a = isset($_GET['a']) ? trim(strip_tags(daddslashes($_GET['a']))) : '';
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', $_POST['sex']) : [];
        $type = isset($_POST['type']) ? trim(strip_tags(daddslashes($_POST['type']))) : '';
        if ($a === '' or empty($sex)) {
            jsonReturn(-1, "请先选择订单");
        }

        if ($type == 1) {
            $sql = "`status`='$a'";
        } elseif ($type == 2) {
            $sql = "`dockstatus`='$a'";
        } else {
            jsonReturn(-1, "参数错误");
        }

        $sexList = implode(',', $sex); // 将订单ID拼接为字符串
        $sql = "UPDATE taixue_wangke_order SET {$sql} WHERE oid IN ({$sexList})";
        $b = $DB->query($sql);
        if ($b) {
            jsonReturn(1, "修改成功");
        } else {
            jsonReturn(-1, "未知异常");
        }

        break;
        // 代理管理页管理无痕修改代理数据
    case  'upuser':
        // 只更新请求里出现、且在白名单内的列；余额/总充值不走这里（走 userjk/userkc1 等专门接口）。
        // 管理员可改下级的资料和上级；上级代理只能改直属下级的昵称和费率
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];
        $uid = isset($data['uid']) ? (int)$data['uid'] : 0;
        if ($uid < 1) {
            jsonReturn(-1, "参数错误");
        }
        $target = $DB->get_row("select uid,uuid from taixue_wangke_user where uid='{$uid}' limit 1");
        if (!$target) {
            jsonReturn(-1, "用户不存在");
        }
        if ($userrow['uid'] == 1) {
            $allowedCols = ['user', 'pass', 'name', 'addprice', 'uuid', 'active', 'grade', 'qq', 'wx', 'notice', 'yqm', 'yqprice'];
        } else {
            if ($uid == $userrow['uid'] || (int)$target['uuid'] !== (int)$userrow['uid']) {
                jsonReturn(-1, "无权限");
            }
            $allowedCols = ['name', 'addprice'];
        }

        $updateValues = [];
        foreach ($allowedCols as $col) {
            if (!array_key_exists($col, $data)) {
                continue;
            }
            if (is_array($data[$col])) {
                jsonReturn(-1, "参数错误");
            }
            $v = trim((string)$data[$col]);
            switch ($col) {
                case 'user':
                    if ($v === '') {
                        jsonReturn(-1, "账号不能为空");
                    }
                    $vs = $DB->escape($v);
                    if ($DB->get_row("select uid from taixue_wangke_user where user='{$vs}' and uid!='{$uid}' limit 1")) {
                        jsonReturn(-1, "该账号已存在");
                    }
                    break;
                case 'pass':
                    if ($v === '') {
                        jsonReturn(-1, "密码不能为空");
                    }
                    break;
                case 'name':
                case 'qq':
                case 'wx':
                case 'grade':
                    $v = trim(strip_tags($v));
                    break;
                case 'addprice':
                    if (!is_numeric($v) || (float)$v <= 0) {
                        jsonReturn(-1, "费率必须是大于0的数字");
                    }
                    if ($userrow['uid'] != 1 && (float)$v < (float)$userrow['addprice']) {
                        jsonReturn(-1, "下级费率不能低于你的费率");
                    }
                    $v = (string)round((float)$v, 2);
                    break;
                case 'uuid':
                    $newUuid = (int)$v;
                    if ($uid == 1 || $newUuid == $uid || $newUuid < 1) {
                        jsonReturn(-1, "上级设置不合法");
                    }
                    if (!$DB->get_row("select uid from taixue_wangke_user where uid='{$newUuid}' limit 1")) {
                        jsonReturn(-1, "上级不存在");
                    }
                    $v = (string)$newUuid;
                    break;
                case 'active':
                    if ($v !== '0' && $v !== '1') {
                        jsonReturn(-1, "状态参数错误");
                    }
                    if ($uid == 1 && $v === '0') {
                        jsonReturn(-1, "不能封禁管理员");
                    }
                    break;
                case 'yqprice':
                    if (!is_numeric($v) || (float)$v < 0) {
                        jsonReturn(-1, "邀请费率必须是数字");
                    }
                    break;
                case 'yqm':
                    if ($v !== '' && !is_numeric($v)) {
                        jsonReturn(-1, "邀请码必须是数字");
                    }
                    if ($v !== '') {
                        $vs = $DB->escape($v);
                        if ($DB->get_row("select uid from taixue_wangke_user where yqm='{$vs}' and uid!='{$uid}' limit 1")) {
                            jsonReturn(-1, "该邀请码已被使用");
                        }
                    }
                    break;
            }
            $updateValues[] = "`{$col}`='" . $DB->escape($v) . "'";
        }
        if (empty($updateValues)) {
            jsonReturn(-1, "没有需要修改的内容");
        }
        $updateString = implode(',', $updateValues);
        $b = $DB->query("UPDATE taixue_wangke_user SET {$updateString} where uid='{$uid}'");

        if ($b) {
            jsonReturn(1, "修改成功");
        } else {
            jsonReturn(-1, "未知失败");
        }
        break;
        // 个人信息页更新个人数据
    case  'upuser2':
        // 只能改本人的资料：目标 uid 固定为当前登录用户，只更新请求里出现、且在白名单内的列
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];
        $myuid = (int)$userrow['uid'];

        $updateValues = [];
        foreach (['name', 'pass', 'qq', 'wx', 'notice', 'yqprice'] as $col) {
            if (!array_key_exists($col, $data)) {
                continue;
            }
            if (is_array($data[$col])) {
                jsonReturn(-1, "参数错误");
            }
            $v = trim((string)$data[$col]);
            if ($col === 'pass' && $v === '') {
                jsonReturn(-1, "密码不能为空");
            }
            if ($col === 'yqprice') {
                if (!is_numeric($v) || (float)$v < 0) {
                    jsonReturn(-1, "邀请费率必须是数字");
                }
                if ($myuid != 1 && (float)$v < (float)$userrow["addprice"]) {
                    jsonReturn(-1, "保存失败，邀请费率不能低于你的费率！");
                }
            }
            if ($col === 'name' || $col === 'qq' || $col === 'wx' || ($col === 'notice' && $myuid != 1)) {
                $v = trim(strip_tags($v));
            }
            $updateValues[] = "`{$col}`='" . $DB->escape($v) . "'";
        }
        if (empty($updateValues)) {
            jsonReturn(-1, "没有需要修改的内容");
        }
        $updateString = implode(',', $updateValues);

        $b = $DB->query("UPDATE taixue_wangke_user SET {$updateString} where uid='{$myuid}'");
        if ($b) {
            jsonReturn(1, "修改成功");
        } else {
            jsonReturn(-1, "未知失败");
        }
        break;
        // 单独修改密码
    case 'passwd':
        $oldpass = isset($_POST['oldpass']) ? trim(strip_tags($_POST['oldpass'])) : '';
        $newpass = isset($_POST['newpass']) ? trim(strip_tags($_POST['newpass'])) : '';
        if ($oldpass !== (string)$userrow['pass']) {
            jsonReturn(-1, "原密码错误");
        }
        if ($newpass == '') {
            jsonReturn(-1, "新密码不能为空");
        }
        $sql = "update `taixue_wangke_user` set `pass` ='" . $DB->escape($newpass) . "' where `uid`='" . (int)$userrow['uid'] . "'";
        if ($DB->query($sql)) {
            jsonReturn(1, "修改成功,请牢记密码");
        } else {
            jsonReturn(-1, "修改失败");
        }
        break;
        // 网站设置
    case 'webset':
        is_admin();
        // 先解析再转义：转义要作用在 parse_str 解码之后的键和值上
        parse_str(isset($_POST['data']) ? (string)$_POST['data'] : '', $row);
        $updateSuccess = true;
        $failedField = '';
        foreach ($row as $k => $value) {
            $k = (string)$k;
            if (!preg_match('/^[A-Za-z0-9_]+$/', $k) || is_array($value)) {
                $updateSuccess = false;
                $failedField = $k;
                break;
            }
            $value = $DB->escape(trim($value));
            $updateResult = $DB->query("UPDATE `taixue_wangke_config` SET k='{$value}' WHERE v='{$k}'");
            if (!$updateResult) {
                $updateSuccess = false;
                $failedField = $k;
                break;
            }
        }
        if ($updateSuccess) {
            jsonReturn(1, "修改成功");
        } else {
            jsonReturn(-1, "修改失败: {$failedField}");
        }
        break;
        // 代理余额
    case 'usermoney':
        $data = $DB->get_row("select money from taixue_wangke_user where uid ='{$userrow['uid']}'");
        if ($data && isset($data['money']) && $data['money'] >= 0) {
            exit(json_encode(["code" => 1, "money" => $data['money']]));
        } else {
            exit(json_encode(["code" => -1]));
        }
        break;
        //设置邀请码
    case 'szyqm':
        $uid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        $yqm = isset($_POST['yqm']) ? trim(strip_tags(daddslashes($_POST['yqm']))) : '';
        $type = isset($_POST['type']) ? daddslashes($_POST['type']) : '';

        if ($type === "newyqm") {
            $yqm = random(5, 5);
            if ($DB->get_row("select uid from taixue_wangke_user where yqm='$yqm' ")) {
                $yqm = random(6, 5);
            }
            $DB->query("update taixue_wangke_user set yqm='{$yqm}' where uid='{$userrow['uid']}' ");
            jsonReturn(1, "生成成功");
        }
        if (strlen($yqm) < 4 || !is_numeric($yqm)) {
            jsonReturn(-1, "邀请码最少4位，且必须为数字");
        }
        if (!is_numeric($yqm)) {
            jsonReturn(-1, "请正确输入邀请码，必须为数字");
        }

        $userExist = $DB->get_row("SELECT uid FROM taixue_wangke_user WHERE yqm = '{$yqm}'");
        if ($userExist) {
            jsonReturn(-1, "该邀请码已被使用，请换一个");
        }

        $a = $DB->get_row("select uuid from taixue_wangke_user where uid='$uid' ");
        if ($userrow['uid'] == '1') {
            $DB->query("update taixue_wangke_user set yqm='{$yqm}' where uid='$uid' ");
            wlog($userrow['uid'], "设置邀请码", "给下级设置邀请码{$yqm}成功", '0');
            jsonReturn(1, "设置成功1");
        } elseif ($userrow['uid'] == $a['uuid']) {
            $DB->query("update taixue_wangke_user set yqm='{$yqm}' where uid='$uid' ");
            wlog($userrow['uid'], "设置邀请码", "给下级设置邀请码{$yqm}成功", '0');
            jsonReturn(1, "设置成功2");
        } else {
            jsonReturn(-1, "无权限");
        }

        break;
        // 获取首页实时公告列表 
    case 'hnlist':
        is_admin();
        $cx = (isset($_POST['cx']) && is_array($_POST['cx'])) ? $_POST['cx'] : [];
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($cx['pagesize']) ? $cx['pagesize'] : 25, 25);

        $result = $DB->query("select * from taixue_wangke_homenotice order by CAST(sort AS UNSIGNED) desc, id desc limit $pageu,$pagesize ");
        $data = [];
        while ($row = $DB->fetch($result)) {
            if (empty($row['name']) || $row['name'] == 'undefined') {
                $row['name'] = 'null';
            }
            if (empty($row["readUIDS"])) {
                $row["readUIDS"] = 0;
            } else {
                $row["readUIDS"] = explode(",", $row["readUIDS"]);
                $row["readUIDS"] = count($row["readUIDS"]) - 1;
            }
            $data[] = $row;
        }

        $count = $DB->count("select count(*) from taixue_wangke_homenotice");
        $last_page = ceil($count / $pagesize); //取最大页数

        if ($result) {
            $response = ["code" => 1, "data" => $data, "last_page" => (int)$last_page, 'count' => (int)$count, 'pagesize' => (int)$pagesize, "current_page" => (int)$page];
        } else {
            $response = ["code" => -1, "msg" => '获取失败'];
        }
        exit(json_encode($response));
        break;
        // 首页实时公告添加
    case 'homenotice_add':
        is_admin();
        $title = isset($_POST['title']) ? trim(strip_tags(daddslashes($_POST['title']))) : '';
        // 公告支持 HTML，内容不去标签（只有站长能写）
        $content = isset($_POST['content']) ? daddslashes($_POST['content']) : '';
        $author = isset($_POST['author']) ? trim(strip_tags(daddslashes($_POST['author']))) : '';
        $status = isset($_POST['status']) ? trim(strip_tags(daddslashes($_POST['status']))) : '';
        $top = isset($_POST['top']) ? trim(strip_tags(daddslashes($_POST['top']))) : '';

        // 新公告排在最前：sort 取当前最大值 + 1
        $maxIdResult = $DB->query("SELECT MAX(CAST(sort AS UNSIGNED)) AS max_id FROM taixue_wangke_homenotice");
        $maxIdRow = $DB->fetch($maxIdResult);
        $maxId = (int)$maxIdRow['max_id'];
        $maxId = $maxId + 1;

        $result =  $DB->query(" insert into taixue_wangke_homenotice (sort,title,content,author,status,top,addtime) values ('{$maxId}','{$title}','{$content}','{$author}','{$status}','{$top}','{$date}') ");

        if ($result) {
            exit(json_encode(["code" => 1, "msg" => "添加成功"]));
        } else {
            exit(json_encode(["code" => -1, "msg" => "添加失败"]));
        }

        break;
        // 实时公告删除
    case 'homenotice_del':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', $_POST['sex']) : [];
        if ($userrow['uid'] == 1) {
            foreach ($sex as $oid) {
                $DB->query("DELETE FROM taixue_wangke_homenotice WHERE id='{$oid}'");
            }
            exit('{"code":1,"msg":"已删除！"}');
        } else {
            exit('{"code":-1,"msg":"失败"}');
        }
        break;
        // 首页公告更新
    case 'homenotice_up':
        is_admin();
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];

        $updateValues = [];

        // 构建更新语句：只更新白名单内、且 data 中存在的列
        foreach (['title', 'content', 'author', 'status', 'top'] as $key) {
            if (isset($data[$key]) && !is_array($data[$key])) {
                $updateValues[] = "`$key` = '" . $DB->escape((string)$data[$key]) . "'";
            }
        }
        if (empty($updateValues)) {
            exit(json_encode(["code" => -1, "msg" => "没有需要更新的内容"]));
        }

        $updateString = implode(', ', $updateValues);

        // 执行更新
        $result = $DB->query("UPDATE taixue_wangke_homenotice SET $updateString, upTime = '{$date}' WHERE id = '{$id}'");

        if ($result) {
            exit(json_encode(["code" => 1, "msg" => "更新成功"]));
        } else {
            exit(json_encode(["code" => -1, "msg" => "更新失败"]));
        }
        break;
        // 首页公告排序
    case 'homenotice_sort':
        is_admin();
        $type = isset($_POST['type']) ? (string)$_POST['type'] : '';
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

        if ($type !== 'up' && $type !== 'down') {
            echo json_encode(["code" => -1, "msg" => "参数错误"]);
        } elseif (sort_move('taixue_wangke_homenotice', $id, $type)) {
            echo json_encode(["code" => 1, "msg" => "成功"]);
        } else {
            echo json_encode(["code" => -1, "msg" => "未找到相应的数据"]);
        }
        break;
        // 设置邀请费率
    case 'yqprice':
        $yqprice = isset($_POST['yqprice']) ? trim(strip_tags(daddslashes($_POST['yqprice']))) : '';
        if (!is_numeric($yqprice)) {
            jsonReturn(-1, "请正确输入费率，必须为数字");
        }
        if ($yqprice < $userrow['addprice']) {
            jsonReturn(-1, "下级默认费率不能比你低哦");
        }
        if ($yqprice < 0.25) {
            jsonReturn(-1, "邀请费率最低设置为0.25");
        }

        if (round($yqprice * 100) % 5 != 0) {
            jsonReturn(-1, "邀请费率必须为0.05的倍数");
        }

        if ($userrow['yqm'] == "") {
            $yqm = random(5, 5);
            if ($DB->get_row("select uid from taixue_wangke_user where yqm='$yqm' ")) {
                $yqm = random(6, 5);
            }
            $sql = "yqm='{$yqm}',yqprice='$yqprice'";
        } else {
            $sql = "yqprice='$yqprice'";
        }
        $DB->query("update taixue_wangke_user set {$sql} where uid='{$userrow['uid']}' ");
        jsonReturn(1, "设置成功");
        break;
        // 微信登录
        // 用户数据
    case 'userinfo':
        if ($islogin != 1) {
            exit('{"code":-10,"msg":"请先登录"}');
        }
        $a = $DB->get_row("select uid,user,notice from taixue_wangke_user where uid='{$userrow['uuid']}' ");
        $dd = $DB->count("select count(oid) from taixue_wangke_order where uid='{$userrow['uid']}' ");
        //$zcz=$DB->count("select sum(money) as money from taixue_wangke_log where type='上级充值' and uid='{$userrow['uid']}' ");

        //安全验证1
        if ($userrow['addprice'] < 0.0001) {
            $DB->query("update taixue_wangke_user set addprice='0.2' where uid='{$userrow['uid']}' ");
            // jsonReturn(-9, "费率异常，已自动设置为0.2");
        }
        //安全验证2
        if ($userrow['uid'] != 1) {
            if ((int)$userrow['money'] - (int)'0.1' > (int)$userrow['zcz']) {
                // $DB->query("update taixue_wangke_user set money='$zcz',active='0' where uid='{$userrow['uid']}' ");
                // jsonReturn(-9, "账号异常，请联系你老大");
            }
        }

        // 当邀请费率小于代理等级费率
        if ($userrow["yqprice"] < $userrow["addprice"]) {
            $DB->query("update taixue_wangke_user set yqprice='{$userrow['addprice']}' where uid='{$userrow['uid']}' ");
        }

        if ($userrow['uid'] == '1') {
            if (strlen($userrow["qq"]) < 5 || $userrow["qq"] == '123456') {
                $DB->query("update taixue_wangke_user set qq='{$conf['smtp_user']}' where uid='{$userrow['uid']}' ");
            }
        } else {
            if (strlen($userrow["qq"]) < 5 || $userrow["qq"] == '123456') {
                $DB->query("update taixue_wangke_user set qq='{$userrow['user']}' where uid='{$userrow['uid']}' ");
            }
        }

        $jtdate = date('Y-m-d h:i:s');
        //代理数据统计
        $dlzs = $DB->count("select count(uid) from taixue_wangke_user where uuid='{$userrow['uid']}' ");
        $dldl = $DB->count("select count(uid) from taixue_wangke_user where uuid='{$userrow['uid']}' and endtime>'$jtdate' ");
        $dlzc = $DB->count("select count(uid) from taixue_wangke_user where uuid='{$userrow['uid']}' and addtime>'$jtdate' ");
        $jrjd = $DB->count("select count(uid) from taixue_wangke_order where uid='{$userrow['uid']}' and addtime>'$jtdate' ");


        //       while($dllist2=$DB->fetch($DB->query("select uid from taixue_wangke_user where uuid='{$userrow['uid']}'"))){
        //       	  $dlxd+=$DB->count("select count(oid) from taixue_wangke_order where uid='{$ddlist2['uid']}' and addtime>'$jtdate' ");
        //       }

        //$dlxd="emmmmmm";
        $dlxd = 0;
        $homenotice = [];
        $dailitongji = array(
            'dlzc' => $dlzc,
            'dldl' => $dldl,
            'dlxd' => $dlxd,
            'dlzs' => $dlzs,
            'jrjd' => $jrjd
        );

        // 公告，仅取10条；已读记录按 ",uid," 带分隔符匹配，避免 uid 1 被 11、21 误判为已读
        $DB->query("update taixue_wangke_homenotice SET readUIDS = CONCAT(readUIDS, '{$userrow['uid']},') where CONCAT(',', readUIDS) NOT LIKE '%,{$userrow['uid']},%' ");
        $homenotice1 = $DB->query(" select sort,title,content,top,author,uptime,addtime,readUIDS from taixue_wangke_homenotice where status!=0 order by CAST(sort AS UNSIGNED) desc, id desc limit 10");
        while ($row = $DB->fetch($homenotice1)) {
            if ($row['name'] == '' || $row['name'] == 'undefined') {
                $row['name'] = 'null';
            }


            if (empty($row["readUIDS"])) {
                $row["readUIDS"] = 0;
            } else {
                $row["readUIDS"] = explode(",", $row["readUIDS"]);
                $row["readUIDS"] = count($row["readUIDS"]) - 1;
            }

            $homenotice[] = $row;
        }


        $data = array(
            'code' => 1,
            'msg' => '查询成功',
            'uid' => $userrow['uid'],
            'user' => $userrow['user'],
            'name' => $userrow['name'],
            'qq_openid' => $userrow['qq_openid'],
            'nickname' => $userrow['nickname'],
            'faceimg' => $userrow['faceimg'],
            'money' => round($userrow['money'], 3),
            'addprice' => $userrow['addprice'],
            'key' => $userrow['key'],
            'sjuser' => $a['user'],
            'dd' => $dd,
            'zcz' => $userrow['zcz'],
            'yqm' => $userrow['yqm'],
            'yqprice' => $userrow['yqprice'],
            // 'notice' => $conf['notice'],
            'my_notice' => $userrow['notice'],
            'sjnotice' => $a['notice'],
            'dailitongji' => $dailitongji,
            'pass' => $userrow['pass'],
            'qq' => $userrow['qq'] ?: '',
            'wx' => $userrow['wx'] ?: '',
            'homenotice' => $homenotice,
        );
        exit(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        break;
        // 开通api
    case 'ktapi':
        $type = isset($_GET['type']) ? trim(strip_tags(daddslashes($_GET['type']))) : '';
        $uid = isset($_GET['uid']) ? (int)$_GET['uid'] : 0;
        $key = random(16);
        if ($type == 1) { //自我开通		  
            if ($userrow['money'] < 300) {
                if (money_deduct($userrow['uid'], 10)) {
                    $DB->query("update taixue_wangke_user set `key`='$key' where uid='{$userrow['uid']}' ");
                    wlog($userrow['uid'], "开通接口", "开通接口成功!扣费10", '-10');
                    exit('{"code":1,"msg":"花费10开通接口成功","key":"' . $key . '"}');
                } else {
                    exit('{"code":-1,"msg":"余额不足"}');
                }
            } else {
                $DB->query("update taixue_wangke_user set `key`='$key' where uid='{$userrow['uid']}' ");
                wlog($userrow['uid'], "开通接口", "免费开通接口成功!", '0');
                exit('{"code":1,"msg":"免费开通成功","key":"' . $key . '"}');
            }
        } elseif ($type == 2) {
            if ($uid < 1) {
                jsonReturn(-2, "uid不能为空");
            }
            // 只能给自己的直属下级开通（管理员不限）
            $ktTarget = $DB->get_row("select uid,uuid from taixue_wangke_user where uid='{$uid}' limit 1");
            if (!$ktTarget || ($userrow['uid'] != 1 && (int)$ktTarget['uuid'] !== (int)$userrow['uid'])) {
                jsonReturn(-2, "只能给直属下级开通");
            }
            if (!money_deduct($userrow['uid'], 5)) {
                wlog($userrow['uid'], "开通接口", "尝试给下级UID{$uid}开通接口失败! 原因：余额不足", '0');
                jsonReturn(-2, "余额不足以开通");
            } else {
                $DB->query("update taixue_wangke_user set `key`='$key' where uid='{$uid}' ");
                wlog($userrow['uid'], "开通接口", "给下级代理UID{$uid}开通接口成功!扣费5", '-5');
                wlog($uid, "开通接口", "你上级给你开通API接口成功!", '0');
                exit('{"code":1,"msg":"花费5开通成功"}');
            }
        } elseif ($type == 3) {
            if ($userrow['key'] == "0") {
                exit('{"code":-1,"msg":"请先开通key""}');
            } elseif ($userrow['key'] != "") {
                $DB->query("update taixue_wangke_user set `key`='$key' where uid='{$userrow['uid']}' ");
                wlog($userrow['uid'], "开通接口", "更换接口{$key}成功", '0');
                exit('{"code":1,"msg":"更换成功","key":"' . $key . '"}');
            }
        } elseif ($type == 4) {
            if ($userrow['key'] == "0") {
                exit('{"code":-1,"msg":"请先开通key""}');
            } elseif ($userrow['key'] != "") {
                $DB->query("update taixue_wangke_user set `key`='0' where uid='{$userrow['uid']}' ");
                wlog($userrow['uid'], "关闭接口", "关闭接口{$key}成功", '0');
                exit('{"code":1,"msg":"关闭成功","key":"' . $key . '"}');
            }
        }
        jsonReturn(-2, "未知异常");
        break;

    case 'get':
        $cid = isset($_POST['cid']) ? (int)$_POST['cid'] : 0;
        $userinfo = isset($_POST['userinfo']) ? daddslashes((string)$_POST['userinfo']) : '';
        $rs = $DB->get_row("select * from taixue_wangke_class where cid='$cid' limit 1 ");
        if (!$rs) {
            exit('{"code":-1,"msg":"课程不存在"}');
        }
        $kms = str_replace(array("\r\n", "\r", "\n"), "[br]", $userinfo);
        $info = explode("[br]", $kms);


        // 余额预警邮件
        // preg_match("/余额小于|余额不足|请充值|低于|小于/", $result["msg"]) || preg_match("/余额小于|余额不足|请充值|低于|小于/", $result["message"]) || preg_match("/余额小于|余额不足|请充值|低于|小于/", $result)
        if (true) {
            if ($conf["smtp_open_huo"] == 1 && $conf["smtp_open"] == 1) {
                $now_huoyuan = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$rs['queryplat']}' limit 1 ");
                $cookie = $now_huoyuan['cookie'];

                $data = [
                    "uid" => $now_huoyuan["user"],
                    "key" => $now_huoyuan["pass"],
                    "token" => $now_huoyuan["token"],
                ];
                $header = jk_headers($now_huoyuan);
                $moneyInfo = huoyuan_money($now_huoyuan, $cookie, $header, $data);
                if ($moneyInfo['ok']) {
                    if ((float)$now_huoyuan["smtp_money"] >= $moneyInfo['money']) {
                        $email_c = '
                            【' . $now_huoyuan['hid'] . '】' . $now_huoyuan['name'] . ' → 余额不足<br />
                            当前货源余额：' . $moneyInfo['money'] . '<hr />' . $date . '
                        ';
                        $admin_info = $DB->get_row("select qq from taixue_wangke_user where uid=1 limit 1");
                        emailGo($userrow['uid'], $conf["smtp_user"], "🧨 货源余额不足", $email_c, $admin_info['qq'] . '@qq.com', "余额提醒邮件");
                    }
                }
            }
        }

        $info_count = count($info);
        $DB->query("update taixue_wangke_user set ck1=ck1+$info_count where uid='{$userrow['uid']}' ");

        $key = 'AES_Encryptwords';
        $iv = '0123456789abcdef';
        // $hash = openssl_decrypt($hash, 'aes-128-cbc', $key, 0, $iv);
        // if ((empty($_SESSION['addsalt']) || $hash != $_SESSION['addsalt'])) {
        //     exit('{"code":-1,"msg":"验证失败，请刷新页面重试"}');
        // }



        // getWk 失败时返回 code != 1（网络失败 404，其他 -1，货源停用带 disabled），没有 data 键
        $result0 = ["code" => -1, "msg" => "请输入查询信息"];
        for ($i = 0; $i < count($info); $i++) {
            $str = merge_spaces(trim($info[$i]));
            // 不能 array_pad 到 3 段：会把“账号 密码”误当成“学校 账号 密码”
            $userinfo2 = $str === '' ? [] : explode(" ", $str);

            $result0 = getWk($rs, $userinfo2);
            if (!is_array($result0)) {
                $result0 = ["code" => -1, "msg" => "查课失败"];
            }

            $userinfo3 = trim(implode(" ", array_slice($userinfo2, 0, 3)));
            $result0['userinfo'] = $userinfo3;
            wlog($userrow['uid'], "查课", "{$rs['name']}-查课信息：{$userinfo3}", 0);
        }

        exit(json_encode($result0));
        break;
        // 支付
    case 'pay':
        $zdpay = $conf['zdpay'];
        $money = isset($_POST['money']) ? trim(strip_tags($_POST['money'])) : '';
        // 金额只允许整数或最多两位小数
        if (!preg_match('/^[0-9]+(\.[0-9]{1,2})?$/', $money)) exit('{"code":-1,"msg":"订单金额不合法"}');
        $money = (string)(float)$money;
        $name = "零食购买-" . $money . "";
        if ((float)$money <= 0 || (float)$money < (float)$zdpay) {
            jsonReturn(-1, "在线充值最低{$zdpay}");
        }

        $row = $DB->get_row("select * from taixue_wangke_user where uid='{$userrow['uuid']}' ");
        $czAuth = $DB->get_row("select * from taixue_wangke_dengji where rate='" . $DB->escape((string)$userrow['addprice']) . "'")["czAuth"];
        if ($row['uid'] == '1' || $userrow['uid'] == "1" || $userrow['czAuth'] == 1 || $czAuth) {
            $out_trade_no = date("YmdHis") . rand(111, 999); //生成本地订单号
            $wz = $DB->escape($_SERVER['HTTP_HOST']);
            $clientipSql = $DB->escape((string)$clientip);
            $sql = "insert into `taixue_wangke_pay` (`out_trade_no`,`uid`,`num`,`name`,`money`,`ip`,`addtime`,`domain`,`status`) values ('" . $out_trade_no . "','" . (int)$userrow['uid'] . "','" . $money . "','" . $name . "','" . $money . "','" . $clientipSql . "','" . $date . "','" . $wz . "','0')";
            if ($DB->query($sql)) {
                exit('{"code":1,"msg":"生成订单成功！","out_trade_no":"' . $out_trade_no . '","need":"' . $money . '"}');
            } else {
                exit('{"code":-1,"msg":"生成订单失败！"}');
            }
        } else {
            jsonReturn(-1, "请您根据上面的信息联系上家充值。");
        }

        break;
    case 'getclass_pl':
        $a = $DB->query("select * from taixue_wangke_class where status=1 order by sort desc");
        $data = [];
        $miaoshua = '';
        while ($row = $DB->fetch($a)) {
            if ($row['yunsuan'] == "*") {
                $price = round($row['price'] * $userrow['addprice'], 20);
                $price1 = $price;
            } elseif ($row['yunsuan'] == "+") {
                $price = round($row['price'] + $userrow['addprice'], 20);
                $price1 = $price;
            } else {
                $price = round($row['price'] * $userrow['addprice'], 20);
                $price1 = $price;
            }
            //密价
            $mijia = $DB->get_row("select * from taixue_wangke_mijia where uid='{$userrow['uid']}' and cid='{$row['cid']}' ");
            if ($mijia) {
                if ($mijia['mode'] == 0) {
                    $price = round($price - $mijia['price'], 20);
                    if ($price <= 0) {
                        $price = 0;
                    }
                } elseif ($mijia['mode'] == 1) {
                    $price = round(($row['price'] - $mijia['price']) * $userrow['addprice'], 20);
                    if ($price <= 0) {
                        $price = 0;
                    }
                } elseif ($mijia['mode'] == 2) {
                    $price = $mijia['price'];
                    if ($price <= 0) {
                        $price = 0;
                    }
                }
                $row['name'] = "【密价】{$row['name']}";
            }
            if ($price >= $price1) { //密价价格大于原价，恢复原价
                $price = $price1;
            }
            
            $price = round($price, 3);
            $data[] = array(
                'sort' => $row['sort'],
                'cid' => $row['cid'],
                'name' => $row['name'],
                'noun' => $row['noun'],
                'price' => $price,
                'content' => $row['content'],
                'status' => $row['status'],
                'miaoshua' => $miaoshua
            );
        }
        $data = array('code' => 1, 'data' => $data);
        exit(json_encode($data));
        break;
        // 提交订单
    case 'add':

        $cid = isset($_POST['cid']) ? (int)$_POST['cid'] : 0;
        $qg = isset($_POST['qg']) ? daddslashes($_POST['qg']) : '';
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? daddslashes($_POST['data']) : [];
        $miaoshua = '';
        if ($cid < 1 || empty($data)) {
            exit('{"code":-1,"msg":"请选择课程"}');
        }

        $clientip = real_ip();
        $rs = $DB->get_row("select * from taixue_wangke_class where cid='$cid' limit 1 ");
        if (!$rs) {
            exit('{"code":-1,"msg":"课程不存在"}');
        }
        if ($rs['status'] != 1) {
            exit('{"code":-1,"msg":"该课程已下架"}');
        }

        $data_count = count($data);
        $DB->query("update taixue_wangke_user set xd1=xd1+$data_count where uid='{$userrow['uid']}' ");
        if ($rs['yunsuan'] == "*") {
            $danjia = round($rs['price'] * $userrow['addprice'], 20);
        } elseif ($rs['yunsuan'] == "+") {
            $danjia = round($rs['price'] + $userrow['addprice'], 20);
        } else {
            $danjia = round($rs['price'] * $userrow['addprice'], 20);
        }
        $danjia1 = $danjia;
        //密价
        $mijia = $DB->get_row("select * from taixue_wangke_mijia where uid='{$userrow['uid']}' and cid='$cid' ");
        if ($mijia) {
            if ($mijia['mode'] == 0) {
                $danjia = round($danjia - $mijia['price'], 20);
                if ($danjia <= 0) {
                    $danjia = 0;
                }
            } elseif ($mijia['mode'] == 1) {
                $danjia = round(($rs['price'] - $mijia['price']) * $userrow['addprice'], 20);
                if ($danjia <= 0) {
                    $danjia = 0;
                }
            } elseif ($mijia['mode'] == 2) {
                $danjia = $mijia['price'];
                if ($danjia <= 0) {
                    $danjia = 0;
                }
            }
        }
        if ($danjia >= $danjia1) { //密价价格大于原价，恢复原价（与价格列表一致）
            $danjia = $danjia1;
        }

        if ($danjia == 0 || $userrow['addprice'] < 0.01) {
            exit('{"code":-1,"msg":"大佬，我得罪不起您，我小本生意，有哪里得罪之处，还望多多包涵"}');
        }
        
        $danjia = $danjia < 0.001 ? 0.001: sprintf("%.3f", $danjia);

            
        $money = count($data) * $danjia;
        if ($userrow['money'] < $money) {
            exit('{"code":-1,"msg":"余额不足"}');
        }

        $sentEmails = array();
        $rsName = $DB->escape($rs['name']);
        $rsNoun = $DB->escape($rs['noun']);
        $rsDocking = (int)$rs['docking'];
        $runner_platform = isset($rs['runner_platform']) ? trim($rs['runner_platform']) : '';
        $runner_platform_sql = $DB->escape($runner_platform);
        $runner_status = $runner_platform ? 'queued' : '';
        // 新订单的对接状态：配了 Runner 平台走 Runner（98），否则由统一规则决定（自营/没配下单接口的货源为 99，其余等待对接）
        $dockstatus = $runner_platform ? '98' : order_dockstatus($rsDocking);
        $okCount = 0;
        $noMoney = false;
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }

            $userinfo = isset($row['userinfo']) ? (string)$row['userinfo'] : '';
            $userName = isset($row['userName']) ? $row['userName'] : '';
            $userinfo = explode(" ", $userinfo); //分割账号密码
            if (count($userinfo) > 2) {
                $school = $userinfo[0];
                $user = $userinfo[1];
                $pass = $userinfo[2];
            } else {
                $school = "自动识别";
                $user = $userinfo[0];
                $pass = isset($userinfo[1]) ? $userinfo[1] : '';
            }

            $kcid = isset($row['data']['id']) ? $row['data']['id'] : '';
            $kcname = isset($row['data']['name']) ? $row['data']['name'] : '';
            $kcjs = isset($row['data']['kcjs']) ? $row['data']['kcjs'] : '';

            // 先扣款再写订单，写订单失败再退回；扣款是原子的，并发下不会扣成负数
            if (!money_deduct($userrow['uid'], $danjia)) {
                $noMoney = true;
                break;
            }
            $is = db_try("insert into taixue_wangke_order (uid,cid,hid,ptname,school,name,user,pass,kcid,kcname,courseEndTime,fees,noun,miaoshua,addtime,ip,dockstatus,qg,runner_platform,runner_status) values ('{$userrow['uid']}','{$rs['cid']}','{$rsDocking}','{$rsName}','{$school}','$userName','$user','$pass','$kcid','$kcname','{$kcjs}','{$danjia}','{$rsNoun}','$miaoshua','{$date}','$clientip','$dockstatus','$qg','{$runner_platform_sql}','$runner_status') "); //将对应课程写入数据库
            if (!$is) {
                $DB->query("update taixue_wangke_user set money=money+'{$danjia}' where uid='{$userrow['uid']}' limit 1 ");
                continue;
            }
            $okCount++;
            if ($is) {

                wlog($userrow['uid'], "添加任务", "  {$rsName} {$user} {$pass} {$kcname} 扣除{$danjia}！", -$danjia);

                if (!empty($conf["smtp_open_xd"])) {
                    $email_c =  '
                    <h1>🍕成功下单！UID：' . $userrow['uid'] . '</h1>
                    <hr />
                    <p><b>平台：' . htmlspecialchars($rs['name'], ENT_QUOTES, 'UTF-8') . '</b></p>
                    <p><b>账号：' . htmlspecialchars(stripslashes($user), ENT_QUOTES, 'UTF-8') . '</b></p>
                    <p><b>密码：' . htmlspecialchars(stripslashes($pass), ENT_QUOTES, 'UTF-8') . '</b></p>
                    <p><b>学校：' . htmlspecialchars(stripslashes($school), ENT_QUOTES, 'UTF-8') . '</b></p>
                    <p><b>课程：' . htmlspecialchars(stripslashes($kcname), ENT_QUOTES, 'UTF-8') . '</b></p>
                    ' . DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format("Y-m-d H:i:s--u");
                    if (!in_array($email_c, $sentEmails)) {
                        $aa = trim($emails["j"]) == '123456@qq.com' || trim($emails["j"]) == '1@qq.com';
                        $qq = $userrow['qq'];
                        if ($aa || empty($qq)) {
                            $qq = $userrow['user'];
                        }
                        // 调用 emailGo 函数发送邮件
                        emailGo($userrow['uid'], $conf["smtp_user"], "☪ 下单成功啦 →", $email_c, $qq . '@qq.com', "下单邮件");
                    }
                }
            }
        }

        if ($okCount > 0) {
            $data = $DB->get_row("select money from taixue_wangke_user where uid ='{$userrow['uid']}'");
            exit(json_encode(["code" => 1, "msg" => $noMoney ? "已提交{$okCount}条，余额不足，其余未提交" : "提交成功", "money" => $data["money"], "money2" => round($okCount * $danjia, 3)]));
        } elseif ($noMoney) {
            exit('{"code":-1,"msg":"余额不足"}');
        } else {

            exit('{"code":-1,"msg":"提交失败"}');
        }
        break;
        // 帮助文档列表
    case 'helplist':
        $cx = (isset($_POST['cx']) && is_array($_POST['cx'])) ? $_POST['cx'] : [];
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($cx['pagesize']) ? $cx['pagesize'] : 25, 25);
        $type = isset($_POST["type"]) ? (string)$_POST["type"] : '';

        // 管理员可以看到全部（含停用）的文档，其他人只能看到启用的
        $sql = '';
        if ($type == '1' || $userrow['uid'] != 1) {
            $sql = 'where status!=0';
        }

        // 已读记录按 ",uid," 带分隔符匹配，避免 uid 1 被 11、21 误判为已读
        $DB->query("update taixue_wangke_help SET readUIDS = CONCAT(readUIDS, '{$userrow['uid']},') where CONCAT(',', readUIDS) NOT LIKE '%,{$userrow['uid']},%' ");
        $a = $DB->query("select * from taixue_wangke_help  $sql  order by CAST(sort AS UNSIGNED) desc, id desc limit $pageu,$pagesize ");
        $data = [];
        while ($row = $DB->fetch($a)) {
            if ($row['name'] == '' || $row['name'] == 'undefined') {
                $row['name'] = 'null';
            }
            if (empty($row["readUIDS"])) {
                $row["readUIDS"] = 0;
            } else {
                $row["readUIDS"] = explode(",", $row["readUIDS"]);
                $row["readUIDS"] = count($row["readUIDS"]) - 1;
            }
            $data[] = $row;
        }

        $count = $DB->count("select count(*) from taixue_wangke_help $sql");
        $last_page = ceil($count / $pagesize); //取最大页数

        if ($a) {
            $data = ["code" => 1, "data" => $data, "last_page" => (int)$last_page, 'count' => (int)$count, 'pagesize' => (int)$pagesize, "current_page" => (int)$page];
        } else {
            $data = ["code" => -1, "msg" => '获取失败'];
        }
        exit(json_encode($data));
        break;
        // 帮助文档添加
    case 'help_add':
        is_admin();
        $status = isset($_POST['status']) ? trim(strip_tags(daddslashes($_POST['status']))) : '';
        $title = isset($_POST['title']) ? trim(strip_tags(daddslashes($_POST['title']))) : '';
        // 帮助文档支持 HTML，内容不去标签（只有站长能写）
        $content = isset($_POST['content']) ? trim(daddslashes($_POST['content'])) : '';
        $clientip = real_ip();

        // 新文档排在最前：sort 取当前最大值 + 1
        $maxIdResult = $DB->query("SELECT MAX(CAST(sort AS UNSIGNED)) AS max_id FROM taixue_wangke_help");
        $maxIdRow = $DB->fetch($maxIdResult);
        $maxId = (int)$maxIdRow['max_id'];
        $maxId = $maxId + 1;
        $is = $DB->query("insert into taixue_wangke_help (status,sort,title,content,addTime,upTime,ip) values ('{$status}','{$maxId}','{$title}','{$content}','{$date}','{$date}','{$clientip}')");

        if ($is) {
            exit(json_encode(["code" => 1]));
        } else {
            exit(json_encode(["code" => -1]));
        }
        break;
        // 帮助文档更新
    case 'help_up':
        is_admin();
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];
        $updateFields = [];

        // 只更新白名单内、且请求里出现的列
        foreach (['title', 'content', 'status'] as $key) {
            if (isset($data[$key]) && !is_array($data[$key])) {
                $updateFields[] = "`{$key}` = '" . $DB->escape((string)$data[$key]) . "'";
            }
        }
        if (empty($updateFields)) {
            exit(json_encode(["code" => -1, "msg" => "没有需要更新的内容"]));
        }
        $updateFields[] = "`upTime` = '{$date}'";

        // 构建完整的更新语句
        $updateQuery = "update taixue_wangke_help set " . implode(", ", $updateFields) . " where id = '{$id}'";

        // 执行更新语句
        if (!db_try($updateQuery)) {
            exit(json_encode(["code" => -1, "msg" => "更新失败"]));
        }
        exit(json_encode(["code" => 1]));

        break;
        // 帮助文档排序
    case 'help_sort':
        is_admin();
        // 接收POST请求中的type和id
        $type = isset($_POST['type']) ? (string)$_POST['type'] : '';
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

        if (($type === 'up' || $type === 'down') && sort_move('taixue_wangke_help', $id, $type)) {
            echo "排序更新成功";
        } else {
            echo "未找到相应的数据";
        }
        break;
        // 帮助文档删除
    case 'help_del':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if ($userrow['uid'] == 1) {
            for ($i = 0; $i < count($sex); $i++) {
                $oid = $sex[$i];
                $DB->query("delete from taixue_wangke_help where id='{$oid}'");
            }
            exit('{"code":1,"msg":"已删除！"}');
        } else {
            exit('{"code":-1,"msg":"失败"}');
        }
        break;
    case 'qglist':
        // 获取数据列表
        $cx = (isset($_POST['cx']) && is_array($_POST['cx'])) ? $_POST['cx'] : [];
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($cx['pagesize']) ? $cx['pagesize'] : 25, 25);

        $sql = "where qg != '' ";
        if ($userrow['uid'] != '1') {
            $sql1 = " and uid='" . (int)$userrow['uid'] . "'";
            $sql = $sql . $sql1;
        }
        $data = [];
        $a = $DB->query("select * from taixue_wangke_order  $sql  order by oid desc limit $pageu,$pagesize ");
        while ($row = $DB->fetch($a)) {
            if ($row['name'] == '' || $row['name'] == 'undefined') {
                $row['name'] = 'null';
            }
            $data[] = $row;
        }

        $count = $DB->count("select count(*) from taixue_wangke_order $sql ");
        $last_page = ceil($count / $pagesize); //取最大页数

        if ($a) {
            $data = ["a" => $sql, "code" => 1, "data" => $data, "last_page" => (int)$last_page, 'count' => (int)$count, 'pagesize' => (int)$pagesize, "current_page" => (int)$page];
        } else {
            $data = ["code" => -1, "msg" => '获取失败'];
        }
        exit(json_encode($data));
        break;
        // 订单补刷
    case 'bs':
        $oid = isset($_GET['oid']) ? (int)$_GET['oid'] : 0;
        $b = $DB->get_row("select hid,cid,dockstatus,status,bsnum,uid from taixue_wangke_order where oid='{$oid}' ");
        // 非管理员只能补刷自己的订单
        if (!$b || ($userrow['uid'] != 1 && (int)$b['uid'] !== (int)$userrow['uid'])) {
            jsonReturn(-1, "订单不存在或无权限");
        }
        $DB->query("update taixue_wangke_user set bs1=bs1+1 where uid='{$userrow['uid']}' ");
        if ($b["bsnum"] >= $conf["api_bs"] && !empty($conf["api_bs"])) {
            jsonReturn(-1, "已补刷" . $conf["api_bs"] . "次，不能再补刷了！");
        }
        if ($b['dockstatus'] == '99') {
            $DB->query("update taixue_wangke_order set status='待处理',`bsnum`=bsnum+1 where oid='{$oid}' ");
            jsonReturn(1, "成功加入线程，排队补刷中");
        }

        if (preg_match("/{$conf['bs0_rw']}/", trim($b['status']))) {
            jsonReturn(-1, "该任务状态订单无法补刷！");
        } elseif (!preg_match("/{$conf['bs_cl']}/", trim($b['dockstatus']))) {
            jsonReturn(-1, "该处理状态订单无法补刷！");
        } else {
            $b = budanWk($oid);
            $bMsg = (is_array($b) && isset($b['msg'])) ? $b['msg'] : '补刷失败';
            if (is_array($b) && isset($b['code']) && $b['code'] == 1) {
                // 上游受理补刷后才改状态；期间被退款/取消的订单不改回
                $DB->query("update taixue_wangke_order set status='补刷中',`bsnum`=bsnum+1 where oid='{$oid}' and dockstatus!='4' and status not in ('已退款','已取消') ");
                jsonReturn(1, $bMsg);
            } else {
                jsonReturn(-1, $bMsg);
            }
        }
        break;
    case 'upOrder':
        $row = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];
        if ($userrow['uid'] == 1) {
            $edit_oid = isset($row['oid']) ? (int)$row['oid'] : 0;
            if ($edit_oid < 1) {
                exit('{"code":-1,"msg":"参数错误"}');
            }
            // 只更新白名单内、且请求里出现的列；进度/状态/Runner 相关列由对接流程维护，不接收整行回写
            $update_pairs = array();
            foreach (['uid', 'cid', 'hid', 'yid', 'ptname', 'school', 'name', 'user', 'pass', 'phone', 'kcid', 'kcname', 'noun'] as $key) {
                if (!isset($row[$key]) || is_array($row[$key])) {
                    continue;
                }
                $value = (string)$row[$key];
                if ($key === 'uid' || $key === 'cid' || $key === 'hid') {
                    $value = (string)(int)$value;
                    if ($key === 'uid' && !$DB->get_row("select uid from taixue_wangke_user where uid='{$value}' limit 1")) {
                        exit('{"code":-1,"msg":"代理不存在"}');
                    }
                }
                $update_pairs[] = "`$key` = '" . $DB->escape($value) . "'";
            }
            if (empty($update_pairs)) {
                exit('{"code":-1,"msg":"没有需要修改的内容"}');
            }

            // 将数组中的属性和值连接成一个字符串
            $update_string = implode(', ', $update_pairs);
            if (!db_try("update taixue_wangke_order set $update_string where oid='{$edit_oid}' ")) {
                exit('{"code":-1,"msg":"操作失败"}');
            }
            exit('{"code":1,"msg":"操作成功2"}');
        } else {
            exit('{"code":-2,"msg":"无权限"}');
        }
        break;
    case 'uporder': //进度刷新
        $oid = isset($_GET['oid']) ? (int)$_GET['oid'] : 0;
        $row = $DB->get_row("select * from taixue_wangke_order where oid='$oid'");
        // 非管理员只能刷新自己的订单
        if (!$row || ($userrow['uid'] != 1 && (int)$row['uid'] !== (int)$userrow['uid'])) {
            jsonReturn(-1, "订单不存在或无权限");
        }
        if ($row['dockstatus'] == '4' || $row['status'] == '已退款' || $row['status'] == '已取消') {
            jsonReturn(-1, "订单已退款或取消，无法同步进度");
        }
        if ($row['hid'] == 'ximeng') {
            exit('{"code":-2,"msg":"当前订单接口异常，请去查询补单","url":""}');
        } elseif ($row['dockstatus'] == '99') {
            //$result=pre_zy($oid);
            //exit(json_encode($result));
            jsonReturn(1, '实时进度无需更新');
        }
        $DB->query("update taixue_wangke_user set jd1=jd1+1 where uid='{$userrow['uid']}' ");
        $result = processCx($oid);

        // processCx 成功时返回上游订单列表（没有 code 键）；失败返回 code != 1：404 网络失败，-1 其他失败（货源停用带 disabled）
        if (!is_array($result)) {
            exit(json_encode(["code" => -1, "msg" => "同步失败"]));
        }
        if (isset($result["code"])) {
            if ($result["code"] === 404) {
                exit(json_encode(["code" => -1, "msg" => "上游通讯异常"]));
            }
            exit(json_encode(["code" => -1, "msg" => empty($result["msg"]) ? "同步失败，无匹配项" : $result["msg"], "data" => []]));
        }

        // 回写交给共用函数：只写当前订单，状态已结束/退款/取消的订单不回写，上游值已转义，空字段不写
        $sync = syncOrderProgress($row, $result);
        if ($sync["code"] == 1 || $sync["code"] == 2) {
            exit(json_encode(["code" => 1, "msg" => "同步成功", "data" => $result]));
        }
        exit(json_encode(["code" => -1, "msg" => $sync["code"] == 5 ? "同步失败，无匹配项" : $sync["msg"], "data" => $sync["code"] == 5 ? [] : $result]));
        break;
    case 'ms_order': //列表提交秒刷
        $oid = isset($_GET['oid']) ? (int)$_GET['oid'] : 0;
        $row = $DB->get_row("select ptname,uid from taixue_wangke_order where oid='{$oid}' ");
        if (!$row || ($userrow['uid'] != 1 && (int)$row['uid'] !== (int)$userrow['uid'])) {
            jsonReturn(-1, "订单不存在或无权限");
        }
        $msg = $row['ptname'] . "不支持提交秒刷";
        jsonReturn(-1, $msg);
        break;
    case 'qx_order': //取消订单
        $oid = isset($_GET['oid']) ? (int)$_GET['oid'] : 0;
        $row = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' ");
        if (!$row || ($row['uid'] != $userrow['uid'] && $userrow['uid'] != 1)) {
            jsonReturn(-1, "无权限");
        } else {
            // 已退款/已取消的订单不再改动；同时清掉 Runner 的领取标记，避免它的回调把订单改回去
            $DB->query("update taixue_wangke_order set `status`='已取消',`dockstatus`=4,`runner_claim_token`='',`runner_status`='' where oid='$oid' and `status` not in ('已退款','已取消') ");
            if ($DB->affected() != 1) {
                jsonReturn(-1, "订单已退款或已取消");
            }
            jsonReturn(1, "取消成功");
        }
        break;
        // 订单列表
    case 'orderlist':
        $cx = (isset($_POST['cx']) && is_array($_POST['cx'])) ? $_POST['cx'] : [];
        // 取查询条件：先去标签，再转义（只转义一次）
        $cxv = function ($k) use ($cx, $DB) {
            return (isset($cx[$k]) && !is_array($cx[$k])) ? $DB->escape(trim(strip_tags((string)$cx[$k]))) : '';
        };
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($cx['pagesize']) ? $cx['pagesize'] : 25, 25);
        $qq = $cxv('qq');
        $status_text = $cxv('status_text');
        $remarks = $cxv('remarks');
        $dock = $cxv('dock');
        $cid = $cxv('cid');
        $oid = $cxv('oid');
        $uid = $cxv('uid');
        $kcname = $cxv('kcname');
        $ptname = $cxv('ptname');
        $school = $cxv('school');
        $sql2 = $sql3 = $sql4 = $sql5 = $sql6 = $sql7 = $sql7b = $sql8 = $sql9 = '';
        if ($userrow['uid'] != '1') {
            $sql1 = "where uid='" . (int)$userrow['uid'] . "'";
        } else {
            $sql1 = "where 1=1";
        }
        if ($kcname != '') {
            //$sql2=" and kcname='{$kcname}'";
            $sql2 = " and kcname like '%" . $kcname . "%' ";
        }
        if ($cid != '') {
            $sql3 = " and cid='" . (int)$cid . "'";
        }
        if ($qq != '') {
            $sql4 = " and user='{$qq}'";
        }
        if ($oid != '') {
            $sql5 = " and oid='" . (int)$oid . "'";
        }
        if ($uid != '') {
            $sql6 = " and uid='" . (int)$uid . "'";
        }
        if ($status_text != '') {
            $sql7 = " and status like '%" . $status_text . "%' ";
        }
        if ($remarks != '') {
            $sql7b = " and remarks like '%" . $remarks . "%' ";
        }
        if ($dock != '') {
            $sql8 = " and dockstatus='{$dock}'";
        }
        if ($school != '') {
            $sql9 = " and school like '%" . $school . "%' ";
        }
        if ($ptname != '') {
            $ptnameB = '';
            $ptnameA = $DB->query("select cid from taixue_wangke_class where name like '%" . $ptname . "%'");
            while ($row = $DB->fetch($ptnameA)) {
                $ptnameB = (int)$row['cid'] . ',' . $ptnameB;
            }
            $ptnameB = rtrim($ptnameB, ',');
            if ($ptnameB === '') {
                $ptnameB = '0';
            }
            $sql3 = $sql3 . " and cid in ({$ptnameB})";
        }
        $sql = $sql1 . $sql2 . $sql3 . $sql4 . $sql5 . $sql6 . $sql7 . $sql7b . $sql8 . $sql9;
        $a = $DB->query("select * from taixue_wangke_order {$sql} order by oid desc limit $pageu,$pagesize ");
        $count1 = $DB->count("select count(*) from taixue_wangke_order {$sql} ");
        $data =  [];
        while ($row = $DB->fetch($a)) {
            if ($row['name'] == '' || $row['name'] == 'undefined') {
                $row['name'] = 'null';
            }
            $data[] = $row;
        }
        $last_page = ceil($count1 / $pagesize); //取最大页数
        $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page, "uid" => (int)$userrow['uid'], 'count' => $count1, "pagesize" => $pagesize);
        exit(json_encode($data));
        break;
        // 对接处理
    case 'duijie':
        is_admin();
        $oid = isset($_GET['oid']) ? (int)$_GET['oid'] : 0;
        $b = $DB->get_row("select * from taixue_wangke_order where oid='$oid' limit 1 ");
        if (!$b) {
            jsonReturn(-1, "订单不存在");
        }
        $d = $DB->get_row("select * from taixue_wangke_class where cid='{$b['cid']}' ");
        $result = addWk($oid);
        if (!is_array($result) || !isset($result['code'])) {
            $result = ["code" => -1, "msg" => "对接失败"];
        }

        // 已退款/已取消的订单不再改状态（dockstatus 4）
        if ($result['code'] == '1') {
            $duijieYid = $DB->escape(isset($result['id']) && is_scalar($result['id']) ? (string)$result['id'] : (isset($result['yid']) && is_scalar($result['yid']) ? (string)$result['yid'] : ''));
            $DB->query("update taixue_wangke_order set `hid`='{$b['hid']}',`status`='进行中',`dockstatus`=1,`yid`='{$duijieYid}',`remarks`='订单已录入服务器，等待进程自动开始' where oid='{$oid}' and dockstatus!='4' "); //对接成功  
        } elseif ($result['code'] == '-69') {
            $DB->query("update taixue_wangke_order set `status`='重复下单',`dockstatus`=3 where oid='{$oid}' and dockstatus!='4' ");
        } elseif ($result['code'] != 404 && empty($result['disabled'])) {
            // 网络失败(404)和货源停用不改订单状态，修好后可直接再次对接；其他失败标记为对接失败
            $DB->query("update taixue_wangke_order set `dockstatus`=2 where oid='{$oid}' and dockstatus!='4' ");
        }
        exit(json_encode($result, true));
        break;
        // 获取商品
    case 'getclass':
        $a = $DB->query("select * from taixue_wangke_class where status=1 order by sort asc");
        $cids = [];
        $data = [];
        while ($row = $DB->fetch($a)) {
            if ($row['docking'] == 'nana') {
                $miaoshua = 1;
            } else {
                $miaoshua = 0;
            }

            if ($row['yunsuan'] == "*") {
                $price = round($row['price'] * $userrow['addprice'], 20);
                $price1 = $price;
            } elseif ($row['yunsuan'] == "+") {
                $price = round($row['price'] + $userrow['addprice'], 20);
                $price1 = $price;
            } else {
                $price = round($row['price'] * $userrow['addprice'], 20);
                $price1 = $price;
            }
            //密价
            $mijia = $DB->get_row("select * from taixue_wangke_mijia where uid='{$userrow['uid']}' and cid='{$row['cid']}' ");
            if ($mijia) {
                if ($mijia['mode'] == 0) {
                    $price = round($price - $mijia['price'], 20);
                    if ($price <= 0) {
                        $price = 0;
                    }
                } elseif ($mijia['mode'] == 1) {
                    $price = round(($row['price'] - $mijia['price']) * $userrow['addprice'], 20);
                    if ($price <= 0) {
                        $price = 0;
                    }
                } elseif ($mijia['mode'] == 2) {
                    $price = $mijia['price'];
                    if ($price <= 0) {
                        $price = 0;
                    }
                }
                $row['name'] = "【密价】{$row['name']}";
            }
            if ($price >= $price1) { //密价价格大于原价，恢复原价
                $price = $price1;
            }

            $price = $price < 0.001 ? 0.001: sprintf("%.3f", $price);

            $cids[] = $row['cid'];
            $data[$row['cid']] = array(
                'sort' => $row['sort'],
                'cid' => $row['cid'],
                'fenlei' => $row['fenlei'],
                'name' => $row['name'],
                'noun' => $row['noun'],
                'getnoun' => $row['getnoun'],
                'nocheck' => $row['nocheck'],
                'changePass' => $row['changePass'],
                'price' => $price,
                'content' => $row['content'],
                'status' => $row['status'],
                'order' => 0,
                'miaoshua' => $miaoshua
            );
        }
        if (!empty($cids)) {
            $cidStr = implode("','", $cids);
            $order = $DB->query("SELECT cid, COUNT(*) as order_count FROM taixue_wangke_order WHERE cid IN ('{$cidStr}') GROUP BY cid");

            // 将查询结果分配到对应的 cid 上
            while ($orderRow = $DB->fetch($order)) {
                $data[$orderRow['cid']]['order'] = $orderRow['order_count'];
            }
        }
        $data = array_values($data);
        usort($data, function ($a, $b) {
            return $a['sort'] - $b['sort'];
        });
        $data = array('code' => 1, 'data' => $data);
        exit(json_encode($data));

        break;
        // 获取商品分类
    case 'getclassfl':
        $fenlei = isset($_POST['id']) ? trim(strip_tags(daddslashes($_POST['id']))) : '';
        if ($fenlei == "") {
            $a = $DB->query("select * from taixue_wangke_class where status=1 order by sort desc");
        } else {
            $a = $DB->query("select * from taixue_wangke_class where status=1 and fenlei='$fenlei' order by sort desc");
        }

        $cids = [];
        $data = [];

        while ($row = $DB->fetch($a)) {
            if ($row['docking'] == 'nana') {
                $miaoshua = 1;
            } else {
                $miaoshua = 0;
            }

            if ($row['yunsuan'] == "*") {
                $price = round($row['price'] * $userrow['addprice'], 20);
                $price1 = $price;
            } elseif ($row['yunsuan'] == "+") {
                $price = round($row['price'] + $userrow['addprice'], 20);
                $price1 = $price;
            } else {
                $price = round($row['price'] * $userrow['addprice'], 20);
                $price1 = $price;
            }
            //密价
            $mijia = $DB->get_row("select * from taixue_wangke_mijia where uid='{$userrow['uid']}' and cid='{$row['cid']}' ");
            if ($mijia) {
                if ($mijia['mode'] == 0) {
                    $price = round($price - $mijia['price'], 20);
                    if ($price <= 0) {
                        $price = 0;
                    }
                } elseif ($mijia['mode'] == 1) {
                    $price = round(($row['price'] - $mijia['price']) * $userrow['addprice'], 20);
                    if ($price <= 0) {
                        $price = 0;
                    }
                } elseif ($mijia['mode'] == 2) {
                    $price = $mijia['price'];
                    if ($price <= 0) {
                        $price = 0;
                    }
                }
                $row['name'] = "【密价】{$row['name']}";
            }
            if ($price >= $price1) { //密价价格大于原价，恢复原价
                $price = $price1;
            }

            //全站一个价
            if (isset($row['suo']) && $row['suo'] != 0) {
                $price = $row['suo'];
            }

            $price = $price < 0.001 ? 0.001: sprintf("%.3f", $price);

            $cids[] = $row['cid'];
            $data[$row['cid']] = array(
                'sort' => $row['sort'],
                'cid' => $row['cid'],
                'fenlei' => $row['fenlei'],
                'name' => $row['name'],
                'noun' => $row['noun'],
                'getnoun' => $row['getnoun'],
                'nocheck' => $row['nocheck'],
                'changePass' => $row['changePass'],
                'price' => $price,
                'content' => $row['content'],
                'status' => $row['status'],
                'order' => 0,
                'miaoshua' => $miaoshua
            );
        }
        // foreach ($data as $key => $row) {
        //     $sort[$key]  = $row['sort'];
        //     $cid[$key] = $row['cid'];
        //     $name[$key] = $row['name'];
        //     $noun[$key] = $row['noun'];
        //     $getnoun[$key] = $row['getnoun'];
        //     $price[$key] = $row['price'];
        //     $info[$key] = $row['info'];
        //     $content[$key] = $row['content'];
        //     $status[$key] = $row['status'];
        //     $miaoshua[$key] = $row['miaoshua'];
        // }
        if (!empty($cids)) {
            $cidStr = implode("','", $cids);
            $order = $DB->query("SELECT cid, COUNT(*) as order_count FROM taixue_wangke_order WHERE cid IN ('{$cidStr}')  GROUP BY cid");

            // 将查询结果分配到对应的 cid 上
            while ($orderRow = $DB->fetch($order)) {
                $data[$orderRow['cid']]['order'] = $orderRow['order_count'];
            }
        }
        $data = array_values($data);
        usort($data, function ($a, $b) {
            return $a['sort'] - $b['sort'];
        });
        $data = array('code' => 1, 'data' => $data);
        exit(json_encode($data));

        break;
        // 商品删除
    case 'class_del':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if ($userrow['uid'] == 1) {
            for ($i = 0; $i < count($sex); $i++) {
                $cid = $sex[$i];
                $DB->query("delete from taixue_wangke_class where cid='{$cid}'");
            }
            exit('{"code":1,"msg":"选择的订单已批量删除！"}');
        } else {
            exit('{"code":-1,"msg":"别乱搞，单子丢了钱你赔吗？"}');
        }
        break;
        // 商品列表
    case 'classlist':
        is_admin();
        if (!ensure_class_table()) {
            jsonReturn(-1, "商品表初始化失败");
        }
        if (!ensure_fenlei_table()) {
            jsonReturn(-1, "分类表初始化失败");
        }
        $cx = (isset($_POST['cx']) && is_array($_POST['cx'])) ? $_POST['cx'] : [];
        $classname = (isset($_POST['classname']) && !is_array($_POST['classname'])) ? $DB->escape((string)$_POST['classname']) : '';
        $fenlei = (isset($_POST['fenlei']) && !is_array($_POST['fenlei'])) ? $DB->escape((string)$_POST['fenlei']) : '';
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($cx['pagesize']) ? $cx['pagesize'] : 15, 15);


        $sql0 = 'where 1=1 ';
        if ($classname) {
            $sql0 = $sql0 . " and  name like '%" . $classname . "%'  ";
        }
        if ($fenlei) {
            $sql0 = $sql0 . " and  fenlei='{$fenlei}'  ";
        }

        $count1 = $DB->count("select count(*) from taixue_wangke_class {$sql0} ");
        $last_page = ceil($count1 / $pagesize); //取最大页数

        if ($userrow['uid'] == '1') {
            $a = $DB->query("select * from taixue_wangke_class {$sql0} order by sort asc limit $pageu,$pagesize ");
            $data = [];
            while ($row = $DB->fetch($a)) {
                $c = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$row['queryplat']}'");
                $d = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$row['docking']}'");
                $row['cx_name'] = $c['name'];
                $row['add_name'] = $d['name'];
                if ($row['queryplat'] == '0') {
                    $row['cx_name'] = '自营';
                }
                if ($row['docking'] == '0') {
                    $row['add_name'] = '自营';
                }


                $data[] = $row;
            }
            foreach ($data as $key => $rows) {
                $sort[$key]  = $rows['sort'];
                $cid[$key] = $rows['cid'];
                $name[$key] = $rows['name'];
                $getnoun[$key] = $rows['getnoun'];
                $noun[$key] = $rows['noun'];
                $price[$key] = $rows['price'];
                $queryplat[$key] = $rows['queryplat'];
                $yunsuan[$key] = $rows['yunsuan'];
                $content[$key] = $rows['content'];
                $addtime[$key] = $rows['addtime'];
                $status[$key] = $rows['status'];
                $cx_names[$key] = $rows['cx_names'];
                $add_name[$key] = $rows['add_name'];
            }

            $count1 = $DB->count("select count(*) from taixue_wangke_class {$sql0} ");

            $max_sort_cid = $DB->get_row("select cid from taixue_wangke_class order by sort desc ")["cid"];
            $min_sort_cid = $DB->get_row("select cid from taixue_wangke_class order by sort  ASC ")["cid"];

            $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page, "count" => $count1, "pagesize" => $pagesize, 'max_sort_cid' => $max_sort_cid, 'min_sort_cid' => $min_sort_cid);
            exit(json_encode($data));
        } else {
            exit('{"code":-2,"msg":"你在干啥"}');
        }
        break;
        // 更新商品
    case 'upclass':
        is_admin();
        if (!ensure_class_table()) {
            jsonReturn(-1, "商品表初始化失败");
        }
        if (!ensure_fenlei_table()) {
            jsonReturn(-1, "分类表初始化失败");
        }
        // 先解析再转义：转义要作用在 parse_str 解码之后的值上
        parse_str(isset($_POST['data']) ? (string)$_POST['data'] : '', $row); //将字符串解析成多个变量
        if ($userrow['uid'] == 1) {
            // 只接收白名单内的列，且只写请求里出现的列；运算方式只接受 * 和 +
            $classCols = ['name', 'getnoun', 'noun', 'nocheck', 'changePass', 'price', 'queryplat', 'docking', 'yunsuan', 'content', 'status', 'fenlei', 'runner_platform'];
            $classVals = [];
            foreach ($classCols as $col) {
                if (!isset($row[$col]) || is_array($row[$col])) {
                    continue;
                }
                $v = (string)$row[$col];
                if ($col === 'runner_platform') {
                    $v = trim($v);
                } elseif ($col === 'yunsuan') {
                    if ($v !== '*' && $v !== '+') {
                        continue;
                    }
                } elseif ($col === 'nocheck' || $col === 'changePass' || $col === 'status') {
                    $v = (string)(int)$v;
                }
                $classVals[$col] = $DB->escape($v);
            }
            $rowAction = isset($row['action']) ? $row['action'] : '';
            if ($rowAction == 'add') {
                $max_sort = $DB->get_row("SELECT MAX(sort) as max_sort from taixue_wangke_class")["max_sort"];
                $next_sort = intval($max_sort) + 1;
                if (!isset($classVals['yunsuan'])) {
                    $classVals['yunsuan'] = '*';
                }
                $classVals['sort'] = (string)$next_sort;
                $classVals['addtime'] = $date;
                $colSql = '`' . implode('`,`', array_keys($classVals)) . '`';
                $valSql = "'" . implode("','", array_values($classVals)) . "'";
                $ok = db_try("insert into taixue_wangke_class ({$colSql}) values ({$valSql})");
                if ($ok) {
                    exit('{"code":1,"msg":"操作成功1"}');
                }
                exit(json_encode(["code" => -1, "msg" => "商品添加失败"]));
            } else {
                $editCid = isset($row['cid']) ? (int)$row['cid'] : 0;
                if ($editCid < 1) {
                    exit(json_encode(["code" => -1, "msg" => "商品ID错误"]));
                }
                $setSql = [];
                foreach ($classVals as $col => $v) {
                    $setSql[] = "`{$col}`='{$v}'";
                }
                if (empty($setSql)) {
                    exit(json_encode(["code" => -1, "msg" => "没有需要更新的内容"]));
                }
                $ok = db_try("update `taixue_wangke_class` set " . implode(',', $setSql) . " where cid='{$editCid}' ");
                if ($ok) {
                    exit('{"code":1,"msg":"操作成功2"}');
                }
                exit(json_encode(["code" => -1, "msg" => "商品更新失败"]));
            }
        } else {
            exit('{"code":-2,"msg":"无权限"}');
        }
        break;
    case "upclass_pl":
        is_admin();
        
        $plv = function ($k) {
            return isset($_POST[$k]) && !is_array($_POST[$k]) ? trim(strip_tags((string)$_POST[$k])) : '';
        };
        $fenlei = $DB->escape($plv('fenlei'));
        $status = $plv('status');
        $price = $plv('price');
        $yunsuan = $plv('yunsuan');
        $nocheck = $plv('nocheck');
        $changePass = $plv('changePass');
        // 数值字段只接受数字；运算方式只接受 * 和 +
        if ($status !== '') {
            $status = (string)(int)$status;
        }
        if ($price !== '') {
            if (!is_numeric($price)) {
                jsonReturn(-1, "价格必须是数字");
            }
            $price = (string)(float)$price;
        }
        if ($yunsuan !== '' && $yunsuan !== '*' && $yunsuan !== '+') {
            jsonReturn(-1, "运算方式只能是 * 或 +");
        }
        if ($nocheck !== '') {
            $nocheck = (string)(int)$nocheck;
        }
        if ($changePass !== '') {
            $changePass = (string)(int)$changePass;
        }

        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if(count($sex) == 0){
            jsonReturn("-1","请传入商品id");
        }
        
        $sucess_num = 0;
        foreach ($sex as $key => $row) {
            
            if($fenlei !== ''){
                $ok = $DB->query("update taixue_wangke_class set fenlei='{$fenlei}' where cid={$row}");
            }
            
            if($status !== ''){
                $ok = $DB->query("update taixue_wangke_class set status={$status} where cid={$row}");
            }
            
            if($price !== ''){
                $ok = $DB->query("update taixue_wangke_class set price='{$price}' where cid={$row}");
            }
            
            if($yunsuan !== ''){
                $ok = $DB->query("update taixue_wangke_class set yunsuan='{$yunsuan}' where cid={$row}");
            }
            
            if($nocheck !== ''){
                $ok = $DB->query("update taixue_wangke_class set nocheck='{$nocheck}' where cid={$row}");
            }
            
            if($changePass !== ''){
                $ok = $DB->query("update taixue_wangke_class set changePass='{$changePass}' where cid={$row}");
            }
            
            if(!empty($ok)){
                $sucess_num = $sucess_num + 1;
            }
            
        }
        exit(json_encode( ["code"=>1,"msg"=>"成功修改".$sucess_num."个条商品"] ));
        break;
        // 商品排序
    case  'class_sort':
        is_admin();
        $type = empty($_POST['type']) ? 'down' : (string)$_POST['type'];
        $cid = isset($_POST['cid']) ? (int)$_POST['cid'] : 0;
        if (empty($cid)) {
            jsonReturn(-1, "未选择商品");
        }
        $now_class = $DB->get_row("select sort,cid from taixue_wangke_class where cid=$cid");
        if (empty($now_class)) {
            jsonReturn(-1, "商品不存在");
        }

        $count = $DB->count("select count(*) from taixue_wangke_class where sort='{$now_class['sort']}' ");
        $min_sort = $DB->get_row("select cid,sort from taixue_wangke_class order by sort  ASC ")["sort"];
        // 如果排序有重复的
        if ($count > 1 || $min_sort < 1) {
            $allClass = $DB->query("select cid from taixue_wangke_class order by sort asc");
            $allClass_data = [];
            while ($row = $DB->fetch($allClass)) {
                $allClass_data[] = $row;
            }
            foreach ($allClass_data as $key => $value) {
                $sort2 = $key + 1;
                $DB->query("update taixue_wangke_class set sort=$sort2 where cid='{$value['cid']}' ");
            }
        }

        $now_class = $DB->get_row("select sort,cid from taixue_wangke_class where cid=$cid");

        // 开始上下移动
        if ($type ===  'top') {
            $min_sort = $DB->get_row("select cid,sort from taixue_wangke_class order by sort  ASC ")["sort"];
            $min_sort = $min_sort - 1;
            $DB->query("update taixue_wangke_class set sort=$min_sort where cid=$cid");
        } elseif ($type ===  'bottom') {
            $max_sort = $DB->get_row("select cid,sort from taixue_wangke_class order by sort desc ")["sort"];
            $max_sort = $max_sort + 1;
            $DB->query("update taixue_wangke_class set sort=$max_sort where cid=$cid");
        } elseif ($type ===  'up') {
            $up_class = $DB->get_row("select sort,cid from taixue_wangke_class where sort=(select max(sort) from taixue_wangke_class where sort < '{$now_class['sort']}') ");
            if (empty($up_class)) {
                jsonReturn(-1, "不能再往上移了");
            }
            $new_sort = $up_class['sort'];
            $DB->query("update taixue_wangke_class set sort=$new_sort where cid=$cid");
            $DB->query("update taixue_wangke_class set sort='{$now_class['sort']}' where cid='{$up_class['cid']}'");
        } else {
            $down_class = $DB->get_row("select sort,cid from taixue_wangke_class where sort=(select min(sort) from taixue_wangke_class where sort > '{$now_class['sort']}') ");
            if (empty($down_class)) {
                jsonReturn(-1, "不能再往下移了");
            }
            $new_sort = $down_class['sort'];
            $DB->query("update taixue_wangke_class set sort=$new_sort where cid=$cid");
            $DB->query("update taixue_wangke_class set sort='{$now_class['sort']}' where cid='{$down_class['cid']}'");
        }

        exit(json_encode(["code" => 1, "msg" => "成功"]));
        break;
        // 删除货源
    case 'huoyuan_del':
        is_admin();

        $hid = (isset($_POST['hid']) && is_array($_POST['hid'])) ? array_map('intval', array_values($_POST['hid'])) : [];

        $a = false;
        foreach ($hid as $row) {
            $a = $DB->query("delete from taixue_wangke_huoyuan where hid='$row' ");
        }

        if ($a) {
            jsonReturn(1, "删除成功");
        } else {
            jsonReturn(-1, "删除失败");
        }
        break;
        // 货源列表
    case 'getHMoney':
        is_admin();
        $hid = isset($_POST['hid']) ? (int)$_POST['hid'] : 0;
        if ($hid < 1) {
            jsonReturn(-1, "未传入货源ID");
        }

        $now_huoyuan = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$hid}' limit 1");
        if (empty($now_huoyuan)) {
            jsonReturn(-1, "货源不存在");
        }

        $token = $now_huoyuan["token"];
        $cookie = $now_huoyuan['cookie'];

        $data = [
            "uid" => $now_huoyuan["user"],
            "key" => $now_huoyuan["pass"],
            "token" => $now_huoyuan["token"],
        ];
        $header = jk_headers($now_huoyuan);
        // 原生货源直接查 /api/v1/open/balance，老货源才走 29 兼容 api.php?act=getmoney
        $moneyInfo = huoyuan_money($now_huoyuan, $cookie, $header, $data);
        if (!$moneyInfo['ok']) {
            jsonReturn(-1, $moneyInfo['msg'] !== '' ? $moneyInfo['msg'] : "获取余额失败");
        }
        exit(json_encode(["code" => 1, "money" => sprintf("%.4f", $moneyInfo['money'])]));


        break;
    case 'huoyuanlist':
        is_admin();
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, 50, 50);
        $count1 = $DB->count("select count(*) from taixue_wangke_huoyuan");
        $last_page = ceil($count1 / $pagesize); //取最大页数
        if ($userrow['uid'] == '1') {
            $a = $DB->query("select * from taixue_wangke_huoyuan limit $pageu,$pagesize ");
            $data = [];
            while ($row = $DB->fetch($a)) {
                $data[] = $row;
            }
            foreach ($data as $key => $value) {
                $order_num = $DB->count("select count(hid) from taixue_wangke_order where hid='{$value['hid']}' ");
                $data[$key]["order_num"] = $order_num;
            }
            $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page);
            exit(json_encode($data));
        } else {
            exit('{"code":-2,"msg":"你在干啥"}');
        }
        break;
        // 更新货源
    case 'uphuoyuan':
        is_admin();
        // 先解析再转义：转义要作用在 parse_str 解码之后的值上
        parse_str(isset($_POST['data']) ? (string)$_POST['data'] : '', $row); //将字符串解析成多个变量

        if ($userrow['uid'] == 1) {
            // 货源表单提交的所有字段（白名单）；只写请求里出现的列
            $hyCols = [
                'pt', 'name', 'url', 'user', 'pass', 'token', 'ip', 'cookie', 'smtp_money', 'post',
                'ckjk', 'ck_post', 'ckcs', 'ck_okcode', 'ck_datakey', 'ck_kcnamekey', 'ck_kcidkey',
                'xdjk', 'xd_post', 'xdcs', 'xd_okcode', 'xd_yidkey',
                'jdjk', 'jd_post', 'jdcs', 'jd_okcode', 'jd_datakey', 'jd_datakey_kcname', 'jd_datakey_status',
                'jd_datakey_process', 'jd_datakey_remarks', 'jd_datakey_kcks', 'jd_datakey_kcjs', 'jd_datakey_ksks', 'jd_datakey_ksjs',
                'bsjk', 'bs_post', 'bscs', 'bs_okcode',
                'changePass_type', 'changePass_jk', 'changePass_cs'
            ];
            // 这些列为空时保持默认/原值（对接解析依赖它们，空值没有意义）
            $hyKeepWhenEmpty = [
                'post', 'ck_post', 'xd_post', 'jd_post', 'bs_post', 'changePass_type', 'smtp_money',
                'ck_okcode', 'ck_datakey', 'ck_kcnamekey', 'ck_kcidkey', 'xd_okcode', 'xd_yidkey',
                'jd_okcode', 'jd_datakey', 'jd_datakey_kcname', 'jd_datakey_status', 'jd_datakey_process',
                'jd_datakey_remarks', 'jd_datakey_kcks', 'jd_datakey_kcjs', 'jd_datakey_ksks', 'jd_datakey_ksjs', 'bs_okcode'
            ];
            $hyVals = [];
            foreach ($hyCols as $col) {
                if (!isset($row[$col]) || is_array($row[$col])) {
                    continue;
                }
                $v = (string)$row[$col];
                if ($v === '' && in_array($col, $hyKeepWhenEmpty, true)) {
                    continue;
                }
                if ($col === 'smtp_money') {
                    if (!is_numeric($v)) {
                        continue;
                    }
                    $v = (string)(int)$v;
                }
                $hyVals[$col] = $DB->escape($v);
            }
            $hyAction = isset($row['action']) ? $row['action'] : '';
            if ($hyAction == 'add') {
                $hyVals['addtime'] = $date;
                $colSql = '`' . implode('`,`', array_keys($hyVals)) . '`';
                $valSql = "'" . implode("','", array_values($hyVals)) . "'";
                if (db_try("insert into taixue_wangke_huoyuan ({$colSql}) values ({$valSql})")) {
                    exit('{"code":1,"msg":"操作成功1"}');
                }
                exit('{"code":-1,"msg":"货源添加失败"}');
            } else {
                $hyHid = isset($row['hid']) ? (int)$row['hid'] : 0;
                if ($hyHid < 1) {
                    exit('{"code":-1,"msg":"货源ID错误"}');
                }
                $hyVals['endtime'] = $date;
                $setSql = [];
                foreach ($hyVals as $col => $v) {
                    $setSql[] = "`{$col}`='{$v}'";
                }
                if (db_try("update `taixue_wangke_huoyuan` set " . implode(',', $setSql) . " where hid='{$hyHid}' ")) {
                    exit('{"code":1,"msg":"操作成功2"}');
                }
                exit('{"code":-1,"msg":"货源保存失败"}');
            }
        } else {
            exit('{"code":-2,"msg":"无权限"}');
        }
        break;
        // 退款
    case 'tk':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if ($userrow['uid'] == 1) {
            $tkNum = 0;
            for ($i = 0; $i < count($sex); $i++) {
                $oid = $sex[$i];
                $order = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' ");
                if (!$order) {
                    continue;
                }
                $user = $DB->get_row("select * from taixue_wangke_user where uid='{$order['uid']}' ");
                if (!$user) {
                    continue;
                }
                // 先改订单状态：只有「尚未退款」的订单才会被抢到（affected=1），抢到才加款，重复点击/重复提交不会重复退款；
                // 同时清掉 Runner 的领取标记，避免它的回调把订单改回去
                $DB->query("update taixue_wangke_order set status='已退款',dockstatus='4',runner_claim_token='',runner_status='' where oid='{$oid}' and status!='已退款'");
                if ($DB->affected() != 1) {
                    continue;
                }
                $refund = sprintf('%.3F', round((float)$order['fees'], 3));
                $DB->query("update taixue_wangke_user set money=money+{$refund} where uid='{$user['uid']}'");
                $tkNum++;
                wlog($user['uid'], "订单退款", daddslashes("订单ID：{$order['oid']} 订单信息：{$order['user']} {$order['pass']} {$order['kcname']}被管理员退款"), "+{$refund}");
            }
            exit('{"code":1,"msg":"选择的订单已批量退款！可在日志中查看！"}');
        } else {
            exit('{"code":-1,"msg":"无权限"}');
        }
        break;
        // 删除订单
    case 'sc':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if ($userrow['uid'] == 1) {
            for ($i = 0; $i < count($sex); $i++) {
                $oid = $sex[$i];
                $order = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' ");
                $user = $DB->get_row("select * from taixue_wangke_user where uid='{$order['uid']}' ");
                $DB->query("delete from taixue_wangke_order where oid='{$oid}'");
                //wlog($user['uid'], "删除订单信息", "订单ID：{$order['oid']} 订单信息：{$order['user']} {$order['pass']} {$order['kcname']}被管理员删除", "+0");
            }
            exit('{"code":1,"msg":"选择的订单已批量删除！"}');
        } else {
            exit('{"code":-1,"msg":"别乱搞，单子丢了钱你赔吗？"}');
        }
        break;
        // 订单所属代理转单 
    case 'xgdl':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        $setuid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        if ($setuid < 1 || !$DB->get_row("select uid from taixue_wangke_user where uid='{$setuid}' limit 1")) {
            exit('{"code":-1,"msg":"代理不存在"}');
        }

        if ($userrow['uid'] == 1) {
            for ($i = 0; $i < count($sex); $i++) {
                $oid = $sex[$i];
                $order = $DB->query("update taixue_wangke_order set uid='{$setuid}' where oid='{$oid}' ");
            }
            exit('{"code":1,"msg":"选择的订单已批量修改！"}');
        } else {
            exit('{"code":-1,"msg":"别乱搞，单子丢了钱你赔吗？"}');
        }
        break;
        // 转单用的代理列表（订单列表的「修改关联代理」下拉用：uid、昵称、是否启用）
    case 'dl_idname':
        is_admin();
        $dlIdnameRs = $DB->query("select uid,name,active from taixue_wangke_user order by uid asc");
        $dlIdnameData = [];
        while ($dlIdnameRow = $DB->fetch($dlIdnameRs)) {
            $dlIdnameData[] = [
                "uid" => $dlIdnameRow['uid'],
                "name" => $dlIdnameRow['name'],
                "active" => $dlIdnameRow['active'],
            ];
        }
        exit(json_encode(["code" => 1, "data" => $dlIdnameData]));
        break;
        // 修改订单在上游的密码
    case "changePass":
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        // 新密码原样发给上游（模板里的 $setpass），写本地库时再单独转义
        $setpass = isset($_POST['pass']) ? (string)$_POST['pass'] : '';
        if ($setpass === '') {
            jsonReturn(-1, "新密码不能为空");
        }
        $returnData = ["code" => 1, "msg" => "修改成功"];
        for ($i = 0; $i < count($sex); $i++) {
            $oid = $sex[$i];

            $order = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' limit 1");
            // 非管理员只能改自己订单的密码
            if (!$order || ($userrow['uid'] != 1 && (int)$order['uid'] !== (int)$userrow['uid'])) {
                jsonReturn(-1, "订单不存在或无权限");
            }

            $class = $DB->get_row("select * from taixue_wangke_class where cid='{$order['cid']}' limit 1");
            if (empty($class["changePass"])) {
                jsonReturn(-1, "当前订单所在商品不支持改密");
            }

            $b = $order;
            $hid = $b["hid"];
            $yid = $b["yid"];
            $user = $b["user"];
            $cid = $b["cid"];
            $school = $b["school"];
            $user = $b["user"];
            $pass = $b["pass"];
            $kcid = $b["kcid"];
            $kcname = $b["kcname"];
            $noun = $b["noun"];
            $miaoshua = $b["miaoshua"];

            $order_hid = $order["hid"];
            $huoyuan = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$order_hid}' limit 1");
            $a = $huoyuan;
            $type = $a["pt"];
            $cookie = $a["cookie"];
            $token = $a["token"];
            $ip = $a["ip"];

            $changePass_jk = $a["changePass_jk"];
            $changePass_cs = $a["changePass_cs"];
            $POSTYPE = $a["changePass_type"];

            $data = [];
            eval("\$data = [$changePass_cs];");
            $header = [
                'Content-type:application/x-www-form-urlencoded',
                "token: " . $token,
                "cookie:" . $cookie,
                "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/101.0.4951.54 Safari/537.36 Edg/101.0.1210.39 toc"
            ];

            $ace_rl = $a["url"];
            $ace_url = jk_url($ace_rl, $changePass_jk);

            preg_match_all('/\$(\w+)(?:\[(\d+)\])?/', $ace_url, $matches, PREG_SET_ORDER);
            // 对每个匹配的变量进行替换
            foreach ($matches as $match) {
                $var_name = $match[1];
                $index = isset($match[2]) ? $match[2] : null;

                // 获取变量的值
                if (isset(${$var_name})) {
                    $value = ${$var_name};

                    // 如果存在索引，则尝试获取数组中的元素
                    if ($index !== null && is_array($value) && isset($value[$index])) {
                        $value = $value[$index];
                    }
                } else {
                    // 如果预定义变量不存在，则使用空字符串
                    $value = "";
                }

                // 替换字符串中的变量
                $ace_url = str_replace("\${$var_name}" . ($index !== null ? "[$index]" : ""), $value, $ace_url);
            }
            $result = get_url($ace_url, $POSTYPE == '1' ? $data : false, $cookie, $header);

            $result = is_array($result) ? $result : json_decode($result, true);
            if (empty($result)) {
                jsonReturn(404, '对接接口错误');
            }

            if ($result["code"] == '1') {
                // 既有口径：code 1 成功
            } else if ($result["code"] == 200) {
                $result["code"] = 1;
            } else if ($result["code"] == '0' && isset($result["data"]) && is_array($result["data"])) {
                // 原生接口：code 0 且带 data 才是成功（29兼容的 code 0 是“uid/key 为空”的失败，不能当成功）
                $result["code"] = 1;
            } else {
                $upMsg = api_result_msg($result);
                $returnData["code"] = $result["code"];
                $returnData["msg"] = $upMsg !== '' ? $upMsg : "上游未返回";
            }
            // 上游改密成功后同步本地订单的密码，之后的补刷/同步用新密码
            if ($result["code"] == '1') {
                $DB->query("update taixue_wangke_order set pass='" . $DB->escape($setpass) . "' where oid='{$oid}' ");
            }
        }
        exit(json_encode(["code" => $returnData["code"], "msg" => $returnData["msg"]]));
        break;
    case 'kbs':
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if ($userrow['uid'] != '') {
            for ($i = 0; $i < count($sex); $i++) {
                $oid = $sex[$i];
                $order = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' ");
                // 非管理员只能重新上号自己的订单；已退款/已取消的订单不再改动
                if (!$order || ($userrow['uid'] != 1 && (int)$order['uid'] !== (int)$userrow['uid'])) {
                    continue;
                }
                if ($order['dockstatus'] == '4' || $order['status'] == '已退款' || $order['status'] == '已取消') {
                    continue;
                }
                $user = $DB->get_row("select * from taixue_wangke_user where uid='{$order['uid']}' ");
                //$DB->query("update taixue_wangke_user set money=money+'{$order['fees']}' where uid='{$user['uid']}'");
                if ($order['hid'] == 11 || $order['hid'] == 12) {
                    $DB->query("update taixue_wangke_order set dockstatus='0',status='待重刷',`process`='',`remarks`='',`bsnum`=bsnum+1 where oid='{$oid}' ");
                } else {
                    $DB->query("update taixue_wangke_order set status='待处理',`process`='',`remarks`='',`bsnum`=bsnum+1 where oid='{$oid}'");
                }
                //wlog($user['uid'], "删除订单信息", "订单ID：{$order['oid']} 订单信息：{$order['user']} {$order['pass']} {$order['kcname']}被管理员删除", "+0");
            }
            exit('{"code":1,"msg":"选择的订单已批量重新上号！"}');
        } else {
            exit('{"code":-1,"msg":"无权限"}');
        }
        break;
    case 'runner_reset':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if (empty($sex)) {
            jsonReturn(-1, "请先选择订单");
        }

        $i = 0;
        foreach ($sex as $oid) {
            $oid = (int)$oid;
            if ($oid < 1) {
                continue;
            }
            $order = $DB->get_row("select oid,runner_platform,cid from taixue_wangke_order where oid='{$oid}' limit 1");
            if (empty($order)) {
                continue;
            }
            $runner_platform = trim($order['runner_platform']);
            if ($runner_platform === '') {
                $runner_platform = 'chaoxing';
            }
            $ok = $DB->query("update taixue_wangke_order set runner_platform='{$runner_platform}',runner_status='queued',runner_claimed_at='',runner_worker_id='',runner_claim_token='',runner_heartbeat_at='',runner_next_run_at='',runner_finished_at='',runner_attempts=0,runner_error='',status='待处理',dockstatus='99',process='0%',remarks='等待Runner领取',uptime='{$date}' where oid='{$oid}'");
            if ($ok) {
                $i++;
            }
        }

        wlog($userrow['uid'], "重置Runner状态", "批量重置Runner状态，共{$i}条", 0);
        jsonReturn(1, "已重置Runner状态，共{$i}条，等待Runner重新领取");
        break;
        // 删除代理
    case 'deluser':
        is_admin();
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        if ($userrow['uid'] == 1) {
            for ($i = 0; $i < count($sex); $i++) {
                $uid = $sex[$i];
                // 管理员账号不能被删除
                if ($uid < 2) {
                    continue;
                }
                $DB->query("delete from taixue_wangke_user where uid='{$uid}'");
                //wlog($user['uid'], "删除订单信息", "订单ID：{$order['oid']} 订单信息：{$order['user']} {$order['pass']} {$order['kcname']}被管理员删除", "+0");
            }
            exit('{"code":1,"msg":"选择的代理已批量删除！"}');
        } else {
            exit('{"code":-1,"msg":"别乱搞，代理丢了钱你赔吗？"}');
        }
        break;
        // 添加代理
    case 'adduser':
        if ($conf['user_htkh'] == '0') {
            jsonReturn(-1, "暂停开户，具体开放时间等通知");
        }
        // 先解析再转义：转义要作用在 parse_str 解码之后的值上
        parse_str(isset($_POST['data']) ? (string)$_POST['data'] : '', $row); //将字符串解析成多个变量
        $type = isset($_POST['type']) ? daddslashes($_POST['type']) : '';
        foreach (['name', 'user', 'addprice'] as $adduserKey) {
            $row[$adduserKey] = (isset($row[$adduserKey]) && !is_array($row[$adduserKey])) ? trim((string)$row[$adduserKey]) : '';
        }
        $row['name'] = trim(strip_tags($row['name']));
        $row['pass'] = $conf['user_pass'];
        if ($row['name'] == '' || $row['user'] == '' || $row['pass'] == '' || $row['addprice'] == '') {
            exit('{"code":-2,"msg":"所有项目不能为空"}');
        }
        if (!preg_match('/^[1-9][0-9]{4,10}$/', $row['user'])) exit('{"code":-1,"msg":"账号必须为QQ号"}');
        if (!is_numeric($row['addprice'])) exit('{"code":-1,"msg":"费率不合法"}');
        $row['addprice'] = (string)round((float)$row['addprice'], 2);
        // 转成 SQL 用的转义值（只转义一次）
        $row['user'] = $DB->escape($row['user']);
        $row['name'] = $DB->escape($row['name']);
        $row['pass'] = $DB->escape($row['pass']);
        if ($DB->get_row("select * from taixue_wangke_user where user='{$row['user']}' ")) {
            exit('{"code":-1,"msg":"该账号已存在"}');
        }
        if ($DB->get_row("select * from taixue_wangke_user where name='{$row['name']}' ")) {
            exit('{"code":-1,"msg":"该昵称已存在"}');
        }

        if ((float)$row['addprice'] < (float)$userrow['addprice']) {
            exit('{"code":-1,"msg":"费率不能比自己低哦"}');
        }

        // 		if($row['addprice']*100 % 5 !=0){
        //     		jsonReturn(-1,"请输入单价为0.05的倍数");
        // 	    }
        if ($row['addprice'] < 0.2 ) {
            jsonReturn(-1, "费率不合法！");
        }

        // 			if($row['addprice']>=0.2 && $row['addprice']<0.3){
        // 	            $cz=2000;		    
        // 			}elseif($row['addprice']>=0.3 && $row['addprice']<0.4){	
        // 				$cz=1000;	   
        // 			}elseif($row['addprice']>=0.4 && $row['addprice']<0.5){	
        // 				$cz=300;	   
        // 			}elseif($row['addprice']>=0.5 && $row['addprice']<0.6){	
        // 				$cz=100;   
        // 			}else{
        // 				$cz=0;		
        // 			}	
        $cz = 0;
        $h = $DB->get_row("select * from taixue_wangke_dengji where rate='{$row['addprice']}' and addkf = '1' ");
        // while ($row1 = $DB->fetch($h)) {
        //     if ($row['addprice'] == $row1['rate']) {
        //         if ($row1['addkf'] == 1) {
        //             $cz = $row1['money'];
        //         }
        //     }
        // }
        $cz = isset($h['money']) ? (float)$h['money'] : 0;
        $ktmoney = (float)$conf['user_ktmoney'];
        $kochu = round($cz * ((float)$userrow['addprice'] / (float)$row['addprice']), 2); //充值 	
        $kochu2 = round($kochu + $ktmoney, 2);
        if ($type != 1) {
            //jsonReturn(1,"开通扣{$conf['user_ktmoney']}<br />开户费<br />代理到账：{$cz}<br />将扣除您：{$kochu}");
            jsonReturn(1, "代理到账：{$cz}<br />手续费：{$ktmoney}<br />将扣除您：{$kochu} + {$ktmoney} = {$kochu2}");
        }
        // 先一次性扣除开户费和充值款（余额不够则不开户），开户失败再退回
        if (money_deduct($userrow['uid'], $kochu2)) {
            $addOk = db_try("insert into taixue_wangke_user (uuid,user,pass,name,addprice,yqprice,addtime,qq,wx) values ('{$userrow['uid']}','{$row['user']}','{$row['pass']}','{$row['name']}','{$row['addprice']}','{$row['addprice']}','$date','123456','123456') ");
            if (!$addOk) {
                $DB->query("update taixue_wangke_user set `money`=`money`+" . sprintf('%.3F', $kochu2) . " where uid='{$userrow['uid']}' ");
                jsonReturn(-1, "开户失败，请重试");
            }
            $is = $DB->get_row("select uid from taixue_wangke_user where user='{$row['user']}' limit 1");
            $newUid = (int)$is['uid'];
            $logUser = daddslashes(stripslashes($row['user']));
            wlog($userrow['uid'], "添加代理", "添加代理{$logUser}成功!扣费{$kochu2}!", "-{$kochu2}");
            if ($cz != 0) {
                $DB->query("update taixue_wangke_user set money=money+" . sprintf('%.3F', $cz) . ",zcz=zcz+" . sprintf('%.3F', $cz) . " where uid='{$newUid}' ");
                wlog($userrow['uid'], "代理充值", "成功给账号为[{$logUser}]的靓仔充值{$cz},手续费{$ktmoney},扣除{$kochu2}", -$kochu2);
                wlog($newUid, "上级充值", daddslashes("你上面的靓仔[{$userrow['name']}]成功给你充值{$cz}"), +$cz);
            }
            exit(json_encode(["code" => 1, "msg" => "开通成功，默认密码：" . $conf['user_pass']], JSON_UNESCAPED_UNICODE));
        } else {
            jsonReturn(-1, "余额不足！<br />开户需扣除：{$kochu2}");
        }

        break;
    case "user2id":
        // 管理员看全部；其他代理只能看到自己和直属下级
        $user2idWhere = $userrow['uid'] == 1 ? '' : " where uid='" . (int)$userrow['uid'] . "' or uuid='" . (int)$userrow['uid'] . "' ";
        $user2id_return = $DB->query("select uid,name from taixue_wangke_user" . $user2idWhere);
        $data = [];
        while($row = $DB->fetch($user2id_return)){
            $data[] = $row;
        }
        exit(json_encode( ["code" => 1, "data" => $data] ));
        break;
        // 代理列表
    case 'userlist':
        $type = isset($_POST['type']) ? trim(strip_tags($_POST['type'])) : '';
        // 查询值只当字符串处理并转义；按 uid 查时再转成整数
        $qq = isset($_POST['qq']) && !is_array($_POST['qq']) ? $DB->escape(trim(strip_tags($_POST['qq']))) : '';
        // $qq = preg_replace('/[^a-zA-Z0-9]/', '', $qq);
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($_POST['pagesize']) ? $_POST['pagesize'] : 15, 15);

        $sql = "where uid != 1";
        $data = [];

        if ($userrow['uid'] == '1') {
            if ($qq != "" and $type == 1) {
                $sql = "where uid=" . (int)$qq;
            } elseif ($qq != "" and $type == 2) {
                $sql = "where user='" . $qq . "'";
            } elseif ($qq != "" and $type == 3) {
                $sql = "where yqm='" . $qq . "'";
            } elseif ($qq != "" and $type == 4) {
                $sql = "where name='" . $qq . "'";
            } elseif ($qq != "" and $type == 5) {
                $sql = "where addprice='" . $qq . "'";
            } elseif ($qq != "" and $type == 6) {
                $sql = "where money='" . $qq . "'";
            } elseif ($qq != "" and $type == 7) {
                $sql = "where endtime>'" . $qq . "'";
            }
        } else {
            if ($qq != "" and $type == 1) {
                $sql = "where uuid='{$userrow['uid']}' and uid=" . (int)$qq;
            } elseif ($qq != "" and $type == 2) {
                $sql = "where uuid='{$userrow['uid']}' and user='" . $qq . "'";
            } elseif ($qq != "" and $type == 3) {
                $sql = "where uuid='{$userrow['uid']}' and yqm='" . $qq . "'";
            } elseif ($qq != "" and $type == 4) {
                $sql = "where uuid='{$userrow['uid']}' and name='" . $qq . "'";
            } elseif ($qq != "" and $type == 5) {
                $sql = "where uuid='{$userrow['uid']}' and addprice='" . $qq . "'";
            } elseif ($qq != "" and $type == 6) {
                $sql = "where uuid='{$userrow['uid']}' and money='" . $qq . "'";
            } elseif ($qq != "" and $type == 7) {
                $sql = "where endtime>'" . $qq . "' and uuid='{$userrow['uid']}'";
            } else {
                $sql = "where uuid='{$userrow['uid']}'";
            }
        }

        $a = $DB->query("select * from taixue_wangke_user {$sql} order by uid desc limit $pageu,$pagesize ");
        $count1 = $DB->count("select count(*) from taixue_wangke_user {$sql}");
        while ($row = $DB->fetch($a)) {
            $zcz = 0;
            if ($userrow['uid'] == '1') {
            } else {
                $row['pass'] = "无权查看";
            }
            if ($userrow['uid'] != 1) {
                $row['key'] = '不允许查看';
            } elseif (empty($row['key'])) {
                $row['key'] = '';
            }

            $dd = $DB->count("select count(oid) from taixue_wangke_order where uid='{$row['uid']}' and uid != 1 ");
            //$zcz=$DB->count("select sum(money) as money from taixue_wangke_log where type='上级充值' and uid='{$row['uid']}' ");
            $row['dd'] = $dd;
            //$row['zcz']=round($zcz,2);
            $data[] = $row;
        }
        $last_page = ceil($count1 / $pagesize); //取最大页数
        $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page, "count" => $count1, "pagesize" => $pagesize);
        exit(json_encode($data));
        break;
        // 支付列表
    case 'paylist':
        list($page, $limit, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($_POST['limit']) ? $_POST['limit'] : 10, 10);

        $sql = ($userrow['uid'] == '1' ? 'where oid!=0 ' : "where uid = '" . (int)$userrow['uid'] . "'  ") . " and ((type!='tourist' and type!='tourist1') OR type IS NULL)  ";
        // exit($sql);
        $a = $DB->query("select * from taixue_wangke_pay {$sql} order by oid desc limit $pageu,$limit");
        $count = $DB->count("select count(*) from taixue_wangke_pay $sql ");
        $data = [];
        while ($row = $DB->fetch($a)) {
            if ($row['status'] == 0) {
                $row['status'] = '未支付';
            } elseif ($row['status'] == 1) {
                $row['status'] = '已支付';
            }
            // if ($row['type'] == "alipay") {
            //     $row['type'] = "支付宝";
            // } elseif ($row['type'] = "vxpay") {
            //     $row['type'] = "微信";
            // } elseif ($row['type'] = "qqpay") {
            //     $row['type'] = "QQ";
            // }
            if ($row['endtime'] == '') {
                $row['endtime'] = "支付未完成";
            }
            $data[] = array(
                'oid' => $row['oid'],
                'payUser' => $row['payUser'],
                'out_trade_no' => $row['out_trade_no'],
                'trade_no' => $row['trade_no'],
                'addtime' => $row['addtime'],
                'type' => $row['type'],
                'uid' => $row['uid'],
                'endtime' => $row['endtime'],
                'name' => $row['name'],
                'money' => $row['money'],
                'money2' => $row['money2'],
                'status' => $row['status'],
                'ip' => $row['ip'],
            );
        }

        exit(json_encode(['code' => 1, 'data' => $data, "count" => $count]));
        break;
        // 课程id列表
    case 'kcidlist':
        list($page, $limit, $pageu) = page_params(isset($_GET['page']) ? $_GET['page'] : 1, isset($_GET['limit']) ? $_GET['limit'] : 10, 10);
        $data = [];
        if ($userrow['uid'] == 1) {
            $a = $DB->query("select * from taixue_wangke_order order by oid desc limit $pageu,$limit");
            $count = $DB->count("select count(*) from taixue_wangke_order");
        } else {
            $a = $DB->query("select * from taixue_wangke_order  where uid='{$userrow['uid']}' order by oid desc limit $pageu,$limit");
            $count = $DB->count("select count(*) from taixue_wangke_order  where uid='{$userrow['uid']}'");
        }
        while ($row = $DB->fetch($a)) {
            $data[] = array(
                'oid' => $row['oid'],
                'ptname' => $row['ptname'],
                'user' => $row['user'],
                'kcname' => $row['kcname'],
                'kcid' => $row['kcid'],
                'addtime' => $row['addtime'],
                'status' => $row['status'],
            );
        }

        //array_multisort($sort, SORT_ASC, $rate, SORT_ASC, $data);
        $data = array('code' => 1, 'data' => $data, "count" => $count);
        exit(json_encode($data));
        break;
        // 日志列表
    case 'log':
        list($page, $limit, $pageu) = page_params(isset($_GET['page']) ? $_GET['page'] : 1, isset($_GET['limit']) ? $_GET['limit'] : 10, 10);
        $data = [];
        if ($userrow['uid'] == 1) {
            $a = $DB->query("select * from taixue_wangke_log order by id desc limit $pageu,$limit");
            $count = $DB->count("select count(*) from taixue_wangke_log");
        } else {
            $a = $DB->query("select * from taixue_wangke_log where uid='{$userrow['uid']}' order by id desc limit $pageu,$limit");
            $count = $DB->count("select count(*) from taixue_wangke_log where uid='{$userrow['uid']}'");
        }

        while ($row = $DB->fetch($a)) {
            $data[] = array(
                'id' => $row['id'],
                'uid' => $row['uid'],
                'type' => $row['type'],
                'money' => $row['money'],
                'smoney' => $row['smoney'],
                'text' => $row['text'],
                'addtime' => $row['addtime'],
                'ip' => $row['ip'],
            );
        }

        //array_multisort($sort, SORT_ASC, $rate, SORT_ASC, $data);
        $data = array('code' => 1, 'data' => $data, "count" => $count);
        exit(json_encode($data));
        break;
        // 获等级
    case 'adddjlist':
        $a = $DB->query("select * from taixue_wangke_dengji where status=1 and rate>='" . $DB->escape((string)$userrow['addprice']) . "' order by sort desc");
        $data = [];
        while ($row = $DB->fetch($a)) {
            $data[] = array(
                'sort' => $row['sort'],
                'name' => $row['name'],
                'rate' => $row['rate'],
                'money' => $row['money'],
            );
        }
        if (!empty($data)) {
            $sort = [];
            $rate = [];
            foreach ($data as $key => $row) {
                $sort[$key]  = $row['sort'];
                $rate[$key] = $row['rate'];
            }
            array_multisort($sort, SORT_ASC, $rate, SORT_ASC, $data);
        }
        $data = array('code' => 1, 'data' => $data);
        exit(json_encode($data));
        break;
        // 代理公告
    case 'user_notice':
        $notice = isset($_POST['notice']) ? trim(strip_tags(daddslashes($_POST['notice']))) : '';
        if ($DB->query("update taixue_wangke_user set notice='{$notice}' where uid='{$userrow['uid']}' ")) {
            wlog($userrow['uid'], "设置公告", "设置公告: {$notice}", 0);
            jsonReturn(1, "设置成功");
        } else {
            jsonReturn(-1, "未知异常");
        }
        break;
    case 'userjk':  // 给下级充值
    case 'userkc1': // 扣下级余额
        // 不同费率之间按倍率换算：换算金额 = 下级变动金额 × 我的费率 ÷ 下级费率
        //   代理充值：下级到账 X，扣我 X×我的费率÷下级费率
        //   代理扣款：扣下级 X，退回我 X×我的费率÷下级费率
        //   管理员：只改下级余额，不扣也不退管理员自己的余额
        // 不带 type=1 时只返回预览，前端确认后带 type=1 再执行
        $isKc = $act == 'userkc1';
        $actName = $isKc ? '扣款' : '充值';
        $uid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        $money = isset($_POST['money']) ? trim(strip_tags($_POST['money'])) : '';
        $confirm = isset($_POST['type']) && $_POST['type'] == '1';
        if (!preg_match('/^[0-9]+(\.[0-9]{1,2})?$/', $money) || (float)$money <= 0) {
            jsonReturn(-1, "{$actName}金额不合法");
        }
        $money = round((float)$money, 2);
        $isAdmin = $userrow['uid'] == 1;
        if (!$isKc && $money < 10 && !$isAdmin) {
            jsonReturn(-1, "最低充值10");
        }
        $row = $DB->get_row("select * from taixue_wangke_user where uid='$uid' limit 1");
        if (!$row) {
            jsonReturn(-1, "用户不存在");
        }
        if ($userrow['uid'] == $uid) {
            jsonReturn(-1, "自己不能给自己{$actName}哦");
        }
        if ($row['uuid'] != $userrow['uid'] && !$isAdmin) {
            jsonReturn(-1, "该用户不是你的直属下级，无法{$actName}");
        }
        $myRate = (float)$userrow['addprice'];
        $subRate = (float)$row['addprice'];
        if ($subRate <= 0 || (!$isAdmin && $myRate <= 0)) {
            jsonReturn(-1, "费率异常，无法{$actName}");
        }
        // 管理员不换算；代理按倍率换算，保留 2 位
        $converted = $isAdmin ? 0 : round($money * $myRate / $subRate, 2);
        if (!$isAdmin && $converted <= 0) {
            jsonReturn(-1, "金额太小");
        }
        if ($isKc && (float)$row['money'] < $money) {
            jsonReturn(-1, "下级余额不足，当前余额 {$row['money']}");
        }
        $moneyStr = sprintf('%.2F', $money);
        $convertedStr = sprintf('%.2F', $converted);
        $rateText = "倍率：{$myRate}（你的费率）÷ {$subRate}（下级费率）";

        if (!$confirm) {
            $who = htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8') . "（UID:{$uid}）";
            if ($isKc) {
                $msg = "扣除{$who}：{$moneyStr}<br />下级当前余额：{$row['money']}<br />"
                    . ($isAdmin ? "管理员扣款，不退回余额" : "{$rateText}<br />退回您：{$moneyStr} × {$myRate} ÷ {$subRate} = {$convertedStr}");
            } else {
                $msg = "{$who}到账：{$moneyStr}<br />"
                    . ($isAdmin ? "管理员充值，不扣除您的余额" : "{$rateText}<br />将扣除您：{$moneyStr} × {$myRate} ÷ {$subRate} = {$convertedStr}");
            }
            jsonReturn(1, $msg);
        }

        if ($isKc) {
            // 先原子扣下级（余额不足不扣），成功后再退回给上级
            if (!money_deduct($uid, $money)) {
                jsonReturn(-1, "下级余额不足，扣款失败");
            }
            // 总充值记的是净充值，扣款同步减掉，最低到 0
            $DB->query("update taixue_wangke_user set zcz=GREATEST(zcz-{$moneyStr},0) where uid='$uid' ");
            if (!$isAdmin) {
                $DB->query("update taixue_wangke_user set money=money+{$convertedStr} where uid='{$userrow['uid']}' ");
                wlog($userrow['uid'], "代理扣款", daddslashes("扣除账号[{$row['user']}]余额{$moneyStr}，按倍率退回{$convertedStr}"), "+{$convertedStr}");
                wlog($uid, "上级扣款", daddslashes("{$userrow['name']}扣除你的余额{$moneyStr}"), "-{$moneyStr}");
                jsonReturn(1, "扣款{$moneyStr}成功，退回您{$convertedStr}");
            }
            wlog($uid, "管理员扣款", daddslashes("管理员扣除你的余额{$moneyStr}"), "-{$moneyStr}");
            jsonReturn(1, "扣款{$moneyStr}成功");
        }

        // 充值：代理先原子扣自己（余额不足不继续），再给下级加款
        if (!$isAdmin && !money_deduct($userrow['uid'], $converted)) {
            jsonReturn(-1, "您当前余额不足，充值需扣除{$convertedStr}");
        }
        $DB->query("update taixue_wangke_user set money=money+{$moneyStr},zcz=zcz+{$moneyStr} where uid='$uid' ");
        if ($isAdmin) {
            wlog($uid, "管理员充值", daddslashes("管理员给你充值{$moneyStr}"), "+{$moneyStr}");
            jsonReturn(1, "充值{$moneyStr}成功");
        }
        wlog($userrow['uid'], "代理充值", daddslashes("成功给账号为[{$row['user']}]的靓仔充值{$moneyStr},扣除{$convertedStr}"), "-{$convertedStr}");
        wlog($uid, "上级充值", daddslashes("{$userrow['name']}成功给你充值{$moneyStr}"), "+{$moneyStr}");
        jsonReturn(1, "充值{$moneyStr}成功，实际扣费{$convertedStr}");
        break;
    case 'usergj':
        // 先解析再转义：uid 转整数，费率校验成数字
        parse_str(isset($_POST['data']) ? (string)$_POST['data'] : '', $row);
        $uid = (isset($row['uid']) && !is_array($row['uid'])) ? (int)trim($row['uid']) : 0;
        $addprice = (isset($row['addprice']) && !is_array($row['addprice'])) ? trim(strip_tags($row['addprice'])) : '';
        $type = isset($_POST['type']) ? trim(strip_tags(daddslashes($_POST['type']))) : '';
        if (!preg_match('/^[0-9]+(\.[0-9]{1,2})?$/', $addprice) || (float)$addprice <= 0) exit('{"code":-1,"msg":"费率不合法"}');

        $row = $DB->get_row("select * from taixue_wangke_user where uid='$uid' limit 1");
        if (!$row) {
            exit('{"code":-1,"msg":"用户不存在"}');
        }
        if ($row['uuid'] != $userrow['uid'] && $userrow['uid'] != 1) {
            exit('{"code":-1,"msg":"该用户你的不是你的下级,无法修改价格"}');
        }
        if ($userrow['uid'] == $uid) {
            exit('{"code":-1,"msg":"自己不能给自己改价哦"}');
        }
        if ((float)$row['addprice'] <= 0) {
            exit('{"code":-1,"msg":"该用户费率异常,无法改价"}');
        }
        if ((float)$userrow['addprice'] > (float)$addprice) {
            exit('{"code":-1,"msg":"你下级的费率不能低于你哦"}');
        }


        // 	if($addprice*100 % 5 !=0){
        // 		jsonReturn(-1,"请输入单价为0.05的倍数");
        // }

        if ((float)$addprice == (float)$row['addprice']) {
            jsonReturn(-1, "该代理已经是{$addprice}费率了，你还修改啥");
        }
        if ((float)$addprice > (float)$row['addprice'] && $userrow['uid'] != 1) {
            jsonReturn(-1, "下调费率，请联系管理员");
        }

        //降价扣费计算：下级余额 /当前费率 *修改费率 ；
        $money = round($row['money'] / $row['addprice'] * $addprice, 2); //涨降价余额变动,自动调费
        $money1 = $money - $row['money']; //日志显示变动余额

        // 		if($addprice>=0.2 && $addprice<0.3){
        //             $cz=2000;		    
        // 		}elseif($addprice>=0.3 && $addprice<0.4){	
        // 			$cz=1000;	    
        // 		}elseif($addprice>=0.4 && $addprice<0.5){	
        // 			$cz=300;	   
        // 		}elseif($addprice>=0.5 && $addprice<0.6){	
        // 			$cz=100;     
        // 		}else{
        // 			$cz=0;		
        // 		}	
        $cz = 0;
        $h = $DB->query("select * from taixue_wangke_dengji");
        while ($row1 = $DB->fetch($h)) {
            if ($addprice == $row1['rate']) {
                if ($row1['gjkf'] == 1) {
                    $cz = $row1['money'];
                }
            }
        }
        $kochu = round($cz * ($userrow['addprice'] / $addprice), 2); //充值	
        $kochu2 = $kochu + $money + 3;
        if ($type != 1) {
            jsonReturn(1, "改价手续费3，并自动给下级[UID:{$uid}]充值{$cz}，将扣除{$kochu}余额");
        }

        // 手续费 3 和充值款一次性原子扣除，余额不足则不改价
        $gjTotal = round($kochu + 3, 2);
        if (!money_deduct($userrow['uid'], $gjTotal)) {
            jsonReturn(-1, "余额不足,改价需扣3手续费,及余额{$kochu}");
        } else {
            // 下级余额按新旧费率的比例在库里换算，只在费率没被别人改过时生效
            $newRate = sprintf('%.2F', (float)$addprice);
            $oldRate = $DB->escape((string)$row['addprice']);
            $DB->query("update taixue_wangke_user set money=ROUND(money/addprice*{$newRate},2),addprice='{$newRate}' where uid='$uid' and addprice='{$oldRate}' "); //调费
            if ($DB->affected() != 1) {
                $DB->query("update taixue_wangke_user set money=money+" . sprintf('%.3F', $gjTotal) . " where uid='{$userrow['uid']}' ");
                jsonReturn(-1, "该代理费率刚刚被修改过，请刷新后重试");
            }
            $newRow = $DB->get_row("select money from taixue_wangke_user where uid='$uid' limit 1");
            $money1 = round((float)$newRow['money'] - (float)$row['money'], 2); //日志显示变动余额
            wlog($userrow['uid'], "修改费率", daddslashes("修改代理{$row['name']},费率：{$addprice},扣除手续费3"), "-3");
            wlog($uid, "修改费率", daddslashes("{$userrow['name']}修改你的费率为：{$addprice},系统根据比例自动调整价格"), $money1);
            if ($cz != 0) {
                $DB->query("update taixue_wangke_user set money=money+" . sprintf('%.3F', (float)$cz) . ",zcz=zcz+" . sprintf('%.3F', (float)$cz) . " where uid='$uid' "); //下级增加	    
                wlog($userrow['uid'], "代理充值", daddslashes("成功给账号为[{$row['user']}]的靓仔充值{$cz},扣除{$kochu}"), -$kochu);
                wlog($uid, "上级充值", daddslashes("{$userrow['name']}成功给你充值{$cz}"), +$cz);
            }
            exit('{"code":1,"msg":"改价成功"}');
        }
        break;
    case 'user_czmm':
        $uid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        if ($userrow['uid'] == $uid) {
            jsonReturn(-1, "自己不能给自己重置哦");
        }
        $row = $DB->get_row("select * from taixue_wangke_user where uid='$uid' limit 1");
        if (!$row) {
            jsonReturn(-1, "用户不存在");
        }
        if ($row['uuid'] != $userrow['uid'] && $userrow['uid'] != 1) {
            exit('{"code":-1,"msg":"该用户你的不是你的下级,无法修改价格"}');
        } else {
            $DB->query("update taixue_wangke_user set pass='" . $DB->escape((string)$conf['user_pass']) . "' where uid='{$uid}' ");
            wlog($row['uid'], "重置密码", daddslashes("成功重置UID为{$uid}的密码为{$conf['user_pass']}"), 0);
            jsonReturn(1, "成功重置密码为{$conf['user_pass']}");
        }
        break;
    case "jcckxz":
        is_admin();
        $uid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        if (empty($uid)) {
            jsonReturn(-1, "参数不合法");
        }
        $row = $DB->get_row("select uid from taixue_wangke_user where uid=$uid");
        if (empty($row)) {
            jsonReturn(-1, "代理不存在");
        }
        $DB->query("update taixue_wangke_user set ck=xd where uid=$uid");
        jsonReturn(1, "解除成功");
        break;
    case "czAuth_user":
        if ($userrow["uid"] != 1) {
            jsonReturn(-1, "非管理员不允许操作");
        }
        $uid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        if (empty($uid)) {
            jsonReturn(-1, "参数不合法");
        }
        $row = $DB->get_row("select uid from taixue_wangke_user where uid=$uid");
        if (empty($row)) {
            jsonReturn(-1, "代理不存在");
        }
        $czAuthReturn = $DB->get_row("select czAuth from taixue_wangke_user where uid=$uid")["czAuth"];
        $czAuth = $czAuthReturn == 1 ? 0 : 1;
        $DB->query("update taixue_wangke_user set czAuth=$czAuth where uid=$uid");
        jsonReturn(1, $czAuth ? '开启成功' : '关闭成功');
        break;
    case 'user_ban':
        is_admin();
        $uid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        $active = isset($_POST['active']) ? trim(strip_tags(daddslashes($_POST['active']))) : '';
        if ($uid < 1) {
            jsonReturn(-1, "参数不合法");
        }
        if ($uid == 1) {
            jsonReturn(-1, "不能封禁管理员");
        }
        if ($active == 1) {
            $a = 0;
            $b = "封禁代理";
        } else {
            $a = 1;
            $b = "解封代理";
        }
        $DB->query("update taixue_wangke_user set active='$a' where uid='{$uid}' ");
        wlog($userrow['uid'], $b, "{$b}[UID {$uid}]成功", 0);
        jsonReturn(1, "操作成功");

        break;
    case 'loglist':
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, isset($_POST['limit']) ? $_POST['limit'] : 10, 10);
        $pv = function ($k) {
            return (isset($_POST[$k]) && !is_array($_POST[$k])) ? trim(strip_tags(daddslashes(trim($_POST[$k])))) : '';
        };
        $type = $pv('type');
        $types = $pv('types');
        $qq = (isset($_POST['qq']) && !is_array($_POST['qq'])) ? daddslashes(trim($_POST['qq'])) : '';
        $sql2 = $sql3 = '';
        $data = [];
        if ($userrow['uid'] != '1') {
            $sql1 = "where uid='" . (int)$userrow['uid'] . "'";
        } else {
            $sql1 = "where 1=1";
        }
        if ($type != '') {
            $sql2 = " and type='$type'";
        }
        if ($types != '') {
            if ($types == '1') {
                $sql3 = " and uid='" . (int)$qq . "'";
            } elseif ($types == '2') {
                $sql3 = " and text like '%" . $qq . "%' ";
            } elseif ($types == '3') {
                $sql3 = " and money like '%" . $qq . "%' ";
            } elseif ($types == '4') {
                $sql3 = " and addtime='$qq'";
            }
        }
        $sql = $sql1 . $sql2 . $sql3;
        $a = $DB->query("select * from taixue_wangke_log {$sql} order by id desc limit  $pageu,$pagesize ");
        $count1 = $DB->count("select count(*) from taixue_wangke_log {$sql} ");
        while ($row = $DB->fetch($a)) {
            $data[] = $row;
        }
        $last_page = ceil($count1 / $pagesize); //取最大页数
        $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page, "count" => $count1);
        exit(json_encode($data));
        break;
    case 'djlist':
        is_admin();
        list($page, $pagesize, $pageu) = page_params(isset($_POST['page']) ? $_POST['page'] : 1, 500, 500);
        $data = [];
        
        $allClass = $DB->query("select id from taixue_wangke_dengji order by CAST(sort AS UNSIGNED) asc");
        $allClass_data = [];
        while ($row = $DB->fetch($allClass)) {
            $allClass_data[] = $row;
        }
        foreach ($allClass_data as $key => $value) {
            $sort2 = $key + 1;
            $DB->query("update taixue_wangke_dengji set sort=$sort2 where id='{$value['id']}' ");
        }
        
        $a = $DB->query("select * from taixue_wangke_dengji ORDER BY sort");
        $count1 = $DB->count("select count(*) from taixue_wangke_dengji");
        while ($row = $DB->fetch($a)) {
            $data[] = array(
                'id' => $row['id'],
                'sort' => $row['sort'],
                'name' => $row['name'],
                'rate' => $row['rate'],
                'money' => $row['money'],
                'addkf' => $row['addkf'],
                'gjkf' => $row['gjkf'],
                'czAuth' => $row['czAuth'],
                'status' => $row['status'],
                'time' => $row['time'],
            );
        }
        $last_page = ceil($count1 / $pagesize); //取最大页数
        $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page);
        exit(json_encode($data));
        break;
        // 添加等级
    case 'dj':
        is_admin();
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];
        $djv = function ($k) use ($data) {
            return (isset($data[$k]) && !is_array($data[$k])) ? trim(strip_tags(daddslashes(trim($data[$k])))) : '';
        };
        $active = isset($_POST['active']) ? trim(strip_tags(daddslashes(trim($_POST['active'])))) : '';
        $id = (int)$djv('id');
        $put = $djv('put');
        $name = $djv('name');
        $rate = $djv('rate');
        $money = $djv('money');
        $status = $djv('status');
        $addkf = $djv('addkf');
        $gjkf = $djv('gjkf');
        $czAuth = $djv('czAuth');
        // 数值字段只接受数字
        $put = $put === '' ? '' : (string)(int)$put;
        $rate = is_numeric($rate) ? (string)(float)$rate : '0';
        $money = is_numeric($money) ? (string)(float)$money : '0';
        $status = (string)(int)$status;
        $addkf = (string)(int)$addkf;
        $gjkf = (string)(int)$gjkf;
        $czAuth = (string)(int)$czAuth;

        if ($userrow['uid'] != '1') {
            jsonReturn(-1, "无权限！");
        }
        if ($active == '1') { //添加

            $put = empty($put) ? "0" : $put;
            $DB->query("insert into taixue_wangke_dengji (sort,name,rate,money,addkf,gjkf,czAuth,status,time) values ('$put','$name','$rate','$money','$addkf','$gjkf','$czAuth','1','{$date}')");

            $allClass = $DB->query("select id from taixue_wangke_dengji order by CAST(sort AS UNSIGNED) asc");
            $allClass_data = [];
            while ($row = $DB->fetch($allClass)) {
                $allClass_data[] = $row;
            }
            foreach ($allClass_data as $key => $value) {
                $sort2 = $key + 1;
                $DB->query("update taixue_wangke_dengji set sort=$sort2 where id='{$value['id']}' ");
            }

            jsonReturn(1, "添加成功");
        } elseif ($active == '2') { //修改 
            $DB->query("update taixue_wangke_dengji set `name`='$name',`rate`='$rate',`money`='$money',`addkf`='$addkf',`gjkf`='$gjkf',`czAuth`='$czAuth',`status`='$status' where id='$id'");
            jsonReturn(1, "修改成功");
        } else {
            jsonReturn(-1, "不知道你在干什么");
        }
        break;
        // 等级删除
    case 'dj_del':
        is_admin();
        $id = (isset($_POST['id']) && is_array($_POST['id'])) ? array_map('intval', array_values($_POST['id'])) : [];

        foreach ($id as $row) {
            $a = $DB->query("delete from taixue_wangke_dengji where id='$row' ");
        }

        jsonReturn(1, "删除成功");
        break;
    case 'dj_sort':

        is_admin();
        // 接收POST请求中的type和id
        $type = isset($_POST['type']) ? (string)$_POST['type'] : '';
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

        $now_class = $DB->get_row("select sort,id from taixue_wangke_dengji where id=$id");
        if (empty($now_class)) {
            jsonReturn(-1, "等级不存在");
        }
        $count = $DB->count("select count(*) from taixue_wangke_dengji where sort='{$now_class['sort']}' ");
        $min_sort = $DB->get_row("select id,sort from taixue_wangke_dengji order by sort  ASC ")["sort"];

        // 如果排序有重复的
        if ($count > 1 || $min_sort < 1) {

            $allClass = $DB->query("select id from taixue_wangke_dengji order by CAST(sort AS UNSIGNED) asc");
            $allClass_data = [];
            while ($row = $DB->fetch($allClass)) {
                $allClass_data[] = $row;
            }
            foreach ($allClass_data as $key => $value) {
                $sort2 = $key + 1;
                $DB->query("update taixue_wangke_dengji set sort=$sort2 where id='{$value['id']}' ");
            }
        }

        $now_class = $DB->get_row("select sort,id from taixue_wangke_dengji where id=$id");
        $now_class['sort'] = (int)$now_class['sort'];
        // 开始上下移动
        if ($type ===  'top') {
            $min_sort = $DB->get_row("select id,sort from taixue_wangke_dengji order by CAST(sort AS UNSIGNED)  ASC ")["sort"];
            $min_sort = $min_sort - 1;
            $DB->query("update taixue_wangke_dengji set sort=$min_sort where id=$id");
        } elseif ($type ===  'bottom') {
            $max_sort = $DB->get_row("select id,sort from taixue_wangke_dengji order by CAST(sort AS UNSIGNED) desc ")["sort"];
            $max_sort = $max_sort + 1;
            $DB->query("update taixue_wangke_dengji set sort=$max_sort where id=$id");
        } elseif ($type ===  'up') {
            $up_class = $DB->get_row("select sort,id from taixue_wangke_dengji where CAST(sort AS UNSIGNED)=(select max(CAST(sort AS UNSIGNED)) from taixue_wangke_dengji where CAST(sort AS UNSIGNED) < '{$now_class['sort']}') ");
            if (empty($up_class)) {
                jsonReturn(-1, "不能再往上移了");
            }
            $new_sort = $up_class['sort'];
            $DB->query("update taixue_wangke_dengji set sort=$new_sort where id=$id");
            $DB->query("update taixue_wangke_dengji set sort='{$now_class['sort']}' where id='{$up_class['id']}'");
        } else {
            $down_class = $DB->get_row("select sort,id from taixue_wangke_dengji where CAST(sort AS UNSIGNED)=(select min(CAST(sort AS UNSIGNED)) from taixue_wangke_dengji where CAST(sort AS UNSIGNED) > '{$now_class['sort']}') ");
            if (empty($down_class)) {
                jsonReturn(-1, "不能再往下移了");
            }

            $new_sort = $down_class['sort'];
            $DB->query("update taixue_wangke_dengji set sort=$new_sort where id=$id");
            $DB->query("update taixue_wangke_dengji set sort='{$now_class['sort']}' where id='{$down_class['id']}'");
        }

        exit(json_encode(["code" => 1, "msg" => "成功"]));
        break;
        // 货源删除
    case 'hy_del':
        is_admin();
        $hid = isset($_POST['hid']) ? (int)$_POST['hid'] : 0;
        if ($userrow['uid'] != '1') {
            jsonReturn(-1, "无权限");
        }
        $DB->query("delete from taixue_wangke_huoyuan where hid='$hid' ");
        jsonReturn(1, "删除成功");
        break;
        // 分类类别
    case 'fllist':
        $page = intval($_POST['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }
        $pagesize = 500;
        $pageu = ($page - 1) * $pagesize; //当前界面		
        if ($userrow['uid'] != '1') {
            jsonReturn(-1, "无权限");
        }

        if (!ensure_fenlei_table()) {
            jsonReturn(-1, "分类表初始化失败");
        }

        $data = [];
        $fenlei_count = $DB->count("select count(*) from taixue_wangke_fenlei");
        if (empty($fenlei_count)) {
            $insert_id = $DB->insert("insert into taixue_wangke_fenlei (sort,name,status,time) values ('0','默认分类','1','{$date}')");
            $DB->query("update taixue_wangke_class set fenlei= {$insert_id} ");
            $fenlei_count = 1;
        }

        $a = $DB->query("select * from taixue_wangke_fenlei ORDER BY CAST(sort AS UNSIGNED) ASC, id ASC");
        $count1 = $DB->count("select count(*) from taixue_wangke_fenlei");

        while ($row = $DB->fetch($a)) {
            $aaa = $DB->count("select count(*) from taixue_wangke_class where fenlei={$row['id']}");


            $data[] = array(
                'id' => $row['id'],
                'sort' => $row['sort'] ?? '0',
                'name' => $row['name'] ?? '',
                'rate' => $row['rate'] ?? '',
                'money' => $row['money'] ?? '',
                'addkf' => $row['addkf'] ?? '',
                'gjkf' => $row['gjkf'] ?? '',
                'status' => $row['status'] ?? '',
                'time' => $row['time'] ?? '',
                'cnum' => $aaa,
            );
        }
        $last_page = ceil($count1 / $pagesize); //取最大页数
        $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page);
        exit(json_encode($data));
        break;
    case 'fl':
        is_admin();
        if (!ensure_fenlei_table()) {
            jsonReturn(-1, "分类表初始化失败");
        }
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];
        $flv = function ($k) use ($data) {
            return (isset($data[$k]) && !is_array($data[$k])) ? trim(strip_tags(daddslashes(trim($data[$k])))) : '';
        };

        $active = isset($_POST['active']) ? trim(strip_tags(daddslashes(trim($_POST['active'])))) : '';

        $addType = $flv('addType');
        $id = (int)$flv('id');
        $sort = $flv('sort');
        $name = $flv('name');
        $status = $flv('status');
        // 排序号只接受整数
        $sort = (string)(int)$sort;

        if ($name === '') {
            jsonReturn(-1, "分类名称不能为空");
        }

        if ($active == '1') { //添加
            if ($addType == '1') {
                $sort = empty($sort) ? "0" : $sort;
                $ok = db_try("insert into taixue_wangke_fenlei (sort,name,status,time) values ('$sort','$name','1','{$date}')");
                if ($ok) {
                    jsonReturn(1, "添加成功");
                }
                jsonReturn(-1, "添加失败");
            } else {
                $put = (string)(int)$flv('put');
                $put = empty($put) ? "0" : $put;

                $ok = db_try("insert into taixue_wangke_fenlei (sort,name,status,time) values ('$put','$name','1','{$date}')");
                if (!$ok) {
                    jsonReturn(-1, "添加失败");
                }

                $allClass = $DB->query("select id from taixue_wangke_fenlei order by CAST(sort AS UNSIGNED) asc");
                $allClass_data = [];
                while ($row = $DB->fetch($allClass)) {
                    $allClass_data[] = $row;
                }
                foreach ($allClass_data as $key => $value) {
                    $sort2 = $key + 1;
                    $DB->query("update taixue_wangke_fenlei set sort=$sort2 where id='{$value['id']}' ");
                }

                jsonReturn(1, "添加成功2");
            }
        } elseif ($active == '2') { //修改 

            // 只更新白名单内、且请求里出现的列
            $updateFields = [];
            $flVals = ['sort' => $sort, 'name' => $name, 'status' => $status];
            foreach ($flVals as $key => $flVal) {
                if (isset($data[$key]) && !is_array($data[$key])) {
                    $updateFields[] = "`{$key}` = '" . $flVal . "'";
                }
            }
            if (empty($updateFields) || $id < 1) {
                jsonReturn(-1, "没有需要修改的内容");
            }

            // 构建完整的更新语句
            $updateQuery = "UPDATE taixue_wangke_fenlei SET " . implode(", ", $updateFields) . " WHERE id = '{$id}'";

            // 执行更新语句
            if (!db_try($updateQuery)) {
                jsonReturn(-1, "修改失败");
            }

            jsonReturn(1, "修改成功");
        } else {
            jsonReturn(-1, "不知道你在干什么");
        }
        break;
        // 分类排序
    case 'fenlei_sort':
        is_admin();
        // 接收POST请求中的type和id
        $type = isset($_POST['type']) ? (string)$_POST['type'] : '';
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

        $now_class = $DB->get_row("select sort,id from taixue_wangke_fenlei where id=$id");
        if (empty($now_class)) {
            jsonReturn(-1, "分类不存在");
        }
        $count = $DB->count("select count(*) from taixue_wangke_fenlei where sort='{$now_class['sort']}' ");
        $min_sort = $DB->get_row("select id,sort from taixue_wangke_fenlei order by sort  ASC ")["sort"];

        // 如果排序有重复的
        if ($count > 1 || $min_sort < 1) {

            $allClass = $DB->query("select id from taixue_wangke_fenlei order by CAST(sort AS UNSIGNED) asc");
            $allClass_data = [];
            while ($row = $DB->fetch($allClass)) {
                $allClass_data[] = $row;
            }
            foreach ($allClass_data as $key => $value) {
                $sort2 = $key + 1;
                $DB->query("update taixue_wangke_fenlei set sort=$sort2 where id='{$value['id']}' ");
            }
        }

        $now_class = $DB->get_row("select sort,id from taixue_wangke_fenlei where id=$id");
        $now_class['sort'] = (int)$now_class['sort'];
        // 开始上下移动
        if ($type ===  'top') {
            $min_sort = $DB->get_row("select id,sort from taixue_wangke_fenlei order by CAST(sort AS UNSIGNED)  ASC ")["sort"];
            $min_sort = $min_sort - 1;
            $DB->query("update taixue_wangke_fenlei set sort=$min_sort where id=$id");
        } elseif ($type ===  'bottom') {
            $max_sort = $DB->get_row("select id,sort from taixue_wangke_fenlei order by CAST(sort AS UNSIGNED) desc ")["sort"];
            $max_sort = $max_sort + 1;
            $DB->query("update taixue_wangke_fenlei set sort=$max_sort where id=$id");
        } elseif ($type ===  'up') {
            $up_class = $DB->get_row("select sort,id from taixue_wangke_fenlei where CAST(sort AS UNSIGNED)=(select max(CAST(sort AS UNSIGNED)) from taixue_wangke_fenlei where CAST(sort AS UNSIGNED) < '{$now_class['sort']}') ");
            if (empty($up_class)) {
                jsonReturn(-1, "不能再往上移了");
            }
            $new_sort = $up_class['sort'];
            $DB->query("update taixue_wangke_fenlei set sort=$new_sort where id=$id");
            $DB->query("update taixue_wangke_fenlei set sort='{$now_class['sort']}' where id='{$up_class['id']}'");
        } else {
            $down_class = $DB->get_row("select sort,id from taixue_wangke_fenlei where CAST(sort AS UNSIGNED)=(select min(CAST(sort AS UNSIGNED)) from taixue_wangke_fenlei where CAST(sort AS UNSIGNED) > '{$now_class['sort']}') ");
            if (empty($down_class)) {
                jsonReturn(-1, "不能再往下移了");
            }

            $new_sort = $down_class['sort'];
            $DB->query("update taixue_wangke_fenlei set sort=$new_sort where id=$id");
            $DB->query("update taixue_wangke_fenlei set sort='{$now_class['sort']}' where id='{$down_class['id']}'");
        }

        exit(json_encode(["code" => 1, "msg" => "成功"]));
        // 获取当前id的sort
        // $sql = "SELECT sort FROM taixue_wangke_fenlei WHERE id = $id";
        // $result = $DB->query($sql);

        // if ($result->num_rows > 0) {
        //     $row = $result->fetch_assoc();
        //     $currentSort = $row["sort"];

        //     // 检查表中是否存在重复的sort值
        //     $sql = "SELECT sort FROM taixue_wangke_fenlei GROUP BY sort HAVING COUNT(*) > 1";
        //     $result = $DB->query($sql);

        //     // 如果存在重复的sort值，则重新排序
        //     if ($result->num_rows > 0) {
        //         $i = 1;
        //         while ($row = $result->fetch_assoc()) {
        //             $sort = $row["sort"];
        //             $DB->query("UPDATE taixue_wangke_fenlei SET sort = $i WHERE sort = $sort");
        //             $i++;
        //         }
        //     }

        //     // 根据type更新排序
        //     if ($type == "up") {
        //         // 找到比当前sort小的第一个数据的sort
        //         $sql = "SELECT sort FROM taixue_wangke_fenlei WHERE sort < $currentSort ORDER BY sort DESC LIMIT 1";
        //         $result = $DB->query($sql);
        //         if ($result->num_rows > 0) {
        //             $row = $result->fetch_assoc();
        //             $targetSort = $row["sort"];
        //         } else {
        //             $targetSort = 0; // 如果没有比当前sort小的数据，设为0
        //         }
        //     } elseif ($type == "down") {
        //         // 找到比当前sort大的第一个数据的sort
        //         $sql = "SELECT sort FROM taixue_wangke_fenlei WHERE sort > $currentSort ORDER BY sort ASC LIMIT 1";
        //         $result = $DB->query($sql);
        //         if ($result->num_rows > 0) {
        //             $row = $result->fetch_assoc();
        //             $targetSort = $row["sort"];
        //         } else {
        //             $targetSort = 999999; // 如果没有比当前sort大的数据，设为一个很大的数
        //         }
        //     }

        //     // 更新当前id的sort和目标id的sort
        //     $DB->query("UPDATE taixue_wangke_fenlei SET sort = $targetSort WHERE id = $id");
        //     $DB->query("UPDATE taixue_wangke_fenlei SET sort = $currentSort WHERE sort = $targetSort AND id != $id");

        //     echo "排序更新成功";
        // } else {
        //     echo "未找到相应的数据";
        // }

        break;
        // 分类删除
    case 'fl_del':
        is_admin();

        if ($userrow['uid'] != '1') {
            jsonReturn(-1, "无权限");
        }
        $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $DB->query("delete from taixue_wangke_class where fenlei='{$id}'");
        $DB->query("delete from taixue_wangke_fenlei where id='$id' ");

        $allClass = $DB->query("select id from taixue_wangke_fenlei order by CAST(sort AS UNSIGNED) asc");
        $allClass_data = [];
        while ($row = $DB->fetch($allClass)) {
            $allClass_data[] = $row;
        }
        foreach ($allClass_data as $key => $value) {
            $sort2 = $key + 1;
            $DB->query("update taixue_wangke_fenlei set sort=$sort2 where id='{$value['id']}' ");
        }

        $fenlei_count = $DB->count("select count(*) from taixue_wangke_fenlei");
        if (empty($fenlei_count)) {
            $insert_id = $DB->insert("insert into taixue_wangke_fenlei (sort,name,status,time) values ('0','默认分类','1','{$date}')");
            $DB->query("update taixue_wangke_class set fenlei= {$insert_id} ");
        }

        jsonReturn(1, "删除成功");
        break;
        // 密价列表
    case 'mijialist':
        is_admin();
        $page = isset($_POST['page']) ? max(1, (int)$_POST['page']) : 1;
        $uid = (isset($_POST['type']) && !is_array($_POST['type'])) ? trim(strip_tags($_POST['type'])) : '';
        $pagesize = 5000;
        $sql = '';
        $data = [];

        if ($userrow['uid'] != '1') {
            jsonReturn(-1, "无权限");
        }

        if ($uid != '') {
            $sql = "where uid='" . (int)$uid . "'";
        }

        // 按代理 UID 精确查找
        $uid2 = (isset($_POST['uid']) && !is_array($_POST['uid'])) ? trim(strip_tags($_POST['uid'])) : '';
        if ($uid2 !== '') {
            $sql = "where uid='" . (int)$uid2 . "' ";
        }


        $a = $DB->query("select * from taixue_wangke_mijia {$sql}");
        $count1 = $DB->count("select count(*) from taixue_wangke_mijia {$sql} ");
        while ($row = $DB->fetch($a)) {
            $r = $DB->get_row("select * from taixue_wangke_class where cid='{$row['cid']}' ");
            $row['name'] = $r['name'];
            $row['fenlei'] = $r['fenlei'];
            $data[] = $row;
        }
        $last_page = ceil($count1 / $pagesize); //取最大页数
        $data = array('code' => 1, 'data' => $data, "current_page" => (int)$page, "last_page" => $last_page, "uid" => $userrow['uid']);
        exit(json_encode($data));
        break;
        // 添加密价
    case 'mijia':
        is_admin();
        $data = (isset($_POST['data']) && is_array($_POST['data'])) ? $_POST['data'] : [];
        $active = isset($_POST['active']) ? trim(strip_tags(daddslashes(trim($_POST['active'])))) : '';

        $uid = (int)(isset($data['uid']) && !is_array($data['uid']) ? $data['uid'] : 0);
        $mid = (int)(isset($data['mid']) && !is_array($data['mid']) ? $data['mid'] : 0);
        $mode = (int)(isset($data['mode']) && !is_array($data['mode']) ? $data['mode'] : 0);
        $cidRaw = isset($data['cid']) ? $data['cid'] : 0;
        $price = (isset($data['price']) && !is_array($data['price'])) ? trim((string)$data['price']) : '';
        $price = is_numeric($price) ? (string)(float)$price : '0';

        if ($userrow['uid'] != '1') {
            jsonReturn(-1, "不知道你在干什么");
        }
        if ($active == '1' || $active == '2') {
            if ($uid < 1) {
                jsonReturn(-1, "请选择代理");
            }
            if ($mode < 0 || $mode > 2) {
                jsonReturn(-1, "密价类型不合法");
            }
        }
        // 同一个代理同一个商品只保留一条密价：已有就更新，没有才新增
        $mijiaSave = function ($mCid) use ($DB, $uid, $mode, $price, $date) {
            $mCid = (int)$mCid;
            if ($mCid < 1) {
                return;
            }
            $old = $DB->get_row("select mid from taixue_wangke_mijia where uid='{$uid}' and cid='{$mCid}' limit 1");
            if ($old) {
                $DB->query("update taixue_wangke_mijia set `price`='{$price}',`mode`='{$mode}',`uptime`='{$date}' where mid='" . (int)$old['mid'] . "' ");
            } else {
                $DB->query("insert into taixue_wangke_mijia (uid,cid,mode,price,addtime) values ('{$uid}','{$mCid}','{$mode}','{$price}','{$date}')");
            }
        };
        if ($active == '1') { //添加
            $type = (isset($data['type']) && !is_array($data['type'])) ? (int)$data['type'] : 0;

            if ($type == 1) {
                // 添加多个商品
                foreach ((array)$cidRaw as $key => $row) {
                    $mijiaSave($row);
                }
                jsonReturn(1, "添加成功");
            } elseif ($type == 2) {
                // 添加单个分类的商品
                $fid = (int)(is_array($cidRaw) ? 0 : $cidRaw);
                $fenlei_class = $DB->query("select cid from taixue_wangke_class where fenlei='{$fid}' ");
                while ($row = $DB->fetch($fenlei_class)) {
                    $mijiaSave($row['cid']);
                }
                jsonReturn(1, "添加成功");
            } elseif ($type == 3) {
                // 添加多个分类的商品
                foreach ((array)$cidRaw as $key => $fidItem) {
                    $fidItem = (int)$fidItem;
                    $fenlei_class = $DB->query("select cid from taixue_wangke_class where fenlei='{$fidItem}' ");
                    while ($row = $DB->fetch($fenlei_class)) {
                        $mijiaSave($row['cid']);
                    }
                }

                jsonReturn(1, "添加成功");
            } else {
                // 添加单个商品
                $mijiaSave(is_array($cidRaw) ? 0 : $cidRaw);
                jsonReturn(1, "添加成功");
            }
        } elseif ($active == '2') { //修改
            $cid = (int)(is_array($cidRaw) ? 0 : $cidRaw);
            $DB->query("update taixue_wangke_mijia set `price`='$price',`mode`='$mode',`uid`='$uid',`cid`='$cid',`uptime`='{$date}' where mid='$mid' ");
            jsonReturn(1, "修改成功");
        } else {
            jsonReturn(-1, "不知道你在干什么");
        }
        break;
        // 删除密价
    case 'mijia_del':
        is_admin();
        $mid = (isset($_POST['mid']) && is_array($_POST['mid'])) ? array_map('intval', array_values($_POST['mid'])) : [];

        foreach ($mid as $row) {
            $delReturn = $DB->query("delete from taixue_wangke_mijia where mid='$row' ");
        }

        jsonReturn(1, "删除成功");
        break;
        // 上级迁移
    case 'sjqy':
        $uuid = isset($_POST['uid']) ? (int)$_POST['uid'] : 0;
        $yqm = isset($_POST['yqm']) && !is_array($_POST['yqm']) ? daddslashes($_POST['yqm']) : '';
        if ($uuid < 1 || $yqm == '') {
            exit('{"code":0,"msg":"所有项目不能为空"}');
        }
        if ($conf['sjqykg'] == 0) {
            exit('{"code":0,"msg":"管理员未打开迁移功能"}');
        } elseif ($conf['sjqykg'] == 1) {
            $row = $DB->get_row("select * from taixue_wangke_user where uid='$uuid' limit 1");
            if ($row) {
                if ($yqm == $row['yqm']) {
                    $row1 = $DB->get_row("select * from taixue_wangke_user where uid='{$userrow['uid']}' limit 1");
                    if ($row1['uuid'] != $uuid) {
                        if ($row1['uid'] != $uuid) {
                            // 现在的上级七天内没登录过才允许迁移（上级不存在时不受限）
                            $ztdate = date("Y-m-d H:i:s", strtotime("-7 day"));
                            $row11 = $DB->get_row("select * from taixue_wangke_user where uid='{$userrow['uuid']}' limit 1");
                            if (!$row11 || $row11['endtime'] < $ztdate) {
                                if (db_try("update taixue_wangke_user set `uuid`='$uuid' where uid='{$userrow['uid']}' ")) {
                                    jsonReturn(1, "迁移成功,您已迁移至[UID$uuid]的名下");
                                } else {
                                    jsonReturn(-1, "迁移失败,未知错误");
                                }
                            } else {
                                jsonReturn(-1, "上级在七天内有登陆记录，禁止转移");
                            }
                        } else {
                            jsonReturn(-1, "禁止填写自己的UID");
                        }
                    } else {
                        jsonReturn(-1, "该用户已经是你的上级了");
                    }
                } else {
                    jsonReturn(-1, "非该用户邀请码，请重新输入");
                }
            } else {
                jsonReturn(-1, "UID不存在，请重新输入");
            }
        }
        break;
        // 批量同步
    case 'plzt':
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        try {
            $redis = new Redis();
            $redis->connect("127.0.0.1", "6379");
            $rediscode = $redis->ping();
        } catch (Throwable $e) {
            jsonReturn(-1, "入队失败");
        }
        if ($rediscode == true) {
            // 非管理员只能同步自己的订单
            $queued = 0;
            foreach ($sex as $oid) {
                $b = $DB->get_row("select oid,uid from taixue_wangke_order where oid='{$oid}' ");
                if (!$b || ($userrow['uid'] != 1 && (int)$b['uid'] !== (int)$userrow['uid'])) {
                    continue;
                }
                $redis->lPush("plztoid", $oid);
                $queued++;
            }
            $DB->query("update taixue_wangke_user set jd1=jd1+$queued where uid='{$userrow['uid']}' ");
            wlog($userrow['uid'], "批量同步状态", "批量同步状态入队成功，共入队{$queued}条", 0);
            jsonReturn(1, "批量同步状态入队成功，共入队{$queued}条，请耐心等待同步");
        } else {
            jsonReturn(-1, "入队失败");
        }

        break;
        // 批量补刷
    case 'plbs':
        $sex = (isset($_POST['sex']) && is_array($_POST['sex'])) ? array_map('intval', array_values($_POST['sex'])) : [];
        try {
            $redis = new Redis();
            $redis->connect("127.0.0.1", "6379");
            $rediscode = $redis->ping();
        } catch (Throwable $e) {
            jsonReturn(-1, "入队失败");
        }
        if ($rediscode == true) {
            $queued = 0;
            foreach ($sex as $oid) {
                $b = $DB->get_row("select hid,cid,dockstatus,status,bsnum,uid from taixue_wangke_order where oid='{$oid}' ");
                // 非管理员只能补刷自己的订单；已退款/已取消的订单不入队
                if (!$b || ($userrow['uid'] != 1 && (int)$b['uid'] !== (int)$userrow['uid'])) {
                    continue;
                }
                if ($b['dockstatus'] == '4' || $b['status'] == '已退款' || $b['status'] == '已取消') {
                    continue;
                }
                if (preg_match("/{$conf['bs0_rw']}/", trim($b['status']))) {
                } elseif (!preg_match("/{$conf['bs_cl']}/", trim($b['dockstatus']))) {
                } else {
                    $redis->lPush("plbsoid", $oid);
                    $DB->query("update taixue_wangke_order set status='待重刷',`bsnum`=bsnum+1 where oid='{$oid}' ");
                    $queued++;
                }
            }
            $DB->query("update taixue_wangke_user set bs1=bs1+$queued where uid='{$userrow['uid']}' ");
            wlog($userrow['uid'], "批量补刷", "批量补刷入队成功，共入队{$queued}条", 0);
            jsonReturn(1, "批量同步状态入队成功，共入队{$queued}条，请耐心等待补刷成功");
        } else {
            jsonReturn(-1, "入队失败");
        }
        break;
        // 一键对接老版
    case 'yjdj':
        is_admin();
        if ($userrow['uid'] == 1) {
            $hid = isset($_GET['hid']) ? (int)$_GET['hid'] : 0;
            $fid = isset($_GET['fid']) ? (int)$_GET['fid'] : 0;
            $pricee = isset($_GET['pricee']) ? trim(strip_tags($_GET['pricee'])) : '';
            $category = isset($_GET['category']) ? trim(strip_tags($_GET['category'])) : '';
            if (!is_numeric($pricee)) {
                jsonReturn(-1, "价格倍数必须是数字");
            }
            $pricee = (float)$pricee;
            $a = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$hid}' ");
            if (!$a) {
                jsonReturn(-1, "货源不存在");
            }
            $data = array("uid" => $a["user"], "key" => $a["pass"], "fenlei" => $category);
            $er_url = "{$a["url"]}api.php?act=getclass";
            $result = get_url($er_url, $data);
            $result1 = json_decode($result, true);
            // 先确认上游返回的商品列表有效，再建分类/入库
            if (!is_array($result1) || !isset($result1["data"]) || !is_array($result1["data"])) {
                jsonReturn(-1, "上游没有返回商品列表，请检查货源配置和分类ID");
            }
            $f_get = $DB->get_row("select id from taixue_wangke_fenlei where id = '{$fid}' ");

            if (!$fid || !$f_get) {
                $now_time = DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format("Y-m-d H:i:s--u");
                if (!db_try("insert into taixue_wangke_fenlei (sort,name,status,time) values ('-999','新渠道','1','{$now_time}')")) {
                    jsonReturn(-1, "新建分类失败");
                }
                $f_get = $DB->get_row("select id from taixue_wangke_fenlei where time = '{$now_time}' ");
                $fid = (int)$f_get['id'];
            }
            $b = $DB->get_row("select * from taixue_wangke_fenlei where id='{$fid}' ORDER BY id DESC LIMIT 0,1");
            $data = $result1["data"];
            $numItems = count($data);
            $i = 0;
            foreach ($data as $k => $value) {
                if (!is_array($value)) {
                    continue;
                }
                if (isset($value['fenlei']) && $value['fenlei'] == $category) { // 对比用户输入的分类ID
                    // 上游返回的内容写库前统一转义/转型
                    $price = (float)(isset($value['price']) ? $value['price'] : 0) * $pricee; // 1.05 就是增加 5% 看不懂问数学老师
                    $sort = $i + 1; // 排序字段，可以根据需要进行调整
                    $vName = $DB->escape(isset($value['name']) && is_scalar($value['name']) ? (string)$value['name'] : '');
                    $vCid = $DB->escape(isset($value['cid']) && is_scalar($value['cid']) ? (string)$value['cid'] : '');
                    $vContent = $DB->escape(isset($value['content']) && is_scalar($value['content']) ? (string)$value['content'] : '');
                    if (db_try("insert into taixue_wangke_class (name, getnoun, noun, fenlei, queryplat, docking, price, sort, content) values ('{$vName}', '{$vCid}', '{$vCid}', '{$fid}', '$hid', '$hid', '{$price}', '{$sort}', '{$vContent}')")) {
                        $i++;
                    }
                }
            }
            jsonReturn(1, "已上架{$a["name"]}的全部分类22的项目，共计{$i}个，并自动新建分类到【{$b["name"]}】中，价格、排序和内容已更新");
        } else {
            jsonReturn(0, "无权限");
        }
        break;
    case 'hotsList':
        $type = (isset($_POST['type']) && !is_array($_POST['type']) && trim(strip_tags($_POST['type'])) !== '') ? trim(strip_tags($_POST['type'])) : 'today';
        $today = date('Y-m-d');

        $classResult = $DB->query("select * from taixue_wangke_class");
        $classData = [];
        while ($row = $DB->fetch($classResult)) {
            $classData[] = $row;
        }

        $data = [];
        switch ($type) {
            case 'daili':
                $userResult = $DB->query("select * from taixue_wangke_user where uid!=1");
                $userData = [];
                while ($row = $DB->fetch($userResult)) {
                    $userData[] = $row;
                }
                foreach ($userData as $key => $value) {
                    $orderNum = $DB->count("select count(*) from taixue_wangke_order where uid='{$value['uid']}' ");
                    $data[] = [
                        "name" => substr($value["user"], 0, 4) . str_repeat('*', max(0, strlen($value["user"]) - 4)),
                        "orderNum" => (float)$orderNum,
                    ];
                }
                usort($data, function ($a, $b) {
                    return $b['orderNum'] <=> $a['orderNum'];
                });
                $data = array_slice($data, 0, 15);
                break;
            case 'all':
                foreach ($classData as $key => $value) {
                    $orderNum = $DB->count("select count(*) from taixue_wangke_order where cid='{$value['cid']}' ");
                    $data[] = [
                        "cid" => $value["cid"],
                        "name" => $value["name"],
                        "orderNum" => (float)$orderNum,
                    ];
                }
                usort($data, function ($a, $b) {
                    return $b['orderNum'] <=> $a['orderNum'];
                });
                $data = array_slice($data, 0, 15);
                foreach ($data as $key => $value) {
                    $data[$key]["orderNum"] = '****' . substr($value["orderNum"], 0, 2);
                }
                break;
            case 'week':
                foreach ($classData as $key => $value) {
                    $orderNum = $DB->count("select count(*) from taixue_wangke_order where cid='{$value['cid']}' and YEARWEEK(addtime, 1) = YEARWEEK(NOW(), 1) ");
                    $data[] = [
                        "cid" => $value["cid"],
                        "name" => $value["name"],
                        "orderNum" => (float)$orderNum,
                    ];
                }
                usort($data, function ($a, $b) {
                    return $b['orderNum'] <=> $a['orderNum'];
                });
                $data = array_slice($data, 0, 15);
                foreach ($data as $key => $value) {
                    $data[$key]["orderNum"] = '****' . substr($value["orderNum"], 0, 2);
                }
                break;
            default:
                foreach ($classData as $key => $value) {
                    $orderNum = $DB->count("select count(*) from taixue_wangke_order where cid='{$value['cid']}' and Date(addtime) = '{$today}' ");
                    $data[] = [
                        "cid" => $value["cid"],
                        "name" => $value["name"],
                        "orderNum" => (float)$orderNum,
                    ];
                }
                usort($data, function ($a, $b) {
                    return $b['orderNum'] <=> $a['orderNum'];
                });
                $data = array_slice($data, 0, 15);
                foreach ($data as $key => $value) {
                    $data[$key]["orderNum"] = '****' . substr($value["orderNum"], 0, 2);
                }
                break;
        }

        exit(json_encode(["code" => 1, "data" => $data]));
        break;
}
$DB->close();



