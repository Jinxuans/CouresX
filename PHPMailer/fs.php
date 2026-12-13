<?php
/**
 * 邮件发送（常驻命令行任务，由 redis/supervisor.php 托管，也可手动 `php PHPMailer/fs.php` 运行）
 *
 * 邮件由 emailGo() 以 status=0 写进 taixue_wangke_emails，这里循环取出并发送。
 * 状态约定（沿用 status 列，不另加字段）：
 *   0  待发送
 *   2  已被本进程认领、发送中
 *   1  已发送成功（只在 SMTP 发送成功后才写入）
 *  -1/-2  第 1/2 次发送失败，隔 FS_RETRY_WAIT 秒后重试
 *  -3  连续失败 FS_MAX_TRIES 次，或收件地址无效，不再重试
 */

// 只允许命令行运行，网页访问一律 404
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('404 Not Found');
}

set_time_limit(0);
$Root = dirname(__DIR__);

// 单实例：拿不到锁说明已经有一个在跑
$fs_lockFile = is_writable(__DIR__) ? __DIR__ . '/fs.lock' : sys_get_temp_dir() . '/coursex_fs_' . md5(__FILE__) . '.lock';
$fs_lock = fopen($fs_lockFile, 'c');
if (!$fs_lock || !flock($fs_lock, LOCK_EX | LOCK_NB)) {
    echo "邮件发送任务已在运行，本进程退出\n";
    exit(0);
}

require_once $Root . '/confing/common.php';

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/src/Exception.php';
require_once __DIR__ . '/src/PHPMailer.php';
require_once __DIR__ . '/src/SMTP.php';

// 数据库连接信息（config.php 里的全局变量），断线重连用
$fs_dbinfo = array($host, $user, $pwd, $dbname, $port);
$fs_pid = getmypid();

define('FS_IDLE_SLEEP', 5);     // 队列为空时的等待秒数
define('FS_SEND_GAP', 10);      // 两封邮件之间的间隔秒数，避免被 SMTP 服务商限流
define('FS_MAX_TRIES', 3);      // 同一封邮件最多发送次数
define('FS_RETRY_WAIT', 600);   // 失败后再次重试前的等待秒数

// 停止：后台任务停止/重启时写下 redis/logs/supervisor.drain（不依赖 pcntl，宝塔默认禁用 pcntl_signal）；
// 收到停止信号也只置标志。正在发送的邮件发完后再退出
function fs_exit_requested()
{
    $flag = dirname(__DIR__) . '/redis/logs/supervisor.drain';
    clearstatcache(true, $flag);
    return is_file($flag);
}
$fs_stop = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $fs_onStop = function () {
        global $fs_stop;
        $fs_stop = true;
    };
    foreach (array(SIGTERM, SIGINT) as $fs_sig) {
        pcntl_signal($fs_sig, $fs_onStop);
    }
}

function fs_log($msg)
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
}

// 可被停止信号打断的等待
function fs_sleep($sec)
{
    global $fs_stop;
    for ($i = 0; $i < $sec && !$fs_stop; $i++) {
        if (fs_exit_requested()) {
            $fs_stop = true;
            break;
        }
        sleep(1);
    }
}

// 执行 SQL，失败（返回 false 或抛异常）统一抛出异常
function fs_q($sql)
{
    global $DB;
    $r = $DB->query($sql);
    if ($r === false) {
        throw new RuntimeException('SQL 执行失败：' . $DB->error());
    }
    return $r;
}

function fs_row($sql)
{
    global $DB;
    $r = fs_q($sql);
    $row = $DB->fetch($r);
    return $row ? $row : null;
}

// 重新读取站点配置（SMTP 账号等改动后无需重启任务）
function fs_conf_reload()
{
    global $DB, $conf;
    $new = array();
    $r = fs_q("SELECT * FROM `taixue_wangke_config`");
    while ($row = $DB->fetch($r)) {
        $new[$row['v']] = $row['k'];
    }
    $conf = $new;
}

// 错误信息截断后转义，写进 status_t（VARCHAR(255)）
function fs_err_sql($msg)
{
    global $DB;
    $msg = trim(preg_replace('/\s+/u', ' ', (string)$msg));
    if (function_exists('mb_substr')) {
        $msg = mb_substr($msg, 0, 120, 'UTF-8');
    } else {
        $msg = substr($msg, 0, 120);
    }
    return $DB->escape($msg);
}

function fs_conf($key)
{
    global $conf;
    return isset($conf[$key]) ? $conf[$key] : '';
}

// 发送一封邮件，失败抛异常
function fs_send($from, $to, $toName, $subject, $body)
{
    $mail = new PHPMailer(true);
    $mail->CharSet = 'UTF-8';
    $mail->Mailer = 'SMTP';
    $mail->SMTPDebug = 0;
    $mail->isSMTP();
    $mail->Host = fs_conf('smtp_host');
    $mail->SMTPAuth = true;
    $mail->Username = fs_conf('smtp_user');
    $mail->Password = fs_conf('smtp_pass');
    $mail->SMTPSecure = fs_conf('smtp_secure');
    $mail->Port = (int)fs_conf('smtp_port');
    $mail->Timeout = 30;

    $mail->setFrom($from, fs_conf('sitename'));
    $mail->addAddress($to, $toName);
    $mail->addReplyTo($from, fs_conf('sitename') . ' 管理员');
    $mail->isHTML(true);
    $mail->Subject = $subject;
    $mail->Body = $body;
    $mail->AltBody = strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $body));
    $mail->send();
    $mail->smtpClose();
}

