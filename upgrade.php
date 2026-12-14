<?php

// 命令行数据库升级：拉完新代码后在站点根目录执行
//   php upgrade.php          执行升级（补表、补列、补索引、整理旧数据），可重复执行
//   php upgrade.php --check  只列出待执行的变更；有待执行的变更时退出码为 1
// 数据多、后台点升级容易超时，或要放进部署脚本时用它；和后台"系统信息与更新"执行的是同一套步骤。

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/confing/common.php';
require_once __DIR__ . '/confing/schema.php';

if (!($DB->link instanceof mysqli)) {
    fwrite(STDERR, "当前数据库驱动不是 mysqli，无法升级\n");
    exit(2);
}
$link = $DB->link;

$plan = schema_plan($link);
echo "程序版本 " . APP_VERSION . "，数据库结构版本 " . schema_db_version($link) . "（代码要求 " . DB_SCHEMA_VERSION . "）\n";
if (!$plan) {
    echo "数据库已是最新，没有待执行的变更\n";
    exit(0);
}
echo "待执行的变更：\n";
foreach ($plan as $item) {
    echo "  - {$item}\n";
}
if (in_array('--check', array_slice($argv, 1), true)) {
    exit(1);
}

echo "开始升级……\n";
$started = microtime(true);
$result = schema_upgrade($link, array(
    'version' => APP_VERSION,
    'sitename' => isset($conf['sitename']) ? (string)$conf['sitename'] : '',
    'verification' => isset($conf['verification']) ? (string)$conf['verification'] : '',
    'serverIP' => isset($conf['serverIP']) ? (string)$conf['serverIP'] : '',
));
if (!$result['ok']) {
    fwrite(STDERR, "升级未完成，下列步骤执行失败（修正后可以再次执行）：\n");
    foreach ($result['errors'] as $error) {
        fwrite(STDERR, "  - {$error}\n");
    }
    exit(2);
}
printf("升级完成，用时 %.1f 秒\n", microtime(true) - $started);
$rest = schema_plan($link);
if ($rest) {
    echo "仍有未完成的变更：\n";
    foreach ($rest as $item) {
        echo "  - {$item}\n";
    }
    exit(1);
}
exit(0);
