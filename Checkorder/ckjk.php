<?php
function getMillisecond()
{

  list($t1, $t2) = explode(' ', microtime());

  return (float) sprintf('%.0f', (floatval($t1) + floatval($t2)) * 1000);
}

// 上游返回的字段转成字符串：数组/对象等非标量按空处理
function jk_text($v)
{
  return is_scalar($v) ? trim((string) $v) : '';
}

// 货源是否已停用（huoyuan.status 不是 1）。货源不存在不算停用，由调用方另行处理
function jk_disabled($a)
{
  return is_array($a) && trim((string) (isset($a['status']) ? $a['status'] : '1')) !== '1';
}

// 把接口地址里的 $变量 / $变量[下标] 替换成调用处的局部变量（$vars 传 get_defined_vars()）
function jk_fill_url($ace_url, $vars)
{
  preg_match_all('/\$(\w+)(?:\[(\d+)\])?/', $ace_url, $matches, PREG_SET_ORDER);

  foreach ($matches as $match) {
    $var_name = $match[1];
    $index = isset($match[2]) ? $match[2] : null;

    if (isset($vars[$var_name])) {
      $value = $vars[$var_name];

      // 如果存在索引，则尝试获取数组中的元素
      if ($index !== null && is_array($value) && isset($value[$index])) {
        $value = $value[$index];
      }
      if (is_array($value)) {
        $value = "";
      }
    } else {
      // 如果预定义变量不存在，则使用空字符串
      $value = "";
    }

    $ace_url = str_replace("\${$var_name}" . ($index !== null ? "[$index]" : ""), $value, $ace_url);
  }
  return $ace_url;
}

// 查课接口设置（出错一律返回 code!=1 的数组，不直接输出/退出，由调用方处理）
function getWk($c,$userinfo2)
{
    // $c 商品数据
  global $DB;
  global $wk;
  global $conf;
  // 货源数据
  $a = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$c['queryplat']}' ");
  if (empty($a)) {
    return ["code" => -1, "msg" => "查课货源不存在，请检查货源配置"];
  }
  if (jk_disabled($a)) {
    return ["code" => -1, "msg" => "查课货源已停用", "disabled" => true];
  }

    if(count($userinfo2) > 2){
        $school = trim($userinfo2[0]);
        $user = trim($userinfo2[1]);
        $pass = trim($userinfo2[2]);
    }else{

        $school = "自动识别";
        $user = trim($userinfo2[0]);
        $pass = isset($userinfo2[1]) ? trim($userinfo2[1]) : '';
    }
    $noun =$c['getnoun'];
    $name =$c['name'];

  $ckjk = $a["ckjk"];

  if ($ckjk) {
    $ace_url = jk_fill_url($a["url"] . $ckjk, get_defined_vars());

    $ckcs = $a["ckcs"];
    $data = [];
    try {
      eval ("\$data = [$ckcs];");
    } catch (Throwable $e) {
      // 参数写法有误（ParseError 等）：交给调用方当作失败处理
      return ["code" => -1, "msg" => "查课参数配置有误，请联系管理员", "detail" => $e->getMessage()];
    }
    $token = $a["token"];
    $cookie = $a['cookie'];
    $header =  array(
      'Content-type:application/x-www-form-urlencoded',
      "token: " . $token,
      "cookie:" . $cookie,
      "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/101.0.4951.54 Safari/537.36 Edg/101.0.1210.39 toc"
    );
    $POSTYPE = $a["ck_post"];

    $result = get_url($ace_url, $POSTYPE=='1'?$data:false,$cookie,$header);

    if (empty($result)) {
        return ["code" => 404, "msg" => "404 网络请求失败"];
    }

    $result = json_decode($result, true);
    if (!is_array($result)) {
        return ["code" => -1, "msg" => "上游返回格式异常"];
    }
    $data = [
        "code" => 1,
        "data" => [],
        "msg" => "查询成功",
    ];

    $datakey = $a["ck_datakey"];
    if( isset($result["code"]) && $result["code"] == $a["ck_okcode"] ){
        if (!isset($result[$datakey]) || !is_array($result[$datakey]) || count($result[$datakey]) == 0) {
            $data["code"] = -1;
            $data["msg"] = empty($result["msg"])?"未查到课程":$result["msg"];
            return $data;
        }
        $data["data"] = $result[$datakey];
        foreach ($result[$datakey] as $key => $row){
            $data["data"][$key]["name"] = isset($row[$a["ck_kcnamekey"]]) ? $row[$a["ck_kcnamekey"]] : '';
            $data["data"][$key]["id"] = isset($row[$a["ck_kcidkey"]]) ? $row[$a["ck_kcidkey"]] : '';
        }
    }else{
        $data["code"] = -1;
        $data["msg"] = empty($result["msg"])?"查询失败":$result["msg"];
    }
    return $data;

  } else {
    $data = ["code" => -1, "msg" => "缺少参数，请检查货源配置"];
    return $data;
  }
}
