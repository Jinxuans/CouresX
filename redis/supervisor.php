<?php
/**
 * CourseX 后台任务：一个进程托管全部消费者（redis_addchu / redis_chu / pltb / plbs / 邮件发送 PHPMailer/fs.php），
 * 并定时执行入队（redis_addru / redis_ru）。
 *
 * 由网站自己启动并守护：每次网页请求末尾（confing/common.php → supervisorctl.php 的 svctl_keepalive）
 * 检查心跳，未运行且没有在后台停止时，以网站运行用户在后台拉起：
 *   php -d disable_functions= redis/supervisor.php --log=redis/logs/supervisor.log
 * 后台【Redis监控】可查看状态、启动 / 停止 / 重启、设置进程数与入队间隔。
 * 调试时也可在命令行前台运行，不加 --log 时日志输出到标准输出。
 * 宝塔默认禁用 proc_open、pcntl_*；-d 只对本进程生效，子进程照常读取 php.ini。
 *
 * logs/ 下的运行文件：
 *   supervisor.pid     单实例
 *   supervisor.status  状态与心跳（JSON，每 2 秒；停止中也照常写，state 为 stopping）
 *   supervisor.conf    进程数与入队间隔（JSON，后台保存，重启后生效）
 *   supervisor.off     后台停止标记：存在时本进程优雅停止后退出，网站也不再拉起
 *   supervisor.cmd     重启请求：本进程优雅停止子进程后，按最新配置重新启动子进程（进程本身不退出）
 *   supervisor.drain   要求子进程退出：消费者每取一次任务（最多等 5 秒）检查一次，做完手头的任务后自行退出
 *   supervisor.log     --log 日志，超过 2MB 轮转为 supervisor.log.1
 *
 * 已有实例在运行、或已在后台停止时直接退出（退出码 0）。
 *
 * 停止 / 重启（网页端只留下 .off / .cmd 就返回，下面的流程由本进程自己完成）：
 *   1. 状态变为 stopping，不再拉起任何子进程，写下 supervisor.drain；入队脚本（短任务）等它们自己结束。
 *      不给消费者发 SIGTERM：宝塔默认禁用 pcntl_signal，子进程收到 SIGTERM 会立即退出，正在下单的订单会被打断。
 *   2. 消费者把手头的订单做完再退出；最多等 SVCTL_STOP_WAIT 秒，超时对剩下的进程发 SIGKILL。
 *   3. 全部退出后：有 .off 或收到的是信号 → 写 stopped 并退出；否则（重启，或停止中又点了启动）重新读配置，重新拉起子进程。
 *   停止中再收到一次信号，立即 SIGKILL 剩余子进程。
 *
 * 消费者退出后自动重启：运行不足 10 秒就退出的（不论退出码，如数据库连不上时 die 的退出码是 0）按 1→60 秒退避，
 * 运行满 10 秒的 1 秒后重启。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/supervisorctl.php';

const TICK_TIMEOUT = 300;
const BEAT_INTERVAL = 2;
const BACKOFF_UPTIME = 10;   // 运行不足这么多秒就退出算快速失败，重启间隔逐步退避
const KILL_GRACE = 15;       // SIGKILL 之后还等这么多秒回收，仍未退出就放弃（进程卡在内核态）
const LOG_MAX_BYTES = 2097152;

function log_line($msg)
{
    $line = date('Y-m-d H:i:s') . ' ' . $msg . "\n";
    if (LOG_FILE === '') {
        echo $line;
    } else {
        @file_put_contents(LOG_FILE, $line, FILE_APPEND);
    }
}

function rotate_log()
{
    if (LOG_FILE === '') {
        return;
    }
    clearstatcache(true, LOG_FILE);
    if (@filesize(LOG_FILE) > LOG_MAX_BYTES) {
        @rename(LOG_FILE, LOG_FILE . '.1');
    }
}

// 单调时钟：计时与调度不受系统改时间影响（hrtime 需 PHP 7.3+，7.2 退回 microtime）
function now()
{
    return function_exists('hrtime') ? hrtime(true) / 1e9 : microtime(true);
}

function cmdline($pid)
{
    $raw = @file_get_contents("/proc/$pid/cmdline");
    return $raw ? explode("\0", rtrim($raw, "\0")) : [];
}

// php 进程的脚本参数（argv[0] 不是 php 或没有脚本参数时返回空串）
function script_arg($pid)
{
    $argv = cmdline($pid);
    if (!$argv || strncmp(basename($argv[0]), 'php', 3) !== 0) {
        return '';
    }
    $n = count($argv);
    for ($i = 1; $i < $n; $i++) {
        $arg = $argv[$i];
        if ($arg === '--' || $arg === '-f') {
            return isset($argv[$i + 1]) ? $argv[$i + 1] : '';
        }
        if ($arg === '-r') {
            return '';
        }
        if ($arg === '-d' || $arg === '-c' || $arg === '-z') {
            $i++; // 选项值在下一个参数里
            continue;
        }
        if ($arg !== '' && $arg[0] === '-') {
            continue;
        }
        return $arg;
    }
    return '';
}

function signal_pid($pid, $sig)
{
    if (function_exists('posix_kill')) {
        return posix_kill($pid, $sig);
    }
    $proc = proc_open('kill -' . (int)$sig . ' ' . (int)$pid, [], $pipes);
    return is_resource($proc) && proc_close($proc) === 0;
}

// 要求子进程做完手头的任务后自行退出 / 撤销该要求（见文件头 supervisor.drain）
function ask_children_exit()
{
    svctl_write_atomic(svctl_path('drain'), (string)getmypid());
}

function clear_exit_request()
{
    @unlink(svctl_path('drain'));
}

// 后台是否已被要求停止 / 重启（网页端留下的标记文件）
function want_stop()
{
    clearstatcache();
    return is_file(svctl_path('off'));
}

function want_restart()
{
    clearstatcache();
    return is_file(svctl_path('cmd'));
}

function new_slot($script, $tick)
{
    return [
        'script' => $script,
        'tick' => $tick,
        'proc' => null,
        'out' => null,
        'tail' => '',
        'started' => 0.0,
        'due' => 0.0,
        'fails' => 0,
        'last' => null,
        'killed' => false,
        // 以下供状态页（墙上时间）
        'pid' => null,
        'since' => null,
        'restarts' => 0,
        'exit' => '',
        'exit_at' => null,
    ];
}

// 按配置建立槽位：每个消费者 N 个进程，加上固定的入队任务；$plan 返回启动计划的文字说明
function make_slots(array $config, &$plan)
{
    $slots = [];
    $plan = [];
    foreach (array_keys(SVCTL_CONSUMERS) as $script) {
        $plan[] = "{$script}×{$config[$script]}";
        for ($i = 1; $i <= $config[$script]; $i++) {
            $slots["$script#$i"] = new_slot($script, false);
        }
    }
    foreach (array_keys(SVCTL_TICKS) as $script) {
        $slots[$script] = new_slot($script, true);
    }
    return $slots;
}

function spawn(array &$slot, $php)
{
    $file = svctl_script($slot['script']);
    $cmd = 'exec ' . svctl_quote($php) . ' ' . svctl_quote($file) . ' 2>&1';
    $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes, dirname($file));
    if (!is_resource($proc)) {
        return false;
    }
    stream_set_blocking($pipes[1], false);
    $slot['proc'] = $proc;
    $slot['out'] = $pipes[1];
    $slot['tail'] = '';
    $slot['started'] = now();
    $slot['killed'] = false;
    $slot['pid'] = proc_get_status($proc)['pid'];
    $slot['since'] = time();
    return true;
}

// 子进程输出只保留末尾 4KB，退出时用来说明原因（消费者自己的日志仍写在 logs/）
function drain(array &$slot)
{
    for ($i = 0; $i < 64; $i++) {
        $chunk = fread($slot['out'], 8192);
        if ($chunk === false || $chunk === '') {
            return;
        }
        $slot['tail'] = substr($slot['tail'] . $chunk, -4096);
    }
}

// 子进程已退出时回收并返回 proc_get_status() 结果，仍在运行返回 null
function reap(array &$slot)
{
    $status = proc_get_status($slot['proc']);
    if ($status['running']) {
        return null;
    }
    drain($slot);
    fclose($slot['out']);
    proc_close($slot['proc']);
    $slot['proc'] = null;
    $slot['out'] = null;
    return $status;
}

function exit_hint($tail)
{
    if (preg_match('/(?:Fatal|Parse) error:[^\r\n]*/', $tail, $m)) {
        $line = $m[0];
    } else {
        $line = '';
        foreach (array_reverse(preg_split('/[\r\n]+/', $tail)) as $candidate) {
            if (trim($candidate, " \t-") !== '') {
                $line = $candidate;
                break;
            }
        }
    }
    $line = trim($line);
    $json = json_decode($line, true);
    if (is_array($json)) {
        $line = json_encode($json, JSON_UNESCAPED_UNICODE);
    }
    return function_exists('mb_substr') ? mb_substr($line, 0, 300, 'UTF-8') : substr($line, 0, 300);
}

