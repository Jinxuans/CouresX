<?php

$host = 'localhost';
$port = 3306;
$user = ''; //数据库用户名
$pwd = '';  //密码
$dbname = '';  //数据库名
$syskey = '';  //登录加密密钥（安装器随机生成，请勿泄露）

if (!defined('IN_CRONLITE')) exit();

$nomysqli = false; 
if (defined('SQLITE') == true) {
	class DB
	{
		var $link = null;

		function __construct($db_file)
		{
			global $siteurl;
			$this->link = new PDO('sqlite:' . ROOT . 'includes/sqlite/' . $db_file . '.db');
			if (!$this->link) die('Connection Sqlite failed.\n');
			return true;
		}

		function fetch($q)
		{
			return $q->fetch();
		}
		function get_row($q)
		{
			$sth = $this->link->query($q);
			return $sth->fetch();
		}
		function count($q)
		{
			$sth = $this->link->query($q);
			return $sth->fetchColumn();
		}
		function query($q)
		{
			return $this->result = $this->link->query($q);
		}
		function affected()
		{
			return $this->result->rowCount();
		}
		function error()
		{
			$error = $this->link->errorInfo();
			return '[' . $error[1] . '] ' . $error[2];
		}
		function ensure()
		{
			return true;
		}
	}
} elseif (extension_loaded('mysqli') && $nomysqli == false) {
	class DB
	{
		var $link = null;
		private $params = null;

		function __construct($db_host, $db_user, $db_pass, $db_name, $db_port)
		{

			// PHP 8.1+ 的 mysqli 默认出错抛异常；全站代码按"失败返回 false"编写，这里统一关掉
			mysqli_report(MYSQLI_REPORT_OFF);
			$this->params = array($db_host, $db_user, $db_pass, $db_name, $db_port);
			$this->link = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, $db_port);

			if (!$this->link) {
				$connectError = 'Connect Error (' . mysqli_connect_errno() . ') ' . mysqli_connect_error();
				// 命令行下以非 0 退出码结束，守护进程据此判断是启动失败
				if (PHP_SAPI === 'cli') {
					fwrite(STDERR, $connectError . "\n");
					exit(1);
				}
				die($connectError);
			}
			//mysqli_select_db($this->link, $db_name) or die(mysqli_error($this->link));
			$this->init_link($this->link);

			return true;
		}
		private function init_link($link)
		{
			mysqli_query($link, "set sql_mode = ''");
			//字符转换，读库
			mysqli_query($link, "set character set 'utf8mb4'");
			//写库
			mysqli_query($link, "set names 'utf8mb4'");
		}
		// 常驻进程（redis/ 下的消费者）每取一个任务前调用：MySQL 重启、空闲超过 wait_timeout 被断开时重新连接。
		// 否则断开后每个任务都查不到订单，进程还活着却什么都不做。重连失败返回 false（不退出），调用方稍后再试
		function ensure()
		{
			if ($this->link && @mysqli_query($this->link, 'SELECT 1')) {
				return true;
			}
			list($host, $user, $pass, $name, $port) = $this->params;
			$link = @mysqli_connect($host, $user, $pass, $name, $port);
			if (!$link) {
				return false;
			}
			$this->init_link($link);
			$this->link = $link;
			return true;
		}
		function fetch($q)
		{
			return mysqli_fetch_assoc($q);
		}
		function get_row($q)
		{
			$result = mysqli_query($this->link, $q);
			return mysqli_fetch_assoc($result);
		}
		function count($q)
		{
			$result = mysqli_query($this->link, $q);
			$count = mysqli_fetch_array($result);
			return $count[0];
		}
		function query($q)
		{
			return mysqli_query($this->link, $q);
		}
		function escape($str)
		{
			return mysqli_real_escape_string($this->link, $str);
		}
		function insert($q)
		{
			if (mysqli_query($this->link, $q))
				return mysqli_insert_id($this->link);
			return false;
		}
		function affected()
		{
			return mysqli_affected_rows($this->link);
		}
		function insert_array($table, $array)
		{
			$q = "INSERT INTO `$table`";
			$q .= " (`" . implode("`,`", array_keys($array)) . "`) ";
			$q .= " VALUES ('" . implode("','", array_values($array)) . "') ";

			if (mysqli_query($this->link, $q))
				return mysqli_insert_id($this->link);
			return false;
		}
		function error()
		{
			$error = mysqli_error($this->link);
			$errno = mysqli_errno($this->link);
			return '[' . $errno . '] ' . $error;
		}
		function close()
		{
			$q = mysqli_close($this->link);
			return $q;
		}
	}
} else { // we use the old mysql
	class DB
	{
		var $link = null;

		function __construct($db_host, $db_user, $db_pass, $db_name, $db_port)
		{

			$this->link = @mysql_connect($db_host . ':' . $db_port, $db_user, $db_pass);

			if (!$this->link) die('Connect Error (' . mysql_errno() . ') ' . mysql_error());

			mysql_select_db($db_name, $this->link) or die(mysql_error($this->link));

			mysql_query("set sql_mode = ''");
			//字符转换，读库
			mysql_query("set character set 'utf8mb4'");
			//写库
			mysql_query("set names 'utf8mb4'");

			return true;
		}
		function ensure()
		{
			return @mysql_ping($this->link);
		}
		function fetch($q)
		{
			return mysql_fetch_assoc($q);
		}
		function get_row($q)
		{
			$result = mysql_query($q, $this->link);
			return mysql_fetch_assoc($result);
		}
		function count($q)
		{
			$result = mysql_query($q, $this->link);
			$count = mysql_fetch_array($result);
			return $count[0];
		}
		function query($q)
		{
			return mysql_query($q, $this->link);
		}
		function escape($str)
		{
			return mysql_real_escape_string($str, $this->link);
		}
		function affected()
		{
			return mysql_affected_rows($this->link);
		}
		function insert($q)
		{
			if (mysql_query($q, $this->link))
				return mysql_insert_id($this->link);
			return false;
		}
		function insert_array($table, $array)
		{
			$q = "INSERT INTO `$table`";
			$q .= " (`" . implode("`,`", array_keys($array)) . "`) ";
			$q .= " VALUES ('" . implode("','", array_values($array)) . "') ";

			if (mysql_query($q, $this->link))
				return mysql_insert_id($this->link);
			return false;
		}
		function error()
		{
			$error = mysql_error($this->link);
			$errno = mysql_errno($this->link);
			return '[' . $errno . '] ' . $error;
		}
		function close()
		{
			$q = mysql_close($this->link);
			return $q;
		}
	}
}
