<?php
error_reporting(0);
date_default_timezone_set('Asia/Shanghai');

$act = isset($_GET["act"]) ? daddslashes($_GET["act"]) : null;
@header("Content-Type: application/json; charset=UTF-8");
if (!checkRefererHost()) {
    http_response_code(403);
    header("Content-Type: text/plain; charset=utf-8");
    exit("403 Forbidden - Permission Denied");
}
switch ($act) {
    case "login":
        $user = trim(strip_tags(isset($_POST["user"]) ? (string) $_POST["user"] : ""));
        $pass = trim(strip_tags(isset($_POST["pass"]) ? (string) $_POST["pass"] : ""));
        $pass2 = trim(strip_tags(isset($_POST["pass2"]) ? (string) $_POST["pass2"] : ""));
        if ($user == "" || $pass == "") {
            jsonReturn(-1, "账号密码不能为空");
        }
        $row = $DB->get_row("SELECT uid,user,pass,qq FROM taixue_wangke_user WHERE user='" . daddslashes($user) . "' limit 1");
        if (empty($row) || $row["user"] == "") {
            exit("{\"code\":-1,\"msg\":\"代理账号不存在\"}");
        }
        // 密码按字符串严格比较，登录凭证里的账号密码取库里的值（common.php 按库里的值校验）
        if ((string) $pass !== (string) $row["pass"]) {
            exit("{\"code\":-1,\"msg\":\"账号或密码错误\"}");
        }
        if ((int) $row["uid"] === 1) {
            // 安全二次验证密码
            $vrow = $DB->get_row("select * from taixue_wangke_config where v = 'verification'");
            $verification = $vrow ? (string) $vrow["k"] : "";
            if ($pass2 === "") {
                exit("{\"code\":5,\"msg\":\"二次验证失败\"}");
            }
            if ($verification === "" || !hash_equals($verification, $pass2)) {
                exit("{\"code\":-1,\"msg\":\"二次验证失败\"}");
            }
        }
        $session = md5($row["user"] . $row["pass"] . $password_hash);
        $token = authcode($row["uid"] . "\t" . $session, "ENCODE", SYS_KEY);
        // 登录有效期（分钟）没填或不是正数时按 2880 分钟（2 天），否则 cookie 一写出就过期、谁都登录不上
        $login_minutes = (int) $conf["login_etime"];
        set_login_cookie($token, time() + ($login_minutes > 0 ? $login_minutes : 2880) * 60);
        wlog($row["uid"], "登录", daddslashes("登录成功，跳转中" . $conf["sitename"]), "0");

        // 登录地址：查询失败时为空
        $ip_city = "";
        try {
            $ip_city = (string) get_ip_city(real_ip());
        } catch (Throwable $e) {
            $ip_city = "";
        }
        if (!empty($conf["smtp_open_login"])) {
            emailGo($row["uid"], $conf["smtp_user"], "🛡【UID:" . $row["uid"] . "】 登录成功 | 请检查是否为本人", "登录IP：" . real_ip() . "<br />登录地址：" . $ip_city . "<br />登录时间：" . $date . "<hr />登录账号：" . $row['user'] . "<br />登录网站：" . $_SERVER["HTTP_HOST"], (empty($row['qq']) ? $row['user'] : $row['qq']) . '@qq.com', "登录邮件");
        }
        $DB->query("UPDATE taixue_wangke_user SET endtime='$date',endip='" . real_ip() . "',endaddress='" . daddslashes($ip_city) . "' WHERE uid='" . (int) $row["uid"] . "' ");
        exit("{\"code\":1,\"msg\":\"登录成功\"}");
        break;
    case "logout":
        setcookie("admin_tokens", "", time() - 216000,'/');
        @header("Content-Type: text/html; charset=UTF-8");
        exit("<script language='javascript'>window.location.href='index';</script>");
        break;
    case "register":
        if ($conf["user_yqzc"] == "0") {
            jsonReturn(-1, "邀请码注册已关闭，具体开放时间等通知");
        }
        $name = trim(strip_tags(daddslashes($_POST["name"])));
        $user = trim(strip_tags(daddslashes($_POST["user"])));
        $pass = trim(strip_tags(daddslashes($_POST["pass"])));
        $yqm = trim(strip_tags(daddslashes($_POST["yqm"])));
        if ($user == "" || $pass == "" || $name == "" || $yqm == "") {
            exit("{\"code\":-1,\"msg\":\"所有项目不能为空\"}");
        }
        if (!preg_match("/[1-9]([0-9]{4,10})/", $user)) {
            exit("{\"code\":-1,\"msg\":\"账号必须为QQ号\"}");
        }
        if (!is_numeric($user)) {
            exit("{\"code\":-1,\"msg\":\"请正确输入账号\"}");
        }
        if ($DB->get_row("select uid from taixue_wangke_user where user='" . $user . "' ")) {
            exit("{\"code\":-1,\"msg\":\"该账号已存在\"}");
        }
        if ($DB->get_row("select uid from taixue_wangke_user where name='" . $name . "' ")) {
            exit("{\"code\":-1,\"msg\":\"该昵称已存在\"}");
        }
        if (strlen($pass) < 6) {
            exit("{\"code\":-1,\"msg\":\"密码最少为6位数\"}");
        }
        $a = $DB->get_row("select uid,yqm,yqprice from taixue_wangke_user where yqm='" . $yqm . "' ");
        if (!$a) {
            exit("{\"code\":-1,\"msg\":\"邀请码不存在\"}");
        }
        if ($a["yqprice"] == "") {
            exit("{\"code\":-1,\"msg\":\"当前邀请码未设置邀请费率\"}");
        }
        $clientip = real_ip();
        $ip = $DB->count("select ip from taixue_wangke_log where type='邀请码注册商户' and addtime>'" . $jtdate . "' and ip='" . $clientip . "' ");
        if ($ip > 1) {
            exit("{\"code\":-1,\"msg\":\"同一个IP同一天最多只能注册1次\"}");
        }
        if ($DB->query("insert into taixue_wangke_user (uuid,name,user,pass,addprice,addtime) values ('" . $a["uid"] . "','" . $name . "','" . $user . "','" . $pass . "','" . $a["yqprice"] . "','" . $date . "')")) {
            wlog($a["uid"], "邀请码注册商户", "成功邀请昵称为[" . $name . "],账号为[" . $user . "]的靓仔注册成功！还望再接再厉！", "0");
            exit("{\"code\":1,\"msg\":\"注册成功！\"}");
        } else {
            exit("{\"code\":-1,\"msg\":\"未知异常\"}");
        }
        break;
    case "connect":
        $res = $Oauth->login("qq");
        if (isset($res["code"]) && $res["code"] == 0) {
            $result = ["code" => 0, "url" => $res["url"]];
        } else {
            if (isset($res["code"])) {
                $result = ["code" => -1, "msg" => $res["msg"]];
            } else {
                $result = ["code" => -1, "msg" => "快捷登录接口请求失败"];
            }
        }
        exit(json_encode($result));
        break;
}