// 状态与心跳：先写临时文件再改名，网页端读到的总是完整 JSON；$extra 是附加字段（stop / strays）
function write_status($state, array $slots, array $meta, array $extra = [])
{
    $workers = [];
    $ticks = [];
    foreach ($slots as $name => $s) {
        if ($s['tick']) {
            $ticks[] = ['name' => $name, 'pid' => $s['proc'] ? $s['pid'] : null, 'at' => $s['exit_at'], 'text' => $s['exit']];
        } else {
            $workers[] = [
                'name' => $name,
                'pid' => $s['proc'] ? $s['pid'] : null,
                'since' => $s['since'],
                'restarts' => $s['restarts'],
                'exit' => $s['exit'],
                'exit_at' => $s['exit_at'],
            ];
        }
    }
    $json = json_encode(
        $meta + $extra + ['state' => $state, 'heartbeat' => time(), 'workers' => $workers, 'ticks' => $ticks],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json !== false) {
        svctl_write_atomic(svctl_path('status'), $json);
    }
}

date_default_timezone_set('Asia/Shanghai');
$php = PHP_BINARY ?: 'php';
$opts = getopt('', ['log:']);
define('LOG_FILE', isset($opts['log']) ? (string)$opts['log'] : '');
if (LOG_FILE !== '') {
    // PHP 自身的警告与致命错误也写进日志（按路径写入，轮转后落到新文件）
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', LOG_FILE);
}

foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $fn) {
    if (!function_exists($fn)) {
        log_line("$fn 已被禁用，请这样启动：$php -d disable_functions= " . __FILE__);
        exit(1);
    }
}

if (want_stop()) {
    log_line('已在后台停止，不启动（在后台【Redis监控】点击启动）');
    exit(0);
}

$config = svctl_config();
$interval = $config['interval'];
$slots = make_slots($config, $plan);

// 单实例：只在检查期间加锁，避免锁句柄被子进程继承后无法释放
$pidFile = svctl_path('pid');
$fh = @fopen($pidFile, 'c+');
if (!$fh) {
    log_line("无法写入 $pidFile");
    exit(1);
}
flock($fh, LOCK_EX);
$running = (int)stream_get_contents($fh);
if ($running > 0 && $running !== getmypid() && in_array(basename(__FILE__), array_map('basename', cmdline($running)), true)) {
    fclose($fh);
    log_line("已在运行（pid {$running}）");
    exit(0);
}
ftruncate($fh, 0);
rewind($fh);
fwrite($fh, (string)getmypid());
fclose($fh);
@unlink(svctl_path('cmd')); // 上一个进程遗留的重启请求不再有意义

$user = '';
if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
    $pw = posix_getpwuid(posix_geteuid());
    $user = $pw ? $pw['name'] : '';
}
$meta = ['pid' => getmypid(), 'user' => $user, 'php' => $php, 'started' => time(), 'interval' => $interval];
write_status('starting', $slots, $meta);

$signals = 0; // 收到的停止信号次数：第一次优雅停止，再收到就立即强杀子进程
$trap = function_exists('pcntl_async_signals') && function_exists('pcntl_signal');
if ($trap) {
    pcntl_async_signals(true);
    $onStop = function () use (&$signals) {
        $signals++;
    };
    foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) {
        pcntl_signal($sig, $onStop);
    }
}

