<?php
include('../confing/common.php');

// 访问验证（命令行由 supervisor.php 在本机调用，跳过）
if (PHP_SAPI !== 'cli') {
    $nowUseIP = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';

    if(empty($conf["serverIP_type"])){
        // 只允许本机访问：回环地址、本站服务器地址，或站点配置的域名（SERVER_NAME，非请求头）解析出的地址
        $localIPs = ['127.0.0.1', '::1'];
        if (!empty($_SERVER['SERVER_ADDR'])) {
            $localIPs[] = $_SERVER['SERVER_ADDR'];
        }
        if (!empty($_SERVER['SERVER_NAME'])) {
            $localIPs[] = gethostbyname($_SERVER['SERVER_NAME']);
        }
        if (!in_array($nowUseIP, $localIPs, true)) {
            echo "【-1】你在干什么\r\n";
            exit();
        }
    }else{
        // 只接受「绑定安全账户」（serverIP_uid）的 uid + key
        $reqUid = isset($_GET["uid"]) && is_scalar($_GET["uid"]) ? (int)$_GET["uid"] : 0;
        $reqKey = isset($_GET["key"]) && is_scalar($_GET["key"]) ? trim((string)$_GET["key"]) : '';
        if($reqUid <= 0){
            echo "参数不足 - 未携带uid";
            exit();
        }
        if($reqKey === ''){
            echo "参数不足 - 未携带key";
            exit();
        }
        $boundUid = isset($conf["serverIP_uid"]) ? (int)$conf["serverIP_uid"] : 0;
        if($boundUid <= 0 || $reqUid !== $boundUid){
            echo "uid不是绑定的安全账户";
            exit();
        }
        $uid_key = $DB->get_row("select `key` from taixue_wangke_user where uid='{$boundUid}' limit 1 ");
        if(empty($uid_key)){
            echo "uid不存在";
            exit();
        }
        if(empty($uid_key["key"])){
            echo "当前uid未开通key";
            exit();
        }
        if(!hash_equals(trim((string)$uid_key["key"]), $reqKey)){
            echo "key错误";
            exit();
        }
    }
}

$redis = new Redis();
$redis->connect("127.0.0.1", "6379");

// 检查 Redis 连接情况
if ($redis->ping()) {
    echo "Redis 连接正常！\r\n";
} else {
    echo "Redis 连接失败！\r\n";
}

$queueLength = $redis->LLEN('addoid');

if ($queueLength == 0) {
    $i = 0;
    // 从数据库中查询待对接的订单并加入队列
    $orders = $DB->query("select oid from taixue_wangke_order where dockstatus='0' and status NOT IN ('已学习','已完成', '已考试', '已退款', '已取消','待支付','待审核') order by oid asc");
    if ($orders) {
        while ($order = $DB->fetch($orders)) {
            // 加到队尾（消费者从队头取）：先下的单先提交
            $redis->rPush("addoid", $order['oid']);
            $i++;
        }
    }

    echo "入队成功！本次入队订单共计：{$i}条\r\n";
} else {
    echo "入队失败！队列池还有：{$queueLength}条订单正在执行\r\n";
}
?>
