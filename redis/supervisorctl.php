<?php
/**
 * 后台任务（redis/supervisor.php）的启停、保活与配置，网页端和 supervisor.php 共用。
 *
 * - confing/common.php 在每次网页请求末尾调用 svctl_keepalive()：心跳超过 SVCTL_STALE 秒未更新、
 *   且没有在后台停止时，用与网站同版本的命令行 PHP 在后台拉起 supervisor.php（两次至少间隔 SVCTL_RETRY 秒）。
 * - 后台【Redis监控】经 redis/monitor.php?act=daemon 调用 svctl_view / svctl_start / svctl_stop /
 *   svctl_restart / svctl_save_config。
 * 停止与重启都是异步的：网页端只留下请求（.off / .cmd）就返回，由 supervisor.php 写下 .drain 让子进程做完手头的任务后退出，
 * 最多等 SVCTL_STOP_WAIT 秒才强制结束；这期间心跳照常，状态为 stopping，网站不会再拉起第二个。
 * 运行文件都在 logs/：supervisor.pid / .status / .conf / .off / .cmd / .drain / .spawn / .log
 *   .off    后台停止：存在时 supervisor.php 优雅退出，网站也不再拉起
 *   .cmd    重启请求：supervisor.php 读到后优雅停止子进程，再按最新配置重新启动
 *   .drain  supervisor.php 要求子进程退出（消费者和邮件发送每轮检查）
 */

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

const SVCTL_CONSUMERS = ['redis_addchu' => '安排新订单', 'redis_chu' => '自动同步', 'pltb' => '批量同步', 'plbs' => '重刷订单', 'fs' => '邮件发送'];
const SVCTL_TICKS = ['redis_addru' => '新订单入队', 'redis_ru' => '同步入队'];
// 不在 redis/ 下的任务：脚本相对站点根目录的路径（没有列出的是 redis/<名字>.php）
const SVCTL_SCRIPTS = ['fs' => 'PHPMailer/fs.php'];
const SVCTL_MAX_PROCS = 20;
const SVCTL_PROC_LIMITS = ['fs' => 1];   // 单个任务的进程数上限（没有列出的用 SVCTL_MAX_PROCS）
const SVCTL_STALE = 10;      // 心跳超过这么多秒未更新视为未运行（supervisor.php 每 2 秒写一次）
const SVCTL_RETRY = 30;      // 自动拉起的最小间隔
const SVCTL_STOP_WAIT = 260; // 停止时等进行中任务做完的上限，超时才 SIGKILL（要大于上游请求的 240 秒超时）
const SVCTL_WEB_WAIT = 3;    // 网页端发出停止后最多等这么多秒看结果，其余交给 supervisor.php 在后台完成

function svctl_path($ext)
{
    return __DIR__ . '/logs/supervisor.' . $ext;
}

// 托管任务的脚本绝对路径（启动命令与残留进程识别用的是同一个字符串）
function svctl_script($name)
{
    return dirname(__DIR__) . '/' . (SVCTL_SCRIPTS[$name] ?? 'redis/' . $name . '.php');
}

function svctl_max_procs($name)
{
    return SVCTL_PROC_LIMITS[$name] ?? SVCTL_MAX_PROCS;
}

// 自己拼单引号转义：escapeshellarg 在 C locale 下会丢掉路径里的非 ASCII 字节
function svctl_quote($arg)
{
    return "'" . str_replace("'", "'\\''", (string)$arg) . "'";
}

// 先写临时文件再改名，读的一方看到的总是完整内容
function svctl_write_atomic($path, $data)
{
    $tmp = $path . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $data) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

// 数字取值并限制在 $min～$max；空值、"null" 之类的非数字返回 $fallback
function svctl_num($value, $min, $max, $fallback)
{
    if (!is_scalar($value) || is_bool($value) || !is_numeric($value)) {
        return $fallback;
    }
    return (int)max($min, min($max, (float)$value));
}

