<?php

// 安装器接口。安装成功后写入 install/install.lock，锁存在时所有接口一律拒绝；
// 需要重新安装时先删除该锁文件。

header('Content-Type: application/json; charset=utf-8');

$version = '1.0.0';
$lockFile = __DIR__ . '/install.lock';
$configFile = dirname(__DIR__) . '/confing/config.php';

function inst_out($data)
{
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
  exit;
}

// code 444：前端直接弹出 msg
function inst_fail($msg, $extra = array())
{
  inst_out(array_merge(array('code' => 444, 'msg' => $msg), $extra));
}

if (is_file($lockFile)) {
  inst_fail('站点已安装，安装程序已锁定。如需重新安装，请先删除 install/install.lock，并把 install/index.zip 解压到 install 目录以还原安装页面。');
}

$act = isset($_GET['act']) ? $_GET['act'] : '';

if (!extension_loaded('mysqli')) {
  inst_fail('PHP 未加载 mysqli 扩展，无法安装');
}
// 数据库出错时返回 false/错误信息，由下面的代码汇总报告（避免 PHP 8.1+ 抛异常变成 500）
mysqli_report(MYSQLI_REPORT_OFF);

// 读取 POST 中 $group[$key] 的字符串值，缺失或类型不对按空字符串处理
function inst_post($group, $key)
{
  if (!isset($_POST[$group]) || !is_array($_POST[$group]) || !isset($_POST[$group][$key]) || !is_scalar($_POST[$group][$key])) {
    return '';
  }
  return (string)$_POST[$group][$key];
}

// 用表单里的数据库信息连接，成功返回 array(连接, '')，失败返回 array(null, 原因)
function inst_connect()
{
  $host = inst_post('mysql', 'host');
  $port = inst_post('mysql', 'port');
  $user = inst_post('mysql', 'user');
  $pwd = inst_post('mysql', 'pwd');
  $dbname = inst_post('mysql', 'dbname');
  if ($host === '' || $user === '' || $dbname === '' || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
    return array(null, '数据库连接信息不完整');
  }
  $conn = @new mysqli($host, $user, $pwd, $dbname, (int)$port);
  if ($conn->connect_errno) {
    return array(null, '数据库连接失败：' . $conn->connect_error);
  }
  $conn->set_charset('utf8mb4');
  return array($conn, '');
}

// 通过 SELECT VERSION() 判断数据库版本：返回 array(是否满足要求, 版本字符串)
function inst_db_version($conn)
{
  $res = $conn->query('SELECT VERSION()');
  $row = $res ? $res->fetch_row() : null;
  $ver = $row ? (string)$row[0] : '';
  // MariaDB 复制兼容的版本号带 5.5.5- 前缀
  $num = preg_replace('/^5\.5\.5-/', '', $ver);
  if (!preg_match('/^\d+(\.\d+)*/', $num, $m)) {
    return array(false, $ver);
  }
  return array(version_compare($m[0], '5.6.5', '>='), $ver);
}

// config.php 中形如 $name = 值; 的变量赋值：值是单引号串、双引号串或数字
function inst_cfg_pattern($name)
{
  return '/^(\$' . $name . '\s*=\s*)(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|[^;\r\n]*)(;)/m';
}

// 读取变量当前值，找不到变量返回 null
function inst_cfg_get($content, $name)
{
  if (!preg_match(inst_cfg_pattern($name), $content, $m)) {
    return null;
  }
  $raw = trim($m[2]);
  if ($raw !== '' && $raw[0] === "'") {
    return strtr(substr($raw, 1, -1), array("\\\\" => "\\", "\\'" => "'"));
  }
  if ($raw !== '' && $raw[0] === '"') {
    return stripcslashes(substr($raw, 1, -1));
  }
  return $raw;
}

// 把变量改成 PHP 字面量（var_export），用回调替换，值里的 $1、\ 等不会被当成替换串
function inst_cfg_set($content, $name, $value, &$count)
{
  $literal = is_int($value) ? (string)$value : var_export((string)$value, true);
  return preg_replace_callback(inst_cfg_pattern($name), function ($m) use ($literal) {
    return $m[1] . $literal . $m[3];
  }, $content, 1, $count);
}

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

