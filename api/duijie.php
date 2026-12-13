<?php
header('Content-Type: text/html; charset=UTF-8');
$root = $_SERVER['DOCUMENT_ROOT'];
include ($root . '/confing/common.php');

// 安全权限控制
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($userrow) ) {
    exit("你想干啥？");
}

$date = (new DateTime('now', new DateTimeZone('Asia/Shanghai')))->format("Y-m-d H:i:s--u");

// 取一个 POST 字符串参数（去标签、转义），不存在返回空串
function duijie_post($key)
{
    if (!isset($_POST[$key]) || is_array($_POST[$key])) {
        return '';
    }
    return trim(strip_tags(daddslashes($_POST[$key])));
}

// 按点号路径取上游字段（如 data.data）；只写一层时等同于 $src[$path]，与旧行为一致
function duijie_pick($src, $path)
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

// 上游提示文案：兼容 msg / message 两种写法
function duijie_msg($result)
{
    if (!is_array($result)) {
        return '';
    }
    foreach (['msg', 'message'] as $key) {
        if (isset($result[$key]) && is_scalar($result[$key])) {
            $text = trim((string) $result[$key]);
            if ($text !== '') {
                return $text;
            }
        }
    }
    return '';
}

function is_admin()
{
    global $userrow;
    if (empty($userrow["uid"]) || (string) $userrow["uid"] != '1') {
        http_response_code(403);
        header("Content-Type: text/plain; charset=utf-8");
        exit("403 Forbidden - Permission Denied");
    }
}

$act = isset($_GET['act']) ? daddslashes($_GET['act']) : null;