// 进程数（0～上限，默认 1）与入队间隔（10～3600 秒，默认 60）；$input 为 null 时读 supervisor.conf。
// $input 里缺失或为空的项取 $base 里的值，没有 $base 时取默认值
function svctl_config($input = null, $base = null)
{
    if ($input === null) {
        $raw = @file_get_contents(svctl_path('conf'));
        $input = $raw ? json_decode($raw, true) : [];
    }
    if (!is_array($input)) {
        $input = [];
    }
    if (!is_array($base)) {
        $base = [];
    }
    $config = [];
    foreach (SVCTL_CONSUMERS as $script => $label) {
        $fallback = svctl_num($base[$script] ?? 1, 0, svctl_max_procs($script), 1);
        $config[$script] = svctl_num($input[$script] ?? null, 0, svctl_max_procs($script), $fallback);
    }
    $fallback = svctl_num($base['interval'] ?? 60, 10, 3600, 60);
    $config['interval'] = svctl_num($input['interval'] ?? null, 10, 3600, $fallback);
    return $config;
}

// 保存配置：提交里为空的项保留原值，原子写入；返回保存后的配置，写入失败返回 false
function svctl_save_config(array $input)
{
    $config = svctl_config($input, svctl_config());
    return svctl_write_atomic(svctl_path('conf'), json_encode($config)) ? $config : false;
}

// supervisor.status 加上 running：心跳未超时、不是已停止、进程还在（stopping 也算运行：还在等任务做完）
function svctl_read()
{
    clearstatcache();
    $raw = @file_get_contents(svctl_path('status'));
    $status = $raw ? json_decode($raw, true) : null;
    if (!is_array($status)) {
        $status = [];
    }
    $age = isset($status['heartbeat']) ? time() - (int)$status['heartbeat'] : null;
    $status['running'] = $age !== null && $age <= SVCTL_STALE && ($status['state'] ?? '') !== 'stopped';
    // 被强杀后心跳文件还新鲜：进程已不存在（ESRCH）就直接判为未运行
    if ($status['running'] && !empty($status['pid']) && function_exists('posix_kill')
        && !posix_kill((int)$status['pid'], 0) && posix_get_last_error() === 3) {
        $status['running'] = false;
    }
    return $status;
}

// 网站无法拉起后台任务的原因，没有问题返回 null
function svctl_problem()
{
    if (PHP_OS_FAMILY !== 'Linux') {
        return '后台任务只支持 Linux，当前系统：' . PHP_OS_FAMILY;
    }
    if (!function_exists('exec')) {
        return 'exec 函数已被禁用，网站无法启动后台任务：在 PHP 的禁用函数中移除 exec';
    }
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_writable($dir)) {
        return $dir . ' 不可写：需要网站运行用户可写';
    }
    return null;
}

// 与网站同版本的命令行 PHP（PHP-FPM 下 PHP_BINARY 是 php-fpm 本身）
function svctl_php_candidates()
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server') {
        return [PHP_BINARY];
    }
    $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    return array_values(array_unique([
        PHP_BINDIR . '/php' . $version,
        PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
        PHP_BINDIR . '/php',
        '/usr/local/bin/php',
        '/usr/bin/php',
    ]));
}

// 在后台拉起 supervisor.php，立即返回。open_basedir 下网页端无法检查 PHP 路径，交给 shell 逐个尝试；
// 先关闭继承自 PHP-FPM 的描述符（监听套接字、数据库连接等），后台进程只保留标准输入输出。
// 脚本里只用 ASCII，参数用 svctl_quote 转义（escapeshellarg 在 C locale 下会丢掉非 ASCII 字节）。
function svctl_spawn()
{
    $script = <<<'SH'
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
for fd in /proc/$$/fd/*; do
    fd=${fd##*/}
    case $fd in
        [3-9]) eval "exec $fd>&-" ;;
        *[!0-9]*|?) ;;
        *) [ -n "$BASH_VERSION" ] && eval "exec $fd>&-" ;;
    esac