// 上次被强杀时遗留的子进程：只认 argv[0] 是 php、脚本参数与托管脚本路径完全相同的进程（不会误伤 vim / tail 等）。
// 写下 supervisor.drain 让它们做完手头的订单再退出，最多等 SVCTL_STOP_WAIT 秒，仍未退出才 KILL
$managed = [];
foreach (array_merge(array_keys(SVCTL_CONSUMERS), array_keys(SVCTL_TICKS)) as $script) {
    $managed[] = svctl_script($script);
}
$euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
$isStray = function ($pid) use ($managed, $euid) {
    if (!in_array(script_arg($pid), $managed, true)) {
        return false;
    }
    if ($euid !== null && $euid !== 0) {
        $owner = @fileowner("/proc/$pid");
        if ($owner !== false && $owner !== $euid) {
            return false; // 别的用户的进程，发不了信号
        }
    }
    return true;
};
$strays = [];
foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
    $pid = (int)basename($dir);
    if ($pid !== getmypid() && $isStray($pid)) {
        $strays[] = $pid;
    }
}
if ($strays) {
    ask_children_exit();
    log_line('等残留子进程做完手头的任务后退出：' . implode(' ', $strays));
    $strayDeadline = now() + SVCTL_STOP_WAIT;
    $nextBeat = 0.0;
    while ($strays && $signals === 0 && now() < $strayDeadline && !want_stop()) {
        usleep(200000);
        $strays = array_values(array_filter($strays, $isStray));
        if (now() >= $nextBeat) {
            write_status('starting', $slots, $meta, ['strays' => count($strays)]);
            $nextBeat = now() + BEAT_INTERVAL;
        }
    }
    if (now() >= $strayDeadline) {
        foreach ($strays as $pid) {
            signal_pid($pid, 9);
            log_line("残留子进程 $pid 在 " . SVCTL_STOP_WAIT . ' 秒内未退出，已强制结束');
        }
    }
}
clear_exit_request();

log_line(sprintf('启动 pid %d：%s，每 %ds 入队%s', getmypid(), implode(' ', $plan), $interval, $trap ? '' : '（pcntl 不可用：收到信号时不会回收子进程，下次启动时清理）'));

