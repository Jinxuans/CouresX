<?php

// 对接下单（出错一律返回 code!=1 的数组，不直接输出/退出，由调用方处理）
// 返回：code=1 成功（id/yid 为上游订单号）；code=404 网络请求失败；code=-1 其他失败；disabled=true 表示货源已停用
function addWk($oid)
{
  global $DB;
  global $wk;
  $oid = (int) $oid;
  $b = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' ");
  if (empty($b)) {
    return ["code" => -1, "msg" => "订单不存在"];
  }
  $cid = $b["cid"];
  $school = $b["school"];
  $user = $b["user"];
  $pass = $b["pass"];
  $kcid = $b["kcid"];
  $kcname = $b["kcname"];
  $miaoshua = $b["miaoshua"];
  $noun = $b["noun"];

  $hid = $b["hid"];
  $a = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$hid}' ");
  if (empty($a)) {
    return ["code" => -1, "msg" => "下单货源不存在，请检查货源配置"];
  }
  // 货源已停用：不向上游提交
  if (jk_disabled($a)) {
    return ["code" => -1, "msg" => "上游货源已停用", "disabled" => true];
  }

  $xdjk = $a["xdjk"];
  if ($xdjk) {
    $xdcs = $a["xdcs"];
    $data = [];
    try {
      eval ("\$data = [$xdcs];");
    } catch (Throwable $e) {
      // 参数写法有误（ParseError 等）：交给调用方当作失败处理
      return ["code" => -1, "msg" => "下单参数配置有误，请联系管理员", "detail" => $e->getMessage()];
    }
    if (!is_array($data)) {
      $data = [];
    }

    if(empty($data["school"])){
        $data["school"] = "自动识别";
    }
    if (empty($data['kcid'])) {
      $data['kcid'] = $kcid;
    }
    if (empty($data['miaoshua'])) {
      $data['miaoshua'] = $miaoshua;
    }

    $token = $a["token"];
    $cookie = $a['cookie'];
    $header = array(
      'Content-type:application/x-www-form-urlencoded',
      "token: " . $token,
      "cookie:" . $cookie,
      "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/101.0.4951.54 Safari/537.36 Edg/101.0.1210.39 toc"
    );
    $ace_rl = $a["url"];
    $ace_url = jk_fill_url($ace_rl . $xdjk, get_defined_vars());

    $POSTYPE = $a["xd_post"];
    $result = get_url($ace_url, $POSTYPE=='1'?$data:false,$cookie,$header,120);

    if (empty($result)) {
        return ["code" => 404, "msg" => "404 网络请求失败"];
    }

    $result = json_decode($result, true);
    if (!is_array($result)) {
        return ["code" => -1, "msg" => "上游返回格式异常"];
    }
    $data = [
        "code" => 1,
        "msg" => "对接下单成功",
        "id" => "",
    ];

    if( isset($result["code"]) && $result["code"] == $a["xd_okcode"] ){
        $data["msg"] = isset($result["msg"]) ? jk_text($result["msg"]) : "对接下单成功";
        $yidkey = $a["xd_yidkey"];
        $data["id"] = isset($result[$yidkey]) ? jk_text($result[$yidkey]) : "";
        $data["yid"] = $data["id"];
    }else{
        $data["code"] = -1;
        $data["msg"] = empty($result["msg"])?"对接下单失败":jk_text($result["msg"]);
        // 保留上游的 code（如 -69 重复下单），调用方有按它分流的
        if (isset($result["code"]) && is_scalar($result["code"])) {
            $data["up_code"] = $result["code"];
        }
    }

    return $data;
  } else {
    $data = ["code" => -1, "msg" => "缺少参数，请检查货源配置",];
    return $data;
  }
}
