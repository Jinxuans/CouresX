<?php
header('Content-Type: application/json; charset=utf-8');

// 定义版本文件路径
$versionFile = __DIR__ . '/../version.json';

// 统一响应格式
function response($code, $msg, $data = null) {
    echo json_encode([
        'code' => $code,
        'msg' => $msg,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 读取版本文件
function readVersionFile($file) {
    if (!file_exists($file)) {
        return null;
    }
    return json_decode(file_get_contents($file), true);
}

// 获取请求方法
$method = $_SERVER['REQUEST_METHOD'];

// 路由处理
if ($method === 'GET') {
    // 获取最新版本信息
    $version = readVersionFile($versionFile);
    if (empty($version)) {
        response(0, '暂无版本信息');
    }
    response(1, '获取成功', $version);
} else {
    response(0, '不支持的请求方法');
}