// 取下一封要发的邮件并原子认领，没有则返回 null
function fs_claim()
{
    global $fs_pid;
    global $DB;

    $cand = fs_row("SELECT eid,status FROM taixue_wangke_emails WHERE status='0' ORDER BY eid ASC LIMIT 1");
    if (!$cand) {
        $cutoff = date('Y-m-d H:i:s', time() - FS_RETRY_WAIT);
        $cand = fs_row("SELECT eid,status FROM taixue_wangke_emails WHERE status IN ('-1','-2') AND endtime<='{$cutoff}' ORDER BY eid ASC LIMIT 1");
    }
    if (!$cand) {
        return null;
    }
    $eid = (int)$cand['eid'];
    $tries = (int)$cand['status'] < 0 ? -(int)$cand['status'] : 0;

    // 认领：只有仍处于待发送/待重试状态才能改成发送中，被别人（或后台清理）改走就放弃
    fs_q("UPDATE taixue_wangke_emails SET status='2',cpid='{$fs_pid}' WHERE eid='{$eid}' AND status IN ('0','-1','-2')");
    if ($DB->affected() !== 1) {
        return false;
    }
    $email = fs_row("SELECT * FROM taixue_wangke_emails WHERE eid='{$eid}' LIMIT 1");
    if (!$email) {
        return false;
    }
    $email['_tries'] = $tries;
    return $email;
}

// 处理一封已认领的邮件
function fs_handle($email)
{
    global $DB;
    $eid = (int)$email['eid'];
    $now = date('Y-m-d H:i:s');

    $to = trim((string)$email['j']);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        fs_q("UPDATE taixue_wangke_emails SET status='-3',endtime='{$now}',status_t='" . fs_err_sql('收件地址无效') . "' WHERE eid='{$eid}' AND status='2'");
        fs_log("邮件 {$eid} 收件地址无效，已放弃");
        return;
    }
    $from = trim((string)$email['f']);
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = fs_conf('smtp_user');
    }
    $u = fs_row("SELECT name FROM taixue_wangke_user WHERE uid='" . (int)$email['uid'] . "' LIMIT 1");
    $toName = $u && isset($u['name']) ? (string)$u['name'] : '';

    try {
        fs_send($from, $to, $toName, (string)$email['f_t'], (string)$email['f_c']);
    } catch (Throwable $e) {
        $fail = $email['_tries'] + 1;
        $status = $fail >= FS_MAX_TRIES ? '-3' : '-' . $fail;
        $now = date('Y-m-d H:i:s');
        fs_q("UPDATE taixue_wangke_emails SET status='{$status}',endtime='{$now}',status_t='" . fs_err_sql($e->getMessage()) . "' WHERE eid='{$eid}' AND status='2'");
        fs_log("邮件 {$eid} 发送失败（第 {$fail} 次）：" . $e->getMessage());
        return;
    }

    // 发送成功才置 1
    $now = date('Y-m-d H:i:s');
    fs_q("UPDATE taixue_wangke_emails SET status='1',endtime='{$now}',status_t='' WHERE eid='{$eid}' AND status='2'");
    fs_log("邮件 {$eid} 已发送");

    // 非站长账号的邮件再抄送一份给站长；抄送失败不影响这封邮件的状态，不重发
    if ((int)$email['uid'] !== 1) {
        $adm = fs_row("SELECT qq FROM taixue_wangke_user WHERE uid='1' LIMIT 1");
        $qq = $adm && isset($adm['qq']) ? trim((string)$adm['qq']) : '';
        // 安装默认的 123456 不是真实邮箱，不抄送
        if (preg_match('/^[1-9]\d{4,11}$/', $qq) && $qq !== '123456') {
            $copy = $qq . '@qq.com';
            if (strcasecmp($copy, $to) !== 0) {
                try {
                    fs_send($from, $copy, fs_conf('sitename') . ' 管理员', (string)$email['f_t'], (string)$email['f_c']);
                } catch (Throwable $e) {
                    fs_log("邮件 {$eid} 抄送站长失败：" . $e->getMessage());
                }
            }
        }
    }
}

fs_log("邮件发送任务启动（pid {$fs_pid}）");

$fs_errors = 0;
try {
    // 单实例已由文件锁保证，上次异常退出遗留的"发送中"重新排队
    fs_q("UPDATE taixue_wangke_emails SET status='0' WHERE status='2'");
} catch (Throwable $e) {
    fs_log('初始化失败：' . $e->getMessage());
    exit(1);
}

while (!$fs_stop && !fs_exit_requested()) {
    try {
        fs_conf_reload();
        // 全局关闭邮件或还没配置 SMTP 服务器时不取邮件，留在队列里
        if ((string)fs_conf('smtp_open') === '0' || fs_conf('smtp_host') === '') {
            fs_sleep(FS_IDLE_SLEEP);
            continue;
        }
        $email = fs_claim();
        if ($email === null) {
            fs_sleep(FS_IDLE_SLEEP);
            continue;
        }
        if ($email === false) {
            continue;
        }
        fs_handle($email);
        $fs_errors = 0;
        fs_sleep(FS_SEND_GAP);
    } catch (Throwable $e) {
        // 数据库等意外错误：记录、重连后继续，不让进程退出
        $fs_errors++;
        fs_log('处理出错：' . $e->getMessage());
        fs_sleep(FS_IDLE_SLEEP);
        if ($fs_errors >= 3 && !$fs_stop) {
            $DB = new DB($fs_dbinfo[0], $fs_dbinfo[1], $fs_dbinfo[2], $fs_dbinfo[3], $fs_dbinfo[4]);
            $fs_errors = 0;
        }
    }
}

fs_log('收到停止信号，邮件发送任务退出');
exit(0);
