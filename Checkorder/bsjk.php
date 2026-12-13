<?php
// 补刷（出错一律返回 code!=1 的数组，不直接输出/退出，由调用方处理）
// 返回：code=1 成功；code=404 网络请求失败；code=-1 其他失败；disabled=true 表示货源已停用
function budanWk($oid)
{
    global $DB;
    $oid = (int) $oid;
    $b = $DB->get_row("select * from taixue_wangke_order where oid='{$oid}' limit 1 ");
    if (empty($b)) {
        return ["code" => -1, "msg" => "订单不存在"];
    }
    $hid = $b["hid"];
    $yid = $b["yid"];
    $user = $b["user"];
    $a = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$hid}' limit 1 ");
    if (empty($a)) {
        return ["code" => -1, "msg" => "补刷货源不存在，请检查货源配置"];
    }
    if (jk_disabled($a)) {
        return ["code" => -1, "msg" => "上游货源已停用", "disabled" => true];
    }
    $type = $a["pt"];
    $cookie = $a["cookie"];
    $token = $a["token"];
    $ip = $a["ip"];
    $cid = $b["cid"];
    $school = $b["school"];
    $user = $b["user"];
    $pass = $b["pass"];
    $kcid = $b["kcid"];
    $kcname = $b["kcname"];
    $noun = $b["noun"];
    $miaoshua = $b["miaoshua"];

    $bsjk = $a["bsjk"];
    if ($bsjk) {
        $miaoshua = $b["miaoshua"];
        $bscs = $a["bscs"];

        $data = [];
        try {
            eval ("\$data = [$bscs];");
        } catch (Throwable $e) {
            // 参数写法有误（ParseError 等）：交给调用方当作失败处理
            return ["code" => -1, "msg" => "补刷参数配置有误，请联系管理员", "detail" => $e->getMessage()];
        }
        $token = $a["token"];
        $cookie = $a['cookie'];
        $header = jk_headers($a);

        $ace_rl = $a["url"];
        $ace_url = jk_fill_url(jk_url($ace_rl, $bsjk), get_defined_vars());

        $POSTYPE = $a["bs_post"];

        $result = get_url($ace_url, $POSTYPE == '1' ? $data : false, $cookie, $header);

        if (empty($result)) {
            return ["code" => 404, "msg" => "404 网络请求失败"];
        }

        $result = is_array($result) ? $result : json_decode($result, true);
        if (!is_array($result)) {
            return ["code" => -1, "msg" => "上游返回格式异常"];
        }
        $data = [
            "code" => 1,
            "msg" => "补刷成功",
            "id" => "",
        ];

        if( isset($result["code"]) && $result["code"] == $a["bs_okcode"] ){
            $data["msg"] = jk_msg($result) !== '' ? jk_msg($result) : "补刷成功";
        }else{
            $data["code"] = -1;
            $data["msg"] = jk_msg($result) !== '' ? jk_msg($result) : "补刷失败";
        }

        return $data;

    } else {
        $data = ["code" => -1, "msg" => "接口异常，请联系管理员"];
        return $data;
    }

}
