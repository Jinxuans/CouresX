<?php
// 该文件不对外提供服务，任何访问一律返回 404
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
exit('404 Not Found');