// 按索引名补齐缺少的索引；同一张表缺的索引合成一条 ALTER，只重建一次表。已有的同名索引不改
// 表不存在时跳过（建表失败已经记过错误）
function inst_ensure_indexes($mysqli, $tableIndexes, &$errors)
{
  foreach ($tableIndexes as $table => $indexes) {
    $res = $mysqli->query("SHOW INDEX FROM $table");
    if ($res === false) {
      continue;
    }
    $existing = array();
    while ($row = $res->fetch_assoc()) {
      $existing[strtolower($row['Key_name'])] = true;
    }
    $adds = array();
    foreach ($indexes as $name => $columns) {
      if (!isset($existing[strtolower($name)])) {
        // uniq_ 开头的是唯一索引
        $adds[] = (strpos($name, 'uniq_') === 0 ? 'ADD UNIQUE INDEX' : 'ADD INDEX') . " $name $columns";
      }
    }
    if ($adds) {
      inst_q($mysqli, "ALTER TABLE $table " . implode(', ', $adds), "给表 $table 加索引", $errors);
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

// 接口
switch ($act) {
  case 'mysql_is':
    // 只给前端预填连接地址类信息，不返回账号密码
    $data = array('host' => '', 'port' => '', 'dbname' => '');
    $content = is_file($configFile) ? @file_get_contents($configFile) : false;
    if ($content !== false) {
      foreach (array_keys($data) as $name) {
        $value = inst_cfg_get($content, $name);
        if ($value !== null) {
          $data[$name] = (string)$value;
        }
      }
    }
    inst_out(array('code' => 1, 'msg' => 'true', 'data' => $data));
    break;
  case 'mysql_c':
    // 把数据库信息和登录加密密钥写进 confing/config.php
    $host = inst_post('mysql', 'host');
    $port = inst_post('mysql', 'port');
    $user = inst_post('mysql', 'user');
    $pwd = inst_post('mysql', 'pwd');
    $dbname = inst_post('mysql', 'dbname');
    foreach (array($host, $port, $user, $pwd, $dbname) as $item) {
      if (strpos($item, "\0") !== false) {
        inst_fail('数据库信息含有非法字符');
      }
    }
    // 先确认连得上，避免把错误的信息写进配置
    list($conn, $err) = inst_connect();
    if (!$conn) {
      inst_fail($err);
    }
    list($versionOk, $dbVersion) = inst_db_version($conn);
    $conn->close();
    if (!$versionOk) {
      inst_fail('数据库版本过低（' . $dbVersion . '），需要 MySQL 5.6.5 及以上或 MariaDB 10 及以上');
    }

    if (!is_file($configFile) || !is_readable($configFile)) {
      inst_fail('找不到 confing/config.php');
    }
    if (!is_writable($configFile)) {
      inst_fail('confing/config.php 不可写，请检查文件权限');
    }
    $content = file_get_contents($configFile);
    if ($content === false) {
      inst_fail('读取 confing/config.php 失败');
    }

    $fields = array('host' => $host, 'port' => (int)$port, 'user' => $user, 'pwd' => $pwd, 'dbname' => $dbname);
    $newContent = $content;
    foreach ($fields as $name => $value) {
      $newContent = inst_cfg_set($newContent, $name, $value, $count);
      if ($count !== 1) {
        inst_fail('confing/config.php 中找不到变量 $' . $name . '，无法写入');
      }
    }

    // 登录加密密钥：已有非空值保留，否则随机生成
    $oldKey = inst_cfg_get($content, 'syskey');
    if ($oldKey === null || $oldKey === '') {
      try {
        $syskey = bin2hex(random_bytes(32));
      } catch (Exception $e) {
        inst_fail('无法生成随机密钥，请检查服务器的随机数来源');
      }
      if ($oldKey === null) {
        // 没有 $syskey 变量时补在 $dbname 那一行后面
        $newContent = preg_replace_callback('/^\$dbname\s*=[^\r\n]*$/m', function ($m) use ($syskey) {
          return $m[0] . "\n" . '$syskey = ' . var_export($syskey, true) . ';';
        }, $newContent, 1, $count);
      } else {
        $newContent = inst_cfg_set($newContent, 'syskey', $syskey, $count);
      }
      if ($count !== 1) {
        inst_fail('写入 $syskey 失败');
      }
      $fields['syskey'] = $syskey;
    }

    // 写入前先确认生成的文件没有语法问题
    try {
      token_get_all($newContent, TOKEN_PARSE);
    } catch (ParseError $e) {
      inst_fail('生成的配置文件语法有误，已放弃写入');
    }

    $written = @file_put_contents($configFile, $newContent, LOCK_EX);
    if ($written === false || $written !== strlen($newContent)) {
      @file_put_contents($configFile, $content, LOCK_EX);
      inst_fail('写入 confing/config.php 失败，请检查文件权限和磁盘空间');
    }
    if (function_exists('opcache_invalidate')) {
      @opcache_invalidate($configFile, true);
    }

    // 回读校验
    clearstatcache(true, $configFile);
    $check = file_get_contents($configFile);
    foreach ($fields as $name => $value) {
      if ($check === false || inst_cfg_get($check, $name) !== (string)$value) {
        @file_put_contents($configFile, $content, LOCK_EX);
        inst_fail('confing/config.php 写入后校验失败（$' . $name . '），已恢复原文件');
      }
    }
    inst_out(array('code' => 1));
    break;
  case 'mysql_ping':
    // 检测数据库是否可连接
    list($conn, $err) = inst_connect();
    if (!$conn) {
      inst_out(array('code' => -1, 'msg' => $err));
    }
    list($versionOk, $dbVersion) = inst_db_version($conn);
    $conn->close();
    if (!$versionOk) {
      inst_fail('数据库版本过低（' . $dbVersion . '），需要 MySQL 5.6.5 及以上或 MariaDB 10 及以上');
    }
    inst_out(array('code' => 1, 'version' => $dbVersion));
    break;
  case 'mysql_sc':

    $installType = isset($_POST['type']) && is_string($_POST['type']) ? $_POST['type'] : 'fg';
    if ($installType !== 'fg' && $installType !== 'xz') {
      inst_fail('安装方式不正确');
    }
    $post_web = array();
    foreach (array('sitename', 'user', 'pass', 'verification', 'serverIP') as $name) {
      $post_web[$name] = inst_post('web', $name);
    }
    foreach (array('sitename', 'user', 'pass', 'verification') as $name) {
      if (trim($post_web[$name]) === '') {
        inst_fail('站点名称、管理员账号、管理员密码、管理二验密码都不能为空');
      }
    }
    list($mysqli, $err) = inst_connect();
    if (!$mysqli) {
      inst_fail($err);
    }

    // 定义表结构的多维数组
    $tableStructure = array(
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

    $taixue_wangke_config_Data = [
      [
        "v" => 'version',
        "k" => $version,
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
        "k" => $post_web['sitename'],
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
        "k" => $post_web['verification'],
      ],
      [
        "v" => 'serverIP',
        "k" => $post_web['serverIP'],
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

    // 查询用的索引，全新安装和增量更新都会补齐
    // utf8mb4 下 VARCHAR(255) 整列超过 MySQL 5.6 默认的 767 字节单列上限，这类列只索引前缀
    $tableIndexes = array(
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
        'runner_idx_platform_cid_status_next' => '(runner_platform, cid, runner_status, dockstatus(16), runner_next_run_at(32), runner_attempts, oid)',
        'runner_idx_account_active' => '(runner_platform, cid, user(64), runner_status, dockstatus(16), oid)',
        'runner_idx_worker_claim' => '(runner_worker_id, runner_status, oid)',
      ),
    );

    // 失败的语句汇总在这里，非空则不算安装成功
    $errors = array();
    $tableCount = 0;

    $adminUser = $mysqli->real_escape_string($post_web['user']);
    $adminPass = $mysqli->real_escape_string($post_web['pass']);
    $insertAdminSQL = "INSERT INTO taixue_wangke_user (uid,uuid,user,pass,name,money,zcz,addprice,yqprice,active,qq) VALUES ('1','1','{$adminUser}','{$adminPass}','admin','999999','999999','0.2','0.2','1','')";

    // 检测并创建表和插入数据
    foreach ($tableStructure as $tableName => $columns) {
      // 检查表是否存在
      $res = $mysqli->query("SHOW TABLES LIKE '$tableName'");
      if ($res === false) {
        $errors[] = "检查表 $tableName：" . $mysqli->error;
        continue;
      }
      $tableExists = $res->num_rows > 0;
      $createSQL = inst_create_sql($tableName, $columns);

      if ($installType === 'fg') { // 全新覆盖：删表重建
        if ($tableExists && !inst_q($mysqli, "DROP TABLE $tableName", "删除表 $tableName", $errors)) {
          continue;
        }
        if (!inst_q($mysqli, $createSQL, "创建表 $tableName", $errors)) {
          continue;
        }
        $tableCount++;

        if ($tableName === 'taixue_wangke_config') {
          foreach ($taixue_wangke_config_Data as $item) {
            $v = $mysqli->real_escape_string($item['v']);
            $k = $mysqli->real_escape_string($item['k']);
            inst_q($mysqli, "INSERT INTO $tableName (v, k) VALUES ('$v', '$k')", "写入配置 {$item['v']}", $errors);
          }
        }

        if ($tableName === 'taixue_wangke_user') {
          inst_q($mysqli, $insertAdminSQL, '创建管理员账号', $errors);
        }
      } else { // 增量更新：补表、补列、补配置
        if (!$tableExists) {
          if (!inst_q($mysqli, $createSQL, "创建表 $tableName", $errors)) {
            continue;
          }
          $tableCount++;
          if ($tableName === 'taixue_wangke_config') {
            foreach ($taixue_wangke_config_Data as $item) {
              $v = $mysqli->real_escape_string($item['v']);
              $k = $mysqli->real_escape_string($item['k']);
              inst_q($mysqli, "INSERT INTO $tableName (v, k) VALUES ('$v', '$k')", "写入配置 {$item['v']}", $errors);
            }
          }
          continue;
        }

        // 获取已存在的列名（MySQL 列名不区分大小写）
        $existingColumns = array();
        $res = $mysqli->query("SHOW COLUMNS FROM $tableName");
        if ($res === false) {
          $errors[] = "读取表 $tableName 的列：" . $mysqli->error;
          continue;
        }
        while ($row = $res->fetch_assoc()) {
          $existingColumns[] = strtolower($row['Field']);
        }

        // 检查并添加尚未存在的列
        foreach ($columns as $columnName => $columnType) {
          if (!in_array(strtolower(trim($columnName, '`')), $existingColumns)) {
            inst_q($mysqli, "ALTER TABLE $tableName ADD COLUMN $columnName $columnType", "给表 $tableName 增加列 $columnName", $errors);
          }
        }

        // 补上缺少的配置项
        if ($tableName === 'taixue_wangke_config') {
          foreach ($taixue_wangke_config_Data as $item) {
            $v = $mysqli->real_escape_string($item['v']);
            $k = $mysqli->real_escape_string($item['k']);
            $res = $mysqli->query("SELECT COUNT(*) AS count FROM $tableName WHERE v = '$v'");
            $row = $res ? $res->fetch_assoc() : null;
            if (!$row) {
              $errors[] = "检查配置 {$item['v']}：" . $mysqli->error;
              continue;
            }
            if ($row['count'] == 0) {
              inst_q($mysqli, "INSERT INTO $tableName (v, k) VALUES ('$v', '$k')", "写入配置 {$item['v']}", $errors);
            }
          }
        }
      }
    }

    if ($installType === 'xz') {
      // 增量更新：站点信息、管理员账号和列类型按本次安装的设置对齐
      $siteName = $mysqli->real_escape_string($post_web['sitename']);
      $verification = $mysqli->real_escape_string($post_web['verification']);
      $serverIP = $mysqli->real_escape_string($post_web['serverIP']);
      $versionEsc = $mysqli->real_escape_string($version);
      foreach (array('version' => $versionEsc, 'sitename' => $siteName, 'verification' => $verification, 'serverIP' => $serverIP) as $configKey => $configValue) {
        inst_q($mysqli, "UPDATE taixue_wangke_config SET k='{$configValue}' WHERE v='{$configKey}' LIMIT 1", "更新配置 $configKey", $errors);
      }

      // 管理员不存在时创建，存在则按本次填写的账号密码更新
      $res = $mysqli->query("SELECT uid FROM taixue_wangke_user WHERE uid='1' LIMIT 1");
      if ($res === false) {
        $errors[] = '查询管理员账号：' . $mysqli->error;
      } elseif ($res->num_rows == 0) {
        inst_q($mysqli, $insertAdminSQL, '创建管理员账号', $errors);
      } else {
        inst_q($mysqli, "UPDATE taixue_wangke_user SET uuid='1',user='{$adminUser}',pass='{$adminPass}' WHERE uid='1' LIMIT 1", '更新管理员账号', $errors);
      }

      // 列类型与全新安装保持一致（类型已满足时不改表）
      $type = inst_col_type($mysqli, 'taixue_wangke_homenotice', 'content');
      if ($type !== null && $type !== 'text') {
        inst_q($mysqli, 'ALTER TABLE taixue_wangke_homenotice MODIFY COLUMN content ' . $tableStructure['taixue_wangke_homenotice']['content'], '修改 homenotice.content', $errors);
      }
      $type = inst_col_type($mysqli, 'taixue_wangke_order', 'qg');
      if ($type !== null && $type !== 'text') {
        inst_q($mysqli, 'ALTER TABLE taixue_wangke_order MODIFY COLUMN qg ' . $tableStructure['taixue_wangke_order']['qg'], '修改 order.qg', $errors);
      }
      $type = inst_col_type($mysqli, 'taixue_wangke_user', 'money');
      if ($type !== null && strpos($type, 'decimal(10,3)') !== 0) {
        inst_q($mysqli, 'ALTER TABLE taixue_wangke_user MODIFY COLUMN money ' . $tableStructure['taixue_wangke_user']['money'], '修改 user.money', $errors);
      }
      // 帮助文档排序必须是数字列；非数字的排序值先按 id 补齐
      $type = inst_col_type($mysqli, 'taixue_wangke_help', 'sort');
      if ($type !== null && strpos($type, 'int') === false) {
        if (inst_q($mysqli, "UPDATE taixue_wangke_help SET sort=id WHERE sort IS NULL OR sort NOT REGEXP '^[0-9]{1,9}$'", '整理 help.sort', $errors)) {
          inst_q($mysqli, 'ALTER TABLE taixue_wangke_help MODIFY COLUMN sort ' . $tableStructure['taixue_wangke_help']['sort'], '修改 help.sort', $errors);
        }
      }
      // 分类名称、时间的长度
      $type = inst_col_type($mysqli, 'taixue_wangke_fenlei', 'name');
      if ($type !== null && inst_varchar_len($type) < 255) {
        inst_q($mysqli, 'ALTER TABLE taixue_wangke_fenlei MODIFY COLUMN name ' . $tableStructure['taixue_wangke_fenlei']['name'], '修改 fenlei.name', $errors);
      }
      $type = inst_col_type($mysqli, 'taixue_wangke_fenlei', 'time');
      if ($type !== null && inst_varchar_len($type) < 32) {
        inst_q($mysqli, 'ALTER TABLE taixue_wangke_fenlei MODIFY COLUMN time ' . $tableStructure['taixue_wangke_fenlei']['time'], '修改 fenlei.time', $errors);
      }
      // 旧版本写入的时间带微秒后缀（2026-12-14 15:46:09--921061），只保留到秒
      $timeColumns = array('addtime', 'uptime', 'endtime', 'usetime', 'paytime', 'time', 'addTime', 'upTime');
      foreach ($tableStructure as $tableName => $columns) {
        foreach ($columns as $columnName => $columnType) {
          if (in_array($columnName, $timeColumns, true) && stripos(ltrim($columnType), 'VARCHAR') === 0) {
            inst_q($mysqli, "UPDATE $tableName SET `$columnName` = LEFT(`$columnName`, 19) WHERE `$columnName` LIKE '____-__-__ __:__:__--%'", "去掉 $tableName.$columnName 的微秒后缀", $errors);
          }
        }
      }
    }

    inst_ensure_indexes($mysqli, $tableIndexes, $errors);

    // 增量更新：旧版本存在 mall_custom 列里的店铺配置迁到新表（唯一索引已在上一步建好）
    if ($installType === 'xz' && count($errors) === 0) {
      inst_mall_migrate($mysqli, $errors);
    }

    $mysqli->close();

    if (count($errors) > 0) {
      inst_fail('安装未完成，下列步骤执行失败（安装程序未锁定，修正后可以重新安装）', array('errors' => $errors));
    }

    // 安装成功：写锁文件，再移除安装页面
    $lockInfo = '安装时间：' . date('Y-m-d H:i:s') . "\n删除本文件后才能重新安装。\n";
    if (@file_put_contents($lockFile, $lockInfo, LOCK_EX) === false) {
      inst_fail('数据已写入，但无法创建锁文件 install/install.lock（请检查 install 目录的写权限，或手动创建该文件）。锁文件创建之前安装程序仍然可以访问。');
    }
    $indexFile = __DIR__ . '/index.php';
    $removed = !is_file($indexFile) || @unlink($indexFile);
    inst_out(array('code' => 1, 'msg' => '安装成功', 'tables' => $tableCount, 'removed' => $removed));

    break;
  default:
    inst_fail('未知的操作');
}
