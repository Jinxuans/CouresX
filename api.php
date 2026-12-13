<?php
include_once ('confing/common.php');
$act = isset($_GET['act']) ? daddslashes($_GET['act']) : null;

// 允许来自所有域的请求
header("Access-Control-Allow-Origin: *");
// 允许使用的请求方法
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
// 允许的自定义请求头
header("Access-Control-Allow-Headers: Content-Type, Authorization");

global $conf;
$date = DateTime::createFromFormat('U.u', sprintf('%.6F', microtime(true)))->setTimezone(new DateTimeZone('Asia/Shanghai'))->format("Y-m-d H:i:s--u");

// 取 POST 字符串参数（已转义），不是字符串时按空处理
function api_post_str($name)
{
  return (isset($_POST[$name]) && is_string($_POST[$name])) ? daddslashes($_POST[$name]) : '';
}

// 代理的下单单价：费率 + 密价，密价高于原价时恢复原价（单查单下、查询判断下单共用）
function api_unit_price($rs, $row, $uid)
{
  global $DB;
  if (empty($rs)) {
    return 0;
  }
  if ($rs['yunsuan'] == "*") {
    $danjia = round($rs['price'] * $row['addprice'], 2);
  } elseif ($rs['yunsuan'] == "+") {
    $danjia = round($rs['price'] + $row['addprice'], 2);
  } else {
    $danjia = round($rs['price'] * $row['addprice'], 2);
  }
  $danjia1 = $danjia;
  //密价
  $mijia = $DB->get_row("select * from taixue_wangke_mijia where uid='" . (int)$uid . "' and cid='" . (int)$rs['cid'] . "' limit 1 ");
  if (!empty($mijia)) {
    if ($mijia['mode'] == 0) {
      $danjia = round($danjia - $mijia['price'], 2);
      if ($danjia <= 0) {
        $danjia = 0;
      }
    } elseif ($mijia['mode'] == 1) {
      $danjia = round(($rs['price'] - $mijia['price']) * $row['addprice'], 2);
      if ($danjia <= 0) {
        $danjia = 0;
      }
    } elseif ($mijia['mode'] == 2) {
      $danjia = $mijia['price'];
      if ($danjia <= 0) {
        $danjia = 0;
      }
    }
  }
  if ($danjia >= $danjia1) { //密价价格大于原价，恢复原价
    $danjia = $danjia1;
  }
  return $danjia;
}

