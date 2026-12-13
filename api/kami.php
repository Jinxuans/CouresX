<?php

$root = $_SERVER['DOCUMENT_ROOT'];
include($root . '/confing/common.php');

// 安全权限控制
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($userrow)) {
    exit("你想干啥？");
}

$date = (new DateTime('now', new DateTimeZone('Asia/Shanghai')))->format("Y-m-d H:i:s--u");

function is_admin()
{
    global $userrow;
    if (empty($userrow["uid"]) || (string)$userrow["uid"] !== '1') {
        http_response_code(403);
        header("Content-Type: text/plain; charset=utf-8");
        exit("403 Forbidden - Permission Denied");
    }
}

// 取一个 POST 字符串参数（去标签、转义），不存在返回空串
function kami_post($key)
{
    if (!isset($_POST[$key]) || is_array($_POST[$key])) {
        return '';
    }
    return trim(strip_tags(daddslashes($_POST[$key])));
}

// 金额转成不带多余 0 的数字字符串（0.100000 -> 0.1）
function kami_money($price)
{
    $s = sprintf('%.6F', (float)$price);
    return rtrim(rtrim($s, '0'), '.');
}

// 时间转换工具
function dateTime($time,$type=null){
    // 转换成秒
    if(!empty($type)){
        return DateTime::createFromFormat("Y-m-d H:i:s--u", $time)->setTimezone(new DateTimeZone('Asia/Shanghai'))->format("U.u");
    }
    // 转换成格式化的日期时间
    return DateTime::createFromFormat('U.u', sprintf("%.6F", $time))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format("Y-m-d H:i:s--u");
}

// 卡密过期检测
function kami_endV(){
    global $DB;
    $DB->query("update taixue_wangke_kami set status='2' where status NOT IN ('0', '2') and endtime IS NOT NULL and endtime <> '' and endtime < NOW()  ");
    return;
}

$act = isset($_GET['act']) ? daddslashes($_GET['act']) : null;