done
main=$1
log=$2
shift 2
for php in "$@"; do
    [ -x "$php" ] || continue
    if command -v setsid >/dev/null 2>&1; then
        setsid "$php" -d disable_functions= "$main" --log="$log" </dev/null >>"$log" 2>&1 &
    else
        "$php" -d disable_functions= "$main" --log="$log" </dev/null >>"$log" 2>&1 &
    fi
    exit 0
done
exit 1
SH;
    $args = array_merge([__DIR__ . '/supervisor.php', svctl_path('log')], svctl_php_candidates());
    $quoted = svctl_quote($script) . ' svctl ' . implode(' ', array_map('svctl_quote', $args));
    // dash 只支持 0～9 号描述符的重定向，有 bash 时用 bash 才能关掉 10 号以上
    exec("if [ -x /bin/bash ]; then exec /bin/bash -c $quoted; else exec /bin/sh -c $quoted; fi", $output, $code);
    if ($code !== 0) {
        $reason = $code === 1 ? '找不到命令行 PHP（已尝试 ' . implode(' ', svctl_php_candidates()) . '）' : "启动命令退出码 $code";
        @file_put_contents(svctl_path('log'), date('Y-m-d H:i:s') . " 启动失败：$reason\n", FILE_APPEND);
    }
    return $code === 0;
}

// 加锁拉起，距上次尝试不足 $minGap 秒则跳过；并发请求中只有一个会执行
function svctl_spawn_once($minGap)
{
    $fh = @fopen(svctl_path('spawn'), 'c+');
    if (!$fh) {
        return false;
    }
    $spawned = false;
    if (flock($fh, $minGap > 0 ? LOCK_EX | LOCK_NB : LOCK_EX)) {
        if (time() - (int)stream_get_contents($fh) >= $minGap) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)time());
            fflush($fh);
            $spawned = svctl_spawn();
        }
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return $spawned;
}

// 每次网页请求调用：心跳新鲜时只多一次 stat。停止中的 supervisor.php 照常写心跳，所以不会被当成未运行而重复拉起
function svctl_keepalive()
{
    $beat = @filemtime(svctl_path('status'));
    if ($beat !== false && time() - $beat <= SVCTL_STALE) {
        return;
    }
    if (is_file(svctl_path('off')) || svctl_problem() !== null) {
        return;
    }
    svctl_spawn_once(SVCTL_RETRY);
}

function svctl_wait(callable $done, $seconds)
{
    $deadline = microtime(true) + $seconds;
    while (true) {
        $status = svctl_read();
        if ($done($status) || microtime(true) >= $deadline) {
            return $status;
        }
        usleep(200000);
    }
}

function svctl_start()
{
    @unlink(svctl_path('off'));
    $status = svctl_read();
    if ($status['running']) {
        if (($status['state'] ?? '') === 'stopping') {
            return [true, '已取消停止：等进行中的任务结束后重新启动'];
        }
        return [true, '后台任务已在运行'];
    }
    $problem = svctl_problem();
    if ($problem !== null) {
        return [false, $problem];
    }
    if (!svctl_spawn_once(0)) {
        return [false, '启动失败，见运行日志'];
    }
    $status = svctl_wait(function ($s) { return $s['running']; }, 6);
    return $status['running'] ? [true, '已启动'] : [false, '已执行启动命令，但 6 秒内没有心跳，见运行日志'];
}

// 异步停止：写下停止标记就返回，supervisor.php 自己做优雅停止（状态 stopping，等进行中的任务做完）
function svctl_stop()
{
    if (@file_put_contents(svctl_path('off'), date('Y-m-d H:i:s')) === false) {
        return [false, '无法写入 ' . svctl_path('off')];
    }
    @unlink(svctl_path('cmd'));
    if (!svctl_read()['running']) {
        return [true, '已停止'];
    }
    $status = svctl_wait(function ($s) { return !$s['running']; }, SVCTL_WEB_WAIT);
    if ($status['running']) {
        return [true, '已发出停止指令：正在等进行中的任务做完（最多 ' . SVCTL_STOP_WAIT . ' 秒），期间不再处理新任务'];
    }
    return [true, '已停止'];
}