is_admin();
switch ($act) {
    case 'huoyuanGet':
        $huoyuanDataReturn = $DB->query("select * from taixue_wangke_huoyuan order by hid ");
        
        if(empty($huoyuanDataReturn)){
            jsonReturn(-1,"获取货源列表失败");
        }
        
        $count = $DB->count("select count(*) from taixue_wangke_huoyuan ");
        
        $huoyuan_data = [];// 分类数据
        while ($row = $DB->fetch($huoyuanDataReturn)) {
            $huoyuan_data[]=$row;
        }
        $data = [];
        foreach ($huoyuan_data as $key => $value) {
            $data[$key] = [
                "hid" => $value["hid"],
                "name" => $value["name"],
                "url" => $value["url"],
                "status" => $value["status"],
                "status2" => $value["status"],
                "uid" => $value["uid"],
                "token" => $value["token"],
                // 商品对接表单根据它决定默认的接口路径/数据字段（原生与 29兼容不一样）
                "ckjk" => isset($value["ckjk"]) ? $value["ckjk"] : '',
            ];
        }
        exit(json_encode(["code"=>1,"data"=>$data,"count"=>(float)$count]));
        break;
    case 'apiClassGet':
        $hid = duijie_post('hid');
        // 注意：不能用 empty() 判空，"0" 也是合法值（原生接口成功码就是 0）
        $postType = duijie_post('postType') === '1' ? 1 : 0;
        $path = duijie_post('path');
        $dataT = duijie_post('dataT') !== '' ? duijie_post('dataT') : "data";
        $yesCode = duijie_post('yesCode') !== '' ? duijie_post('yesCode') : "1";
        
        if(empty($hid)){
            jsonReturn(-1,'参数不足');
        }
        $huoyuanResult = $DB->get_row("select * from taixue_wangke_huoyuan where hid='{$hid}' limit 1");
        if(empty($huoyuanResult)){
            jsonReturn(-1,'货源不存在');
        }
        
        if(empty($huoyuanResult["url"])){
            jsonReturn(-1,'该接口未配置URL');
        }
        
        $token = $huoyuanResult["token"];
        $cookie = $huoyuanResult['cookie'];
        $header = [
          'Content-type:application/x-www-form-urlencoded',
          "token: " . $token,
          "cookie:" . $cookie,
          "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/101.0.4951.54 Safari/537.36 Edg/101.0.1210.39"
        ];
        
        $ace_rl = $huoyuanResult["url"];// 接口url
        $ace_url = jk_url($ace_rl, $path);
        
        $data = [
            "uid"=> $huoyuanResult["user"],
            "key"=> $huoyuanResult["pass"],
            "token"=> $huoyuanResult["token"],
        ];
        
        $apiClassGetResult = get_url($ace_url,$postType?$data:false,$cookie,$header,120);
        
        $apiClassGetResult = json_decode($apiClassGetResult, true);// 结果
        
        if(!is_array($apiClassGetResult) || !isset($apiClassGetResult["code"]) || $apiClassGetResult["code"] != $yesCode){
            jsonReturn(-1,duijie_msg($apiClassGetResult) !== '' ? duijie_msg($apiClassGetResult) : "异常");
        }
        
        // 数据字段支持点号路径（原生接口的商品列表在 data.data）
        $classRows = duijie_pick($apiClassGetResult, $dataT);
        if(!is_array($classRows)){
            jsonReturn(-1,"接口异常");
        }
        if(!count($classRows)){
            jsonReturn(-1,'该接口无商品可对接！');
        }
        
        $data = $classRows;
        
        // 一次查出本货源已对接的本地商品，按上游 cid(noun) 分组；
        // 原来每个上游商品查一次库（上万次查询），且不限货源，别的货源同 cid 的商品也会被误判为已对接
        $dockedMap = [];
        $dockedResult = $DB->query("select cid,noun from taixue_wangke_class where docking='{$hid}'");
        if ($dockedResult) {
            while ($row = $DB->fetch($dockedResult)) {
                $dockedMap[(string)$row['noun']][] = $row['cid'];
            }
        }
        
        foreach ($data as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            $valueCid = isset($value['cid']) && is_scalar($value['cid']) ? (string)$value['cid'] : '';
            $docked = ($valueCid !== '' && isset($dockedMap[$valueCid])) ? $dockedMap[$valueCid] : [];
            $data[$key]["status2"] = $docked ? "已对接 | ".count($docked)." 个" : "未对接";
            $data[$key]["status2_cid"] = $docked;
        }
        
        exit(json_encode(["code"=>1,"data"=> $data,"count"=>count($data)]));
        break;
    case 'fenleiGet':
        $fenleiDataReturn = $DB->query("select * from taixue_wangke_fenlei order by id ");
        $count = $DB->count("select count(*) from taixue_wangke_fenlei ");
        
        $fenlei_data = [];// 分类数据
        while ($row = $DB->fetch($fenleiDataReturn)) {
            $fenlei_data[]=$row;
        }
        exit(json_encode(["code"=>1,"data"=>$fenlei_data,"count"=>$count]));
        break;
    case 'save':
        $list = isset($_POST['list']) && is_string($_POST['list']) ? json_decode($_POST['list'],true) : null;
        if (!is_array($list)) {
            $list = [];
        }
        $hid = duijie_post('hid');
        $fenlei = duijie_post('fenlei');
        $add = empty(duijie_post('add'))?100:(float)duijie_post('add');
        $yunsuan = duijie_post('yunsuan') == '*'?'*':'+';
        
        // 获取数量
        $listCount = count($list);
        if(empty($hid)){
            jsonReturn(-1,"未指定货源");
        }
        if(empty($fenlei)){
            jsonReturn(-1,"未指定分类");
        }
        if(empty($listCount)){
            jsonReturn(-1,"参数不足或未选择需要对接的商品");
        }
        
        $max_sort_row = $DB->get_row("select cid,sort from taixue_wangke_class order by sort desc ");
        $max_sort = $max_sort_row ? (int)$max_sort_row["sort"] : 0;
        $errorNum = 0;
        $index = 0;
        // 上万条逐条自动提交每条都要刷一次盘，放进一个事务里一次提交
        $DB->query("BEGIN");
        foreach ($list as $value) {
            $index++;
            if (!is_array($value)) {
                $errorNum = $errorNum + 1;
                continue;
            }
            // 上游返回的字段写库前统一转义/转型
            $v_name = $DB->escape(isset($value['name']) && is_scalar($value['name']) ? (string)$value['name'] : '');
            $v_cid = $DB->escape(isset($value['cid']) && is_scalar($value['cid']) ? (string)$value['cid'] : '');
            $v_content = $DB->escape(isset($value['content']) && is_scalar($value['content']) ? (string)$value['content'] : '');
            $price = round((isset($value['price']) && is_numeric($value['price']) ? (float)$value['price'] : 0) * ($add/100),3);
            $now_sort = $max_sort + $index;
            $result = $DB->query("insert into taixue_wangke_class (sort,name,getnoun,noun,price,queryplat,docking,content,addtime,status,fenlei,yunsuan) values ('{$now_sort}','{$v_name}','{$v_cid}','{$v_cid}','{$price}','{$hid}','{$hid}','{$v_content}','{$date}','1','{$fenlei}','{$yunsuan}')");
            if(empty($result)){
                $errorNum = $errorNum + 1;
            }
        }
        $DB->query("COMMIT");
        
        exit(json_encode(["code"=>1,"okNum"=>$listCount - $errorNum,"errorNum"=> $errorNum]));
        
        break;
    default:
        // code...
        exit("你想干啥？");
        break;
}

?>