<?php
header('Content-Type: application/json');
$root = $_SERVER['DOCUMENT_ROOT'];
include ($root . '/confing/common.php');

// 安全权限控制：仅站长（uid 1）可用
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($userrow) ) {
    exit("你想干啥？-1");
}

// 验证是否是后台请求
function is_admin()
{
    global $userrow;
    if (empty($userrow["uid"]) || (string)$userrow["uid"] !== '1') {
        http_response_code(403);
        header("Content-Type: text/plain; charset=utf-8");
        exit('403 禁止访问');
    }
}
is_admin();

// 返回 JSON（上游内容可能不是合法 UTF-8，无效字节替换掉，避免整体编码失败）
function out_json($arr)
{
    $json = json_encode($arr, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit($json === false ? '{"curl_error":"响应编码失败","status_code":0}' : $json);
}

// 请求头统一整理成 "Key: Value" 行；支持 [键=>值] 和 ["Key: Value", ...] 两种传法
function build_header_lines($headers)
{
    $lines = [];
    if (!is_array($headers)) {
        $headers = $headers === null || $headers === '' ? [] : [$headers];
    }
    foreach ($headers as $k => $v) {
        if (is_array($v)) {
            continue;
        }
        $line = is_int($k) ? (string)$v : $k . ': ' . $v;
        // 去掉换行，防止注入额外的请求头
        $line = trim(str_replace(["\r", "\n"], '', $line));
        if ($line === '' || strpos($line, ':') === false) {
            continue;
        }
        // 压缩编码交给 curl 自己协商并解码，不能手动指定
        if (stripos($line, 'accept-encoding:') === 0) {
            continue;
        }
        $lines[] = $line;
    }
    return $lines;
}

// 通用的请求方法：返回上游原始响应体、状态码、耗时、大小和 curl 错误信息
function sendRequest($url, $method, $params, $headers, $cookie) {
    $start_time = microtime(true); // 记录开始时间

    // GET/HEAD 的参数拼在 URL 上，不带请求体
    $body_params = null;
    if (is_array($params) && count($params) > 0) {
        if ($method === 'GET' || $method === 'HEAD') {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
        } else {
            $body_params = http_build_query($params);
        }
    } elseif (is_string($params) && $params !== '' && $method !== 'GET' && $method !== 'HEAD') {
        $body_params = $params;
    }

    $ch = curl_init();

    // 设置请求 URL
    curl_setopt($ch, CURLOPT_URL, $url);

    // 设置请求方法
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($method === 'HEAD') {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    }

    // 设置请求参数
    if ($body_params !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body_params);
    }

    // 设置请求头
    $header_lines = build_header_lines($headers);
    if ($header_lines) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $header_lines);
    }

    // 设置 cookie
    if (is_string($cookie) && $cookie !== '') {
        curl_setopt($ch, CURLOPT_COOKIE, $cookie);
    }

    // 只允许 http/https（含重定向），并限制超时和响应大小
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_ENCODING, '');

    // 接收返回的数据（最多 5MB）
    $max_body = 5 * 1024 * 1024;
    $body = '';
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$body, $max_body) {
        $body .= $chunk;
        if (strlen($body) > $max_body) {
            return 0;
        }
        return strlen($chunk);
    });

    // 执行请求
    curl_exec($ch);
    $curl_error = curl_errno($ch) ? curl_error($ch) : '';

    // 获取状态码
    $status_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

    // 获取大小（以 KB 为单位）
    $size = round(strlen($body) / 1024, 2);

    // 关闭 cURL 资源
    curl_close($ch);

    // 获取耗时
    $elapsed_time = microtime(true) - $start_time;

    return array(
        'response' => $body, // 上游原始响应体
        'status_code' => $status_code,
        'elapsed_time' => $elapsed_time,
        'size' => $size,
        'curl_error' => $curl_error
    );
}

// 获取请求参数
$url = isset($_POST['url']) && is_string($_POST['url']) ? trim($_POST['url']) : '';
$method = isset($_POST['method']) && is_string($_POST['method']) ? strtoupper(trim($_POST['method'])) : 'GET';
$params = isset($_POST['params']) ? $_POST['params'] : null;
$headers = isset($_POST['headers']) ? $_POST['headers'] : null;
$cookie = isset($_POST['cookie']) ? $_POST['cookie'] : '';

// 只允许 http/https 地址
$scheme = $url === '' ? '' : parse_url($url, PHP_URL_SCHEME);
if (!is_string($scheme) || !in_array(strtolower($scheme), array('http', 'https'), true)) {
    out_json(array('response' => '', 'status_code' => 0, 'elapsed_time' => 0, 'size' => 0, 'curl_error' => '请输入 http:// 或 https:// 开头的接口地址'));
}
if (!in_array($method, array('GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'), true)) {
    out_json(array('response' => '', 'status_code' => 0, 'elapsed_time' => 0, 'size' => 0, 'curl_error' => '不支持的请求方式'));
}

// 发送请求并返回结果
out_json(sendRequest($url, $method, $params, $headers, $cookie));
