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
    // 模板参数里可以写 handle / options：先给空值，避免 eval 时报未定义变量
    $handle = '';
    $options = '';
    try {
      eval ("\$data = [$xdcs];");
    } catch (Throwable $e) {
      // 参数写法有误（ParseError 等）：交给调用方当作失败处理
      return ["code" => -1, "msg" => "下单参数配置有误，请联系管理员", "detail" => $e->getMessage()];
    }
    if (!is_array($data)) {
      $data = [];
    }

    // 模板没写 school 时按自动识别填；模板明确写了空值（如原生接口要求省略该字段）则保持省略
    if (!array_key_exists('school', $data) || $data['school'] === null) {
        $data["school"] = "自动识别";
    }
    if (empty($data['kcid'])) {
      $data['kcid'] = $kcid;
    }
    // miaoshua 是 29 体系的老字段：模板自己写了才补默认值，模板没写时只有秒刷订单才发
    if (empty($data['miaoshua']) && (!empty($miaoshua) || strpos((string) $xdcs, 'miaoshua') !== false)) {
      $data['miaoshua'] = $miaoshua;
    }

    // 参数用到 $handle（上游需要课程句柄才能下单）时，重新查课取这门课的 handle；
    // 只有模板写了 $handle 才会多查一次，其他货源不受影响。取不到就省略该字段，不要自行拼造。
    if (strpos((string) $xdcs, '$handle') !== false) {
      $handle = '';
      $cls = $DB->get_row("select * from taixue_wangke_class where cid='" . (int) $b['cid'] . "' limit 1");
      if (!empty($cls)) {
        // 学校为自动识别时只传账号密码（和查课一致，由上游自行识别）
        $userinfo2 = (trim((string) $school) === '' || trim((string) $school) === '自动识别') ? [$user, $pass] : [$school, $user, $pass];
        $query = getWk($cls, $userinfo2);
        if (is_array($query) && isset($query['code']) && $query['code'] == 1 && isset($query['data']) && is_array($query['data'])) {
          foreach ($query['data'] as $item) {
            if (!is_array($item) || !isset($item['id'])) {
              continue;
            }
            if ((string) $item['id'] === (string) $kcid) {
              $handle = jk_text(isset($item['handle']) ? $item['handle'] : '');
              break;
            }
          }
        }
      }
      if ($handle !== '') {
        $data['handle'] = $handle;
      }
    }

    // 取不到的 handle / options / school 不要发空值：上游会当成传了非法参数
    foreach (['handle', 'options', 'school'] as $optKey) {
      if (isset($data[$optKey]) && (!is_scalar($data[$optKey]) || trim((string) $data[$optKey]) === '')) {
        unset($data[$optKey]);
      }
    }

    $token = $a["token"];
    $cookie = $a['cookie'];
    $header = jk_headers($a);
    $ace_rl = $a["url"];
    $ace_url = jk_fill_url(jk_url($ace_rl, $xdjk), get_defined_vars());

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
        // 受理数量为 0 不当作下单成功（跳过/未受理同样会返回成功 code）
        $successCount = jk_pick($result, 'success_count');
        if ($successCount === null) {
            $successCount = jk_pick($result, 'data.success_count');
        }
        if (is_scalar($successCount) && (int) $successCount < 1) {
            return ["code" => -1, "msg" => jk_msg($result) !== '' ? jk_msg($result) : "上游未受理任何课程"];
        }
        $data["msg"] = jk_msg($result) !== '' ? jk_msg($result) : "对接下单成功";
        // 订单号键支持点号路径；返回数组（如原生接口的 data.oids）时取第一个
        $yidkey = $a["xd_yidkey"];
        $yidVal = jk_pick($result, $yidkey);
        if (is_array($yidVal)) {
            foreach ($yidVal as $one) {
                if (is_scalar($one)) {
                    $yidVal = $one;
                    break;
                }
            }
        }
        $data["id"] = jk_text($yidVal);
        $data["yid"] = $data["id"];
    }else{
        $data["code"] = -1;
        $data["msg"] = jk_msg($result) !== '' ? jk_msg($result) : "对接下单失败";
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
