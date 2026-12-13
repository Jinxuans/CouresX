<?php

try {
    
    $Root = $_SERVER['DOCUMENT_ROOT'];
    include ($Root . '/confing/common.php');
    // 只有已登录的站长（uid 1）可以看监控、控制后台任务
    if ($islogin != 1 || empty($userrow) || (int)$userrow['uid'] !== 1) {
        header("HTTP/1.0 404 Not Found");
        echo "<h1>404 Not Found</h1>";
        echo "<p>The page you are looking for could not be found.</p>";
        exit();
    }

    // 后台任务状态与控制（index/jkzx.php）：GET 取状态；POST op=start|stop|restart|config
    if (($_GET['act'] ?? '') === 'daemon') {
        require_once __DIR__ . '/supervisorctl.php';
        // 前面的 include 可能已输出空白，此时再发头会在 display_errors 开启时把警告混进 JSON
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        $op = $_GET['op'] ?? '';
        $result = [true, ''];
        if ($op !== '') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                if (!headers_sent()) {
                    http_response_code(405);
                }
                exit(json_encode(['code' => -1, 'msg' => '请使用 POST'], JSON_UNESCAPED_UNICODE));
            }
            // 自定义请求头只有本站页面的 ajax 能带上，跨站表单提交带不了（防 CSRF）
            if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
                if (!headers_sent()) {
                    http_response_code(403);
                }
                exit(json_encode(['code' => -1, 'msg' => '请求来源无效'], JSON_UNESCAPED_UNICODE));
            }
            set_time_limit(60);
            switch ($op) {
                case 'start':
                    $result = svctl_start();
                    break;
                case 'stop':
                    $result = svctl_stop();
                    break;
                case 'restart':
                    $result = svctl_restart();
                    break;
                case 'config':
                    if (svctl_save_config($_POST) === false) {
                        $result = [false, '无法写入 ' . svctl_path('conf')];
                    } elseif (svctl_read()['running']) {
                        // 重启是异步的：马上返回，由后台进程等进行中的任务做完后按新配置重新启动
                        list($ok, $msg) = svctl_restart();
                        $result = [$ok, $ok ? '已保存。' . $msg : '已保存，重启失败：' . $msg];
                    } else {
                        $result = [true, '已保存，启动后生效'];
                    }
                    break;
                default:
                    $result = [false, '未知操作'];
            }
        }
        exit(json_encode(
            ['code' => $result[0] ? 1 : -1, 'msg' => $result[1], 'data' => svctl_view()],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }

    $logFiles = [
        ['type' => '自动同步', 'path' => __DIR__ . '/logs/redis_chu_log.txt'],
        ['type' => '安排新订单', 'path' => __DIR__ . '/logs/redis_addchu_log.txt'],
        ['type' => '重刷订单', 'path' => __DIR__ . '/logs/plbs_log.txt'],
        ['type' => '批量同步', 'path' => __DIR__ . '/logs/pltb_log.txt'],
        // 添加更多 Redis 实例的日志文件路径...
    ];

    // 消费者日志追加写、最新在文件末尾：读末尾约 1500 字节，从完整的一行开始，按行倒序（最新在上）
    function monitor_log_tail($path, $bytes = 1500)
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return '';
        }
        fseek($fh, 0, SEEK_END);
        $size = ftell($fh);
        $length = min($size, $bytes);
        $cut = $length < $size;
        // 多读一个字节：它是换行说明截取位置正好在行首，第一行是完整的
        $from = $cut ? $size - $length - 1 : 0;
        fseek($fh, $from, SEEK_SET);
        $data = $size > 0 ? (string)fread($fh, $length + ($cut ? 1 : 0)) : '';
        fclose($fh);
        if ($cut) {
            $head = substr($data, 0, 1);
            $data = substr($data, 1);
            if ($head !== "\n") {
                $pos = strpos($data, "\n");
                // 整段都没有换行（单行超长）时只能保留这一截
                $data = $pos === false ? $data : substr($data, $pos + 1);
            }
        }
        $lines = preg_split('/\r?\n/', rtrim($data, "\r\n"));
        return implode("\n", array_reverse($lines));
    }

    $logContents = [];

    foreach ($logFiles as $log) {
        $logContents[] = ['type' => $log['type'], 'log' => monitor_log_tail($log['path'])];
    }

    header('Content-Type: application/json');

    // 截断处可能切开多字节字符，非法字节替换掉，避免整个 json_encode 失败
    echo json_encode($logContents, JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Exception $e) {
    // 捕获异常，并记录异常信息
    $errorMessage = $e->getMessage();
    // 记录错误信息到日志文件或其他地方
    echo json_encode(["code" => -1, "msg" => "发生错误：$errorMessage"]);
}
?>