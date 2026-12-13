<?php
include ('confing/common.php');
include ('ayconfig.php');
$host = $_SERVER['HTTP_HOST'];
$php_Self = substr($_SERVER['PHP_SELF'], strripos($_SERVER['PHP_SELF'], "/") + 1);
if ($php_Self != "gd.php") {
    $msg = '%E6%96%87%E4%BB%B6%E9%94%99%E8%AF%AF';
    $msg = urldecode($msg);
    exit(json_encode(['code' => - 1, 'msg' => $msg]));
}

// 检测是否为管理员，若不是，输出403
function is_admin()
{
    global $userrow;
    if (empty($userrow["uid"]) || (string)$userrow["uid"] !== '1') {
        http_response_code(403);
        header("Content-Type: text/plain; charset=utf-8");
        exit("403 Forbidden - Permission Denied1");
    }
}

// 工单内容存放格式：每条消息 `正文ô发送人uid∫毫秒时间戳^`，整段拼在 content 里
// 单条消息、整个对话的长度上限（content 列是 VARCHAR(6666)）
define('GD_MSG_MAX', 2000);
define('GD_CONTENT_MAX', 6000);

function gd_out($code, $msg, $extra = array())
{
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(array_merge(array('code' => $code, 'msg' => $msg), $extra), JSON_UNESCAPED_UNICODE));
}

// 请求里的文本：只取字符串，去掉标签和内容格式用的分隔符，原样返回（入库时再转义）
function gd_text($v)
{
    if (!is_string($v)) {
        return '';
    }
    return trim(strip_tags(str_replace(array('ô', '∫', '^'), '', $v)));
}

function gd_len($s)
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function gd_cut($s, $n)
{
    return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
}

// 毫秒时间戳（以服务器时间为准，不信任客户端传来的）
function gd_now()
{
    return sprintf('%.0f', microtime(true) * 1000);
}

function gd_exec($sql)
{
    global $DB;
    try {
        return (bool)$DB->query($sql);
    } catch (Throwable $e) {
        return false;
    }
}

// 按 gid 取工单，gid 无效或工单不存在则报错退出
function gd_load($gid)
{
    global $DB;
    $gid = is_scalar($gid) ? (int)$gid : 0;
    if ($gid <= 0) {
        gd_out(-1, '工单ID无效');
    }
    $b = $DB->get_row("select * from taixue_wangke_gongdan where gid='{$gid}' limit 1");
    if (empty($b)) {
        gd_out(-1, '工单不存在');
    }
    return $b;
}

// 只有工单所属用户和管理员能操作该工单
function gd_check_owner($b)
{
    global $userrow;
    if ((string)$userrow['uid'] !== '1' && (string)$userrow['uid'] !== (string)$b['uid']) {
        gd_out(-1, '该工单不是你的！无法操作！');
    }
}

