<?php

$date = (new DateTime('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s');
function daddslashes($string, $force = 0, $strip = FALSE)
{
  // PHP 7.2+ 没有 magic_quotes_gpc（get_magic_quotes_gpc() 恒为 false，7.4 起调用还会报弃用）
  !defined("MAGIC_QUOTES_GPC") && define("MAGIC_QUOTES_GPC", false);
  if (!MAGIC_QUOTES_GPC || $force) {
    if (is_array($string)) {
      foreach ($string as $key => $val) {
        $string[$key] = daddslashes($val, $force, $strip);
      }
    } else {
      $string = addslashes($strip ? stripslashes($string) : $string);
    }
  }
  return $string;
}

function real_ip()
{
  $ip = $_SERVER["REMOTE_ADDR"];
  if (isset($_SERVER["HTTP_X_FORWARDED_FOR"]) && preg_match_all("#\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}#s", $_SERVER["HTTP_X_FORWARDED_FOR"], $matches)) {
    foreach ($matches[0] as $xip) {
      if (!preg_match("#^(10|172\\.16|192\\.168)\\.#", $xip)) {
        $ip = $xip;
        break;
      }
    }
  } elseif (isset($_SERVER["HTTP_CLIENT_IP"]) && preg_match("/^([0-9]{1,3}\\.){3}[0-9]{1,3}\$/", $_SERVER["HTTP_CLIENT_IP"])) {
    $ip = $_SERVER["HTTP_CLIENT_IP"];
  } elseif (isset($_SERVER["HTTP_CF_CONNECTING_IP"]) && preg_match("/^([0-9]{1,3}\\.){3}[0-9]{1,3}\$/", $_SERVER["HTTP_CF_CONNECTING_IP"])) {
    $ip = $_SERVER["HTTP_CF_CONNECTING_IP"];
  } elseif (isset($_SERVER["HTTP_X_REAL_IP"]) && preg_match("/^([0-9]{1,3}\\.){3}[0-9]{1,3}\$/", $_SERVER["HTTP_X_REAL_IP"])) {
    $ip = $_SERVER["HTTP_X_REAL_IP"];
  }
  return $ip;
}

// 查 IP 归属地（ip.netart.cn），最多等 3 秒；接口不通或返回格式不对时返回 null
function ip_lookup($ip)
{
  $ctx = stream_context_create(array('http' => array('timeout' => 3)));
  $data = @file_get_contents("https://ip.netart.cn/" . rawurlencode((string)$ip), false, $ctx);
  $arr = is_string($data) ? json_decode($data, true) : null;
  return (is_array($arr) && array_key_exists("ip", $arr)) ? $arr : null;
}

// 归属地文字，如「中国 广东深圳 电信宽带」；查不到返回 false
function get_ip_city($ip='')
{
  $arr = ip_lookup($ip);
  if (!$arr) {
    return false;
  }
  $regions = (isset($arr['regions']) && is_array($arr['regions'])) ? implode('', array_slice($arr['regions'], 0, 3)) : '';
  $country = isset($arr['country']['name']) ? $arr['country']['name'] : '';
  $as = isset($arr['as']['info']) ? $arr['as']['info'] : '';
  $type = isset($arr['type']) && is_string($arr['type']) ? $arr['type'] : '';
  $location = trim("{$country} {$regions} {$as}{$type}");
  return $location !== '' ? $location : false;
}
function get_ip_more($ip='')
{
  $arr = ip_lookup($ip);
  return $arr ? json_encode($arr) : false;
}
function getSubstr($str, $leftStr, $rightStr)
{
  $left = strpos($str, $leftStr);
  $right = strpos($str, $rightStr, $left);
  if ($left < 0 or $right < $left) {
    return '';
  }
  return substr($str, $left + strlen($leftStr), $right - $left - strlen($leftStr));
}
function authcode($string, $operation = "DECODE", $key = '', $expiry = 0)
{
    
  $ckey_length = 4;
  $key = md5($key ? $key : ENCRYPT_KEY);
  $keya = md5(substr($key, 0, 16));
  $keyb = md5(substr($key, 16, 16));
  $keyc = $ckey_length ? $operation == "DECODE" ? substr($string, 0, $ckey_length) : substr(md5(microtime()), -$ckey_length) : '';
  $cryptkey = $keya . md5($keya . $keyc);
  $key_length = strlen($cryptkey);
  $string = $operation == "DECODE" ? base64_decode(substr($string, $ckey_length)) : sprintf("%010d", $expiry ? $expiry + time() : 0) . substr(md5($string . $keyb), 0, 16) . $string;
  $string_length = strlen($string);
  $result = '';
  $box = range(0, 255);
  $rndkey = array();
  for ($i = 0; $i <= 255; $i++) {
    $rndkey[$i] = ord($cryptkey[$i % $key_length]);
  }
   if (is_file(ROOT . '360safe/360webscan.php')) {
    	require_once(ROOT . '360safe/360webscan.php');
    }
  $j = $i = 0;
  while ($i < 256) {
    $j = ($j + $box[$i] + $rndkey[$i]) % 256;
    $tmp = $box[$i];
    $box[$i] = $box[$j];
    $box[$j] = $tmp;
    $i++;
  }
  $a = $j = $i = 0;
  while ($i < $string_length) {
    $a = ($a + 1) % 256;
    $j = ($j + $box[$a]) % 256;
    $tmp = $box[$a];
    $box[$a] = $box[$j];
    $box[$j] = $tmp;
    $result .= chr(ord($string[$i]) ^ $box[($box[$a] + $box[$j]) % 256]);
    $i++;
  }
  if ($operation == "DECODE") {
    // 前 10 位是过期时间（0 表示不过期），伪造/损坏的串解出来不是数字，直接判无效（PHP 8 下非数字串参与减法会抛 TypeError）
    $expiry_at = (string)substr($result, 0, 10);
    if (ctype_digit($expiry_at) && ((int)$expiry_at === 0 || (int)$expiry_at > time()) && hash_equals(substr(md5((string)substr($result, 26) . $keyb), 0, 16), (string)substr($result, 10, 16))) {
      return substr($result, 26);
    } else {
      return '';
    }
  } else {
    return $keyc . str_replace("=", '', base64_encode($result));
  }
}
function getNonceStr($code)
{
  for ($i = 0; $i > 10; $i++) {
    $code .= mt_rand(1000);
  }
  $nonceStrTemp = md5($code);
  $nonce_str = mb_substr($nonceStrTemp, 5, 37);
  return $nonce_str;
}
function random($length, $numeric = 0)
{
  $seed = base_convert(md5(microtime() . $_SERVER["DOCUMENT_ROOT"]), 16, $numeric ? 10 : 35);
  $seed = $numeric ? str_replace("0", '', $seed) . "012340567890" : $seed . "zZ" . strtoupper($seed);
  $hash = '';
  $max = strlen($seed) - 1;
  for ($i = 0; $i < $length; $i++) {
    $hash .= $seed[mt_rand(0, $max)];
  }
  return $hash;
}
function showmsg($content = "未知的异常", $type = 4, $back = false, $back_name = false)
{
    if (is_file(ROOT . '360safe/360webscan.php')) {
    	require_once(ROOT . '360safe/360webscan.php');
    }
  switch ($type) {
    case 1:
      $panel = "success";
      break;
    case 2:
      $panel = "info";
      break;
    case 3:
      $panel = "warning";
      break;
    case 4:
      $panel = "danger";
      break;
  }
  echo "<div class=\"container\" style=\"padding-top:70px;\"> <div class=\"col-xs-12 col-sm-10 col-lg-8 center-block\" style=\"float: none;\">";
  echo "<div class=\"panel panel-" . $panel . "\">\r\n      <div class=\"panel-heading\">\r\n        <h3 class=\"panel-title\">提示信息</h3>\r\n        </div>\r\n        <div class=\"panel-body\">";
  echo $content;
  if ($back) {
    if ($back_name) {
      echo "<hr/><a href=\"" . $back . "\"><< " . $back_name . "</a>";
    } else {
      echo "<hr/><a href=\"" . $back . "\"><< 返回列表</a>";
    }
    echo "<br/><a href=\"javascript:history.back(-1)\"><< 返回上一页</a>";
  } else {
    echo "<hr/><a href=\"javascript:history.back(-1)\"><< 返回上一页</a>";
  }
  echo "</div>\r\n    </div>";
}
function checkRefererHost()
{
  if (!$_SERVER["HTTP_REFERER"]) {
    return false;
  }
  $url_arr = parse_url($_SERVER["HTTP_REFERER"]);
  $http_host = $_SERVER["HTTP_HOST"];
  if (strpos($http_host, ":")) {
    $http_host = substr($http_host, 0, strpos($http_host, ":"));
  }
  return $url_arr["host"] === $http_host;
}

function merge_spaces($string)
{
  return preg_replace("/\\s+/", " ", $string);
}
function alert($a, $wz = false)
{
  if ($wz == '') {
    $wz = $_SERVER["SCRIPT_NAME"];
  }
  exit("<script language='javascript'>layer.alert('{$a}',function(){window.location.href='{$wz}'});</script>");
}
// 网站设置「全站字体自定义」开启时，输出站长填写的字体 <link>。
// 样式表先按 media="print" 下载，加载完再切成 all，不阻塞页面显示：字体站点慢或连不上时页面照常打开，只是先用默认字体。
// preconnect 等其它 <link> 原样输出
function site_font_links($conf)
{
  if (($conf['fontsZDY'] ?? '0') != 1) {
    return '';
  }
  $attr = function ($tag, $name) {
    return preg_match('/\b' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $tag, $m) ? implode('', array_slice($m, 1)) : '';
  };
  preg_match_all('/<link\b[^>]*>/i', (string)($conf['fontsZDY_jscss'] ?? ''), $tags);
  $html = '';
  foreach ($tags[0] as $tag) {
    $href = $attr($tag, 'href');
    if ($href === '' || !in_array('stylesheet', preg_split('/\s+/', strtolower($attr($tag, 'rel'))), true)) {
      $html .= $tag;
      continue;
    }
    $href = htmlspecialchars(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $html .= '<link rel="stylesheet" href="' . $href . '" media="print" onload="this.media=\'all\'">'
      . '<noscript><link rel="stylesheet" href="' . $href . '"></noscript>';
  }
  return $html;
}
// 自定义字体开启时的 font-family 规则；关闭时为空，用默认字体。去掉 < > { } ; 防止跳出样式块
function site_font_family_css($conf)
{
  $family = trim(preg_replace('/[<>{};]/', '', (string)($conf['fontsFamily'] ?? '')));
  if (($conf['fontsZDY'] ?? '0') != 1 || $family === '') {
    return '';
  }
  return 'html, body { font-family: ' . $family . '; }';
}
function jsonReturn($code, $msg)
{
  $data = array("code" => $code, "msg" => $msg);
  return exit(json_encode($data));
}
function get_curl($url, $post = 0, $referer = 0, $cookie = 0, $header = 0, $ua = 0, $nobaody = 0)
{
  $ch = curl_init();
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
  $httpheader[] = "Accept: */*";
  $httpheader[] = "Accept-Encoding: gzip,deflate,sdch";
  $httpheader[] = "Accept-Language: zh-CN,zh;q=0.8";
  $httpheader[] = "Connection: close";
  curl_setopt($ch, CURLOPT_TIMEOUT, 30);
  if ($post) {
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
  }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $httpheader);
  if ($header) {
    curl_setopt($ch, CURLOPT_HEADER, TRUE);
  }
  if ($cookie) {
    curl_setopt($ch, CURLOPT_COOKIE, $cookie);
  }
  if ($referer) {
    if ($referer == 1) {
      curl_setopt($ch, CURLOPT_REFERER, "http://m.qzone.com/infocenter?g_f=");
    } else {
      curl_setopt($ch, CURLOPT_REFERER, $referer);
    }
  }
  if ($ua) {
    curl_setopt($ch, CURLOPT_USERAGENT, $ua);
  } else {
    curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/55.0.2883.87 Safari/537.36");
  }
  if ($nobaody) {
    curl_setopt($ch, CURLOPT_NOBODY, 1);
  }
  curl_setopt($ch, CURLOPT_ENCODING, "gzip");
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
  $ret = curl_exec($ch);
  curl_close($ch);
  return $ret;
}

// 去掉 URL 查询参数值两端的空白；协议、主机、端口、路径和 # 之后的部分原样保留，没有查询参数时原样返回
function parseUrlFn($url){
    $url = (string)$url;
    $pos = strpos($url, '?');
    if ($pos === false) {
        return $url;
    }
    $hash = strpos($url, '#', $pos);
    $query = $hash === false ? substr($url, $pos + 1) : substr($url, $pos + 1, $hash - $pos - 1);
    parse_str($query, $params);
    array_walk_recursive($params, function (&$value) {
        $value = trim($value);
    });
    return substr($url, 0, $pos) . '?' . http_build_query($params) . ($hash === false ? '' : substr($url, $hash));
}

function get_url($url, $post = false, $cookie = false, $header = false, $timeout = 240)
{
  $ch = curl_init();
  $url = parseUrlFn($url);
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
  curl_setopt($ch, CURLOPT_AUTOREFERER, 1);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
  curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (compatible; MSIE 10.0; Windows NT 6.1; Trident/6.0)");
  if ($post) {
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
  }
  if ($cookie) {
    curl_setopt($ch, CURLOPT_COOKIE, $cookie);
  }
  // 设置连接超时时间，单位是秒
  curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
  

  // 设置请求超时时间，单位是秒

  curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
  // PHP 8 起 CURLOPT_HTTPHEADER 只接受数组，传 false 会抛 TypeError
  if (is_array($header) && $header) {
    curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
  }

  $result = curl_exec($ch);
  curl_close($ch);
  return $result;
}
function get_url2($url, $post = false, $cookie = false, $header = false)
{
  $ch = curl_init();
  if ($header) {
    curl_setopt($ch, CURLOPT_HEADER, 1);
  } else {
    curl_setopt($ch, CURLOPT_HEADER, 0);
  }
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
  curl_setopt($ch, CURLOPT_USERAGENT, "application/json;charset=UTF-8 user-agent: Mozilla/5.0 (Windows NT 10.0; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/70.0.3538.25 Safari/537.36 Core/1.70.3741.400 QQBrowser/10.5.3863.400");
  if ($post) {
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
  }
  if ($cookie) {
    curl_setopt($ch, CURLOPT_HTTPHEADER, array("content-type:application/json;charset=UTF-8"));
    curl_setopt($ch, CURLOPT_COOKIE, $cookie);
  }
  $result = curl_exec($ch);
  curl_close($ch);
  return $result;
}
function get_url3($url, $post = false, $cookie = false, $header = false)
{
  $ch = curl_init();
  if ($header) {
    curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
  } else {
    curl_setopt($ch, CURLOPT_HEADER, 0);
  }
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
  curl_setopt($ch, CURLOPT_USERAGENT, $header);
  if ($post) {
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
  }
  if ($cookie) {
    curl_setopt($ch, CURLOPT_HTTPHEADER, array("content-type:application/json;charset=UTF-8"));
    curl_setopt($ch, CURLOPT_COOKIE, $cookie);
  }
  $result = curl_exec($ch);
  curl_close($ch);
  return $result;
}
function wlog($uid, $type, $text, $money)
{
  global $DB;
  global $clientip;
  $a = $DB->get_row("select money from taixue_wangke_user where uid='{$uid}' ");
  $smoney = $a["money"];
  $DB->query("insert into taixue_wangke_log (uid,type,text,money,smoney,ip) values ('{$uid}','{$type}','{$text}','{$money}','{$smoney}','{$clientip}')  ");
}

// 写登录 cookie（admin_tokens）：全站路径、HttpOnly、SameSite=Lax。PHP 7.2 的 setcookie 不支持 samesite 参数，用 path 附带
function set_login_cookie($token, $expire)
{
  if (PHP_VERSION_ID >= 70300) {
    return setcookie("admin_tokens", $token, ['expires' => $expire, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
  }
  return setcookie("admin_tokens", $token, $expire, '/; samesite=Lax', '', false, true);
}

// 扣余额：余额不少于 $amount 时才扣，扣成功返回 true。并发请求不会把余额扣成负数
function money_deduct($uid, $amount)
{
  global $DB;
  $amount = round((float)$amount, 3);
  if ($amount <= 0) {
    return $amount == 0;
  }
  $amount = sprintf('%.3F', $amount);
  $DB->query("UPDATE taixue_wangke_user SET money=money-{$amount} WHERE uid='" . (int)$uid . "' AND money>={$amount} LIMIT 1");
  return $DB->affected() == 1;
}

// 新订单的 dockstatus（各下单入口共用）：自营商品（docking 为 0）和货源没配下单接口的商品交给 Runner（'99'），
// 其余等待对接（'0'）。货源不存在时也返回 '0'，由对接时报"请检查货源配置"
function order_dockstatus($docking)
{
  global $DB;
  $docking = (int)$docking;
  if ($docking === 0) {
    return '99';
  }
  $hy = $DB->get_row("select xdjk from taixue_wangke_huoyuan where hid='{$docking}' limit 1");
  return ($hy && trim((string)$hy['xdjk']) === '') ? '99' : '0';
}
// 下单失败时写进订单备注的文字（备注列最长 255 字符，截到 200 字）
function order_fail_remarks($msg)
{
  $msg = is_scalar($msg) ? trim(preg_replace('/\s+/u', ' ', (string)$msg)) : '';
  $text = '下单失败：' . ($msg === '' ? '未知原因' : $msg);
  return function_exists('mb_substr') ? mb_substr($text, 0, 200, 'UTF-8') : substr($text, 0, 200);
}
include ('ckjk.php');
include ('xdjk.php');
function get_cookie($url, $data)
{
  $ch = curl_init();
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, FALSE);
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, FALSE);
  curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; MSIE 5.01; Windows NT 5.0)');
  curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
  //curl_setopt($curl, CURLOPT_AUTOREFERER, 1);    
  curl_setopt($ch, CURLOPT_POST, 1);
  curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
  curl_setopt($ch, CURLOPT_TIMEOUT, 30);
  curl_setopt($ch, CURLOPT_HEADER, 1);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
  $output = curl_exec($ch);
  curl_close($ch);
  $cki = (preg_match_all('|Set-Cookie: (.*);|U', $output));
  if ($cki == 1) {
    preg_match_all('|Set-Cookie: (.*);|U', $output, $arr);
  } else {
    preg_match_all('|set-cookie: (.*);|U', $output, $arr);
  }
  $cookies = implode(';', $arr[1]);
  return $cookies;
}
include ('jdjk.php');
include ('bsjk.php');
function post($url, $data, $header = [])
{

  $ch = curl_init();
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
  curl_setopt($ch, CURLOPT_POST, 1);
  curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
  curl_setopt($ch, CURLOPT_TIMEOUT, 10);
  curl_setopt($ch, CURLOPT_USERAGENT, isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_13_6) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/68.0.3440.106 Safari/537.36');
  $output = curl_exec($ch);
  curl_close($ch);
  return $output;
}
function get_jnrturl($url, $post, $header)
{
  $ch = curl_init();

  curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
  curl_setopt($ch, CURLOPT_URL, $url);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

  curl_setopt($ch, CURLOPT_POST, 1);
  curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
  $result = curl_exec($ch);
  curl_close($ch);
  return $result;
}

