<?php

// 数据库结构：表、默认配置、索引和增量升级步骤。
// 安装程序（install/api.php）、后台"系统信息与更新"（apiadmin.php?act=sys_upgrade）和命令行 upgrade.php 共用，
// 只依赖传进来的 mysqli 连接；调用方负责连接，并先 mysqli_report(MYSQLI_REPORT_OFF)。

require_once __DIR__ . '/version.php';

// 执行一条语句，失败时记录原因
function inst_q($mysqli, $sql, $label, &$errors)
{
  if ($mysqli->query($sql) === false) {
    $errors[] = $label . '：' . $mysqli->error;
    return false;
  }
  return true;
}

function inst_create_sql($table, $columns)
{
  $defs = array();
  foreach ($columns as $name => $type) {
    $defs[] = $name . ' ' . trim($type);
  }
  return 'CREATE TABLE ' . $table . ' (' . implode(', ', $defs) . ')';
}

// 当前列类型（小写），表或列不存在返回 null
function inst_col_type($mysqli, $table, $column)
{
  $res = $mysqli->query("SHOW COLUMNS FROM $table LIKE '" . $mysqli->real_escape_string($column) . "'");
  if (!$res) {
    return null;
  }
  $row = $res->fetch_assoc();
  return $row ? strtolower($row['Type']) : null;
}

function inst_varchar_len($type)
{
  return preg_match('/^varchar\((\d+)\)/', (string)$type, $m) ? (int)$m[1] : 0;
}

// 已有表里缺少的索引：表名 => 索引名 => 列；表不存在时跳过（建表失败已经记过错误）
function schema_missing_indexes($mysqli, $tableIndexes)
{
  $missing = array();
  foreach ($tableIndexes as $table => $indexes) {
    $res = $mysqli->query("SHOW INDEX FROM $table");
    if ($res === false) {
      continue;
    }
    $existing = array();
    while ($row = $res->fetch_assoc()) {
      $existing[strtolower($row['Key_name'])] = true;
    }
    foreach ($indexes as $name => $columns) {
      if (!isset($existing[strtolower($name)])) {
        $missing[$table][$name] = $columns;
      }
    }
  }
  return $missing;
}

// 按索引名补齐缺少的索引；同一张表缺的索引合成一条 ALTER，只重建一次表。已有的同名索引不改。
// 先按不锁表的在线方式加（加索引期间表照常读写），引擎不支持时再按普通方式加
function inst_ensure_indexes($mysqli, $tableIndexes, &$errors)
{
  foreach (schema_missing_indexes($mysqli, $tableIndexes) as $table => $indexes) {
    $adds = array();
    foreach ($indexes as $name => $columns) {
      // uniq_ 开头的是唯一索引
      $adds[] = (strpos($name, 'uniq_') === 0 ? 'ADD UNIQUE INDEX' : 'ADD INDEX') . " $name $columns";
    }
    $sql = "ALTER TABLE $table " . implode(', ', $adds);
    if ($mysqli->query($sql . ', ALGORITHM=INPLACE, LOCK=NONE') === false) {
      inst_q($mysqli, $sql, "给表 $table 加索引", $errors);
    }
  }
}

// 取前 $len 个字符（按 UTF-8 字符算，不会截断半个字）
function inst_cut($s, $len)
{
  return preg_match('/^.{0,' . (int)$len . '}/su', (string)$s, $m) ? $m[0] : '';
}

// 一批店铺配置写入新表；已有的行不覆盖（ON DUPLICATE KEY UPDATE 只是占位，不改任何列）
function inst_mall_flush($mysqli, $table, $columns, &$tuples, &$errors)
{
  if (!$tuples) {
    return true;
  }
  $ok = inst_q($mysqli, "INSERT INTO $table ($columns) VALUES " . implode(',', $tuples) . ' ON DUPLICATE KEY UPDATE uid=uid', "迁移店铺配置到 $table", $errors);
  $tuples = array();
  return $ok;
}

// 把 class / fenlei 表 mall_custom 列里的店铺配置（JSON）迁到 taixue_wangke_mall_class / taixue_wangke_mall_fenlei。
// 每批 1000 个商品；坏 JSON、不是数组的条目跳过；同一商品里同一店铺有多条时取第一条（和原来按顺序找的结果一致）。
// 迁完在配置表记一条标记，之后不再迁；已在新表里的行不覆盖，迁移后店主在新表里改的数据不会被旧 JSON 冲掉。mall_custom 列保留不动
function inst_mall_migrate($mysqli, &$errors)
{
  $res = $mysqli->query("SELECT k FROM taixue_wangke_config WHERE v='mall_custom_migrated' LIMIT 1");
  if ($res === false) {
    $errors[] = '检查店铺配置迁移标记：' . $mysqli->error;
    return;
  }
  if ($res->num_rows > 0) {
    return;
  }
  if (function_exists('set_time_limit')) {
    @set_time_limit(0);
  }

  // 商品
  $last = 0;
  while (true) {
    $res = $mysqli->query("SELECT cid, fenlei, mall_custom FROM taixue_wangke_class WHERE cid > $last AND mall_custom IS NOT NULL AND mall_custom <> '' ORDER BY cid LIMIT 1000");
    if ($res === false) {
      $errors[] = '读取商品的店铺配置：' . $mysqli->error;
      return;
    }
    if ($res->num_rows == 0) {
      break;
    }
    $tuples = array();
    while ($row = $res->fetch_assoc()) {
      $last = (int)$row['cid'];
      $mc = json_decode($row['mall_custom'], true);
      if (!is_array($mc)) {
        continue;
      }
      $seen = array();
      foreach ($mc as $e) {
        if (!is_array($e) || !isset($e['uid']) || !is_scalar($e['uid'])) {
          continue;
        }
        $uid = (int)$e['uid'];
        if ($uid < 1 || isset($seen[$uid])) {
          continue;
        }
        $seen[$uid] = true;
        $name = isset($e['name']) && is_scalar($e['name']) ? "'" . $mysqli->real_escape_string(inst_cut($e['name'], 255)) . "'" : 'NULL';
        $price = isset($e['price']) && is_numeric($e['price']) && abs((float)$e['price']) < 1e9 ? "'" . sprintf('%.4F', round((float)$e['price'], 4)) . "'" : 'NULL';
        $status = isset($e['status']) && $e['status'] == 1 ? 1 : 0;
        // 没写分类的取商品当前的分类（和原来补默认值一致）
        $fenleiSrc = array_key_exists('fenlei', $e) ? $e['fenlei'] : $row['fenlei'];
        $fenlei = isset($fenleiSrc) && is_scalar($fenleiSrc) ? "'" . $mysqli->real_escape_string(inst_cut($fenleiSrc, 11)) . "'" : 'NULL';
        $tuples[] = "($uid,$last,$name,$price,$status,$fenlei)";
        if (count($tuples) >= 500 && !inst_mall_flush($mysqli, 'taixue_wangke_mall_class', 'uid,cid,name,price,status,fenlei', $tuples, $errors)) {
          return;
        }
      }
    }
    $res->free();
    if (!inst_mall_flush($mysqli, 'taixue_wangke_mall_class', 'uid,cid,name,price,status,fenlei', $tuples, $errors)) {
      return;
    }
  }

  // 分类（数量有限，一次读完）
  $res = $mysqli->query("SELECT id, mall_custom FROM taixue_wangke_fenlei WHERE mall_custom IS NOT NULL AND mall_custom <> '' ORDER BY id");
  if ($res === false) {
    $errors[] = '读取分类的店铺配置：' . $mysqli->error;
    return;
  }
  $tuples = array();
  while ($row = $res->fetch_assoc()) {
    $fid = (int)$row['id'];
    $mc = json_decode($row['mall_custom'], true);
    if (!is_array($mc)) {
      continue;
    }
    $seen = array();
    foreach ($mc as $e) {
      if (!is_array($e) || !isset($e['uid']) || !is_scalar($e['uid'])) {
        continue;
      }
      $uid = (int)$e['uid'];
      if ($uid < 1 || isset($seen[$uid])) {
        continue;
      }
      $seen[$uid] = true;
      $name = isset($e['name']) && is_scalar($e['name']) ? "'" . $mysqli->real_escape_string(inst_cut($e['name'], 255)) . "'" : 'NULL';
      // 没写显示状态的按显示算（和原来补默认值一致）
      $status = !array_key_exists('status', $e) || (isset($e['status']) && $e['status'] == 1) ? 1 : 0;
      $tuples[] = "($uid,$fid,$name,$status)";
      if (count($tuples) >= 500 && !inst_mall_flush($mysqli, 'taixue_wangke_mall_fenlei', 'uid,fid,name,status', $tuples, $errors)) {
        return;
      }
    }
  }
  $res->free();
  if (!inst_mall_flush($mysqli, 'taixue_wangke_mall_fenlei', 'uid,fid,name,status', $tuples, $errors)) {
    return;
  }

  inst_q($mysqli, "INSERT INTO taixue_wangke_config (v, k) VALUES ('mall_custom_migrated', '1') ON DUPLICATE KEY UPDATE k='1'", '记录店铺配置迁移完成', $errors);
}