switch ($act) {
    case 'addgd':
        $title = gd_text(isset($_POST['title']) ? $_POST['title'] : '');
        $region = gd_text(isset($_POST['region']) ? $_POST['region'] : '');
        $content = gd_text(isset($_POST['content']) ? $_POST['content'] : '');
        // 提交人只能是当前登录用户，时间以服务器为准
        $uid = (int)$userrow['uid'];
        $addtime = gd_now();

        if ($title == "" || $region == "" || $content == "") {
            gd_out(-1, '务必保证每项不能为空');
        }
        $title = gd_cut($title, 100);
        $region = gd_cut($region, 50);
        $content = gd_cut($content, GD_MSG_MAX);
        $new_content = $content . 'ô' . $uid . '∫' . $addtime . '^';

        $title_sql = $DB->escape($title);
        $region_sql = $DB->escape($region);
        $content_sql = $DB->escape($new_content);
        if (!gd_exec("insert into taixue_wangke_gongdan (title,region,content,uid,state,addtime) values ('$title_sql','$region_sql','$content_sql','{$uid}','待回复','$addtime')")) {
            gd_out(-1, '提交失败，请稍后重试！');
        }
        gd_out(1, '提交成功！');
    break;
    case 'gdlist':
        if ((string)$userrow['uid'] !== '1') {
            $sql1 = "where uid='" . (int)$userrow['uid'] . "'";
        } else {
            $sql1 = "where 1=1";
        }
        $data = [];
        $a = $DB->query("select * from taixue_wangke_gongdan {$sql1} order by gid desc");
        while ($row = $DB->fetch($a)) {
            $data[] = $row;
        }
        exit(json_encode(array('code' => 1, 'data' => $data)));
    break;
    case 'shan':
        is_admin();
        $b = gd_load(isset($_POST['gid']) ? $_POST['gid'] : 0);
        if (!gd_exec("delete from taixue_wangke_gongdan where gid='" . (int)$b['gid'] . "'") || $DB->affected() < 1) {
            gd_out(-1, '删除失败！');
        }
        gd_out(1, '删除成功！');
    break;
    case 'gbgd':
        $b = gd_load(isset($_POST['gid']) ? $_POST['gid'] : 0);
        gd_check_owner($b);
        if (!gd_exec("update taixue_wangke_gongdan set `state`='已关闭' where gid='" . (int)$b['gid'] . "'")) {
            gd_out(-1, '操作失败！');
        }
        gd_out(1, '操作成功！');
    break;
    case 'wjgd':
        $b = gd_load(isset($_POST['gid']) ? $_POST['gid'] : 0);
        gd_check_owner($b);
        if (!gd_exec("update taixue_wangke_gongdan set `state`='已完结' where gid='" . (int)$b['gid'] . "'")) {
            gd_out(-1, '操作失败！');
        }
        gd_out(1, '操作成功！');
    break;
    case 'bclgd':
        is_admin();
        $b = gd_load(isset($_POST['gid']) ? $_POST['gid'] : 0);
        if (!gd_exec("update taixue_wangke_gongdan set `state`='已忽略' where gid='" . (int)$b['gid'] . "'")) {
            gd_out(-1, '操作失败！');
        }
        gd_out(1, '操作成功！');
    break;
    case 'answer':
        $answer = gd_cut(gd_text(isset($_POST['answer']) ? $_POST['answer'] : ''), GD_MSG_MAX);
        if ($answer === '') {
            gd_out(-1, '请输入消息');
        }
        // gid 为空或工单不存在都会在这里报错；回复人只取当前登录用户，不信任客户端的 uid
        $b = gd_load(isset($_POST['gid']) ? $_POST['gid'] : 0);
        gd_check_owner($b);
        $uid = (int)$userrow['uid'];
        $state = $uid === 1 ? '已回复' : '待回复';
        $segment = $answer . 'ô' . $uid . '∫' . gd_now() . '^';

        // 在数据库里直接追加，避免并发回复互相覆盖；已完结/已忽略的工单和超长对话不再追加
        $segment_sql = $DB->escape($segment);
        $seglen = gd_len($segment);
        $ok = gd_exec("update taixue_wangke_gongdan set `content`=CONCAT(IFNULL(`content`,''),'$segment_sql'),`state`='$state' where gid='" . (int)$b['gid'] . "' and `state` not in ('已完结','已忽略') and CHAR_LENGTH(IFNULL(`content`,''))+{$seglen}<=" . GD_CONTENT_MAX);
        if (!$ok || $DB->affected() < 1) {
            gd_out(-1, '回复失败：工单已完结或已忽略，或对话内容过长');
        }
        gd_out(1, '回复成功！');
    break;
    case 'bohui':
        is_admin();
        $b = gd_load(isset($_POST['gid']) ? $_POST['gid'] : 0);
        $answer = gd_cut(gd_text(isset($_POST['answer']) ? $_POST['answer'] : ''), GD_MSG_MAX);
        // 驳回理由作为官方消息追加进对话（工单表没有单独的回复列）
        $append = '';
        if ($answer !== '') {
            $append = $answer . 'ô1∫' . gd_now() . '^';
        }
        $append_sql = $DB->escape($append);
        $seglen = gd_len($append);
        $ok = gd_exec("update taixue_wangke_gongdan set `content`=CONCAT(IFNULL(`content`,''),'$append_sql'),`state`='已驳回' where gid='" . (int)$b['gid'] . "' and CHAR_LENGTH(IFNULL(`content`,''))+{$seglen}<=" . GD_CONTENT_MAX);
        if (!$ok || $DB->affected() < 1) {
            gd_out(-1, '驳回失败：对话内容过长或工单状态未变化');
        }
        gd_out(1, '已驳回！');
    break;
    case 'toanswer':
        $toanswer = gd_cut(gd_text(isset($_POST['toanswer']) ? $_POST['toanswer'] : ''), GD_MSG_MAX);
        if ($toanswer === '') {
            gd_out(-1, '请输入内容');
        }
        $b = gd_load(isset($_POST['gid']) ? $_POST['gid'] : 0);
        gd_check_owner($b);
        // 编辑：用一条新消息替换整个对话，发送人为当前用户
        $uid = (int)$userrow['uid'];
        $new_content = $toanswer . 'ô' . $uid . '∫' . gd_now() . '^';
        $new_sql = $DB->escape($new_content);
        $ok = gd_exec("update taixue_wangke_gongdan set `content`='$new_sql',`state`='待回复' where gid='" . (int)$b['gid'] . "' and `state` not in ('已完结','已忽略')");
        if (!$ok || $DB->affected() < 1) {
            gd_out(-1, '修改失败：工单已完结或已忽略');
        }
        gd_out(1, '成功回复！');
    break;
    default:
        gd_out(-1, '未知操作');
    break;
}
?>
