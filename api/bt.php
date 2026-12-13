<?php
header('Content-Type: text/html; charset=UTF-8');
$root = $_SERVER['DOCUMENT_ROOT'];
include ($root . '/confing/common.php');


function is_admin()
{
    global $userrow;
    if (empty($userrow["uid"]) || (string) $userrow["uid"] !== '1') {
        http_response_code(403);
        header("Content-Type: text/plain; charset=utf-8");
        exit("403 Forbidden - Permission Denied");
    }
}
is_admin();
class bt_api {
	private $BT_KEY;  //接口密钥
  	private $BT_PANEL;	   //面板地址
  	//如果希望多台面板，可以在实例化对象时，将面板地址与密钥传入
	public function __construct($bt_key, $bt_panel){
		 // 面板地址末尾的 / 去掉，避免拼出 //config 这样的路径
		 $this->BT_PANEL = rtrim(trim((string)$bt_panel), '/');
		 $this->BT_KEY = $bt_key;
	}
	
	
	public function get_token(){
		//拼接URL地址
		$url = $this->BT_PANEL.'/config?action=get_token';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
		
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
	
	// 获取定时任务列表
	public function GetCrontab(){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=GetCrontab';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
		$p_data['search'] = '';
		$p_data['type_id'] = '';
		$p_data['order_param'] = '';
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
	// 添加定时任务
	public function AddCrontab($data){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=AddCrontab';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
        $p_data["name"] = bt_val($data, "name");
        $p_data["type"] = bt_val($data, "type");
        $p_data["week"] = empty($data["week"])?1:bt_val($data, "week");
        $p_data["hour"] = intval(bt_val($data, "hour", 0));
        $p_data["minute"] = intval(bt_val($data, "minute", 0));
        $p_data["where1"] = bt_val($data, "where1");
        $p_data["timeSet"] = 1;
        $p_data["timeType"] = empty($data["timeType"])?"sday":bt_val($data, "timeType");
        $p_data["sType"] = bt_val($data, "sType");
        $p_data["sBody"] = bt_val($data, "sBody");
        $p_data["sName"] = bt_val($data, "sName");
        $p_data["backupTo"] = bt_val($data, "backupTo");
        $p_data["save"] = bt_val($data, "save");
        $p_data["urladdress"] = bt_val($data, "urladdress");
        $p_data["save_local"] = bt_val($data, "save_local");
        $p_data["notice"] = bt_val($data, "notice");
        $p_data["notice_channel"] = bt_val($data, "notice_channel");
        $p_data["datab_name"] = bt_val($data, "datab_name");
        $p_data["tables_name"] = bt_val($data, "tables_name");
        $p_data["keyword"] = bt_val($data, "keyword");
        $p_data["flock"] = 1;
        $p_data["user_agent"] = bt_val($data, "user_agent");
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
	// 按 ID 取面板里现有的定时任务（取不到返回 null）
	public function FindCrontab($id){
		$list = $this->GetCrontab();
		if (!is_array($list)) {
			return null;
		}
		foreach ($list as $item) {
			if (is_array($item) && isset($item['id']) && (string)$item['id'] === (string)$id) {
				return $item;
			}
		}
		return null;
	}
	// 修改定时任务
	public function modify_crond($data){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=modify_crond';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名

        // 表单没提交的项沿用面板里现有的值，避免每次修改都把它们清掉
        $old = $this->FindCrontab(bt_val($data, "id"));
        $keep = function ($key, $default) use ($data, $old) {
            if (isset($data[$key]) && $data[$key] !== '') {
                return $data[$key];
            }
            if (is_array($old) && isset($old[$key]) && $old[$key] !== null) {
                return $old[$key];
            }
            return $default;
        };

        $p_data["id"] = bt_val($data, "id");
        $p_data["name"] = bt_val($data, "name");
        $p_data["type"] = bt_val($data, "type");
        $p_data["hour"] = intval(bt_val($data, "hour", 0));
        $p_data["minute"] = intval(bt_val($data, "minute", 0));
        $p_data["where1"] = empty($data["where1"])?30:intval($data["where1"]);
        $p_data["week"] = empty($data["week"])?1:intval($data["week"]);
        $p_data["timeType"] = empty($data["timeType"])?1:intval($data["timeType"]);
        $p_data["timeSet"] =1;
        $p_data["sType"] = bt_val($data, "sType") ? $data["sType"] : "toUrl";
        $p_data["sBody"] = $keep("sBody", '');
        $p_data["sName"] = $keep("sName", '');
        $p_data["backupTo"] = $keep("backupTo", '');
        $p_data["save"] = $keep("save", '');
        $p_data["urladdress"] = bt_val($data, "urladdress");
        $p_data["save_local"] = intval($keep("save_local", 0));
        $p_data["notice"] = intval($keep("notice", 0));
        $p_data["notice_channel"] = $keep("notice_channel", '');
        $p_data["datab_name"] = bt_val($data, "datab_name");
        $p_data["tables_name"] = bt_val($data, "tables_name");
        $p_data["keyword"] = bt_val($data, "keyword");
        $p_data["flock"] = 1;
        $p_data["user_agent"] = bt_val($data, "user_agent");
        

        // foreach ($p_data as $key => $value){
        //     if($value===null){
        //         $p_data[$key] = '';
        //     }
        // }
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
	
    // 修改定时任务状态
	public function set_cron_status($data){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=set_cron_status';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
		$p_data['id'] = $data['id'];
		// 面板按任务当前状态自行切换启停，if_stop 不参与判断
		$p_data['if_stop'] = 'False';
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
    // 删除定时任务
	public function DelCrontab($data){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=DelCrontab';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
		$p_data['id'] = $data[0];
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
    // 运行定时任务
	public function StartTask($id){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=StartTask';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
		$p_data['id'] = $id;
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
    // 获取定时任务日志
	public function GetLogs($id){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=GetLogs';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
		$p_data['id'] = $id;
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
    // 清空定时任务日志
	public function DelLogs($id){
		//拼接URL地址
		$url = $this->BT_PANEL.'/crontab?action=DelLogs';
		
		//准备POST数据
		$p_data = $this->GetKeyData();		//取签名
		$p_data['id'] = $id;
		
		//请求面板接口
		$result = $this->HttpPostCookie($url,$p_data);
		
		//解析JSON数据
		$data = json_decode($result,true);
      	return $data;
	}
    // 	构造带有签名的关联数组
  	private function GetKeyData(){
  		$now_time = time();
    	$p_data = array(
    	    'api_sk' => $this -> BT_KEY,
			'request_token'	=>	md5($now_time.''.md5($this->BT_KEY)),
			'request_time'	=>	$now_time
		);
    	return $p_data;    
    }
    private function HttpPostCookie($url, $data,$timeout = 60)
    {
        
    	//定义cookie保存位置
        // $cookie_file='./'.md5($this->BT_PANEL).'.cookie';
        // if(!file_exists($cookie_file)){
        //     $fp = fopen($cookie_file,'w+');
        //     fclose($fp);
        // }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $output = curl_exec($ch);
        curl_close($ch);
        return $output;
    }
}
// 取数组里的值，不存在返回默认值
function bt_val($arr, $key, $default = '')
{
    return is_array($arr) && isset($arr[$key]) && !is_array($arr[$key]) ? $arr[$key] : $default;
}
// 面板接口是否返回成功
function bt_ok($result)
{
    return is_array($result) && isset($result["status"]) && $result["status"] === true;
}
// 面板接口返回的提示（请求失败时给默认提示）
function bt_msg($result)
{
    return is_array($result) && isset($result["msg"]) ? $result["msg"] : "宝塔API请求失败，请检查面板地址和Token";
}
// 任务 ID 转整数（兼容 id 或 [id] 两种提交方式）
function bt_id($id)
{
    if (is_array($id)) {
        $id = reset($id);
    }
    return (int)$id;
}

//实例化对象
$bt_key = isset($conf["bt_token"]) ? $conf["bt_token"] : '';
$bt_panel = isset($conf["bt_panel"]) ? $conf["bt_panel"] : '';
$api = new bt_api($bt_key,$bt_panel);
$act = isset($_GET['act']) ? daddslashes($_GET['act']) : null;
switch ($act) {
    
    case "setBT":
        $token = trim((string)bt_val($_POST, "token"));
        // 面板地址末尾的 / 统一去掉
        $panel = rtrim(trim((string)bt_val($_POST, "panel")), '/');
        if(empty($token)){
            jsonReturn(-1,"Token为空");
        }
        if(empty($panel)){
            jsonReturn(-1,"面板地址为空");
        }
        if(!preg_match('#^https?://[^\s/]+#i', $panel)){
            jsonReturn(-1,"面板地址需以 http:// 或 https:// 开头");
        }
        $token = $DB->escape($token);
        $panel = $DB->escape($panel);
        $result1 = $DB->query("update taixue_wangke_config set k='{$token}' where v='bt_token'");
        $result2 = $DB->query("update taixue_wangke_config set `k`='{$panel}' where `v`='bt_panel'");
        if($result2 && $result1){
            exit(json_encode(["code"=>1,"msg"=>"保存成功"]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>"保存失败"]));
        }
        break;
    case 'v':
        $result = $api->get_token();
        
        if(empty($result) || !is_array($result)){
            exit(json_encode(["code"=>-1,"msg"=>"宝塔API接口未开启或面板地址错误","data"=>$result]));
        }
        if(isset($result["status"]) && $result["status"] === false){
            exit(json_encode(["code"=>-2,"msg"=>"密钥校验失败","data"=>$result]));
        }



        exit(json_encode(["code"=>1,"data"=>["token"=>isset($result["token"]) ? $result["token"] : ''] ]));
        break;
        // 获取定时任务列表
    case "GetCrontab":
        $result = $api->GetCrontab();
        if(!is_array($result)){
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        exit(json_encode(["code"=>1,"data"=>$result]));
        break;
    case "AddCrontab":
        if(empty($_POST["urladdress"])){
            exit(json_encode(["code"=>-1,"msg"=>"url不能为空"]));
        }
        $result = $api->AddCrontab($_POST);
        if(bt_ok($result)){
            exit(json_encode(["code"=>1,"data"=>$result]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        break;
    case "modify_crond":
        if(empty($_POST["urladdress"])){
            exit(json_encode(["code"=>-1,"msg"=>"url不能为空"]));
        }
        $result = $api->modify_crond($_POST);
        if(bt_ok($result)){
            exit(json_encode(["code"=>1,"data"=>$result["msg"]]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        break;
    case "set_cron_status":
        $result = $api->set_cron_status([ "id"=>bt_id(bt_val($_POST, "id")) ]);
        if(bt_ok($result)){
            exit(json_encode(["code"=>1,"data"=>$result]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        break;
    case "DelCrontab":
        $result = $api->DelCrontab([ bt_id(isset($_POST["id"]) ? $_POST["id"] : 0) ]);
        if(bt_ok($result)){
            exit(json_encode(["code"=>1,"data"=>$result]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        break;
    case "GetLogs":
        $result = $api->GetLogs(bt_id(bt_val($_POST, "id")));
        if(bt_ok($result)){
            exit(json_encode(["code"=>1,"data"=>$result["msg"]]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        break;
    case "StartTask":
        $result = $api->StartTask(bt_id(bt_val($_POST, "id")));
        if(bt_ok($result)){
            exit(json_encode(["code"=>1,"data"=>$result["msg"]]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        break;
    case "DelLogs":
        $result = $api->DelLogs(bt_id(bt_val($_POST, "id")));
        if(bt_ok($result)){
            exit(json_encode(["code"=>1,"data"=>$result["msg"]]));
        }else{
            exit(json_encode(["code"=>-1,"msg"=>bt_msg($result),"data"=>$result]));
        }
        break;
    default:
        // code...
        break;
}

?>