// 表结构：表名 => 列名 => 列定义
function schema_tables()
{
  return array(
    'taixue_wangke_config' => array(
      'v' => 'VARCHAR(180) COLLATE utf8mb4_unicode_ci PRIMARY KEY ',
      'k' => 'TEXT COLLATE utf8mb4_unicode_ci',
    ),
    'taixue_wangke_class' => array(
      'cid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'sort' => 'INT(50) DEFAULT 10',
      'name' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "网课平台名字" ',
      'getnoun' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "查询参数" ',
      'noun' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "对接参数" ',
      'nocheck' => 'INT(11) COMMENT "是否无查下单" DEFAULT 0',
      'changePass' => 'INT(11) COMMENT "是否支持改密" DEFAULT 0',
      'price' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "定价" ',
      'queryplat' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "查询平台" ',
      'docking' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "对接平台" ',
      'yunsuan' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "代理费率运算" DEFAULT "*" ',
      'content' => 'VARCHAR(1000) COLLATE utf8mb4_unicode_ci COMMENT "说明" ',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "添加时间" ',
      'uptime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "更新时间" ',
      'status' => 'INT(11) COMMENT "状态0为下架。1为上架" DEFAULT 1',
      'fenlei' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci COMMENT "分类" ',
      'mall_custom' => 'MEDIUMTEXT COLLATE utf8mb4_unicode_ci',
      'runner_platform' => 'VARCHAR(50) COLLATE utf8mb4_unicode_ci COMMENT "本地Runner平台" DEFAULT "" ',
    ),
    'taixue_wangke_dengji' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'sort' => 'INT(11) COLLATE utf8mb4_unicode_ci DEFAULT 0',
      'name' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'rate' => 'DECIMAL(10,2)',
      'money' => 'DECIMAL(10,2)',
      'addkf' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT 1',
      'gjkf' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT 1',
      'czAuth' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT 0',
      'status' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'time' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
    ),
    'taixue_wangke_fenlei' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'status' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'sort' => 'INT(11) DEFAULT 0',
      'name' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci',
      'time' => 'VARCHAR(32) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'mall_custom' => 'MEDIUMTEXT COLLATE utf8mb4_unicode_ci',
    ),
    // 店铺（代理）的商品配置：店铺 uid + 商品 cid 一行；没有行 = 下架、名称/分类跟随商品、默认售价
    'taixue_wangke_mall_class' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uid' => 'INT(11) NOT NULL DEFAULT 0 COMMENT "店铺(代理)uid" ',
      'cid' => 'INT(11) NOT NULL DEFAULT 0 COMMENT "商品cid" ',
      'name' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT "店铺自定义名称，NULL跟随商品" ',
      'price' => 'DECIMAL(14,4) DEFAULT NULL COMMENT "店铺售价，NULL用默认售价" ',
      'status' => 'TINYINT(4) NOT NULL DEFAULT 0 COMMENT "店铺里是否上架" ',
      'fenlei' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT "店铺里的分类" ',
      'sort' => 'INT(11) NOT NULL DEFAULT 0 COMMENT "店铺里的排序，大的靠前" ',
    ),
    // 店铺（代理）的分类配置：店铺 uid + 分类 id 一行；没有行 = 显示、名称跟随分类
    'taixue_wangke_mall_fenlei' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uid' => 'INT(11) NOT NULL DEFAULT 0 COMMENT "店铺(代理)uid" ',
      'fid' => 'INT(11) NOT NULL DEFAULT 0 COMMENT "分类id" ',
      'name' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT "店铺自定义名称，NULL跟随分类" ',
      'status' => 'TINYINT(4) NOT NULL DEFAULT 1 COMMENT "店铺里是否显示" ',
    ),
    'taixue_wangke_gongdan' => array(
      'gid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uid' => 'INT(3)',
      'region' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "工单类型" ',
      'title' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "工单标题" ',
      'content' => 'VARCHAR(6666) COLLATE utf8mb4_unicode_ci COMMENT "工单内容" ',
      'state' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci COMMENT "工单状态" ',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "添加时间" ',
    ),
    'taixue_wangke_help' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'title' => 'VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'content' => 'TEXT COLLATE utf8mb4_unicode_ci',
      'addTime' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'upTime' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'ip' => 'VARCHAR(50) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'sort' => 'INT(11) DEFAULT 0',
      'status' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'readUIDS' => 'VARCHAR(4000) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
    ),
    'taixue_wangke_huoyuan' => array(
      'hid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'pt' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'name' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'url' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "不带http|https 顶级" ',
      'user' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'pass' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'token' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'ip' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'cookie' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'money' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'status' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT 1 ',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'endtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      
      'ckjk' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "查课接口" ',
      'ck_post' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "查课请求方式" DEFAULT 1 ',
      'ckcs' => 'VARCHAR(2000) COLLATE utf8mb4_unicode_ci COMMENT "查课参数" ',
      'ck_okcode' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "查课成功Code" DEFAULT 1 ',
      'ck_datakey' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "查课数据键" DEFAULT "data" ',
      'ck_kcnamekey' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "查课数据课程名称键" DEFAULT "name" ',
      'ck_kcidkey' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "查课数据课程ID键" DEFAULT "id" ',
      
      'xdjk' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "下单接口" ',
      'xd_post' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "下单请求方式" DEFAULT 1 ',
      'xdcs' => 'VARCHAR(2000) COLLATE utf8mb4_unicode_ci COMMENT "下单参数" ',
      'xd_okcode' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "下单成功Code" DEFAULT 0 ',
      'xd_yidkey' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "下单成功上游的订单ID键" DEFAULT "id" ',
      
      'jdjk' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "同步进度接口" ',
      'jd_post' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "同步进度请求方式" DEFAULT 1 ',
      'jdcs' => 'VARCHAR(2000) COLLATE utf8mb4_unicode_ci COMMENT "同步进度参数" ',
      'jd_okcode' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "同步进度成功Code" DEFAULT 1 ',
      'jd_datakey' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键" DEFAULT "data" ',
      'jd_datakey_kcname' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-课程名称" DEFAULT "kcname" ',
      'jd_datakey_status' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-状态" DEFAULT "status" ',
      'jd_datakey_process' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-进度" DEFAULT "process" ',
      'jd_datakey_remarks' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-日志" DEFAULT "remarks" ',
      'jd_datakey_kcks' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-课程开始时间" DEFAULT "courseStartTime" ',
      'jd_datakey_kcjs' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-课程结束时间" DEFAULT "courseEndTime" ',
      'jd_datakey_ksks' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-考试开始时间" DEFAULT "examStartTime" ',
      'jd_datakey_ksjs' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci COMMENT "同步进度数据键-考试结束时间" DEFAULT "examEndTime" ',
      
      'bsjk' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "补刷接口" ',
      'bs_post' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "补刷请求方式" DEFAULT 1 ',
      'bscs' => 'VARCHAR(2000) COLLATE utf8mb4_unicode_ci COMMENT "补刷参数" ',
      'bs_okcode' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "补刷成功Code" DEFAULT 1 ',
      
      'post' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT 1 ',
      'changePass_type' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci COMMENT "改密请求方式" DEFAULT 1',
      'changePass_jk' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'changePass_cs' => 'VARCHAR(2000) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'smtp_money' => 'INT(11) DEFAULT 15 ',
    ),
    'taixue_wangke_log' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uid' => 'INT(11)',
      'type' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'text' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'money' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'smoney' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'ip' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'addtime' => 'TIMESTAMP ON UPDATE CURRENT_TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT "添加时间" ',
    ),
    'taixue_wangke_mijia' => array(
      'mid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uid' => 'INT(11) ',
      'cid' => 'INT(11) ',
      'mode' => 'INT(11) COMMENT "0.价格的基础上扣除 1.倍数的基础上扣除 2.直接定价" ',
      'price' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'addtime' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'uptime' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
    ),
    'taixue_wangke_pay' => array(
      'oid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'out_trade_no' => 'VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'trade_no' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'type' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'uid' => 'INT(11) ',
      'num' => 'INT(11) DEFAULT 1',
      'addtime' => 'DATETIME ',
      'endtime' => 'DATETIME ',
      'name' => 'VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'money' => 'VARCHAR(32) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'money2' => 'VARCHAR(32) COLLATE utf8mb4_unicode_ci COMMENT "代理商城收支" ',
      'domain' => 'VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'status' => 'INT(11) ',
      'payUser' => 'VARCHAR(200) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'ip' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
    ),
    'taixue_wangke_user' => array(
      'uid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uuid' => 'INT(11) ',
      'user' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'pass' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'name' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'qq_openid' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "QQUID" ',
      'nickname' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "QQ昵称" ',
      'faceimg' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "QQ头像" ',
      'money' => 'DECIMAL(10,3) DEFAULT "0.00" ',
      'zcz' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT "0" ',
      'addprice' => 'DECIMAL(10,2) COMMENT "加价" DEFAULT "1.00" ',
      '`key`' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'yqm' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "邀请码" ',
      'yqprice' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "邀请单价" DEFAULT "0.20" ',
      'notice' => 'TEXT COLLATE utf8mb4_unicode_ci',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "添加/注册时间" ',
      'endtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "最后一次登录时间" ',
      'ip' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "当前登录ip" ',
      'endip' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "最后一次登录ip" ',
      'endaddress' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "上次登录地址" ',
      'grade' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'active' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT 1',
      'qq' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT 123456',
      'wx' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT 123456',
      'tourist' => 'INT(2) DEFAULT 0',
      'ck' => 'INT(11) DEFAULT 0',
      'xd' => 'INT(11) DEFAULT 0',
      'jd' => 'INT(11) DEFAULT 0',
      'bs' => 'INT(11) DEFAULT 0',
      'ck1' => 'INT(11) DEFAULT 0',
      'xd1' => 'INT(11) DEFAULT 0',
      'jd1' => 'INT(11) DEFAULT 0',
      'bs1' => 'INT(11) DEFAULT 0',
      'paydata' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "支付独立配置" ',
      'touristdata' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "商城独立配置" ',
      'fldata' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "商城分类独立配置" ',
      'cldata' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "商城商品独立配置" ',
      'czAuth' => 'VARCHAR(11) COLLATE utf8mb4_unicode_ci COMMENT "在线充值权限" DEFAULT 0',
    ),
    'taixue_wangke_order' => array(
      'oid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uid' => 'INT(11) ',
      'cid' => 'INT(11) COMMENT "平台ID" ',
      'hid' => 'INT(11) COMMENT "接口ID" ',
      'yid' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "对接站ID" ',
      'ptname' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "平台名字" ',
      'school' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "学校" ',
      'name' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "姓名" ',
      'user' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "账号" ',
      'pass' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "密码" ',
      'phone' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "手机号" ',
      'kcid' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "课程ID" ',
      'kcname' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "课程名字" ',
      'courseStartTime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "课程开始时间" ',
      'courseEndTime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "课程结束时间" ',
      'examStartTime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "考试开始时间" ',
      'examEndTime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "考试结束时间" ',
      'chapterCount' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "总章数" ',
      'unfinishedChapterCount' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "剩余章数" ',
      'cookie' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "cookie" ',
      'fees' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "扣费" ',
      'shoujia' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "商城售价" ',
      'noun' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "对接标识" ',
      'miaoshua' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "0不秒 1秒" DEFAULT 0 ',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "添加时间" ',
      'ip' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "下单ip" ',
      'dockstatus' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "对接状态 0待 1成 2失 3重复 4取消" DEFAULT 0 ',
      'loginstatus' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "" ',
      'status' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "" DEFAULT "待处理" ',
      'process' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "" ',
      'bsnum' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "补刷次数" DEFAULT 0 ',
      'remarks' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "备注" ',
      'uptime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "" ',
      'qg' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "" ',
      'out_trade_no' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "" ',
      'paytime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "" ',
      'payUser' => 'VARCHAR(200) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'type' => 'VARCHAR(200) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'runner_platform' => 'VARCHAR(50) COLLATE utf8mb4_unicode_ci COMMENT "本地Runner平台" DEFAULT "" ',
      'runner_status' => 'VARCHAR(50) COLLATE utf8mb4_unicode_ci COMMENT "Runner机器状态" DEFAULT "" ',
      'runner_claimed_at' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "Runner领取时间" DEFAULT "" ',
      'runner_worker_id' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci COMMENT "Runner设备ID" DEFAULT "" ',
      'runner_claim_token' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci COMMENT "Runner领取令牌" DEFAULT "" ',
      'runner_heartbeat_at' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "Runner心跳时间" DEFAULT "" ',
      'runner_next_run_at' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "Runner下次执行时间" DEFAULT "" ',
      'runner_finished_at' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "Runner完成时间" DEFAULT "" ',
      'runner_attempts' => 'INT(11) COMMENT "Runner尝试次数" DEFAULT 0 ',
      'runner_error' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "Runner错误" ',
    ),
    'taixue_wangke_kami' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'codeKey' => 'VARCHAR(250) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'code' => 'VARCHAR(250) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'price' => 'VARCHAR(6000) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'onlynum' => 'VARCHAR(6000) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'status' => 'VARCHAR(50) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'user' => 'VARCHAR(250) COLLATE utf8mb4_unicode_ci COMMENT "使用者" ',
      'user_uid' => 'VARCHAR(250) COLLATE utf8mb4_unicode_ci COMMENT "使用者UID"  ',
      'usetime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "使用时间" ',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'uptime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'endtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
    ),
    'taixue_wangke_homenotice' => array(
      'id' => 'INT(11) AUTO_INCREMENT PRIMARY KEY', 
      'sort' => 'INT(50) DEFAULT 10',
      'status' => 'VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'title' => 'VARCHAR(250) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'content' => 'TEXT COLLATE utf8mb4_unicode_ci',
      'readUIDS' => 'VARCHAR(4000) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'author' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'top' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
      'uptime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT "" ',
    ),
    'taixue_wangke_emails' => array(
      'eid' => 'INT(11) AUTO_INCREMENT PRIMARY KEY',
      'uid' => 'INT(11) ',
      'cpid' => 'INT(11) ',
      'status' => 'VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT 0 COMMENT "发送状态" ',
      'status_t' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "状态备注" ',
      'f' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "发送人账号" ',
      'f_t' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "发送标题" ',
      'f_c' => 'TEXT COLLATE utf8mb4_unicode_ci COMMENT "发送内容" ',
      'j' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "接收人账号" ',
      'type' => 'VARCHAR(100) COLLATE utf8mb4_unicode_ci COMMENT "标识" ',
      'addtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "添加时间" ',
      'endtime' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci COMMENT "发送时间" ',
    ),
  );
}

