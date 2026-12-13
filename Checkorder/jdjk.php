<?php

// 同步进度（出错返回带 code 的数组：404 网络请求失败，-1 其他失败；成功返回上游订单列表，不直接输出/退出）
function processCx($oid)
{
  global $DB;
  $oid = (int) $oid;
  $b = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' ");
  if (empty($b)) {
    return ["code" => -1, "msg" => "订单不存在"];
  }
  $a = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$b['hid']}' ");
  if (empty($a)) {
    return ["code" => -1, "msg" => "同步货源不存在，请检查货源配置"];
  }
  if (jk_disabled($a)) {
    return ["code" => -1, "msg" => "上游货源已停用", "disabled" => true];
  }
  $type = $a["pt"];
  $cookie = $a["cookie"];
  $token = $a["token"];
  $ip = $a["ip"];
  $user = $b["user"];
  $pass = $b["pass"];
  $kcname = $b["kcname"];
  $school = $b["school"];
  $noun = $b["noun"];
  $kcid = $b["kcid"];
  $yid = $b["yid"];

  $jdjk = $a["jdjk"];

  $data = [];
  if ($jdjk) {
    $miaoshua = $b["miaoshua"];
    $jdcs = $a["jdcs"];

    $data = [];
    try {
      eval ("\$data = [$jdcs];");
    } catch (Throwable $e) {
      // 参数写法有误（ParseError 等）：交给调用方当作失败处理
      return ["code" => -1, "msg" => "同步参数配置有误，请联系管理员", "detail" => $e->getMessage()];
    }
    $token = $a["token"];
    $cookie = $a['cookie'];
    $header = [
      'Content-type:application/x-www-form-urlencoded',
      "token: " . $token,
      "cookie:" . $cookie,
      "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/101.0.4951.54 Safari/537.36 Edg/101.0.1210.39 toc"
    ];
    $ace_rl = $a["url"];
    $ace_url = jk_fill_url($ace_rl . $jdjk, get_defined_vars());

    $POSTYPE = $a["jd_post"];
    $result = get_url($ace_url, $POSTYPE==1?$data:false,$cookie,$header,120);

    $result = json_decode($result, true);
    if (empty($result) || !is_array($result)) {
        return ["code" => 404, "msg" => "404 网络请求失败"];
    }

    $list = [];
    if( isset($result["code"]) && $result["code"] == $a["jd_okcode"] ){
        $datakey = $a["jd_datakey"];
        $rows = (isset($result[$datakey]) && is_array($result[$datakey])) ? $result[$datakey] : [];
        foreach ($rows as $key => $row){
            if (!is_array($row)) {
                continue;
            }
            $item = $row;
            $item["user"] = $user;
            $item["pass"] = $pass;
            $item["id"] = isset($row["id"]) ? $row["id"] : "";
            $item["yid"] = $item["id"];
            $item["kcname"] = isset($row[$a["jd_datakey_kcname"]]) ? $row[$a["jd_datakey_kcname"]] : "";
            $item["status_text"] = isset($row[$a["jd_datakey_status"]]) ? $row[$a["jd_datakey_status"]] : "";
            $item["process"] = isset($row[$a["jd_datakey_process"]]) ? $row[$a["jd_datakey_process"]] : "";
            $item["remarks"] = isset($row[$a["jd_datakey_remarks"]]) ? $row[$a["jd_datakey_remarks"]] : "";
            $item["kcks"] = isset($row[$a["jd_datakey_kcks"]]) ? $row[$a["jd_datakey_kcks"]] : "";
            $item["kcjs"] = isset($row[$a["jd_datakey_kcjs"]]) ? $row[$a["jd_datakey_kcjs"]] : "";
            $item["ksks"] = isset($row[$a["jd_datakey_ksks"]]) ? $row[$a["jd_datakey_ksks"]] : "";
            $item["ksjs"] = isset($row[$a["jd_datakey_ksjs"]]) ? $row[$a["jd_datakey_ksjs"]] : "";
            $list[] = $item;
        }
    }else{
        return ["code" => -1, "msg" => empty($result["msg"]) ? "同步失败" : jk_text($result["msg"])];
    }

    return $list;

  } else {
    return ["code" => -1, "msg" => "接口异常，请联系管理员"];
  }
}

// 进度回写不再覆盖的订单状态（已结束/已退款/已取消/未支付）
function sync_final_statuses()
{
  return ['已退款', '已取消', '已完成', '已学习', '已考试', '待支付', '待审核'];
}

function sync_now()
{
  return DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s--u');
}

function sync_ret($code, $msg)
{
  return ["code" => $code, "msg" => $msg];
}