$stop = null;        // 停止 / 重启进行中：['since' => 开始时间, 'deadline' => 强杀时刻, 'killed' => 是否已强杀, 'killed_at' => 强杀时刻]
$exitAfter = false;  // 停止完成后是否退出（收到信号）；否则有 .off 才退出，没有则重新启动子进程
$nextBeat = 0.0;
while (true) {
    // 1. 停止 / 重启请求：信号、.off、.cmd
    if ($stop === null) {
        $reason = null;
        if ($signals > 0) {
            $reason = '收到停止信号';
            $exitAfter = true;
        } elseif (want_stop()) {
            $reason = '已在后台停止';
        } elseif (want_restart()) {
            $reason = '收到重启指令';
        }
        if ($reason !== null) {
            @unlink(svctl_path('cmd'));
            $stop = ['since' => time(), 'deadline' => now() + SVCTL_STOP_WAIT, 'killed' => false, 'killed_at' => 0.0];
            log_line($reason . '，不再拉起子进程，等进行中的任务做完（最多 ' . SVCTL_STOP_WAIT . ' 秒）');
            // 消费者看到 supervisor.drain 后做完手头的订单才退出；入队脚本是短任务，等它自己结束
            ask_children_exit();
            $nextBeat = 0.0;
        }
    } else {
        if ($signals > 0) {
            $exitAfter = true;
        }
        if (want_restart()) {
            @unlink(svctl_path('cmd')); // 已经在停止，重启请求并入这一次
        }
        if (!$stop['killed'] && ($signals > 1 || now() >= $stop['deadline'])) {
            foreach ($slots as $name => &$slot) {
                if ($slot['proc']) {
                    proc_terminate($slot['proc'], 9);
                    log_line("[$name] " . ($signals > 1 ? '再次收到停止信号' : SVCTL_STOP_WAIT . ' 秒内未退出') . '，已强制结束');
                }
            }
            unset($slot);
            $stop['killed'] = true;
            $stop['killed_at'] = now();
        }
    }

    // 2. 拉起 / 调度子进程（停止中不再拉起）；入队脚本超时强杀
    $now = now();
    foreach ($slots as $name => &$slot) {
        if ($slot['proc']) {
            if ($slot['tick'] && !$slot['killed'] && $now - $slot['started'] > TICK_TIMEOUT) {
                proc_terminate($slot['proc'], 9);
                $slot['killed'] = true;
                log_line("[$name] 超过 " . TICK_TIMEOUT . ' 秒未结束，已终止');
            }
        } elseif ($stop === null && $now >= $slot['due']) {
            if (!spawn($slot, $php)) {
                $slot['due'] = $now + 5;
                log_line("[$name] 启动失败，5 秒后重试");
            } elseif ($slot['tick']) {
                $slot['due'] = $now + $interval;
            }
        }
    }
    unset($slot);

    $read = [];
    foreach ($slots as $s) {
        if ($s['out']) {
            $read[] = $s['out'];
        }
    }
    if ($read) {
        $write = $except = null;
        @stream_select($read, $write, $except, 1);
    } else {
        usleep(500000);
    }

    // 3. 回收退出的子进程
    foreach ($slots as $name => &$slot) {
        if (!$slot['proc']) {
            continue;
        }
        drain($slot);
        $status = reap($slot);
        if (!$status) {
            continue;
        }
        $clean = !$status['signaled'] && $status['exitcode'] === 0;
        $how = $status['signaled'] ? '被信号 ' . $status['termsig'] . ' 终止' : '退出码 ' . $status['exitcode'];
        $slot['exit_at'] = time();
        if ($slot['tick']) {
            // 入队结果只在变化或出错时记录
            $text = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', $slot['tail']));
            if (!$clean || $text !== $slot['last']) {
                log_line("[$name] $text" . ($clean ? '' : "（{$how}）"));
            }
            $slot['last'] = $text;
            $slot['exit'] = $text . ($clean ? '' : "（{$how}）");
            continue;
        }
        $now = now();
        $uptime = $now - $slot['started'];
        if ($stop !== null) {
            $slot['exit'] = sprintf('%s，运行 %ds，已按停止指令退出', $how, $uptime);
            log_line(sprintf('[%s] %s，运行 %ds，已退出', $name, $how, $uptime));
            continue;
        }
        // 按存活时长退避，与退出码无关：数据库连不上时 die 的退出码也是 0
        if ($uptime < BACKOFF_UPTIME) {
            $slot['fails']++;
            $delay = min(60, 2 ** min(6, $slot['fails'] - 1));
        } else {
            $slot['fails'] = 0;
            $delay = 1;
        }
        $slot['due'] = $now + $delay;
        $slot['restarts']++;
        $hint = exit_hint($slot['tail']);
        $hint = $hint === '' ? '' : '：' . $hint;
        $slot['exit'] = sprintf('%s，运行 %ds%s', $how, $uptime, $hint);
        log_line(sprintf('[%s] %s，运行 %ds，%ds 后重启%s', $name, $how, $uptime, $delay, $hint));
    }
    unset($slot);

    // 4. 停止流程：子进程全部退出后收尾
    if ($stop !== null) {
        $alive = 0;
        foreach ($slots as $s) {
            if ($s['proc']) {
                $alive++;
            }
        }
        if ($alive && $stop['killed'] && now() >= $stop['killed_at'] + KILL_GRACE) {
            foreach ($slots as $name => &$slot) {
                if ($slot['proc']) {
                    log_line("[$name] 强制结束后仍未退出，不再等待");
                    $slot['proc'] = null;
                    $slot['out'] = null;
                }
            }
            unset($slot);
            $alive = 0;
        }
        if (!$alive) {
            if ($exitAfter || $signals > 0 || want_stop()) {
                break;
            }
            // 重启（或停止中又点了启动）：按最新配置重新拉起子进程，本进程不退出
            clear_exit_request();
            $config = svctl_config();
            $interval = $config['interval'];
            $slots = make_slots($config, $plan);
            $meta['interval'] = $interval;
            $meta['started'] = time();
            $stop = null;
            log_line(sprintf('已重新启动：%s，每 %ds 入队', implode(' ', $plan), $interval));
            $nextBeat = 0.0;
        }
    }

    if (now() >= $nextBeat) {
        if ($stop === null) {
            write_status('running', $slots, $meta);
        } else {
            $after = ($exitAfter || $signals > 0 || want_stop()) ? 'stop' : 'restart';
            write_status('stopping', $slots, $meta, ['stop' => [
                'after' => $after,
                'since' => $stop['since'],
                'deadline_at' => $stop['since'] + SVCTL_STOP_WAIT,
                'killed' => $stop['killed'],
            ]]);
        }
        rotate_log();
        $nextBeat = now() + BEAT_INTERVAL;
    }
}

write_status('stopped', $slots, $meta);
if ((int)@file_get_contents($pidFile) === getmypid()) {
    @unlink($pidFile);
}
@unlink(svctl_path('cmd'));
clear_exit_request();
log_line('已停止');
