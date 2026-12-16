<?php

// 批量补刷消费者：只由后台任务（supervisor）以命令行常驻运行
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

include (__DIR__ . '/../confing/common.php');

function connectRedis()
{
    $r = new Redis();
    $r->connect('127.0.0.1', 6379);
    return $r;
}

// 创建 Redis 连接
$redis = connectRedis();
$codeType = 'plbsoid';// 任务唯一标识

$logFilePath = __DIR__ . '/logs/plbs_log.txt';

// 停止：后台任务停止/重启时写下 logs/supervisor.drain（不依赖 pcntl，宝塔默认禁用 pcntl_signal），
// 每取一次任务（blpop 最多等 5 秒）检查一次；收到 SIGTERM/SIGINT 也只置停止标志。处理中的订单做完、释放锁后再退出
function exitRequested()
{
    $flag = __DIR__ . '/logs/supervisor.drain';
    clearstatcache(true, $flag);
    return is_file($flag);
}
$stopping = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $onStop = function () {
        global $stopping;
        $stopping = true;
    };
    foreach ([SIGTERM, SIGINT] as $sig) {
        pcntl_signal($sig, $onStop);
    }
}

// 获取当前时间
function getTimeStamp()
{
    return (new DateTime('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s');
}

// 写入日志：追加写（最新在文件末尾），每条一行；超过 20MB 时把当前文件改名为 .1（覆盖旧的 .1）再写新文件
function writeLog($logContent)
{
    global $logFilePath;

    $line = trim(preg_replace('/\s*[\r\n]+\s*/', ' | ', trim($logContent)), ' |');
    $line = trim(preg_replace('/(\s*\|\s*)?-{10,}(\s*\|\s*)?/', ' | ', $line), ' |');

    clearstatcache(true, $logFilePath);
    if (is_file($logFilePath) && filesize($logFilePath) > 20 * 1024 * 1024) {
        if (!@rename($logFilePath, $logFilePath . '.1')) {
            @unlink($logFilePath . '.1');
            @rename($logFilePath, $logFilePath . '.1');
        }
    }
    if (@file_put_contents($logFilePath, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        echo "无法写入日志文件\r\n";
    }

    // 输出日志内容
    echo $logContent;
}


// 整理日志
function formatLog($oid, $message, $additional = '')
{
    $pid = getmypid();
    $uptime = getTimeStamp();
    return "【" . $pid . "】" . "订单ID：{$oid} {$message}\r\n {$additional} 出队时间：{$uptime}\r\n----------------------------------------\r\n";
}

// 队列剩余数量（取不到不影响主流程）
function queueLeft()
{
    global $redis, $codeType;
    try {
        return "队列池剩余：" . $redis->LLEN($codeType);
    } catch (Throwable $e) {
        return "队列池剩余：未知";
    }
}

// 加锁函数（锁时长须大于上游补刷超时 240s，否则多进程时同一订单可能被重复补刷）
function acquireTaskLock($redis, $taskId, $timeout = 300)
{
    global $codeType;
    $identifier = getmypid() . '-' . uniqid('', true); // 生成唯一标识符
    $lockKey = $codeType . "_taskLock:$taskId";

    // 尝试获取锁
    $acquired = $redis->set($lockKey, $identifier, ['nx', 'ex' => $timeout]);

    // 返回锁的标识符或 false（获取失败）
    return $acquired ? $identifier : false;
}

// 释放锁函数（标识符一致才删除）
function releaseTaskLock($redis, $taskId, $identifier)
{
    global $codeType;
    $lockKey = $codeType . "_taskLock:$taskId";
    $redis->eval("if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end", [$lockKey, $identifier], 1);
}

// 处理任务
function processTask($taskId)
{
    global $DB;

    $oid = (int) trim((string) $taskId);
    if ($oid <= 0) {
        return;
    }
    $row = $DB->get_row("SELECT SQL_NO_CACHE oid,status,dockstatus FROM taixue_wangke_order WHERE oid='$oid'");
    if (!$row) {
        return;
    }

    // 入队后订单可能已退款/取消：不再向上游补刷
    $skipStatus = ['已退款', '已取消', '待支付', '待审核'];
    if (in_array(trim((string) $row['status']), $skipStatus, true) || in_array((string) $row['dockstatus'], ['3', '4'], true)) {
        writeLog(formatLog($oid, "订单状态为「{$row['status']}」（对接状态 {$row['dockstatus']}），不再补刷，跳过。\r\n" . queueLeft()));
        return;
    }

    $result = budanWk($oid);

    if (isset($result["code"]) && $result["code"] === 404) {
        writeLog(formatLog($oid, "失败，上游通讯异常"));
        return;
    }

    if (isset($result["code"]) && $result["code"] === -1) {
        // 上游货源已停用：把订单标成补刷异常，免得一直停在「待重刷」
        if (!empty($result["disabled"])) {
            $DB->query("UPDATE taixue_wangke_order SET `status`='补刷异常', `remarks`='上游货源已停用，补刷已跳过', `uptime`='" . getTimeStamp() . "' WHERE oid='{$oid}' AND `status`='待重刷'");
        }
        writeLog(formatLog($oid, "失败，" . $result["msg"]));
        return;
    }

    $uptime = getTimeStamp();
    $msgType = "[1]";
    // 补刷请求已被上游接受：只改状态；补刷次数已在入队时累加。订单期间被退款/取消则不回写
    $skipSql = "'" . implode("','", $skipStatus) . "'";
    $ok = $DB->query("UPDATE taixue_wangke_order SET `status`='补刷中', `uptime`='{$uptime}' WHERE oid='{$oid}' AND `status` NOT IN ({$skipSql}) AND `dockstatus` NOT IN ('3','4')");

    if ($ok && $DB->affected() > 0) {
        writeLog(formatLog($oid, "成功！{$msgType}\r\n信息：{$result['msg']}\r\n出队时间: {$uptime}\r\n" . queueLeft()));
    } elseif ($ok) {
        writeLog(formatLog($oid, "上游已受理补刷，但订单状态已变更（已退款/取消），未回写。\r\n信息：{$result['msg']}\r\n" . queueLeft()));
    } else {
        writeLog(formatLog($oid, "失败！{$msgType}\r\n信息：{$result['msg']}\r\n出队时间: {$uptime}"));
    }
}

// 异常退出（致命错误等）也释放任务锁，否则该订单要等锁过期才能重试
$currentLock = null;
register_shutdown_function(function () use (&$redis, &$currentLock) {
    if ($currentLock) {
        try {
            releaseTaskLock($redis, $currentLock[0], $currentLock[1]);
        } catch (Throwable $e) {
        }
    }
});

// 取任务：blpop 5 秒超时，超时后检查停止标志再继续
while (!$stopping && !exitRequested()) {
    try {
        $item = $redis->blpop($codeType, 5);
    } catch (Throwable $e) {
        if ($stopping) {
            break;
        }
        writeLog(formatLog('-', "Redis 读取异常：" . $e->getMessage()));
        sleep(3);
        try {
            $redis = connectRedis();
        } catch (Throwable $e2) {
        }
        continue;
    }
    if (empty($item) || !isset($item[1])) {
        continue;
    }
    $taskId = trim((string) $item[1]);
    if ($taskId === '') {
        continue;
    }

    // MySQL 断开（重启、空闲超过 wait_timeout）时先重连；连不上就把任务放回队尾稍后再试，不丢任务
    if (!$DB->ensure()) {
        writeLog(formatLog($taskId, "数据库连接已断开且重连失败，任务已放回队列，稍后重试"));
        try {
            $redis->rPush($codeType, $taskId);
        } catch (Throwable $e) {
        }
        sleep(5);
        continue;
    }

    try {
        $lockIdentifier = acquireTaskLock($redis, $taskId);
        if ($lockIdentifier !== false) {
            $currentLock = [$taskId, $lockIdentifier];
            // 成功获取锁，可以进行队列处理操作
            try {
                processTask($taskId);
            } catch (Throwable $e) {
                writeLog(formatLog($taskId, "处理异常：" . $e->getMessage()));
            }

            // 释放锁
            releaseTaskLock($redis, $taskId, $lockIdentifier);
            $currentLock = null;
        } else {
            // 获取锁失败：该订单正在被其它进程处理
            echo "获取锁失败\r\n----------------------------------------\r\n";
        }
    } catch (Throwable $e) {
        writeLog(formatLog($taskId, "Redis 异常：" . $e->getMessage()));
        try {
            $redis = connectRedis();
        } catch (Throwable $e2) {
        }
        $currentLock = null;
    }

    if ($stopping) {
        break;
    }
    sleep(2);
}

writeLog(formatLog('-', "收到停止指令，已处理完当前任务并退出"));
exit(0);