if (!$conf['settings']) {
  exit('{"code":-1,"msg":"API功能已关闭，请联系管理员！"}');
} else {

    // 权限验证：uid 转整数，key 按字符串严格比较；key 为空或 '0' 的账号未开通 API
  $uid = (isset($_POST['uid']) && is_scalar($_POST['uid'])) ? (int)$_POST['uid'] : 0;
  $key = (isset($_POST['key']) && is_string($_POST['key'])) ? trim($_POST['key']) : '';
  $row = null;
  $authed = false;
  // chadan2、budan 也是前台查单页用的公开接口：不带 uid/key 时不验证（budan 另需订单的下单账号，见下）
  if (($act != 'chadan2' && $act != 'budan') || $uid > 0 || $key !== '') {
    if ($key === '' || $uid <= 0) {
      jsonReturn(0, '所有项目不能为空1');
    }
    $row = $DB->get_row("select * from taixue_wangke_user where uid=$uid limit 1");
    if (empty($row)) {
      jsonReturn(0, "UID不存在");
    }
    $rowKey = (string)$row["key"];
    if ($rowKey === '' || $rowKey === '0' || !hash_equals($rowKey, $key)) {
      jsonReturn(0, 'Key错误或未开通');
    }
    $authed = true;
  }

  switch ($act) {
    case 'getmoney': //查询当前余额

      wlog($uid, "api->查询余额", "UID {$uid} | 剩余余额：{$row['money']}", 0);
       $result = [
          'code' => 1,
          'msg' => '查询成功',
          'money' => $row['money']
        ];
        exit(json_encode($result));
      break;
    case 'get': //单查询
      $ckmoney = $conf['api_ck'];
      
      
      $platform = api_post_str('platform');
      $school = api_post_str('school');
      $user = api_post_str('user');
      $pass = api_post_str('pass');
      $type = api_post_str('type');
      
      $ck = intval($row["ck"]);
      $xd = intval($row["xd"]);
      $xdb = $ck - $xd;// 差值
      
      if (empty($platform) || empty($user) || empty($pass)) {
        jsonReturn(0,"所有项目不能为空");
      }
      $DB->query("update taixue_wangke_user set ck=ck+1 where uid=$uid ");
      
      $rs = $DB->get_row("select * from taixue_wangke_class where cid='$platform' limit 1 ");
      
      if ($row['money'] < $ckmoney) {
        $result = ["code" => -2, "msg" => "余额小于{$ckmoney}禁止调用查课"];
        exit(json_encode($result));
      } elseif ($rs['status'] == 0) {
        $result = ["code" => -2, "msg" => "网课已下架禁止查课！"];
        exit(json_encode($result));
      } else {
        if ($xdb < $conf['api_ck_threshold']) {
            // 查课扣费：原子扣款，余额不足不查课
            $ckkf_paid = 0;
            if(!empty($conf["api_ckkf"])){
                if (!money_deduct($uid, $conf["api_ckkf"])) {
                    exit(json_encode(["code" => -2, "msg" => "余额不足以支付查课费用"]));
                }
                $ckkf_paid = round((float)$conf["api_ckkf"], 3);
                wlog($uid, "api->查课扣费", "UID {$uid} | 查课扣除：{$ckkf_paid}", -$ckkf_paid);
            }
            
          $DB->query("update taixue_wangke_user set ck=ck+1 where uid=$uid");
            
          $userinfo = (empty($school)?"自动识别":$school).' '.$user.' '.$pass;
            $userinfo2 = explode(" ", $userinfo); //分割
            $result = getWk($rs,$userinfo2);
          if (!is_array($result)) {
            $result = ['code' => -1, 'msg' => '查课失败'];
          }
          // 上游查课失败（网络错误、货源停用、无结果等）：退回已扣的查课费
          if (!isset($result['code']) || $result['code'] != 1) {
            if ($ckkf_paid > 0) {
              $DB->query("update taixue_wangke_user set money=money+" . round((float)$ckkf_paid, 3) . " where uid=$uid limit 1 ");
              wlog($uid, "api->查课退费", "UID {$uid} | 查课失败退回：{$ckkf_paid}", $ckkf_paid);
            }
            if (!isset($result['code'])) {
              $result['code'] = -1;
            }
            if (!isset($result['msg'])) {
              $result['msg'] = '查课失败';
            }
          }
          
          $result['userinfo'] = $userinfo;
          wlog($uid, "api->查课", "UID {$uid} | 查课信息：{$school} {$user} {$pass}", 0);

          if ($type == "xiaochu") {
            $value = '';
            if (isset($result['data']) && is_array($result['data'])) {
              foreach ($result['data'] as $item) {
                if ($value == '') {
                  $value = $item['name'];
                } else {
                  $value = $value . ',' . $item['name'];
                }
              }
            }
            $v[0] = $rs['name'];
            $v[1] = $user;
            $v[2] = $pass;
            $v[3] = $school;
            $v[4] = $value;
            $data = array(
              'code' => $result['code'],
              'msg' => isset($result['msg']) ? $result['msg'] : '',
              'data' => $v,
              'js' => '',
              'info' => '昔日之苦，安知异日不在尝之? 共勉'
            );
            exit(json_encode($data));
          } else {
            exit(json_encode($result));
          }
        } else {
         jsonReturn(-2,"恶意查课，请联系管理员解除");
          
        }
      }
      break;

    case 'add': //单下单
      $xdmoney = $conf['api_xd'];
      
      $platform = api_post_str('platform');
      $school = api_post_str('school');
      $user = api_post_str('user');
      $pass = api_post_str('pass');
      $kcid = api_post_str('kcid');
      $kcname = api_post_str('kcname');
      $clientip = real_ip();
      $miaoshua = 0;
      
      if (empty($platform) || empty($user) || empty($pass) || empty($kcname)) {
        jsonReturn(-1,"所有项目不能为空");
      }
      // 学校为空按"自动识别"（和查课、网页下单一致）
      if ($school === '') {
        $school = '自动识别';
      }
      $DB->query("update taixue_wangke_user set xd=xd+1 where uid=$uid ");
      
      $rs = $DB->get_row("select * from taixue_wangke_class where cid='$platform' limit 1 ");
      
      if ($row['money'] < $xdmoney) {
        $result = array("code" => -2, "msg" => "余额小于{$xdmoney}禁止调用API下单");
        exit(json_encode($result));
      } elseif ($rs['status'] == 0) {
        $result = array("code" => -2, "msg" => "商品已下架，禁止下单！");
        exit(json_encode($result));
      } else {
        $res = $DB->get_row("select * from taixue_wangke_huoyuan where hid='" . (int)$rs['docking'] . "' limit 1 ");
        $danjia = api_unit_price($rs, $row, $uid);
        if ($danjia == 0 || $row['addprice'] < 0.01) {
          exit('{"code":-1,"msg":"大佬，我得罪不起您，我小本生意，有哪里得罪之处，还望多多包涵"}');
        }

        $c = explode(",", $kcname);
        $d = explode(",", $kcid);

        // wkm4 货源：课程名必须和查课结果里的某门课完全一致，课程 id 取查课结果的
        if (!empty($res) && $res['pt'] == 'wkm4') {
          $userinfo2 = [$school, $user, $pass];
          $m4 = getWk($rs, $userinfo2);
          if (!is_array($m4) || !isset($m4['code']) || $m4['code'] != 1 || !isset($m4['data']) || !is_array($m4['data'])) {
            $m4msg = (is_array($m4) && isset($m4['msg'])) ? $m4['msg'] : '查课失败，请稍后重试';
            exit(json_encode(array("code" => -1, "msg" => $m4msg)));
          }
          for ($i = 0; $i < count($c); $i++) {
            $found = false;
            foreach ($m4['data'] as $m4item) {
              if (isset($m4item['name']) && daddslashes((string)$m4item['name']) === $c[$i]) {
                $d[$i] = isset($m4item['id']) ? daddslashes((string)$m4item['id']) : '';
                $found = true;
                break;
              }
            }
            if (!$found) {
              exit('{"code":-1,"msg":"请完整输入课程名字","status":-1,"message":"请完整输入课程名字"}');
            }
          }
        }

        // 重复订单拦截：只看当前代理自己 90 天内的有效订单（已退款、已取消的不算）
        for ($i = 0; $i < count($c); $i++) {
          $d_i = isset($d[$i]) ? $d[$i] : '';
          $repeatOrder = $DB->get_row("select oid from taixue_wangke_order where uid=$uid and user='{$user}' and pass='{$pass}' and kcname='{$c[$i]}' and kcid='{$d_i}' and cid='{$platform}' and dockstatus<>'4' and status not in ('已退款','已取消') and addtime >= DATE_SUB(NOW(), INTERVAL 90 DAY) limit 1");
          if (!empty($repeatOrder)) {
            jsonReturn(-69,"重复订单，请手动点击一下同步");
          }
        }

        // 先原子扣款，再插入订单，插入失败退回
        if (!money_deduct($uid, $danjia * count($c))) {
          exit('{"code":-1,"msg":"余额不足以本次提交"}');
        }

        $runner_platform = isset($rs['runner_platform']) ? trim($rs['runner_platform']) : '';
        $runner_status = $runner_platform ? 'queued' : '';
        $dockstatus = $runner_platform ? '98' : order_dockstatus($rs['docking']);
        $rs_name = daddslashes($rs['name']);
        $rs_noun = daddslashes($rs['noun']);
        $runner_platform = daddslashes($runner_platform);
        $last_oid = 0;
        for ($i = 0; $i < count($c); $i++) {
          $d_i = isset($d[$i]) ? $d[$i] : '';
          $is = $DB->query("insert into taixue_wangke_order (uid,cid,hid,ptname,school,user,pass,kcid,kcname,fees,noun,miaoshua,addtime,ip,dockstatus,runner_platform,runner_status) values ('{$uid}','" . (int)$rs['cid'] . "','" . (int)$rs['docking'] . "','{$rs_name}','{$school}','$user','$pass','$d_i','$c[$i]','{$danjia}','{$rs_noun}','$miaoshua','$date','$clientip','$dockstatus','$runner_platform','$runner_status') "); //将对应课程写入数据库
          if ($is) {
            $last_oid = (int)$DB->count("select last_insert_id()");

            wlog($uid, "api->下单", "UID {$uid} | 添加任务：{$school} {$user} {$pass} {$c[$i]} 扣除：{$danjia}！", -$danjia);
          } else {
            // 这一门和后面还没插入的课程退款
            $DB->query("update taixue_wangke_user set money=money+" . round($danjia * (count($c) - $i), 3) . " where uid=$uid limit 1 ");
            jsonReturn(-1,"下单失败");
          }
        }
        $DB->query("update taixue_wangke_user set xd=xd+1 where uid=$uid");
        $result = array("code" => 1, 'msg' => '提交成功', "status" => 0, "message" => "提交成功", "id" => $last_oid, "yid" => $last_oid, "oid" => $last_oid);
        exit(json_encode($result));
      }
      break;
    case 'getadd': //查询判断下单
    
      $platform = api_post_str('platform');
      $school = api_post_str('school');
      $user = api_post_str('user');
      $pass = api_post_str('pass');
      $kcname = api_post_str('kcname');
      $kcname_raw = (isset($_POST['kcname']) && is_string($_POST['kcname'])) ? $_POST['kcname'] : '';
      $miaoshua = 0;
      $clientip = real_ip();
      
      if ($platform == '' || $user == '' || $pass == '' || $kcname == '') {
        exit('{"code":0,"msg":"所有项目不能为空"}');
      }
      if ($school === '') {
        $school = '自动识别';
      }
      $DB->query("update taixue_wangke_user set xd=xd+1 where uid=$uid ");
      $rs = $DB->get_row("select * from taixue_wangke_class where cid='$platform' limit 1 ");
      if (empty($rs) || $rs['status'] == 0) {
        exit('{"code":-2,"msg":"商品已下架，禁止下单！"}');
      }

      $danjia = api_unit_price($rs, $row, $uid);
      if ($danjia == 0 || $row['addprice'] < 0.01) {
        exit('{"code":-1,"msg":"大佬，我得罪不起您，我小本生意，有哪里得罪之处，还望多多包涵"}');
      }
      if ($row['money'] < $danjia) {
        exit('{"code":-1,"msg":"余额不足"}');
      }
      $userinfo2 = [$school, $user, $pass];
      $a = getWk($rs, $userinfo2);

      if (is_array($a) && isset($a['code']) && $a['code'] == 1) {
        $ok = 0;
        $courses = (isset($a['data']) && is_array($a['data'])) ? $a['data'] : array();
        for ($i = 0; $i < count($courses); $i++) {
          // 上游返回的课程 id、名称写库前必须转义
          $kcid1 = isset($courses[$i]['id']) ? (string)$courses[$i]['id'] : '';
          $kcname1 = isset($courses[$i]['name']) ? (string)$courses[$i]['name'] : '';
          similar_text($kcname1, $kcname_raw, $percent);
          if ($percent > 90) {
            $kcid1 = daddslashes($kcid1);
            $kcname1 = daddslashes($kcname1);
            $runner_platform = isset($rs['runner_platform']) ? trim($rs['runner_platform']) : '';
            $runner_status = $runner_platform ? 'queued' : '';
            $dockstatus = $runner_platform ? '98' : order_dockstatus($rs['docking']);
            // 先原子扣款，再插入订单，插入失败退回
            if (!money_deduct($uid, $danjia)) {
              exit('{"code":-1,"msg":"余额不足"}');
            }
            $is = $DB->query("insert into taixue_wangke_order (uid,cid,hid,ptname,school,user,pass,kcid,kcname,fees,noun,miaoshua,addtime,ip,dockstatus,runner_platform,runner_status) values ('{$uid}','" . (int)$rs['cid'] . "','" . (int)$rs['docking'] . "','" . daddslashes($rs['name']) . "','{$school}','$user','$pass','$kcid1','$kcname1','{$danjia}','" . daddslashes($rs['noun']) . "','$miaoshua','$date','$clientip','$dockstatus','" . daddslashes($runner_platform) . "','$runner_status') "); //将对应课程写入数据库
            if (!$is) {
              $DB->query("update taixue_wangke_user set money=money+{$danjia} where uid=$uid limit 1 ");
              exit('{"code":-1,"msg":"下单失败，请稍后重试"}');
            }
            wlog($uid, "API添加任务", "{$user} {$pass} {$kcname} 扣除{$danjia}元！", -$danjia);
            $ok = 1;
            break;
          }
        }
        if ($ok == 1) {
          exit('{"code":0,"msg":"提交成功","status":0,"message":"提交成功","id":"订单号登录后台自行查看，老子懒得写了"}');
        } else {
          exit('{"code":-1,"msg":"请完整输入课程名字","status":-1,"message":"请完整输入课程名字"}');
        }
      } else {
        $msg = (is_array($a) && isset($a['msg'])) ? $a['msg'] : '查课失败';
        $result = array("code" => -1, 'msg' => $msg);
        exit(json_encode($result));
      }
      break;
    case 'chadan':

      $username = trim(strip_tags(api_post_str('username')));
      $yid = trim(strip_tags(api_post_str('yid')));
      $id = trim(strip_tags(api_post_str('id')));
      $query_oid = $yid !== '' ? $yid : $id;

      if (empty($username) && empty($query_oid)) {
        jsonReturn(-1,"参数不完整");
      }
      $DB->query("update taixue_wangke_user set jd=jd+1 where uid=$uid ");

      if ($query_oid !== '') {
        $a = $DB->query("select * from taixue_wangke_order where oid='$query_oid' and uid=$uid order by oid desc ");
      } else {
        $a = $DB->query("select * from taixue_wangke_order where user='$username' and uid=$uid order by oid desc ");
      }
      $data = [];
      if ($a) {
        while ($row = $DB->fetch($a)) {
          $data[] = array(
            'id' => $row['oid'],
            'oid' => $row['oid'],
            'yid' => $row['oid'],
            'cid' => $row['cid'],
            'ptname' => $row['ptname'],
            'school' => $row['school'],
            'name' => $row['name'],
            'user' => $row['user'],
            'kcname' => $row['kcname'],
            'addtime' => $row['addtime'],
            'courseStartTime' => $row['courseStartTime'],
            'courseEndTime' => $row['courseEndTime'],
            'examStartTime' => $row['examStartTime'],
            'examEndTime' => $row['examEndTime'],
            'status' => $row['status'],
            'process' => $row['process'],
            'remarks' => $row['remarks']
          );
        }
        $data = array('code' => 1, 'data' => $data);
        exit(json_encode($data));
      } else {
        $data = array('code' => -1, 'msg' => "未查到该账号的下单信息","data"=>[]);
        exit(json_encode($data));
      }
      break;
    case 'chadan2':
      $username = trim(strip_tags(api_post_str('username')));
      
      if (empty($username)) {
        jsonReturn(-1,"参数不完整");
      }
      // 查询范围：带 uid/key 的请求只查自己的订单；前台查单页（不带 uid/key）按 t 指定的代理，t 为空时按默认代理
      if ($authed) {
        $scope = $uid;
        $DB->query("update taixue_wangke_user set jd=jd+1 where uid=$uid ");
      } else {
        $t = (isset($_POST['t']) && is_scalar($_POST['t'])) ? (int)$_POST['t'] : 0;
        $scope = $t > 0 ? $t : (int)$conf["chadan_default"];
      }
      if ($scope > 0) {
        $sql = "and uid = '{$scope}'";
      } else {
        $sql = '';
      }

      $a = $DB->query("select * from taixue_wangke_order where user='$username' {$sql}  order by oid desc ");
      $list = array();
      if ($a) {
        while ($orow = $DB->fetch($a)) {
          $list[] = array(
            'id' => $orow['oid'],
            'ptname' => $orow['ptname'],
            'school' => $orow['school'],
            'user' => $orow['user'],
            'kcname' => $orow['kcname'],
            'status' => $orow['status'],
            'process' => $orow['process'],
            'remarks' => $orow['remarks'],
            'addtime' => $orow['addtime'],
            'bsnum' => $orow['bsnum'],
          );
        }
        $data = array('code' => 1, 'data' => empty($list) ? null : $list);
        
        exit(json_encode($data));
      } else {
        $data = array('code' => -1, 'msg' => "未查到该账号的下单信息","data"=>[]);
        exit(json_encode($data));
      }
      break;
    case 'budan':
        
      $oid = (isset($_POST['id']) && is_scalar($_POST['id'])) ? (int)$_POST['id'] : 0;

      if ($oid <= 0) {
        jsonReturn(-1,"参数不完整");
      }

      // 只能补刷自己的订单，已退款/已取消的订单不能补刷
      if ($authed) {
        $b = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' and uid=$uid limit 1 ");
      } else {
        // 前台查单页的补刷：站点开启了查单补刷，并且提交的下单账号与订单一致
        $buser = api_post_str('user');
        if ($conf['chadan_bs'] != 1 || $buser === '') {
          jsonReturn(-1,"参数不完整");
        }
        $b = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' and user='{$buser}' limit 1 ");
        $uid = empty($b) ? 0 : (int)$b['uid'];
      }
      if (empty($b)) {
        jsonReturn(-1,"订单不存在");
      }
      if ($b['status'] == '已退款' || $b['status'] == '已取消' || (string)$b['dockstatus'] === '4') {
        jsonReturn(-1,"订单已退款或已取消，无法补刷！");
      }
      if ($b['bsnum'] >= $conf["api_bs"] && !empty($conf["api_bs"]) ) {
          jsonReturn(-1,"该订单补刷已超过".$conf["api_bs"]."次不支持再次补刷！");
      }
      $DB->query("update taixue_wangke_user set bs=bs+1 where uid=$uid ");

      $c = budanWk($oid);
      if (!is_array($c)) {
        $c = ['code' => -1, 'msg' => '补刷失败'];
      }
      $cmsg = isset($c['msg']) ? $c['msg'] : '';
      if (isset($c['code']) && $c['code'] == 1) {
        $guard = " and uid=$uid and dockstatus<>'4' and status not in ('已退款','已取消')";
        if ($b['hid'] == '10') {
          $DB->query("update taixue_wangke_order set status='待处理',`process`='',`remarks`='',`bsnum`=bsnum+1 where oid='{$oid}'{$guard} ");
          jsonReturn(1, "成功加入补刷线程，排队补刷中");
        }
        if ($b['hid'] == '11' || $b['hid'] == '12') {
          $DB->query("update taixue_wangke_order set dockstatus='0',status='待重刷',`process`='',`remarks`='',`bsnum`=bsnum+1 where oid='{$oid}'{$guard} ");
          jsonReturn(1, "补刷成功，等待重新上号！");
        }
        $DB->query("update taixue_wangke_order set status='补刷中',`bsnum`=bsnum+1 where oid='{$oid}'{$guard} ");
        jsonReturn(1, $cmsg);
      } else {
        jsonReturn(-12, $cmsg !== '' ? $cmsg : '补刷失败');
      }

      break;
    case 'getclass':
        
      $result = $DB->query("select * from taixue_wangke_class where status=1 ");
      $data = [];
      while ($crow = $DB->fetch($result)) {
        $data[] = array(
          'cid' => $crow['cid'],
          'name' => $crow['name'],
          'price' => $crow['price'],
          'status' => $crow['status'],
          'sort' => $crow['sort'],
          'content' => $crow['content'],
          'fenlei' => $crow['fenlei'],
        );
      }
      $data = array('code' => 1, 'data' => $data,"count"=>count($data));
      exit(json_encode($data));
      break;
  }
}