// 以下操作必须登录
if ($islogin != 1) {
    exit("{\"code\":-10,\"msg\":\"请先登录\"}");
}
switch ($act) {
    case "get1":
        $cid = trim(strip_tags(daddslashes(isset($_POST["cid"]) ? $_POST["cid"] : "")));
        $userinfo = daddslashes(isset($_POST["userinfo"]) ? $_POST["userinfo"] : "");
        $hash = daddslashes(isset($_POST["hash"]) ? $_POST["hash"] : "");
        $rs = $DB->get_row("select * from taixue_wangke_class where cid='" . $cid . "' limit 1 ");
        if (empty($rs)) {
            exit("{\"code\":-1,\"msg\":\"商品不存在\"}");
        }
        $kms = str_replace(array("\r\n", "\r", "\n"), " ", $userinfo);
        $info = $kms;
        $key = "AES_Encryptwords";
        $iv = "0123456789abcdef";
        $hash = openssl_decrypt($hash, "aes-128-cbc", $key, 0, $iv);
        if (empty($_SESSION["addsalt"]) || $hash != $_SESSION["addsalt"]) {
            exit("{\"code\":-1,\"msg\":\"验证失败，请刷新页面重试\"}");
        }
        $str = merge_spaces(trim($info));
        $userinfo2 = explode(" ", $str);
        $result = getWk($rs, $userinfo2);
        if (!is_array($result)) {
            $result = array("code" => -1, "msg" => "查课失败");
        }
        $userinfo3 = trim($userinfo2[0] . " " . (isset($userinfo2[1]) ? $userinfo2[1] : "") . " " . (isset($userinfo2[2]) ? $userinfo2[2] : ""));
        $result["userinfo"] = $userinfo3;
        wlog((int) $userrow["uid"], "查课", daddslashes($rs["name"]) . "-查课信息：" . $userinfo3, 0);
        exit(json_encode($result));
        break;
    case "add_pl":
        $uid = (int) $userrow["uid"];
        $cid = trim(strip_tags(daddslashes(isset($_POST["cid"]) ? $_POST["cid"] : "")));
        $lines = isset($_POST["userinfo"]) ? $_POST["userinfo"] : array();
        if (!is_array($lines)) {
            $lines = preg_split('/\r\n|\r|\n/', (string) $lines);
        }
        if ($cid === "") {
            exit("{\"code\":-1,\"msg\":\"请选择课程\"}");
        }
        $rs = $DB->get_row("select * from taixue_wangke_class where cid='" . $cid . "' limit 1 ");
        if (empty($rs) || $rs["status"] != 1) {
            exit("{\"code\":-1,\"msg\":\"商品不存在或已下架\"}");
        }
        // 价格与网页下单（apiadmin.php 的 add）一致：费率 + 密价
        if ($rs["yunsuan"] == "*") {
            $danjia = round($rs["price"] * $userrow["addprice"], 20);
        } elseif ($rs["yunsuan"] == "+") {
            $danjia = round($rs["price"] + $userrow["addprice"], 20);
        } else {
            $danjia = round($rs["price"] * $userrow["addprice"], 20);
        }
        $mijia = $DB->get_row("select * from taixue_wangke_mijia where uid='" . $uid . "' and cid='" . $cid . "' ");
        if ($mijia) {
            if ($mijia["mode"] == 0) {
                $danjia = round($danjia - $mijia["price"], 20);
                if ($danjia <= 0) {
                    $danjia = 0;
                }
            } elseif ($mijia["mode"] == 1) {
                $danjia = round(($rs["price"] - $mijia["price"]) * $userrow["addprice"], 20);
                if ($danjia <= 0) {
                    $danjia = 0;
                }
            } elseif ($mijia["mode"] == 2) {
                $danjia = $mijia["price"];
                if ($danjia <= 0) {
                    $danjia = 0;
                }
            }
        }
        if ($danjia == 0 || $userrow["addprice"] < 0.01) {
            exit("{\"code\":-1,\"msg\":\"大佬，我得罪不起您，我小本生意，有哪里得罪之处，还望多多包涵\"}");
        }
        $danjia = $danjia < 0.001 ? 0.001 : sprintf("%.3f", $danjia);

        // 解析：每行「学校 账号 密码 课程...」或「账号 密码 课程...」，空行跳过
        if (count($lines) > 1000) {
            exit("{\"code\":-1,\"msg\":\"单次最多提交1000行\"}");
        }
        $items = array();
        $lineNo = 0;
        foreach ($lines as $line) {
            $lineNo++;
            if (!is_scalar($line)) {
                continue;
            }
            $line = trim(str_replace("\xE3\x80\x80", " ", (string) $line));
            if ($line === "") {
                continue;
            }
            $parts = preg_split('/\s+/', $line, -1, PREG_SPLIT_NO_EMPTY);
            $n = is_array($parts) ? count($parts) : 0;
            // 第一段含中文即学校；全英文学校名要求至少4段、第一段不是纯数字、第三段（按"有学校"算的密码）不含中文
            $hasSchool = false;
            if ($n > 0) {
                if (preg_match("/[\x7f-\xff]/", $parts[0])) {
                    $hasSchool = true;
                } elseif ($n >= 4 && !ctype_digit($parts[0]) && !preg_match("/[\x7f-\xff]/", $parts[2])) {
                    $hasSchool = true;
                }
            }
            if ($hasSchool) {
                $minParts = 4;
                $pi = 3;
            } else {
                $minParts = 3;
                $pi = 2;
            }
            if ($n < $minParts) {
                exit("{\"code\":-1,\"msg\": \"第" . $lineNo . "行格式错误，请修改后重新提交！！！\"}");
            }
            $school = $hasSchool ? $parts[0] : "自动识别";
            $uname = $parts[$pi - 2];
            $upass = $parts[$pi - 1];
            if (preg_match("/[\x7f-\xff]/", $upass)) {
                exit("{\"code\":-1,\"msg\": \"第" . $lineNo . "行格式错误，请修改后重新提交！！！\"}");
            }
            for ($j = $pi; $j < $n; $j++) {
                $items[] = array("school" => $school, "user" => $uname, "pass" => $upass, "kcname" => $parts[$j], "dup" => false);
            }
        }
        if (count($items) == 0) {
            exit("{\"code\":-1,\"msg\":\"没有可提交的内容\"}");
        }
        if (count($items) > 1000) {
            exit("{\"code\":-1,\"msg\":\"单次最多提交1000门课程\"}");
        }

        // 重复订单（本批内重复，或该代理已有未退款/未取消的同账号同课程订单）不扣费
        $seen = array();
        $chargeCnt = 0;
        foreach ($items as $k => $it) {
            $dupKey = md5($it["school"] . "\0" . $it["user"] . "\0" . $it["pass"] . "\0" . $it["kcname"]);
            $dup = isset($seen[$dupKey]);
            if (!$dup) {
                $dup = (bool) $DB->get_row("select oid from taixue_wangke_order where uid='" . $uid . "' and cid='" . (int) $rs["cid"] . "' and school='" . daddslashes($it["school"]) . "' and user='" . daddslashes($it["user"]) . "' and pass='" . daddslashes($it["pass"]) . "' and kcname='" . daddslashes($it["kcname"]) . "' and dockstatus<>'3' and dockstatus<>'4' and status not in ('已退款','已取消') limit 1 ");
            }
            $seen[$dupKey] = true;
            $items[$k]["dup"] = $dup;
            if (!$dup) {
                $chargeCnt++;
            }
        }
        $money = $chargeCnt * $danjia;
        if ($userrow["money"] < $money) {
            exit("{\"code\":-1,\"msg\": \"余额不足！\"}");
        }

        $runner_platform = isset($rs["runner_platform"]) ? trim($rs["runner_platform"]) : "";
        $runner_status = $runner_platform ? "queued" : "";
        $dockstatus_new = $runner_platform ? "98" : order_dockstatus($rs["docking"]);
        $ptname = daddslashes($rs["name"]);
        $noun = daddslashes($rs["noun"]);
        $okCnt = 0;
        $dupCnt = 0;
        $failCnt = 0;
        $noMoney = false;
        foreach ($items as $it) {
            $school = daddslashes($it["school"]);
            $user = daddslashes($it["user"]);
            $pass = daddslashes($it["pass"]);
            $kcname = daddslashes($it["kcname"]);
            if ($it["dup"]) {
                // 重复订单只记录（dockstatus=3，不对接），费用记 0，避免退款时凭空加款
                $fees = "0";
                $dockstatus = "3";
                $rp = "";
                $rst = "";
            } else {
                if (!money_deduct($uid, $danjia)) {
                    $noMoney = true;
                    break;
                }
                $fees = $danjia;
                $dockstatus = $dockstatus_new;
                $rp = daddslashes($runner_platform);
                $rst = $runner_status;
            }
            $is = $DB->query("insert into taixue_wangke_order (uid,cid,hid,ptname,school,name,user,pass,kcid,kcname,courseEndTime,fees,noun,miaoshua,addtime,ip,dockstatus,runner_platform,runner_status) values ('" . $uid . "','" . (int) $rs["cid"] . "','" . (int) $rs["docking"] . "','" . $ptname . "','" . $school . "','','" . $user . "','" . $pass . "','','" . $kcname . "','','" . $fees . "','" . $noun . "','0','" . $date . "','" . $clientip . "','" . $dockstatus . "','" . $rp . "','" . $rst . "') ");
            if (!$is) {
                if (!$it["dup"]) {
                    // 插入失败，退回刚扣的费用
                    $DB->query("update taixue_wangke_user set money=money+" . $danjia . " where uid='" . $uid . "' limit 1 ");
                }
                $failCnt++;
                continue;
            }
            if ($it["dup"]) {
                $dupCnt++;
            } else {
                wlog($uid, "批量提交", " " . $ptname . " " . $school . " " . $user . " " . $pass . " " . $kcname . " ", -1 * $danjia);
                $okCnt++;
            }
        }
        if ($okCnt == 0 && $dupCnt == 0) {
            exit(json_encode(array("code" => -1, "msg" => $noMoney ? "余额不足！" : "提交失败，请稍后重试")));
        }
        $msg = "成功提交 " . $okCnt . " 门课程,扣费" . round($okCnt * $danjia, 3) . "元！！！";
        if ($dupCnt > 0) {
            $msg .= "另有 " . $dupCnt . " 门重复订单，已记录为重复下单，未扣费。";
        }
        if ($noMoney) {
            $msg .= "余额不足，剩余课程未提交。";
        }
        if ($failCnt > 0) {
            $msg .= $failCnt . " 门提交失败，已退回费用。";
        }
        exit(json_encode(array("code" => 1, "msg" => $msg)));
        break;
    case "loglist1":
        $page = (int) (isset($_POST["page"]) ? $_POST["page"] : 1);
        if ($page < 1) {
            $page = 1;
        }
        if ($page > 100000) {
            $page = 100000;
        }
        $types = trim(strip_tags(daddslashes(isset($_POST["types"]) ? trim($_POST["types"]) : "")));
        $qq = trim(strip_tags(daddslashes(isset($_POST["qq"]) ? trim($_POST["qq"]) : "")));
        $pagesize = 20;
        $pageu = ($page - 1) * $pagesize;
        if ((int) $userrow["uid"] !== 1) {
            $sql1 = "where uid='" . (int) $userrow["uid"] . "'";
        } else {
            $sql1 = "where 1=1";
        }
        $sql2 = " and type='批量提交'";
        $sql3 = "";
        if ($types != "") {
            if ($types == "1") {
                $sql3 = " and text like '%" . $qq . "%' ";
            } elseif ($types == "2") {
                $sql3 = " and money like '%" . $qq . "%' ";
            } elseif ($types == "3") {
                $sql3 = " and addtime='" . $qq . "' ";
            }
        }
        $sql = $sql1 . $sql2 . $sql3;
        $a = $DB->query("select * from taixue_wangke_log " . $sql . " order by id desc limit  " . $pageu . "," . $pagesize . " ");
        $count1 = $DB->count("select count(*) from taixue_wangke_log " . $sql . " ");
        $list = array();
        while ($row = $DB->fetch($a)) {
            $list[] = $row;
        }
        $last_page = ceil($count1 / $pagesize);
        $data = array("code" => 1, "data" => $list, "current_page" => $page, "last_page" => $last_page);
        exit(json_encode($data));
        break;
}
