<?php

// 安装器接口。安装成功后写入 install/install.lock，锁存在时所有接口一律拒绝；
// 需要重新安装时先删除该锁文件。

header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__) . '/confing/schema.php';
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

    $site = array(
      'version' => APP_VERSION,
      'sitename' => $post_web['sitename'],
      'verification' => $post_web['verification'],
      'serverIP' => $post_web['serverIP'],
    );

    // 失败的语句汇总在这里，非空则不算安装成功
    $errors = array();
    // 建表、补列、补索引、整理旧数据（和后台"系统信息与更新"、upgrade.php 共用 confing/schema.php）
    $tableCount = schema_apply($mysqli, $installType, $site, $errors);

    $adminUser = $mysqli->real_escape_string($post_web['user']);
    $adminPass = $mysqli->real_escape_string($post_web['pass']);
    $insertAdminSQL = "INSERT INTO taixue_wangke_user (uid,uuid,user,pass,name,money,zcz,addprice,yqprice,active,qq) VALUES ('1','1','{$adminUser}','{$adminPass}','admin','999999','999999','0.2','0.2','1','')";
    if ($installType === 'fg') {
      inst_q($mysqli, $insertAdminSQL, '创建管理员账号', $errors);
    } else {
      // 增量更新：站点信息、管理员账号按本次安装的设置对齐
      foreach (array('sitename', 'verification', 'serverIP') as $configKey) {
        $configValue = $mysqli->real_escape_string($post_web[$configKey]);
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
