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

// 组装上游请求头：token / cookie 为空时不发
// （原生接口只用 uid/key 或 X-API-UID/X-API-Key 鉴权，没有 token/cookie 这两个头）
function jk_headers($a)
{
  $header = array(
    'Content-type:application/x-www-form-urlencoded',
    "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/101.0.4951.54 Safari/537.36 Edg/101.0.1210.39 toc"
  );
  $token = is_array($a) && isset($a['token']) ? trim((string) $a['token']) : '';
  if ($token !== '') {
    $header[] = 'token: ' . $token;
  }
  $cookie = is_array($a) && isset($a['cookie']) ? trim((string) $a['cookie']) : '';
  if ($cookie !== '') {
    $header[] = 'cookie: ' . $cookie;
  }
  return $header;
}

// 拼接货源地址与接口路径：地址带不带结尾 /、路径带不带开头 / 都能拼对
function jk_url($base, $path)
{
  $base = rtrim(trim((string) $base), '/');
  $path = ltrim(trim((string) $path), '/');
  if ($path === '') {
    return $base;
  }
  return $base . '/' . $path;
}

// 按点号路径取上游字段（如 data.list / data.oids）；取不到返回 null
// 数据键只支持一层时行为不变（写 data 仍是 $result['data']）
function jk_pick($src, $path)
{
  if (!is_array($src)) {
    return null;
  }
  $path = trim((string) $path);
  if ($path === '') {
    return null;
  }
  $cur = $src;
  foreach (explode('.', $path) as $seg) {
    $seg = trim($seg);
    if ($seg === '' || !is_array($cur) || !array_key_exists($seg, $cur)) {
      return null;
    }
    $cur = $cur[$seg];
  }
  return $cur;
}

// 上游提示文案：原生接口把动作结果放在 data.msg，错误放在 msg / message
// 顺序：data.msg → msg → message；"success" 这种空话跳过，让调用方用自己的默认提示
function jk_msg($result)
{
  if (!is_array($result)) {
    return '';
  }
  $cands = [jk_pick($result, 'data.msg')];
  foreach (['msg', 'message'] as $key) {
    $cands[] = isset($result[$key]) ? $result[$key] : '';
  }
  foreach ($cands as $cand) {
    $text = jk_text($cand);
    if ($text !== '' && strtolower($text) !== 'success') {
      return $text;
    }
  }
  return '';
}

// 选项/句柄配置异常文案：原生接口放在 data.options_error，29兼容放在外层；正常返回空串
function jk_options_error($result)
{
  $text = jk_text(jk_pick($result, 'options_error'));
  if ($text === '') {
    $text = jk_text(jk_pick($result, 'data.options_error'));
  }
  return $text;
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

    // 只有「学校 账号 密码」三段都非空时才算填了学校；
    // 只给「账号 密码」（或调用方把第三段补成空串）时，第一段是账号，学校交上游自动识别
    $seg0 = trim(isset($userinfo2[0]) ? (string) $userinfo2[0] : '');
    $seg1 = trim(isset($userinfo2[1]) ? (string) $userinfo2[1] : '');
    $seg2 = trim(isset($userinfo2[2]) ? (string) $userinfo2[2] : '');
    if (count($userinfo2) > 2 && $seg0 !== '' && $seg1 !== '' && $seg2 !== '') {
        $school = $seg0;
        $user = $seg1;
        $pass = $seg2;
    } else {
        $school = "自动识别";
        $user = $seg0;
        $pass = $seg1;
    }
    $noun =$c['getnoun'];
    $name =$c['name'];

  $ckjk = $a["ckjk"];

  if ($ckjk) {
    $ace_url = jk_fill_url(jk_url($a["url"], $ckjk), get_defined_vars());

    $ckcs = $a["ckcs"];
    $data = [];
    try {
      eval ("\$data = [$ckcs];");
    } catch (Throwable $e) {
      // 参数写法有误（ParseError 等）：交给调用方当作失败处理
      return ["code" => -1, "msg" => "查课参数配置有误，请联系管理员", "detail" => $e->getMessage()];
    }
    if (!is_array($data)) {
      $data = [];
    }
    // 学校为空（自动识别）时省略该字段，避免上游把空字符串当成学校名
    if (isset($data['school']) && (!is_scalar($data['school']) || trim((string) $data['school']) === '')) {
      unset($data['school']);
    }
    $token = $a["token"];
    $cookie = $a['cookie'];
    $header = jk_headers($a);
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
        // 选项/句柄配置异常时必须中断，不能当成可选信息忽略
        $optionsError = jk_options_error($result);
        if ($optionsError !== '') {
            return ["code" => -1, "msg" => "上游选项配置异常：{$optionsError}"];
        }
        // 数据键支持点号路径（原生接口是 data.data，旧模板写 data 仍然有效）
        $rows = jk_pick($result, $datakey);
        $list = [];
        if (is_array($rows)) {
            // 只收数组项：数据键指错层时宁可报错，也不要造出一堆空课程
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $list[] = $row;
                }
            }
        }
        if (count($list) == 0) {
            $data["code"] = -1;
            $data["msg"] = jk_msg($result) !== '' ? jk_msg($result) : "未查到课程";
            return $data;
        }
        $data["data"] = $list;
        foreach ($list as $key => $row){
            $data["data"][$key]["name"] = isset($row[$a["ck_kcnamekey"]]) ? $row[$a["ck_kcnamekey"]] : '';
            $data["data"][$key]["id"] = isset($row[$a["ck_kcidkey"]]) ? $row[$a["ck_kcidkey"]] : '';
        }
    }else{
        $data["code"] = -1;
        $data["msg"] = jk_msg($result) !== '' ? jk_msg($result) : "查询失败";
    }
    return $data;

  } else {
    $data = ["code" => -1, "msg" => "缺少参数，请检查货源配置"];
    return $data;
  }
}
