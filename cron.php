<?php
include('confing/common.php');
$act=isset($_GET['act'])?daddslashes($_GET['act']):null;

// 不再下单/同步的订单状态（已取消、已退款、未支付、待审核）
$cronSkip = ['已取消', '已退款', '待支付', '待审核'];
$cronSkipSql = "'" . implode("','", $cronSkip) . "'";

// 同一类任务不允许重叠运行（非阻塞文件锁）：add/add2/ziying 都会向上游下单，共用一把锁；同步类按 act 各一把
function cron_run_lock($act)
{
    $name = in_array($act, ['add', 'add2', 'ziying'], true) ? 'submit' : preg_replace('/[^a-z0-9]/i', '', $act);
    $dir = __DIR__ . '/redis/logs';
    if (!is_dir($dir) || !is_writable($dir)) {
        $dir = sys_get_temp_dir();
    }
    $fp = @fopen($dir . '/cron_' . $name . '.lock', 'c');
    if (!$fp) {
        // 锁文件打不开时不阻塞任务（下单仍有按订单的 Redis 锁兜底）
        return true;
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false;
    }
    return $fp;
}

// 按订单的下单锁：与 redis_addchu 消费者使用同一个 Redis 键，避免两边同时提交同一订单；没有 Redis 时只靠文件锁
function cron_task_lock($oid)
{
    static $redis = null;
    static $tried = false;
    if (!$tried) {
        $tried = true;
        try {
            if (class_exists('Redis')) {
                $r = new Redis();
                if ($r->connect('127.0.0.1', 6379, 2)) {
                    $redis = $r;
                }
            }
        } catch (Throwable $e) {
            $redis = null;
        }
    }
    if (!$redis) {
        return ['ok' => true, 'redis' => null, 'id' => ''];
    }
    $id = getmypid() . '-' . uniqid('', true);
    try {
        $got = $redis->set('addoid_taskLock:' . $oid, $id, ['nx', 'ex' => 300]);
    } catch (Throwable $e) {
        return ['ok' => true, 'redis' => null, 'id' => ''];
    }
    return ['ok' => (bool) $got, 'redis' => $redis, 'id' => $id];
}

function cron_task_unlock($lock, $oid)
{
    if (empty($lock['ok']) || empty($lock['redis'])) {
        return;
    }
    try {
        $lock['redis']->eval("if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end", ['addoid_taskLock:' . $oid, $lock['id']], 1);
    } catch (Throwable $e) {
    }
}

// 提交一个订单到上游并回写。$expect 是该订单应处于的 dockstatus（add 为 0，add2 为 2）；返回 true 表示提交成功
function cron_submit($b, $expect)
{
    global $DB, $cronSkipSql, $cronSkip;
    $oid = (int) $b['oid'];
    $expectSql = "'" . implode("','", $expect) . "'";

    $lock = cron_task_lock($oid);
    if (!$lock['ok']) {
        return false; // 消费者正在处理这个订单
    }
    // 加锁后重新读订单：期间被处理/退款/取消的不再提交
    $cur = $DB->get_row("select oid,dockstatus,status from taixue_wangke_order where oid='{$oid}'");
    if (empty($cur) || !in_array((string) $cur['dockstatus'], $expect, true) || in_array(trim((string) $cur['status']), $cronSkip, true)) {
        cron_task_unlock($lock, $oid);
        return false;
    }

    $result = addWk($oid);
    $now = sync_now();
    $ok = false;
    if (isset($result['code']) && $result['code'] == '1') {
        $yid = $DB->escape(isset($result['yid']) ? (string) $result['yid'] : '');
        // 保持订单自己的 hid；只在订单仍是待对接状态时回写
        $DB->query("update taixue_wangke_order set `status`='进行中',`dockstatus`=1,`yid`='{$yid}',`remarks`='订单已录入服务器，等待进程自动开始',`uptime`='{$now}' where oid='{$oid}' and `dockstatus` in ({$expectSql}) and `status` not in ({$cronSkipSql})");
        $ok = true;
    } elseif (!empty($result['disabled'])) {
        $DB->query("update taixue_wangke_order set `status`='货源已停用',`dockstatus`=2,`remarks`='上游货源已停用，已跳过下单',`uptime`='{$now}' where oid='{$oid}' and `dockstatus` in ({$expectSql}) and `status` not in ({$cronSkipSql})");
    } else {
        // 失败也刷新 uptime：add2 按 uptime 轮转，一个一直失败的订单不会卡住其它订单
        $remarks = $DB->escape(order_fail_remarks(isset($result['msg']) ? $result['msg'] : ''));
        $DB->query("update taixue_wangke_order set `dockstatus`=2,`remarks`='{$remarks}',`uptime`='{$now}' where oid='{$oid}' and `dockstatus` in ({$expectSql}) and `status` not in ({$cronSkipSql})");
    }
    cron_task_unlock($lock, $oid);
    return $ok;
}