// 把 processCx() 取到的上游列表回写到一个订单（只写这一个 oid）。
// 返回 code：1 已更新；2 无变化（仍刷新 uptime）；3 上游返回为空而跳过；4 订单已结束/退款/取消或状态已变更而跳过；5 无匹配项；-1 写库失败
// 上游字段一律转义；空值不写（不会把已有的 status/process/remarks 等清空）；
// 回写前重新读订单，且 UPDATE 带 oid 与状态条件，期间被退款/取消的订单不会被改回。
function syncOrderProgress($row, $result)
{
  global $DB;
  $oid = (int) (isset($row['oid']) ? $row['oid'] : 0);
  if ($oid <= 0) {
    return sync_ret(-1, "订单号无效");
  }
  $cur = $DB->get_row("select SQL_NO_CACHE oid,hid,user,kcname,yid,status,process,remarks,dockstatus from taixue_wangke_order where oid='{$oid}'");
  if (empty($cur)) {
    return sync_ret(4, "订单不存在，跳过");
  }
  $finals = sync_final_statuses();
  if ((string) $cur['dockstatus'] !== '1' || in_array(trim((string) $cur['status']), $finals, true)) {
    return sync_ret(4, "订单当前状态为「{$cur['status']}」（对接状态 {$cur['dockstatus']}），不回写");
  }
  if (!is_array($result)) {
    return sync_ret(5, "同步失败，无匹配项");
  }

  $items = [];
  foreach ($result as $item) {
    if (is_array($item)) {
      $items[] = $item;
    }
  }

  // 1. 按上游订单号（yid）匹配
  $match = null;
  $matchByUser = false;
  $curYid = trim((string) $cur['yid']);
  if ($curYid !== '') {
    foreach ($items as $item) {
      foreach (['yid', 'id', 'oid'] as $k) {
        if (isset($item[$k]) && jk_text($item[$k]) === $curYid) {
          $match = $item;
          break 2;
        }
      }
    }
  }

  // 2. yid 查不出来：按账号+课程名匹配，但仍只回写当前这一个订单；
  //    上游订单号已被本货源下其它本地订单占用的候选跳过
  if ($match === null) {
    $curUser = trim((string) $cur['user']);
    $curKc = trim((string) $cur['kcname']);
    if ($curUser !== '' && $curKc !== '') {
      foreach ($items as $item) {
        if (jk_text(isset($item['user']) ? $item['user'] : '') !== $curUser || jk_text(isset($item['kcname']) ? $item['kcname'] : '') !== $curKc) {
          continue;
        }
        $iy = '';
        foreach (['yid', 'id', 'oid'] as $k) {
          if ($iy === '' && isset($item[$k])) {
            $iy = jk_text($item[$k]);
          }
        }
        if ($iy !== '') {
          $dup = $DB->get_row("select oid from taixue_wangke_order where hid='" . (int) $cur['hid'] . "' and yid='" . $DB->escape($iy) . "' and oid<>'{$oid}' limit 1");
          if (!empty($dup)) {
            continue;
          }
        }
        $match = $item;
        $matchByUser = true;
        break;
      }
    }
  }
  if ($match === null) {
    return sync_ret(5, "同步失败，无匹配项");
  }

  // 状态可能在 status 或 status_text
  $status = jk_text(isset($match['status']) ? $match['status'] : '');
  if ($status === '') {
    $status = jk_text(isset($match['status_text']) ? $match['status_text'] : '');
  }
  $process = jk_text(isset($match['process']) ? $match['process'] : '');
  $remarks = jk_text(isset($match['remarks']) ? $match['remarks'] : '');
  if ($status === '' && $process === '' && $remarks === '') {
    return sync_ret(3, "返回状态为空！跳过。");
  }

  $cols = [
    'name' => jk_text(isset($match['name']) ? $match['name'] : ''),
    'kcname' => jk_text(isset($match['kcname']) ? $match['kcname'] : ''),
    'status' => $status,
    'courseStartTime' => jk_text(isset($match['kcks']) ? $match['kcks'] : ''),
    'courseEndTime' => jk_text(isset($match['kcjs']) ? $match['kcjs'] : ''),
    'examStartTime' => jk_text(isset($match['ksks']) ? $match['ksks'] : ''),
    'examEndTime' => jk_text(isset($match['ksjs']) ? $match['ksjs'] : ''),
    'process' => $process,
    'remarks' => $remarks,
  ];
  if ($matchByUser) {
    $newYid = '';
    foreach (['yid', 'id', 'oid'] as $k) {
      if ($newYid === '' && isset($match[$k])) {
        $newYid = jk_text($match[$k]);
      }
    }
    $cols['yid'] = $newYid;
  }
  $sets = [];
  foreach ($cols as $col => $val) {
    if ($val !== '') {
      $sets[] = "`{$col}`='" . $DB->escape($val) . "'";
    }
  }
  $sets[] = "`uptime`='" . sync_now() . "'";

  $finalsSql = "'" . implode("','", $finals) . "'";
  $ok = $DB->query("UPDATE taixue_wangke_order SET " . implode(',', $sets) . " WHERE oid='{$oid}' AND dockstatus='1' AND status NOT IN ({$finalsSql})");
  if (!$ok) {
    return sync_ret(-1, "同步失败！" . $DB->error());
  }
  if ($DB->affected() < 1) {
    return sync_ret(4, "订单状态已变更（已结束/退款/取消），未回写");
  }

  $oldStatus = trim((string) $cur['status']);
  $oldProcess = trim((string) $cur['process']);
  $oldRemarks = trim((string) $cur['remarks']);
  $changed = ($status !== '' && $status !== $oldStatus) || ($process !== '' && $process !== $oldProcess) || ($remarks !== '' && $remarks !== $oldRemarks);
  if (!$changed) {
    return sync_ret(2, "状态无需更新！跳过。");
  }
  $msg = "状态更新：{$oldStatus}=>" . ($status !== '' ? $status : $oldStatus)
    . "\r\n进度更新：{$oldProcess}=>" . ($process !== '' ? $process : $oldProcess)
    . "\r\n备注更新：{$oldRemarks}=>" . ($remarks !== '' ? $remarks : $oldRemarks);
  return sync_ret(1, $msg);
}