// 默认配置项（全新安装写入；增量升级只补缺少的项）。$site：version、sitename、verification、serverIP
function schema_config_defaults($site)
{
  return [
    [
      "v" => 'version',
      "k" => $site['version'],
    ],
    [
      "v" => 'paolu',
      "k" => '0',
    ],
    [
      "v" => 'paolu_t',
      "k" => '我们跑路啦~有缘江湖再见',
    ],
    [
      "v" => 'paolu_u',
      "k" => 'paolu.php',
    ],
    [
      "v" => 'login_etime',
      "k" => '2880',
    ],
    [
      "v" => 'menuList',
      "k" => '[{ "title": "首页", "children": [], "icon": "layui-icon layui-icon-home", "href": "home1", "admin": false, "hidden": false, "type": "shou3ye4_home" }, { "title": "后台管理", "icon": "layui-icon layui-icon-set", "children": [{ "title": "网站管理", "icon": "", "href": "", "children": [{ "title": "网站设置", "icon": "", "href": "wzsz", "children": [] }, { "title": "帮助设置", "icon": "", "href": "helpsz", "children": [], "type": "bang1zhu4she4zhi4_692" }], "type": "wang3zhan4guan3li3_302" }, { "title": "商品管理", "icon": "", "href": "", "children": [{ "title": "对接设置", "icon": "", "href": "djsz", "children": [], "type": "dui4jie1she4zhi4_491" }, { "title": "分类设置", "icon": "", "href": "flsz", "children": [], "type": "fen1lei4she4zhi4_729" }, { "title": "商品设置", "icon": "", "href": "spsz", "children": [], "type": "shang1pin3she4zhi4_392" }, { "title": "密价设置", "icon": "", "href": "mjsz", "children": [], "type": "mi4jia4she4zhi4_767" }], "type": "shang1pin3guan3li3_225" }, { "title": "代理等级", "icon": "", "href": "dldj", "children": [], "type": "dai4li3deng3ji2_973" }, { "title": "卡密管理", "icon": "", "href": "kamisz", "children": [], "type": "ka3mi4guan3li3_74" }], "admin": true, "type": "hou4tai2guan3li3_61" }, { "title": "学习中心", "icon": "layui-icon layui-icon-component", "href": "", "children": [{ "title": "提交订单", "icon": "", "href": "add_pl", "children": [], "admin": false, "type": "ti2jiao1ding4dan1_796" }, { "title": "订单管理", "icon": "", "href": "list", "children": [], "type": "ding4dan1guan3li3_848" }, { "title": "接单商城", "icon": "", "href": "tourist_spsz", "children": [], "type": "jie1dan1shang1cheng2_892" }, { "title": "强国学习", "icon": "", "href": "", "children": [{ "title": "ax强国", "icon": "", "href": "axqg", "children": [], "type": "axqiang2guo2_176" }], "type": "qiang2guo2xue2xi2_169" }], "type": "xue2xi2zhong1xin1_803" }, { "title": "个人中心", "icon": "layui-icon layui-icon-username", "href": "", "children": [{ "title": "个人信息", "icon": "", "href": "userinfo", "children": [], "type": "ge4ren2xin4xi1_185" }, { "title": "操作日志", "icon": "", "href": "log", "children": [], "type": "cao1zuo4ri4zhi4_412" }], "type": "ge4ren2zhong1xin1_37" }, { "title": "在线充值", "icon": "layui-icon layui-icon-rmb", "href": "pay", "children": [], "type": "zai4xian4chong1zhi2_589" }, { "title": "提交工单", "icon": "layui-icon layui-icon-survey", "href": "gongdan", "children": [], "type": "ti2jiao1gong1dan1_317" }, { "title": "代理管理", "icon": "layui-icon layui-icon-user", "href": "userlist", "children": [], "type": "dai4li3guan3li3_443" }, { "title": "便携功能", "icon": "layui-icon layui-icon-find-fill", "href": "", "children": [{ "title": "销量热榜", "icon": "", "href": "hots", "children": [], "type": "xiao1liang4re4bang3_672" }, { "title": "学习价格", "icon": "", "href": "myprice", "children": [], "type": "xue2xi2jia4ge2_320" }, { "title": "对接文档", "icon": "", "href": "docking", "children": [], "type": "dui4jie1wen2dang4_494" }], "type": "bian4xie2gong1neng2_578" }, { "title": "帮助文档", "icon": "layui-icon layui-icon-form", "href": "help", "children": [], "type": "bang1zhu4wen2dang4_136" }, { "title": "云端任务", "icon": "layui-icon layui-icon-template-1", "href": "btManage", "children": [], "admin": true, "type": "yun2duan1ren4wu0_191" }, { "title": "内置图标", "icon": "layui-icon layui-icon-face-surprised", "href": "components/iconPreview", "children": [], "admin": true, "type": "nei4zhi4tu2biao1_14" }]',
    ],
    [
      "v" => 'f_homePath',
      "k" => '/components/indexDefault.php',
    ],
    [
      "v" => 'homePath',
      "k" => 'home.php',
    ],
    [
      "v" => 'storePath',
      "k" => '/components/onlineStore.php',
    ],
    [
      "v" => 'api_ck',
      "k" => '15',
    ],
    [
      "v" => 'api_ckkf',
      "k" => '0',
    ],
    [
      "v" => 'api_ck_threshold',
      "k" => '30',
    ], 
    [
      "v" => 'chaoxing_query_url',
      "k" => 'http://127.0.0.1:8765',
    ],
    [
      "v" => 'chaoxing_query_token',
      "k" => '',
    ],
    [
      "v" => 'api_proportion',
      "k" => '20',
    ],
    [
      "v" => 'api_xd',
      "k" => '5',
    ],
    [
      "v" => 'api_bs',
      "k" => '10',
    ],
    [
      "v" => 'axqg',
      "k" => '1',
    ],
    [
      "v" => 'axqg_type',
      "k" => '0',
    ],
    [
      "v" => 'axqg_price',
      "k" => '1',
    ],
    [
      "v" => 'axqg_url',
      "k" => '',
    ],
    [
      "v" => 'axqg_uid',
      "k" => '',
    ],
    [
      "v" => 'axqg_token',
      "k" => '',
    ],
    [
      "v" => 'fontsZDY',
      "k" => '0',
    ],
    [
      "v" => 'fontsZDY_jscss',
      "k" => '<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+SC&display=swap" rel="stylesheet">',
    ],
    [
      "v" => 'fontsFamily',
      "k" => 'Noto Serif SC, serif',
    ],
    [
      "v" => 'description',
      "k" => 'CourseX',
    ],
    [
      "v" => 'dlgl_notice_open',
      "k" => 'on',
    ],
    [
      "v" => 'dlgl_notice',
      "k" => '充值扣费：扣除费用=充值金额*(我的总价格/代理价格)<br />改价手续费：改价一次需要[user_ktmoney]元手续费<br />下级费率不能高于你的费率',
    ],
    [
      "v" => 'epay_zs_open',
      "k" => '1',
    ],
    [
      "v" => 'epay_zs',
      "k" => '[{"min":0,"max":10,"zsprice":0},{"min":10,"max":100,"zsprice":3},{"min":100,"max":200,"zsprice":6},{"min":200,"max":"","zsprice":10}]',
    ],
    [
      "v" => 'epay_protocol',
      "k" => 'https',
    ],
    [
      "v" => 'epay_api',
      "k" => 'https://epay.leaderx.cn/',
    ],
    [
      "v" => 'epay_key',
      "k" => '',
    ],
    [
      "v" => 'epay_pid',
      "k" => '',
    ],
    [
      "v" => 'flkg',
      "k" => '1',
    ],
    [
      "v" => 'fllx',
      "k" => '2',
    ],
    [
      "v" => 'xdsmopen',
      "k" => '0',
    ],
    [
      "v" => 'is_alipay',
      "k" => '1',
    ],
    [
      "v" => 'is_qqpay',
      "k" => '0',
    ],
    [
      "v" => 'is_wxpay',
      "k" => '0',
    ],
    [
      "v" => 'keywords',
      "k" => 'CourseX',
    ],
    [
      "v" => 'login_apiurl',
      "k" => '',
    ],
    [
      "v" => 'login_appid',
      "k" => '',
    ],
    [
      "v" => 'login_appkey',
      "k" => '',
    ],
    [
      "v" => 'logo',
      "k" => '/CourseXLogo.png',
    ],
    [
      "v" => 'login_logo',
      "k" => '/assets/images/CourseXLogo.png',
    ],
    [
      "v" => 'login_banner',
      "k" => '/assets/images/login_banner.jpg',
    ],
    [
      "v" => 'cb_logo',
      "k" => '/favicon.ico',
    ],
    [
      "v" => 'notice_open',
      "k" => 'on',
    ],
    [
      "v" => 'onlineStore_open',
      "k" => '0',
    ],
    [
      "v" => 'onlineStore_trdltz',// 右上方代理跳转
      "k" => '1',
    ],
    [
      "v" => 'onlineStore_add',
      "k" => '3',
    ],
    [
      "v" => 'notice',
      "k" => '<div class="layui-timeline">
<div class="layui-timeline-item">
  <i class="layui-icon layui-timeline-axis layui-icon-fire"></i>
  <div class="layui-timeline-content layui-text" >
    <h4 class="layui-timeline-title" style="color: #796f6f;">网站更新</h4 >
    <p class="" style="color: #696969;">
      1.上架全网最低价的【坤坤】项目，超级低价，质量的话自测，内部同行说还可以
    </p>
  </div>
</div>
<div class="layui-timeline-item">
  <i class="layui-icon layui-timeline-axis layui-icon-fire"></i>
  <div class="layui-timeline-content layui-text" >
    <h4 class="layui-timeline-title" style="color: #796f6f;">网站更新</h4 >
    <p class="" style="color: #696969;">
      1. 新增下单邮箱推送功能，代理下单后将推送下单信息到代理邮箱；<br />
      2. 优化下单查询课程流程，现在多账号会依次查询完一个后再查询下一个，不会再并发
    </p>
  </div>
</div>
<div class="layui-timeline-item">
  <i class="layui-icon layui-timeline-axis layui-icon-fire"></i>
  <div class="layui-timeline-content layui-text" >
    <h4 class="layui-timeline-title" style="color: #796f6f;">上架呱呱分类</h4 >
    <p class="" style="color: #696969;">
      上架目前市面上很火的高质量呱呱学习通，支持更多章测、考试、作业类型，通杀选修课，必修专业课部分也可以解决。
一秒考试、继教、剑指等各种有难度的题目类型都可以解决，欢迎各位下单自测！
    </p>
  </div>
</div>

</div>',
    ],
    [
      "v" => 'qd_notice_open',
      "k" => 'on',
    ],
    [
      "v" => 'qd_notice',
      "k" => '<div style="padding: 5px">
！！学习通、智慧树用手机号查，不要用学号！！
<hr/>
学习通/超星：<br />
知到/智慧树：<br />
U校园：<br />
智慧职教：<br />
中国大学：<br />
冷门：
</div>',],
    [
      "v" => 'login_top_notice_open',
      "k" => 'on',
    ],
    [
      "v" => 'login_top_notice',
      "k" => '欢迎使用本站服务！若无法登录请联系上级！',
    ],
    [
      "v" => 'home_top_notice_open',
      "k" => 'on',
    ],
    [
      "v" => 'home_top_notice',
      "k" => '这是重要公告，注意长度！',
    ],
    [
      "v" => 'settings',
      "k" => '1',
    ],
    [
      "v" => 'sitename',
      "k" => $site['sitename'],
    ],
    [
      "v" => 'subsitename',
      "k" => '',
    ],
    [
      "v" => 'themesData',
      "k" => '[{"id":"dark","name":"暗影黑","url":"/assets/theme/toc_theme_dark.css","code":"dark","c1":"#202020","c2":"#16b777","author":"CourseX"},{"id":"light","name":"白月光","url":"","code":"light","c1":"#ffffff","c2":"#333A42","author":"CourseX"}]',
    ],
    [
      "v" => 'themesData_default',
      "k" => 'light',
    ],
    [
      "v" => 'sjqykg',
      "k" => '0',
    ],
    [
      "v" => 'sykg',
      "k" => '0',
    ],
    [
      "v" => 'webVfx_open',
      "k" => '1',
    ],
    [
      "v" => 'webVfx',
      "k" => '<script src="/assets/webVfx/shehuizhuyi.js"></script>
<script src="/assets/webVfx/inputParticles.js"></script>',
    ],
    [
      "v" => 'tcgonggao_open',
      "k" => 'on',
    ],
    [
      "v" => 'tcgonggao',
      "k" => '<div style="padding: 5px"><p>推荐电脑端操作，电脑网页效果最佳~</p><p>多来点单，爸爸们！！！</p><p>客户查进度网址：<br />https://域名/query?t=你的uid</p></div>',
    ],
    [
      "v" => 'user_htkh',
      "k" => '1',
    ],
    [
      "v" => 'user_ktmoney',
      "k" => '0',
    ],
    [
      "v" => 'user_pass',
      "k" => 'abc123456',
    ],
    [
      "v" => 'user_yqzc',
      "k" => '1',
    ],
    [
      "v" => 'verification',
      "k" => $site['verification'],
    ],
    [
      "v" => 'serverIP',
      "k" => $site['serverIP'],
    ],
    [
      "v" => 'serverIP_type',
      "k" => '0',
    ],
    [
      "v" => 'serverIP_uid',
      "k" => '1',
    ],
    [
      "v" => 'zdpay',
      "k" => '10',
    ],
    [
      "v" => 'emails',
      "k" => '[]',
    ],
    [
      "v" => 'smtp_open',
      "k" => '1',
    ],
    [
      "v" => 'smtp_open_login',
      "k" => '1',
    ],
    [
      "v" => 'smtp_open_xd',
      "k" => '0',
    ],
    [
      "v" => 'smtp_open_gd',
      "k" => '1',
    ],
    [
      "v" => 'smtp_open_cz',
      "k" => '1',
    ],
    [
      "v" => 'smtp_open_huo',
      "k" => '1',
    ],
    [
      "v" => 'smtp_host',
      "k" => 'smtp.qq.com',
    ],
    [
      "v" => 'smtp_port',
      "k" => '465',
    ],
    [
      "v" => 'smtp_user',
      "k" => '',
    ],
    [
      "v" => 'smtp_pass',
      "k" => '',
    ],
    [
      "v" => 'smtp_secure',
      "k" => 'ssl',
    ],
    [
      "v" => 'smtp_cuser',
      "k" => '',
    ],
    [
      "v" => 'useF12_d',
      "k" => '',
    ],
    [
      "v" => 'chadan_open',
      "k" => '1',
    ],
    [
      "v" => 'chadan_bs',
      "k" => '1',
    ],
    [
      "v" => 'chadan_default',
      "k" => '',
    ],
    [
      "v" => 'chadan_t_notice',
      "k" => '',
    ],
    [
      "v" => 'bt_token',
      "k" => '',
    ],
    [
      "v" => 'bt_panel',
      "k" => '',
    ],
    [
      "v" => 'bs0_rw',
      "k" => '已退款|待支付|已取消|待审核|接码',
    ],
    [
      "v" => 'bs_cl',
      "k" => '1',
    ],
    [
      "v" => 'sxdk_token',
      "k" => '',
    ],
    [
      "v" => 'sxdk_user',
      "k" => '',
    ],
    [
      "v" => 'sxdk_notice',
      "k" => '',
    ],
    [
      "v" => 'axqg_notice',
      "k" => '',
    ],
    [
      "v" => 'lanyangyang_fenlei',
      "k" => '',
    ],
    [
      "v" => 'lanyangyang_huoyuan',
      "k" => '',
    ],
    [
      "v" => 'lanyangyang_factor',
      "k" => '1',
    ]
  ];
}

function schema_indexes()
{
  // 查询用的索引，全新安装和增量更新都会补齐
  // utf8mb4 下 VARCHAR(255) 整列超过 MySQL 5.6 默认的 767 字节单列上限，这类列只索引前缀
  return array(
    // 下单页平台列表：按分类筛选、按 sort 排序分页
    'taixue_wangke_class' => array(
      'class_idx_status_sort' => '(status, sort, cid)',
      'class_idx_fenlei_status_sort' => '(fenlei, status, sort, cid)',
    ),
    // 店铺商城：游客商品列表按店铺、上架状态、排序取一页，按分类筛选；店铺 + 商品唯一
    'taixue_wangke_mall_class' => array(
      'uniq_mall_class_uid_cid' => '(uid, cid)',
      'mall_class_idx_uid_status_sort' => '(uid, status, sort, cid)',
      'mall_class_idx_uid_fenlei_status_sort' => '(uid, fenlei, status, sort, cid)',
    ),
    'taixue_wangke_mall_fenlei' => array(
      'uniq_mall_fenlei_uid_fid' => '(uid, fid)',
    ),
    // 平台列表、下单时查当前用户的密价
    'taixue_wangke_mijia' => array(
      'mijia_idx_uid_cid' => '(uid, cid)',
    ),
    // Runner 领单、按账号查进行中的订单、按设备回收订单；销量榜按 cid 聚合、按下单时间筛选
    'taixue_wangke_order' => array(
      'order_idx_cid' => '(cid)',
      'order_idx_addtime_cid' => '(addtime(19), cid)',
      // 代理列表按代理数订单、货源列表按货源数订单
      'order_idx_uid' => '(uid)',
      'order_idx_hid' => '(hid)',
      // 新订单入队（待对接）、同步入队（进行中）、失败重试按对接状态 + 订单状态找订单
      'order_idx_dockstatus_status' => '(dockstatus(16), status(32), oid)',
      'runner_idx_platform_cid_status_next' => '(runner_platform, cid, runner_status, dockstatus(16), runner_next_run_at(32), runner_attempts, oid)',
      'runner_idx_account_active' => '(runner_platform, cid, user(64), runner_status, dockstatus(16), oid)',
      'runner_idx_worker_claim' => '(runner_worker_id, runner_status, oid)',
    ),
  );
}

// 数据库里记录的结构版本；没有记录（老站）返回 0
function schema_db_version($mysqli)
{
  $res = $mysqli->query("SELECT k FROM taixue_wangke_config WHERE v='db_schema_version' LIMIT 1");
  $row = $res ? $res->fetch_row() : null;
  return $row && ctype_digit((string)$row[0]) ? (int)$row[0] : 0;
}

// 列类型和全新安装不一致、需要改的列：array(array('label' =>, 'sql' =>, 可选 'pre' 先执行的整理语句, 'pre_label'))
function schema_type_fixes($mysqli, $tables)
{
  $fixes = array();
  $plain = array(
    // 表, 列, 判断当前类型是否需要改
    array('taixue_wangke_homenotice', 'content', function ($t) { return $t !== 'text'; }),
    array('taixue_wangke_order', 'qg', function ($t) { return $t !== 'text'; }),
    array('taixue_wangke_user', 'money', function ($t) { return strpos($t, 'decimal(10,3)') !== 0; }),
    // 分类名称、时间的长度
    array('taixue_wangke_fenlei', 'name', function ($t) { return inst_varchar_len($t) < 255; }),
    array('taixue_wangke_fenlei', 'time', function ($t) { return inst_varchar_len($t) < 32; }),
  );
  foreach ($plain as $item) {
    list($table, $column, $needs) = $item;
    $type = inst_col_type($mysqli, $table, $column);
    if ($type !== null && $needs($type)) {
      $fixes[] = array(
        'label' => '修改 ' . substr($table, strlen('taixue_wangke_')) . '.' . $column,
        'sql' => "ALTER TABLE $table MODIFY COLUMN $column " . $tables[$table][$column],
      );
    }
  }
  // 帮助文档排序必须是数字列；非数字的排序值先按 id 补齐
  $type = inst_col_type($mysqli, 'taixue_wangke_help', 'sort');
  if ($type !== null && strpos($type, 'int') === false) {
    $fixes[] = array(
      'label' => '修改 help.sort',
      'sql' => 'ALTER TABLE taixue_wangke_help MODIFY COLUMN sort ' . $tables['taixue_wangke_help']['sort'],
      'pre' => "UPDATE taixue_wangke_help SET sort=id WHERE sort IS NULL OR sort NOT REGEXP '^[0-9]{1,9}$'",
      'pre_label' => '整理 help.sort',
    );
  }
  return $fixes;
}

// 待执行的变更（后台展示用，只读）：缺的表、列、索引，要改类型的列，没整理过的旧数据
function schema_plan($mysqli)
{
  $items = array();
  $tables = schema_tables();
  foreach ($tables as $table => $columns) {
    $res = $mysqli->query("SHOW COLUMNS FROM $table");
    if ($res === false) {
      $items[] = "新建表 $table";
      continue;
    }
    $have = array();
    while ($row = $res->fetch_assoc()) {
      $have[strtolower($row['Field'])] = true;
    }
    $missing = array();
    foreach (array_keys($columns) as $name) {
      $name = trim($name, '`');
      if (!isset($have[strtolower($name)])) {
        $missing[] = $name;
      }
    }
    if ($missing) {
      $items[] = "表 $table 增加列：" . implode('、', $missing);
    }
  }
  foreach (schema_type_fixes($mysqli, $tables) as $fix) {
    $items[] = $fix['label'];
  }
  foreach (schema_missing_indexes($mysqli, schema_indexes()) as $table => $indexes) {
    $items[] = "表 $table 加索引：" . implode('、', array_keys($indexes));
  }
  if (schema_db_version($mysqli) < DB_SCHEMA_VERSION) {
    $items[] = '整理旧数据：时间去掉微秒后缀、店铺配置迁到新表（已处理过的会跳过）';
  }
  return $items;
}

// 建表、补列、补配置、改列类型、整理旧数据、补索引，成功后记录结构版本。返回新建的表数，失败原因追加到 $errors。
// $mode：'fg' 删表重建（全新安装），'xz' 增量（不删数据，可重复执行）。管理员账号由安装程序自己处理
function schema_apply($mysqli, $mode, $site, &$errors)
{
  $tableStructure = schema_tables();
  $configData = schema_config_defaults($site);
  $fromVersion = $mode === 'xz' ? schema_db_version($mysqli) : DB_SCHEMA_VERSION;
  $tableCount = 0;
  $insertConfig = function ($onlyMissing) use ($mysqli, $configData, &$errors) {
    foreach ($configData as $item) {
      $v = $mysqli->real_escape_string($item['v']);
      $k = $mysqli->real_escape_string($item['k']);
      if ($onlyMissing) {
        $res = $mysqli->query("SELECT COUNT(*) AS count FROM taixue_wangke_config WHERE v = '$v'");
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
          $errors[] = "检查配置 {$item['v']}：" . $mysqli->error;
          continue;
        }
        if ($row['count'] != 0) {
          continue;
        }
      }
      inst_q($mysqli, "INSERT INTO taixue_wangke_config (v, k) VALUES ('$v', '$k')", "写入配置 {$item['v']}", $errors);
    }
  };

  foreach ($tableStructure as $tableName => $columns) {
    $res = $mysqli->query("SHOW TABLES LIKE '$tableName'");
    if ($res === false) {
      $errors[] = "检查表 $tableName：" . $mysqli->error;
      continue;
    }
    $tableExists = $res->num_rows > 0;
    $createSQL = inst_create_sql($tableName, $columns);

    if ($mode === 'fg' || !$tableExists) {
      if ($mode === 'fg' && $tableExists && !inst_q($mysqli, "DROP TABLE $tableName", "删除表 $tableName", $errors)) {
        continue;
      }
      if (!inst_q($mysqli, $createSQL, "创建表 $tableName", $errors)) {
        continue;
      }
      $tableCount++;
      if ($tableName === 'taixue_wangke_config') {
        $insertConfig(false);
      }
      continue;
    }

    // 增量：补上缺少的列（MySQL 列名不区分大小写）
    $existingColumns = array();
    $res = $mysqli->query("SHOW COLUMNS FROM $tableName");
    if ($res === false) {
      $errors[] = "读取表 $tableName 的列：" . $mysqli->error;
      continue;
    }
    while ($row = $res->fetch_assoc()) {
      $existingColumns[] = strtolower($row['Field']);
    }
    foreach ($columns as $columnName => $columnType) {
      if (!in_array(strtolower(trim($columnName, '`')), $existingColumns)) {
        inst_q($mysqli, "ALTER TABLE $tableName ADD COLUMN $columnName $columnType", "给表 $tableName 增加列 $columnName", $errors);
      }
    }
    if ($tableName === 'taixue_wangke_config') {
      $insertConfig(true);
    }
  }

  if ($mode === 'xz') {
    // 列类型与全新安装保持一致（类型已满足时不改表）
    foreach (schema_type_fixes($mysqli, $tableStructure) as $fix) {
      if (isset($fix['pre']) && !inst_q($mysqli, $fix['pre'], $fix['pre_label'], $errors)) {
        continue;
      }
      inst_q($mysqli, $fix['sql'], $fix['label'], $errors);
    }
    // 结构版本 1 之前写入的时间带微秒后缀（2026-12-14 15:46:09--921061），只保留到秒；整理过一次后不再扫表
    if ($fromVersion < 1) {
      $timeColumns = array('addtime', 'uptime', 'endtime', 'usetime', 'paytime', 'time', 'addTime', 'upTime');
      foreach ($tableStructure as $tableName => $columns) {
        foreach ($columns as $columnName => $columnType) {
          if (in_array($columnName, $timeColumns, true) && stripos(ltrim($columnType), 'VARCHAR') === 0) {
            inst_q($mysqli, "UPDATE $tableName SET `$columnName` = LEFT(`$columnName`, 19) WHERE `$columnName` LIKE '____-__-__ __:__:__--%'", "去掉 $tableName.$columnName 的微秒后缀", $errors);
          }
        }
      }
    } elseif ($fromVersion < 2) {
      // 结构版本 1 升级后没重启的后台进程还在按旧格式写订单更新时间，再整理一次
      inst_q($mysqli, "UPDATE taixue_wangke_order SET `uptime` = LEFT(`uptime`, 19) WHERE `uptime` LIKE '____-__-__ __:__:__--%'", "去掉 taixue_wangke_order.uptime 的微秒后缀", $errors);
    }
  }

  inst_ensure_indexes($mysqli, schema_indexes(), $errors);

  // 增量：旧版本存在 mall_custom 列里的店铺配置迁到新表（唯一索引已在上一步建好；迁过一次有标记，不会重复迁）
  if ($mode === 'xz' && count($errors) === 0) {
    inst_mall_migrate($mysqli, $errors);
  }

  // 全部成功才记录版本：程序版本、结构版本
  if (count($errors) === 0) {
    $ver = $mysqli->real_escape_string((string)$site['version']);
    inst_q($mysqli, "INSERT INTO taixue_wangke_config (v, k) VALUES ('version', '$ver') ON DUPLICATE KEY UPDATE k='$ver'", '记录程序版本', $errors);
    inst_q($mysqli, "INSERT INTO taixue_wangke_config (v, k) VALUES ('db_schema_version', '" . (int)DB_SCHEMA_VERSION . "') ON DUPLICATE KEY UPDATE k='" . (int)DB_SCHEMA_VERSION . "'", '记录数据库结构版本', $errors);
  }
  return $tableCount;
}

// 后台和命令行的数据库升级：同一时间只允许一个在跑；返回 array('ok' => bool, 'busy' => bool, 'errors' => array)
function schema_upgrade($mysqli, $site)
{
  ignore_user_abort(true);
  if (function_exists('set_time_limit')) {
    @set_time_limit(0);
  }
  $res = $mysqli->query("SELECT GET_LOCK('coursex_schema_upgrade', 0)");
  $row = $res ? $res->fetch_row() : null;
  if (!$row || (string)$row[0] !== '1') {
    return array('ok' => false, 'busy' => true, 'errors' => array('另一个数据库升级正在执行，请等它结束后再试'));
  }
  $errors = array();
  schema_apply($mysqli, 'xz', $site, $errors);
  $mysqli->query("SELECT RELEASE_LOCK('coursex_schema_upgrade')");
  return array('ok' => count($errors) === 0, 'busy' => false, 'errors' => $errors);
}