// 同步进度：每个订单取一次上游列表，只回写它自己（只写这个 oid）
function cron_sync($sql)
{
    global $DB;
    $a = $DB->query($sql);
    if (!$a) {
        echo "no</br>";
        return;
    }
    while ($b = $DB->fetch($a)) {
        $result = processCx($b['oid']);
        if (isset($result['code']) && ($result['code'] === 404 || $result['code'] === -1)) {
            echo "no</br>";
            continue;
        }
        $r = syncOrderProgress($b, $result);
        echo ($r['code'] >= 1 && $r['code'] <= 3 ? "ok" : "no") . "</br>";
    }
}

$runLock = null;
if ($act === 'add' || $act === 'add2' || $act === 'ziying' || in_array($act, ['update', 'update2', 'update3', 'update4', 'update5'], true)) {
    @set_time_limit(0);
    $runLock = cron_run_lock($act);
    if ($runLock === false) {
        echo "上一次任务还在运行，已跳过";
        exit();
    }
}

if($act=='add'){//执行对接
	$a=$DB->query("select * from taixue_wangke_order where dockstatus='0' and status not in ({$cronSkipSql}) order by oid asc");
	while($b=$DB->fetch($a)){
		// 每个订单单独判断和提交，结果不会带到下一个订单
		if($b['user']=="1" || $b['user']==""){
			 $DB->query("update taixue_wangke_order set `status`='请检查账号',`dockstatus`=2 where oid='{$b['oid']}' and `dockstatus`='0' ");
		}elseif($b['school']==""){
			 $DB->query("update taixue_wangke_order set `status`='请检查学校名字',`dockstatus`=2 where oid='{$b['oid']}' and `dockstatus`='0' ");
		}else{
			if(cron_submit($b, ['0'])){
				echo 'ok';
			}
		}
	}

}elseif($act=='add2'){//执行对接2号：重试对接失败的订单（按上次尝试时间轮转，每次取最久没试过的一个）
	$b=$DB->get_row("select * from taixue_wangke_order where dockstatus='2' and status not in ({$cronSkipSql},'请检查账号','请检查学校名字') and (runner_status is null or runner_status not in ('failed','manual_required')) order by uptime asc, oid asc limit 1 ");
	if(empty($b)){
		echo 'no';
	}elseif(cron_submit($b, ['2'])){
		echo 'ok';
	}else{
		echo 'no';
	}

}elseif($act=='ziying'){//自营订单处理
	$b=$DB->get_row("select * from taixue_wangke_order where dockstatus='99' and status='待处理' order by uptime asc, oid asc limit 1 ");
	if(empty($b)){
		echo 'no';
	}else{
		$oid=(int)$b['oid'];
		$lock=cron_task_lock($oid);
		if(!$lock['ok']){
			echo 'no';
		}else{
			$result=addWk($b['oid']);
			if(isset($result['code']) && $result['code']=='1'){
				echo 'ok';
				$DB->query("update taixue_wangke_order set `hid`='0',`status`='进行中' where oid='{$oid}' and `dockstatus`='99' and `status`='待处理' ");//对接成功
			}else{
				echo 'no';
				$DB->query("update taixue_wangke_order set `uptime`='".sync_now()."' where oid='{$oid}' and `dockstatus`='99' and `status`='待处理' ");
			}
			cron_task_unlock($lock,$oid);
		}
	}

}elseif($act=='update'){//同步进行中
	cron_sync("select * from taixue_wangke_order where dockstatus=1 and status='进行中'  order by oid desc");
}elseif($act=='update2'){//同步补刷中
	cron_sync("select * from taixue_wangke_order where dockstatus=1 and status='补刷中' order by oid desc");
}elseif($act=='update3'){//获取源ID
	cron_sync("select * from taixue_wangke_order where oid>'30000' and dockstatus='1' and yid='' order by oid desc ");
}elseif($act=='update4'){//同步进行中
	cron_sync("select * from taixue_wangke_order where dockstatus=1 and status='进行中' ");
}elseif($act=='update5'){//同步待处理
	cron_sync("select * from taixue_wangke_order where dockstatus='1' and status='待处理' order by oid desc");
}


?>
