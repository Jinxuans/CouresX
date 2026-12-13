<?php
header('Content-Type: application/json; charset=UTF-8');
$root = $_SERVER['DOCUMENT_ROOT'];
include($root . '/confing/common.php');
date_default_timezone_set('Asia/Shanghai');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    exit(json_encode(['code' => -1, 'msg' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// 请求参数保持原样（不预先转义），拼进 SQL 时在用处各转义一次
function runner_post($name, $default = '') {
    return (isset($_POST[$name]) && is_scalar($_POST[$name])) ? trim((string)$_POST[$name]) : $default;
}

$act = (isset($_GET['act']) && is_scalar($_GET['act'])) ? trim((string)$_GET['act']) : '';
$uid = runner_post('uid');
$key = runner_post('key');
$platform = runner_post('platform', 'chaoxing');
$worker_id = runner_post('worker_id');
$cids = runner_post('cids');

function runner_text($escaped) {
    return json_decode('"' . $escaped . '"');
}

function runner_now() {
    return DateTime::createFromFormat('U.u', microtime(true))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s');
}

function runner_fail($msg, $code = -1, $http_code = 200) {
    http_response_code($http_code);
    exit(json_encode(['code' => $code, 'msg' => $msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function runner_substr($text, $limit) {
    $text = (string)$text;
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $limit, 'UTF-8');
    }
    return substr($text, 0, $limit * 3);
}

function runner_require_admin($DB, $uid, $key) {
    if ($uid === '' || $key === '') {
        runner_fail('missing auth');
    }
    if (!ctype_digit($uid)) {
        runner_fail('invalid auth');
    }
    $row = $DB->get_row("SELECT uid, `key` FROM taixue_wangke_user WHERE uid='" . (int)$uid . "' LIMIT 1");
    if (!$row) {
        runner_fail('invalid auth');
    }
    if ((string)$row['uid'] !== '1') {
        runner_fail('permission denied', -1, 403);
    }
    if (!hash_equals(trim((string)$row['key']), $key)) {
        runner_fail('invalid auth');
    }
}

function runner_route_clause($platform, $cids) {
    $platform_clause = "(runner_platform='' OR runner_platform='" . daddslashes($platform) . "')";
    if ($cids !== '') {
        $parts = array_values(array_filter(array_map('trim', explode(',', $cids)), 'strlen'));
        if (!empty($parts)) {
            $escaped = array_map(function($cid) { return "'" . daddslashes($cid) . "'"; }, $parts);
            return $platform_clause . " AND cid IN (" . implode(',', $escaped) . ")";
        }
    }
    return $platform_clause;
}

function runner_release_lock($DB, $lock_name) {
    try {
        $DB->query("SELECT RELEASE_LOCK('" . daddslashes($lock_name) . "')");
    } catch (Exception $exc) {
        // best effort
    }
}

function runner_account_lock_name($platform, $account) {
    $account_hash = substr(sha1($account), 0, 24);
    return 'coursex:' . $platform . ':' . $account_hash;
}

function runner_network_error_clause() {
    $field = "LOWER(IFNULL(runner_error, ''))";
    $hints = [
        'socks5 authentication failed',
        'failed to establish a new connection',
        'max retries exceeded',
        'proxyerror',
        'connectionerror',
        'read timed out',
        'connect timeout',
        'connection timed out',
        'remote end closed connection',
    ];
    $parts = [];
    foreach ($hints as $hint) {
        $parts[] = $field . " LIKE '%" . daddslashes($hint) . "%'";
    }
    return '(' . implode(' OR ', $parts) . ')';
}

function runner_attempt_clause($max_attempts) {
    return "(runner_attempts < " . intval($max_attempts) . " OR (runner_status='retrying' AND " . runner_network_error_clause() . "))";
}

// 已退款/已取消的订单不再被 Runner 领取、回写
function runner_final_clause() {
    return " AND status NOT IN ('" . daddslashes(runner_text('已退款')) . "', '" . daddslashes(runner_text('已取消')) . "')";
}

// Runner 回调只能改还在 Runner 流程里（dockstatus 98/99）且未退款/取消的订单
function runner_guard_clause() {
    return "dockstatus IN ('98', '99')" . runner_final_clause();
}

// 服务端自己写回订单用到的列（done/failed/manual_required 等）
function runner_internal_columns() {
    return [
        'runner_status', 'runner_finished_at', 'runner_heartbeat_at', 'runner_error', 'runner_worker_id',
        'runner_claim_token', 'runner_next_run_at', 'status', 'process', 'remarks', 'dockstatus', 'uptime',
    ];
}

// Runner 通过 update 可以改的列：进度类字段和 Runner 自己的心跳/状态；金额、归属、对接、领取令牌等一律不开放
function runner_public_columns() {
    return [
        'status', 'process', 'remarks', 'name', 'kcname', 'yid',
        'courseStartTime', 'courseEndTime', 'examStartTime', 'examEndTime',
        'chapterCount', 'unfinishedChapterCount', 'cookie', 'loginstatus', 'phone',
        'runner_status', 'runner_heartbeat_at', 'runner_error', 'runner_next_run_at',
    ];
}

// 当前领取令牌是否仍然有效（订单还在 Runner 流程里）
function runner_claim_exists($DB, $oid, $token) {
    $row = $DB->get_row("SELECT oid FROM taixue_wangke_order WHERE oid='" . (int)$oid . "' AND runner_claim_token='" . daddslashes($token) . "' AND " . runner_guard_clause() . " LIMIT 1");
    return !empty($row);
}

// 按领取令牌更新订单。$fields 的值保持原样，这里统一转义一次；列名必须在 $allowed 白名单里。
// 返回命中的行数（0 表示令牌已失效或订单已不在 Runner 流程里），SQL 失败或列名不合法返回 false
function runner_update_order($DB, $oid, $token, $fields, $allowed) {
    if (empty($fields) || !is_array($fields)) {
        return 1;
    }
    $assignments = [];
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) {
            return false;
        }
        $assignments[] = "`" . $k . "`='" . daddslashes(is_scalar($v) ? (string)$v : '') . "'";
    }
    $assignments[] = "uptime='" . runner_now() . "'";
    $sql = "UPDATE taixue_wangke_order SET " . implode(',', $assignments) . " WHERE oid='" . (int)$oid . "' AND runner_claim_token='" . daddslashes($token) . "' AND " . runner_guard_clause();
    if (!$DB->query($sql)) {
        return false;
    }
    $n = $DB->affected();
    if ($n < 1 && runner_claim_exists($DB, $oid, $token)) {
        // 值与原来完全相同时 affected 也是 0，订单仍有效就算成功
        return 1;
    }
    return $n < 0 ? 0 : $n;
}

// 回调更新的统一收尾：失败、令牌失效都明确告诉 Runner
function runner_finish_update($n, $fail_msg) {
    if ($n === false) {
        runner_fail($fail_msg);
    }
    if ($n < 1) {
        runner_fail('claim lost or order no longer in runner flow', -1, 409);
    }
    exit(json_encode(['code' => 1, 'msg' => 'ok'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function runner_claim_order($DB, $platform, $cids, $claim_timeout, $max_attempts, $worker_id, $status_queue, $status_canceled, $remark_claimed) {
    $route_clause = runner_route_clause($platform, $cids);
    $attempt_clause = runner_attempt_clause($max_attempts);
    $final_clause = runner_final_clause();
    $now = runner_now();
    $worker_value = $worker_id !== '' ? $worker_id : $platform . '-api';
    $cursor = $DB->query(
        "SELECT oid, user FROM taixue_wangke_order WHERE {$route_clause} AND user!='' AND (runner_status='' OR runner_status='queued' OR runner_status='retrying') AND dockstatus IN ('98', '99') AND status!='" . daddslashes($status_canceled) . "'{$final_clause} AND {$attempt_clause} AND (runner_next_run_at='' OR runner_next_run_at IS NULL OR runner_next_run_at <= NOW()) ORDER BY oid ASC LIMIT 200"
    );
    if (!$cursor) {
        return [null, null];
    }

    while ($row = $DB->fetch($cursor)) {
        $oid = (int)$row['oid'];
        $account = trim((string)$row['user']);
        if ($oid <= 0 || $account === '') {
            continue;
        }

        $lock_name = runner_account_lock_name($platform, $account);
        $lock_row = $DB->get_row("SELECT GET_LOCK('" . daddslashes($lock_name) . "', 0) AS locked");
        if ((int)($lock_row['locked'] ?? 0) !== 1) {
            continue;
        }

        try {
            $active_order = $DB->get_row(
                "SELECT oid FROM taixue_wangke_order WHERE {$route_clause} AND user='" . daddslashes($account) . "' AND oid<>{$oid} AND runner_status IN ('claimed', 'running') AND dockstatus IN ('98', '99') AND status!='" . daddslashes($status_canceled) . "'{$final_clause} LIMIT 1"
            );
            if ($active_order) {
                continue;
            }

            $claim_token = bin2hex(random_bytes(16));
            $ok = $DB->query(
                "UPDATE taixue_wangke_order SET runner_platform=IF(runner_platform='', '" . daddslashes($platform) . "', runner_platform), runner_status='claimed', runner_claimed_at='" . daddslashes($now) . "', runner_heartbeat_at='" . daddslashes($now) . "', runner_worker_id='" . daddslashes($worker_value) . "', runner_claim_token='" . daddslashes($claim_token) . "', runner_attempts=runner_attempts+1, status='" . daddslashes($status_queue) . "', remarks='" . daddslashes($remark_claimed) . "' WHERE oid='{$oid}' AND {$route_clause} AND (runner_status='' OR runner_status='queued' OR runner_status='retrying') AND dockstatus IN ('98', '99') AND status!='" . daddslashes($status_canceled) . "'{$final_clause} AND {$attempt_clause} AND (runner_next_run_at='' OR runner_next_run_at IS NULL OR runner_next_run_at <= NOW())"
            );
            if (!$ok || $DB->affected() !== 1) {
                continue;
            }

            $order = $DB->get_row("SELECT * FROM taixue_wangke_order WHERE oid='{$oid}' LIMIT 1");
            if (!$order) {
                continue;
            }
            $order['runner_claim_token'] = $claim_token;
            $order['runner_worker_id'] = $worker_value;
            return [$order, $claim_token];
        } finally {
            runner_release_lock($DB, $lock_name);
        }
    }

    return [null, null];
}

function runner_mark_account_queued($DB, $platform, $cids, $account, $exclude_oid, $now, $status_queue, $status_canceled) {
    $route_clause = runner_route_clause($platform, $cids);
    $exclude_clause = $exclude_oid !== null ? 'AND oid<>' . intval($exclude_oid) : '';
    $remark_text = runner_text('排队中，同账号已有课程运行，请勿同时登陆');
    $active_order = $DB->get_row(
        "SELECT oid, kcname, process, remarks FROM taixue_wangke_order WHERE {$route_clause} AND user='" . daddslashes($account) . "' AND runner_status IN ('claimed', 'running') AND dockstatus IN ('98', '99') AND status!='" . daddslashes($status_canceled) . "' ORDER BY runner_claimed_at DESC, oid DESC LIMIT 1"
    );
    if ($active_order) {
        $remark_text = runner_text('排队中，当前进行课程:[') . $active_order['oid'] . '] ' . trim((string)$active_order['kcname']) . runner_text('，当前进度:') . trim((string)$active_order['process']) . runner_text('，请勿同时登陆。实时进度:') . $now . ' ' . trim((string)$active_order['remarks']);
    }
    $DB->query(
        "UPDATE taixue_wangke_order SET runner_status='queued', status='" . daddslashes($status_queue) . "', remarks='" . daddslashes(runner_substr($remark_text, 255)) . "', uptime='" . daddslashes($now) . "' WHERE {$route_clause} AND user='" . daddslashes($account) . "' {$exclude_clause} AND (runner_status='' OR runner_status='retrying') AND dockstatus IN ('98', '99') AND status!='" . daddslashes($status_canceled) . "'" . runner_final_clause()
    );
}

runner_require_admin($DB, $uid, $key);

$STATUS_PENDING = runner_text('待处理');
$STATUS_QUEUE = runner_text('排队中');
$STATUS_RUNNING = runner_text('进行中');
$STATUS_DONE = runner_text('已完成');
$STATUS_ERROR = runner_text('异常');
$STATUS_CANCELED = runner_text('已取消');
$REMARK_CLAIMED = runner_text('Runner已领取');
$REMARK_RECOVER = runner_text('Runner心跳超时，等待重新领取');
$REMARK_RECOVER_FAIL = runner_text('Runner心跳超时，已达最大重试次数');
$REMARK_DONE = runner_text('Runner已完成');
$REMARK_FAIL_WAIT = runner_text('Runner执行失败，等待重试');
$REMARK_FAIL = runner_text('Runner执行失败');
$REMARK_MANUAL = runner_text('Runner需要人工验证');
$REMARK_INTERRUPT = runner_text('Runner手动中断，等待重试');
$REMARK_NETWORK = runner_text('代理/网络异常，等待重试');

$claim_timeout = isset($conf['claim_timeout']) ? (int)$conf['claim_timeout'] : 600;
$max_attempts = isset($conf['max_attempts']) ? (int)$conf['max_attempts'] : 3;
$internal_columns = runner_internal_columns();
$guard = runner_guard_clause();

try {
switch ($act) {
    case 'ping':
        exit(json_encode(['code' => 1, 'msg' => 'pong'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    case 'claim':
        list($order, $claim_token) = runner_claim_order($DB, $platform, $cids, $claim_timeout, $max_attempts, $worker_id, $STATUS_QUEUE, $STATUS_CANCELED, $REMARK_CLAIMED);
        exit(json_encode(['code' => 1, 'data' => $order ? $order : null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    case 'maintenance':
        $route_clause = runner_route_clause($platform, $cids);
        $attempt_clause = runner_attempt_clause($max_attempts);
        $final_clause = runner_final_clause();
        $stale_sql = "COALESCE(NULLIF(runner_heartbeat_at, ''), STR_TO_DATE(SUBSTRING_INDEX(NULLIF(uptime, ''), '--', 1), '%Y-%m-%d %H:%i:%s'), STR_TO_DATE(SUBSTRING_INDEX(NULLIF(addtime, ''), '--', 1), '%Y-%m-%d %H:%i:%s'))";
        $stale_cond = "((runner_status IN ('claimed', 'running') AND ({$stale_sql} IS NULL OR TIMESTAMPDIFF(SECOND, {$stale_sql}, NOW()) > {$claim_timeout})) OR ((runner_status='' OR runner_status IS NULL) AND status IN ('" . daddslashes($STATUS_RUNNING) . "', '" . daddslashes($STATUS_QUEUE) . "') AND ({$stale_sql} IS NULL OR TIMESTAMPDIFF(SECOND, {$stale_sql}, NOW()) > {$claim_timeout})))";
        $now = runner_now();
        $DB->query('START TRANSACTION');
        // 超时的领取：还有尝试次数的回到待重试；
        $DB->query(
            "UPDATE taixue_wangke_order SET runner_status='retrying', runner_worker_id='', runner_claim_token='', runner_error=CONCAT(IFNULL(runner_error, ''), '\nstale claim recovered at ', '" . daddslashes($now) . "'), status='" . daddslashes($STATUS_PENDING) . "', remarks='" . daddslashes($REMARK_RECOVER) . "' WHERE {$route_clause} AND dockstatus IN ('98', '99'){$final_clause} AND {$attempt_clause} AND {$stale_cond}"
        );
        $recovered = $DB->affected();
        // 次数已用完的置为失败。这里不再看 runner_error 里的网络错误提示：
        // 旧错误里带这类提示会让超时的领取既不能重试、也不能置失败，一直停在 claimed 并挡住同账号的其它订单
        $DB->query(
            "UPDATE taixue_wangke_order SET runner_status='failed', runner_worker_id='', runner_claim_token='', runner_error=CONCAT(IFNULL(runner_error, ''), '\nstale claim failed at ', '" . daddslashes($now) . "'), status='" . daddslashes($STATUS_ERROR) . "', dockstatus='2', remarks='" . daddslashes($REMARK_RECOVER_FAIL) . "', runner_finished_at='" . daddslashes($now) . "', uptime='" . daddslashes($now) . "' WHERE {$route_clause} AND dockstatus IN ('98', '99'){$final_clause} AND runner_attempts >= {$max_attempts} AND {$stale_cond}"
        );
        $recovered += $DB->affected();
        $active = $DB->query("SELECT DISTINCT user FROM taixue_wangke_order WHERE {$route_clause} AND runner_status IN ('claimed', 'running') AND dockstatus IN ('98', '99') AND status!='" . daddslashes($STATUS_CANCELED) . "'{$final_clause} AND user!=''");
        $queued = 0;
        if ($active) {
            while ($row = $DB->fetch($active)) {
                $account = trim((string)$row['user']);
                if ($account === '') {
                    continue;
                }
                runner_mark_account_queued($DB, $platform, $cids, $account, null, $now, $STATUS_QUEUE, $STATUS_CANCELED);
                $queued += $DB->affected();
            }
        }
        $DB->query('COMMIT');
        exit(json_encode(['code' => 1, 'data' => ['recovered' => $recovered, 'queued' => $queued]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    case 'update':
        $oid = runner_post('oid');
        $token = runner_post('token');
        $fields = (isset($_POST['fields']) && is_string($_POST['fields'])) ? json_decode($_POST['fields'], true) : [];
        if (!$oid || !$token || !is_array($fields)) {
            runner_fail('bad request');
        }
        foreach ($fields as $k => $v) {
            if (!in_array($k, runner_public_columns(), true)) {
                runner_fail('field not allowed: ' . (is_string($k) ? preg_replace('/[^A-Za-z0-9_]/', '?', $k) : $k));
            }
        }
        runner_finish_update(runner_update_order($DB, $oid, $token, $fields, runner_public_columns()), 'update failed');

    case 'done':
        $oid = runner_post('oid');
        $token = runner_post('token');
        $remarks = runner_post('remarks');
        if (!$oid || !$token) runner_fail('bad request');
        $current = $DB->get_row("SELECT remarks FROM taixue_wangke_order WHERE oid='" . (int)$oid . "' AND runner_claim_token='" . daddslashes($token) . "' AND {$guard} LIMIT 1");
        if (!$current) {
            // 重复上报 done（上一次已成功）当作成功；其它情况是令牌失效或订单已退款/取消
            $finished = $DB->get_row("SELECT oid FROM taixue_wangke_order WHERE oid='" . (int)$oid . "' AND runner_claim_token='" . daddslashes($token) . "' AND runner_status='done' AND status='" . daddslashes($STATUS_DONE) . "' LIMIT 1");
            if ($finished) {
                exit(json_encode(['code' => 1, 'msg' => 'ok'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            runner_fail('not found or order no longer in runner flow', -1, 404);
        }
        $current_remarks = trim((string)($current['remarks'] ?? ''));
        if ($remarks !== '') {
            $current_remarks = $remarks;
        }
        if ($current_remarks === '') {
            $current_remarks = $REMARK_DONE;
        }
        $payload = [
            'runner_status' => 'done',
            'status' => $STATUS_DONE,
            'process' => '100%',
            'remarks' => $current_remarks,
            'dockstatus' => '1',
            'runner_finished_at' => runner_now(),
            'runner_heartbeat_at' => runner_now(),
        ];
        runner_finish_update(runner_update_order($DB, $oid, $token, $payload, $internal_columns), 'done failed');

    case 'failed':
        $oid = runner_post('oid');
        $token = runner_post('token');
        $error = runner_post('error');
        $attempt_limit = isset($_POST['max_attempts']) ? (int)$_POST['max_attempts'] : $max_attempts;
        if (!$oid || !$token) runner_fail('bad request');
        $row = $DB->get_row("SELECT runner_attempts FROM taixue_wangke_order WHERE oid='" . (int)$oid . "' AND runner_claim_token='" . daddslashes($token) . "' AND {$guard} LIMIT 1");
        if (!$row) runner_fail('not found', -1, 404);
        $attempts = (int)$row['runner_attempts'];
        if ($attempts < $attempt_limit) {
            $payload = [
                'runner_status' => 'retrying',
                'status' => $STATUS_PENDING,
                'dockstatus' => '98',
                'remarks' => $REMARK_FAIL_WAIT,
                'runner_finished_at' => '',
                'runner_heartbeat_at' => runner_now(),
                'runner_error' => runner_substr($error, 4000),
                'runner_worker_id' => '',
                'runner_claim_token' => '',
                'runner_next_run_at' => date('Y-m-d H:i:s', strtotime('+2 minutes')),
                'uptime' => runner_now(),
            ];
        } else {
            $payload = [
                'runner_status' => 'failed',
                'status' => $STATUS_ERROR,
                'dockstatus' => '2',
                'remarks' => $REMARK_FAIL,
                'runner_finished_at' => runner_now(),
                'runner_heartbeat_at' => runner_now(),
                'runner_error' => runner_substr($error, 4000),
                'runner_next_run_at' => '',
                'uptime' => runner_now(),
            ];
        }
        runner_finish_update(runner_update_order($DB, $oid, $token, $payload, $internal_columns), 'failed update failed');

    case 'manual_required':
        $oid = runner_post('oid');
        $token = runner_post('token');
        $message = runner_post('message');
        $error = runner_post('error');
        if (!$oid || !$token) runner_fail('bad request');
        $payload = [
            'runner_status' => 'manual_required',
            'status' => $STATUS_ERROR,
            'dockstatus' => '2',
            'remarks' => runner_substr($message, 255),
            'runner_finished_at' => runner_now(),
            'runner_heartbeat_at' => runner_now(),
            'runner_error' => runner_substr($error !== '' ? $error : $message, 4000),
            'runner_next_run_at' => '',
            'uptime' => runner_now(),
        ];
        runner_finish_update(runner_update_order($DB, $oid, $token, $payload, $internal_columns), 'manual update failed');

    case 'interrupted':
        $oid = runner_post('oid');
        $token = runner_post('token');
        if (!$oid || !$token) runner_fail('bad request');
        $sql = "UPDATE taixue_wangke_order SET runner_status='retrying', status='" . daddslashes($STATUS_PENDING) . "', dockstatus='98', remarks='" . daddslashes($REMARK_INTERRUPT) . "', runner_worker_id='', runner_claim_token='', runner_attempts=IF(runner_attempts > 0, runner_attempts - 1, 0), runner_heartbeat_at='" . runner_now() . "', runner_next_run_at=DATE_ADD(NOW(), INTERVAL 1 MINUTE), uptime='" . runner_now() . "' WHERE oid='" . (int)$oid . "' AND runner_claim_token='" . daddslashes($token) . "' AND {$guard}";
        if (!$DB->query($sql)) runner_fail('interrupted update failed');
        runner_finish_update($DB->affected(), 'interrupted update failed');

    case 'network_retry':
        $oid = runner_post('oid');
        $token = runner_post('token');
        $error = runner_post('error');
        $delay_seconds = isset($_POST['delay_seconds']) ? max(30, (int)$_POST['delay_seconds']) : 180;
        if (!$oid || !$token) runner_fail('bad request');
        $sql = "UPDATE taixue_wangke_order SET runner_status='retrying', status='" . daddslashes($STATUS_PENDING) . "', dockstatus='98', remarks='" . daddslashes($REMARK_NETWORK) . "', runner_worker_id='', runner_claim_token='', runner_attempts=IF(runner_attempts > 0, runner_attempts - 1, 0), runner_heartbeat_at='" . runner_now() . "', runner_error='" . daddslashes(runner_substr($error, 4000)) . "', runner_next_run_at=DATE_ADD(NOW(), INTERVAL {$delay_seconds} SECOND), uptime='" . runner_now() . "' WHERE oid='" . (int)$oid . "' AND runner_claim_token='" . daddslashes($token) . "' AND {$guard}";
        if (!$DB->query($sql)) runner_fail('network update failed');
        runner_finish_update($DB->affected(), 'network update failed');

    case 'workers_interrupted':
        $worker_ids = (isset($_POST['worker_ids']) && is_string($_POST['worker_ids'])) ? json_decode($_POST['worker_ids'], true) : [];
        if (!is_array($worker_ids) || empty($worker_ids)) runner_fail('bad request');
        $escaped = [];
        foreach ($worker_ids as $item) {
            if (is_scalar($item)) {
                $escaped[] = "'" . daddslashes((string)$item) . "'";
            }
        }
        if (empty($escaped)) runner_fail('bad request');
        $sql = "UPDATE taixue_wangke_order SET runner_status='retrying', status='" . daddslashes($STATUS_PENDING) . "', dockstatus='98', remarks='" . daddslashes($REMARK_INTERRUPT) . "', runner_worker_id='', runner_claim_token='', runner_attempts=IF(runner_attempts > 0, runner_attempts - 1, 0), runner_heartbeat_at='" . runner_now() . "', runner_next_run_at=DATE_ADD(NOW(), INTERVAL 1 MINUTE), uptime='" . runner_now() . "' WHERE runner_worker_id IN (" . implode(',', $escaped) . ") AND runner_status IN ('claimed', 'running') AND {$guard}";
        if (!$DB->query($sql)) runner_fail('workers interrupted failed');
        exit(json_encode(['code' => 1, 'data' => ['released' => max(0, $DB->affected())]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    default:
        runner_fail('unknown act');
}
} catch (Throwable $e) {
    // 数据库等异常：维护里开着事务时先回滚，再给 Runner 一个明确的错误
    try {
        $DB->query('ROLLBACK');
    } catch (Throwable $e2) {
    }
    runner_fail('internal error', -1, 500);
}