// 发送邮件（不阻塞运行版本）
function emailGo($uid, $f, $f_t, $f_c, $j, $type = '')
{
    global $conf;
    
    // 检测全局邮件发送状态
    if ($conf['smtp_open'] == 0) {
        return '已关闭全局邮件发送';
    }
  
    // uid、发送人的邮箱、发送的标题、发送的内容、接收人的邮箱、类型
    // 只写入邮件队列，由后台任务（redis/supervisor.php 托管的 PHPMailer/fs.php）发送
    global $DB;
    global $date;

    $f_t = preg_replace('/\s*<(\w+)/', '<$1', $f_t);
    $f_c = preg_replace('/\s*<(\w+)/', '<$1', $f_c);

    $fields = array_map([$DB, 'escape'], [(string)$f, (string)$f_t, (string)$f_c, (string)$j, (string)$type]);
    $DB->query("insert into taixue_wangke_emails (uid,f,f_t,f_c,j,status,addtime,type) values ('" . (int)$uid . "','{$fields[0]}','{$fields[1]}','{$fields[2]}','{$fields[3]}',0,'{$date}','{$fields[4]}') ");
}

class CardGenerator
{
  private $encryptionKey;

  public function __construct($encryptionKey)
  {
    $this->encryptionKey = $encryptionKey;
  }

  // 生成唯一的卡密（随机，不可由时间推算）
  private function generateUniqueCode()
  {
    return bin2hex(random_bytes(9));
  }

  // 生成指定金额的卡密
  public function generateCard($amount, $count)
  {
    $cards = [];

    for ($i = 0; $i < $count; $i++) {
      $code = $this->generateUniqueCode();
      $encryptedAmount = $this->encryptAmount($amount);
      $cards[] = ['code' => $code, 'encryptedAmount' => $encryptedAmount];
    }

    return $cards;
  }

  // IV 为密钥前 16 字节，不足 16 字节补 \0（与 openssl 对短 IV 的处理一致，只是不再告警）
  private function iv()
  {
    return str_pad(substr((string)$this->encryptionKey, 0, 16), 16, "\0");
  }

  // 加密金额
  private function encryptAmount($amount)
  {
    return openssl_encrypt($amount, 'aes-256-cbc', $this->encryptionKey, 0, $this->iv());
  }

  // 解密金额
  public function decryptAmount($encryptedAmount)
  {
    return openssl_decrypt($encryptedAmount, 'aes-256-cbc', $this->encryptionKey, 0, $this->iv());
  }
}

function readUIDS(){
    
}