// 异步重启：留下重启请求就返回，supervisor.php 等进行中的任务做完后按最新配置重新启动；没在运行则直接启动
function svctl_restart()
{
    @unlink(svctl_path('off'));
    if (!svctl_read()['running']) {
        return svctl_start();
    }
    if (!svctl_write_atomic(svctl_path('cmd'), json_encode(['op' => 'restart', 'at' => time()]))) {
        return [false, '无法写入 ' . svctl_path('cmd')];
    }
    return [true, '已发出重启指令：等进行中的任务做完（最多 ' . SVCTL_STOP_WAIT . ' 秒）后重新启动'];
}

function svctl_log_tail($lines)
{
    $fh = @fopen(svctl_path('log'), 'rb');
    if (!$fh) {
        return '';
    }
    fseek($fh, 0, SEEK_END);
    $size = ftell($fh);
    $length = min($size, 32768);
    fseek($fh, -$length, SEEK_END);
    $data = $length > 0 ? fread($fh, $length) : '';
    fclose($fh);
    $rows = explode("\n", rtrim($data, "\n"));
    if ($length < $size) {
        array_shift($rows); // 截断处的第一行不完整
    }
    return implode("\n", array_slice($rows, -$lines));
}

// 后台状态页数据；state：running / starting / stopping（停止或重启中，等进行中的任务做完）/ off（后台停止）/ down（未运行，等待自动拉起）
function svctl_view()
{
    $status = svctl_read();
    $running = $status['running'];
    $workers = [];
    $ticks = [];
    if ($running) {
        foreach ($status['workers'] ?? [] as $worker) {
            $script = strstr($worker['name'], '#', true) ?: $worker['name'];
            $worker['label'] = SVCTL_CONSUMERS[$script] ?? $script;
            $workers[] = $worker;
        }
        foreach ($status['ticks'] ?? [] as $tick) {
            $tick['label'] = SVCTL_TICKS[$tick['name']] ?? $tick['name'];
            $ticks[] = $tick;
        }
    }
    if ($running) {
        $state = $status['state'] ?? 'running';
    } else {
        $state = is_file(svctl_path('off')) ? 'off' : 'down';
    }
    // 停止中还没结束的任务（进程仍在）
    $pending = [];
    if ($state === 'stopping') {
        foreach (array_merge($workers, $ticks) as $item) {
            if (!empty($item['pid'])) {
                $pending[] = $item['label'] . (strpos($item['name'], '#') !== false ? ' ' . $item['name'] : '');
            }
        }
    }
    $limits = [];
    foreach (array_keys(SVCTL_CONSUMERS) as $script) {
        $limits[$script] = svctl_max_procs($script);
    }
    return [
        'state' => $state,
        'running' => $running,
        'pid' => $running ? ($status['pid'] ?? null) : null,
        'user' => $status['user'] ?? '',
        'php' => $status['php'] ?? '',
        'started' => $running ? ($status['started'] ?? null) : null,
        'interval' => $status['interval'] ?? null,
        'workers' => $workers,
        'ticks' => $ticks,
        'stop' => $state === 'stopping' ? ($status['stop'] ?? null) : null,
        'pending' => $pending,
        'strays' => $state === 'starting' ? (int)($status['strays'] ?? 0) : 0,
        'stop_wait' => SVCTL_STOP_WAIT,
        'config' => svctl_config(),
        'max_procs' => $limits,
        'problem' => svctl_problem(),
        'log' => svctl_log_tail(100),
        'now' => time(),
    ];
}