switch ($act) {
    // 卡密列表（含卡号，仅站长可看）
    case 'kamilist':
        is_admin();
        $cx = isset($_POST['cx']) && is_array($_POST['cx']) ? $_POST['cx'] : [];
        $page = isset($_POST['page']) ? (int)$_POST['page'] : 1;
        if ($page < 1) {
            $page = 1;
        }
        $pagesize = isset($cx['pagesize']) ? (int)$cx['pagesize'] : 25;
        if ($pagesize < 1) {
            $pagesize = 25;
        }
        if ($pagesize > 1000) {
            $pagesize = 1000;
        }
        $pageu = ($page - 1) * $pagesize; //当前界面

        kami_endV();

        $result = $DB->query("select * from taixue_wangke_kami order by id desc limit $pageu,$pagesize ");

        $data = [];

        if ($result) {
            while ($row = $DB->fetch($result)) {
                $data[] = $row;
            }

            $count = $DB->count("select count(*) from taixue_wangke_kami");
            $last_page = ceil($count / $pagesize); //取最大页数

            $responseData = ["code" => 1, "data" => $data, "last_page" => (int)$last_page, 'count' => (int)$count, 'pagesize' => (int)$pagesize, "current_page" => (int)$page];
        } else {
            $responseData = ["code" => -1, "msg" => '获取失败'];
        }
        exit(json_encode($responseData));
        break;
        // 卡密生成
    case 'km_sc':
        is_admin();
        $codeKey = kami_post('codeKey'); // 加密钥匙
        $num = (int)kami_post('num'); // 生成数量
        $price = (float)kami_post('price'); // 每个金额
        $endtime = kami_post('endtime'); // 过期时间
        $endtime = !empty($endtime)?dateTime((float)$endtime / 1000):'';
        $onlynum = (int)kami_post('onlynum'); // 当前批次卡密每个代理可领数量
        $onlynum = $onlynum > 0 ? (string)$onlynum : '';

        if ($codeKey === '') {
            exit(json_encode(["code" => -1, "msg" => "请输入加密密钥"]));
        }
        if ($price <= 0) {
            exit(json_encode(["code" => -1, "msg" => "请输入正确的金额"]));
        }
        if ($num < 1 || $num > 9999) {
            exit(json_encode(["code" => -1, "msg" => "生成数量为 1-9999"]));
        }

        $generator = new CardGenerator($codeKey);

        $cards = $generator->generateCard($price, $num);
        $cardsData = [];

        foreach ($cards as $card) {
            $amount = $generator->decryptAmount($card['encryptedAmount']);
            if ($amount === false || (float)$amount <= 0) {
                continue;
            }
            $amount = kami_money($amount);
            $ok = $DB->query(" insert into taixue_wangke_kami (codeKey,code,price,onlynum,status,addtime,endtime) values ('{$codeKey}','{$card['code']}','{$amount}','{$onlynum}','1','{$date}','{$endtime}') ");
            if ($ok) {
                $cardsData[] = ["code" => $card['code'], "price" => $amount];
            }
        }

        if (count($cardsData)  > 0) {
            exit(json_encode(["code" => 1, "msg" => "生成成功", "num" => count($cardsData)]));
        } else {
            exit(json_encode(["code" => -1, "msg" => "生成失败"]));
        }

        break;
        // 卡密信息更新
    case 'kami_up':
        is_admin();
        $id = (int)kami_post('id');
        $data = isset($_POST['data']) && is_array($_POST['data']) ? daddslashes($_POST['data']) : [];
        $status = isset($data['status']) ? (string)$data['status'] : '';
        if ($id <= 0 || !in_array($status, ['0', '1', '2'], true) || !isset($data['price']) || (float)$data['price'] <= 0) {
            exit(json_encode(["code" => -1, "msg" => "参数错误"]));
        }
        $price = kami_money($data['price']);
        $codeKey = isset($data['codeKey']) ? trim(strip_tags($data['codeKey'])) : '';
        $DB->query("update taixue_wangke_kami set status = '{$status}' ,price = '{$price}' ,codeKey = '{$codeKey}', upTime = '{$date}' where id = '{$id}' ");
        exit(json_encode(["code" => 1, "id" => "$id"]));
        break;
        // 卡密删除
    case 'kami_del':
        is_admin();
        $sex = isset($_POST['sex']) && is_array($_POST['sex']) ? $_POST['sex'] : [];
        $deletedIds = [];
        foreach ($sex as $id) {
            $id = (int)$id;
            if ($id <= 0) {
                continue;
            }
            $result = $DB->query("DELETE FROM taixue_wangke_kami WHERE id='{$id}'");
            if (!$result) {
                $deletedIds[] = $id;
            }
        }
        if (count($deletedIds) > 0) {
            exit(json_encode(["code" => -1, "msg" => "删除失败", "failed_ids" => implode(",", $deletedIds)]));
        } else {
            exit(json_encode(["code" => 1, "msg" => "删除成功"]));
        }
        break;
        // 卡密使用验证
    case 'kami_v':
        kami_endV();
        $type = kami_post('type');
        $code = kami_post('kamiCode');
        $uid = (int)$userrow['uid'];
        $kami = $DB->get_row("select * from taixue_wangke_kami where code = '{$code}' limit 1 ");
        if (!$kami) {
            exit(json_encode(["code" => -1, "msg" => "卡密不存在！"]));
        }
        if ($kami["status"] !== '1') {
            if ($kami["status"] === '2') {
                exit(json_encode(["code" => -1, "msg" => "卡密已过期！"]));
            }
            exit(json_encode(["code" => -1, "msg" => "卡密已被使用！"]));
        }

        // 批次领取数量限制：预检和兑换都要检查
        $batchTime = $DB->escape($kami['addtime']);
        $batchMax = (int)$kami['onlynum'];
        if ($batchMax > 0) {
            $aa = (int)$DB->count("select COUNT(*) from taixue_wangke_kami where user_uid = '{$uid}' and addtime = '{$batchTime}' and status = '0' ");
            if ($aa >= $batchMax) {
                exit(json_encode(["code" => -1, "msg" => "当前批次卡密已不能领取！"]));
            }
        }

        if (!$type) {
            exit(json_encode(["code" => 2, "msg" => "卡密可用！","price"=>$kami["price"]]));
        }

        $price = (float)$kami['price'];
        if ($price <= 0) {
            exit(json_encode(["code" => -1, "msg" => "卡密金额异常！"]));
        }
        $priceStr = kami_money($price);
        $b = $DB->get_row("select uid,user from taixue_wangke_user where uid='{$uid}' limit 1 ");
        if (!$b) {
            exit(json_encode(["code" => -1, "msg" => "用户不存在！"]));
        }
        $buser = $DB->escape($b['user']);

        // 先原子地占用卡密（status 1 -> 0），只有占用成功的那一个请求才能加款
        $DB->query("update taixue_wangke_kami set status='0',user='{$buser}',user_uid='{$uid}',usetime='{$date}' where code = '{$code}' and status='1' ");
        if ($DB->affected() != 1) {
            exit(json_encode(["code" => -1, "msg" => "卡密已被使用！"]));
        }

        // 占用后再复核批次领取数量（并发领取同批次多张时，超出的回滚占用）
        if ($batchMax > 0) {
            $aa = (int)$DB->count("select COUNT(*) from taixue_wangke_kami where user_uid = '{$uid}' and addtime = '{$batchTime}' and status = '0' ");
            if ($aa > $batchMax) {
                $DB->query("update taixue_wangke_kami set status='1',user='',user_uid='',usetime='' where code = '{$code}' and status='0' and user_uid='{$uid}' ");
                exit(json_encode(["code" => -1, "msg" => "当前批次卡密已不能领取！"]));
            }
        }

        // 相对加款
        $DB->query("update taixue_wangke_user set money = money + {$priceStr},zcz = zcz + {$priceStr} where uid='{$uid}' limit 1 ");
        if ($DB->affected() != 1) {
            $DB->query("update taixue_wangke_kami set status='1',user='',user_uid='',usetime='' where code = '{$code}' and status='0' and user_uid='{$uid}' ");
            exit(json_encode(["code" => -1, "msg" => "充值失败，请重试！"]));
        }

        $codeEsc = $DB->escape($kami['code']);
        $hostEsc = $DB->escape($_SERVER['HTTP_HOST']);
        $ipEsc = $DB->escape($clientip);
        $DB->query(" insert into taixue_wangke_pay ( out_trade_no,status,type,uid,num,addtime,endtime,name,money,ip,domain ) values ( '{$codeEsc}','1','卡密','{$uid}','{$priceStr}','{$date}','{$date}','卡密充值-{$priceStr}','{$priceStr}','{$ipEsc}','{$hostEsc}' ) ");
        wlog($uid, "卡密充值", "成功充值：{$priceStr}", $priceStr);
        exit(json_encode(["code" => 1, "msg" => "充值成功！", "data" => ["uid" => $uid, "user" => $b['user']]]));
        break;
    default:
        // 请求参数值限制
        exit("你想干啥？");
        break;
}
