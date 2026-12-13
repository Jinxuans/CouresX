<?php
include_once ('../../confing/common.php');
include_once ('jscss.php');

// 控制权限
if ($islogin != 1 || $userrow['uid'] != "1") {
  exit("<script language='javascript'>window.location.href='//" . $_SERVER['HTTP_HOST'] . "/index';</script>");
}

?>

<!DOCTYPE html>
<html>

<head>
  <meta charset="utf-8">
  <meta name="renderer" content="webkit">
  <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
  <meta name="viewport"
    content="width=device-width, initial-scale=1.0, minimum-scale=1.0, maximum-scale=1.0, user-scalable=0">
  <link rel="stylesheet" href="/assets/css/buttons.css">
</head>

<style>
    .layui-transfer-header{
        display: flex;
        align-items: center;
    }
    .layui-form-item{
        margin-bottom: 5px;
    }
    .layui-inline{
        margin-bottom: 5px !important;
    }
    .layui-form-label{
        width: max-content;
        text-align: left;
    }
    .layui-form-selected dl{
        /*bottom: auto !important;*/
    }
    
    #saveBox{
        position: fixed;
        bottom: 0;
        left: 0;
        background: #ffffff;
        z-index: 200;
        width: 100%;
    }
    #saveBox .layui-panel{
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 5px 5px;
    }
</style>

<body style="overflow-x: hidden;">
    <div id="djTool" class="layui-padding-2" style="display:none;">
        <!--$(window).width()-->
        <el-row :gutter="10" :style='`margin-bottom:${saveBox_height}px`'>
            
            <el-col :xs="24" :sm="10" style="height: 90vh; overflow-y: auto;overflow-x: auto;">
                <form class="layui-form" action="" lay-filter="huoyuanConfig_form_filter">
                    
                    <fieldset class="layui-elem-field">
                        <legend class="layui-font-green" style="width: auto; font-size: 14px; border-bottom: 0px; margin-bottom: 0px;">
                            <b>接口相关</b>
                        </legend>
                        <div class="layui-field-box">
                    
                            <div class="layui-form-item">
                                <div class="layui-inline" style="width: 100%; display: flex; align-items: center;">
                                    <!--<label class="layui-form-label">Token</label>-->
                                    <div class=" layui-input-wrap" style="flex:auto">
                                        <select lay-append-to="body" name="hid" lay-verify="required" v-model="huoyuanConfig_form.hid" lay-filter="huoyuanConfig_form_huoyuan" lay-search>
                                            <template v-for="(item,index) in huoyuanData.data" :key="index">
                                                <option  :value="item.hid" >【{{item.hid}}】{{item.name}}</option>
                                            </template>
                                        </select>
                                    </div>
                                    <button type="button" class="layui-btn layui-btn-primary" @click="getHuoyuan()" style="margin-left: 5px;">
                                        <i class="layui-icon layui-icon-refresh"></i>
                                    </button>
                                </div>
                            </div>
                            
                            <div class="layui-form-item">
                                <div class="layui-inline" style="width: 100%; display: flex; align-items: center;">
                                    <!--<label class="layui-form-label">Token</label>-->
                                    <div class=" layui-input-wrap" style="flex:auto">
                                        <input :value="huoyuanData.data.find(i=>i.hid == huoyuanConfig_form.hid)?(huoyuanData.data.find(i=>i.hid == huoyuanConfig_form.hid).url?huoyuanData.data.find(i=>i.hid == huoyuanConfig_form.hid).url:'当前接口未配置URL'):'获取中...'" disabled="" class="layui-input">
                                    </div>
                                    <button type="button" class="layui-btn layui-btn-primary layui-bg-blue" @click="getApiClass(huoyuanConfig_form.hid)" style="margin-left: 5px;">
                                        <i class="layui-icon layui-icon-release"></i>获取数据
                                    </button>
                                </div>
                            </div>
                            
                            <el-collapse>
                                <el-collapse-item  name="1">
                                    <template #title>
                                        更多配置
                                        <button type="button" class="layui-btn layui-btn-xs layui-btn-primary" @click.stop="Object.keys(huoyuanConfig_form_defalut).map(i=>{huoyuanConfig_form[i] = huoyuanConfig_form_defalut[i]});formRender()" style="margin-left: 5px;">
                                            恢复默认
                                        </button>
                                    </template>
                                    <div class="layui-form-item">
                                        <div class="layui-inline" style="width: 100%;">
                                            <div class="">对接方式</div>
                                            <div class=" layui-input-wrap">
                                                <select lay-append-to="body" name="postType" lay-verify="required" v-model="huoyuanConfig_form.postType" lay-filter="huoyuanConfig_form_postType" >
                                                    <option  value="1"  >
                                                        POST
                                                    </option>
                                                    <option  value="0" >
                                                        GET
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="layui-form-item">
                                        <div class="layui-inline" style="width: 100%;">
                                            <div class="">接口路径</div>
                                            <div class=" layui-input-wrap">
                                                <input type="text" name="path" v-model="huoyuanConfig_form.path" class="layui-input">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="layui-form-item">
                                        <div class="layui-inline" style="width: 100%;">
                                            <div class="">接口返回成功码</div>
                                            <div class=" layui-input-wrap">
                                                <input type="text" name="yesCode" v-model="huoyuanConfig_form.yesCode" class="layui-input">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="layui-form-item">
                                        <div class="layui-inline" style="width: 100%;">
                                            <div class="">接口返回数据字段</div>
                                            <div class=" layui-input-wrap">
                                                <input type="text" name="dataT" v-model="huoyuanConfig_form.dataT" class="layui-input">
                                            </div>
                                        </div>
                                    </div>
                                </el-collapse-item>
                            </el-collapse>
                            
                        </div>
                    </fieldset>
                    
                    <hr />
                    
                </form>
                
                <form class="layui-form" action="" lay-filter="addForm_form_filter">
                    
                    <fieldset class="layui-elem-field">
                        <legend class="layui-font-green" style="width: auto; font-size: 14px; border-bottom: 0px; margin-bottom: 0px;">
                            <b>对接相关</b>
                        </legend>
                        <div class="layui-field-box">
                            
                            <div class="layui-form-item">
                                <div class="layui-inline" style="width: 100%; display: flex; align-items: center;">
                                    <div class="">分类&nbsp;</div>
                                    <div class=" layui-input-wrap" style="flex:auto;">
                                        <select lay-append-to="body" name="fenlei" lay-verify="required" v-model="addForm.fenlei" lay-filter="addForm_form_fenlei" lay-search>
                                            <template v-for="(item,index) in fenleiData.data" :key="index">
                                                <option  :value="item.id" >【{{item.id}}】{{item.name}}</option>
                                            </template>
                                        </select>
                                    </div>
                                    <button type="button" class="layui-btn layui-btn-primary" @click="getFenlei()" style="margin-left: 5px;">
                                        <i class="layui-icon layui-icon-refresh"></i>
                                    </button>
                                </div>
                            </div>
                            
                            <div class="layui-form-item">
                                <div class="layui-inline" style="width: 100%; display: flex; align-items: flex-end;">
                                    
                                    <div class=" layui-input-wrap" style="flex:auto">
                                        <div class="">
                                            加价百分比 <span class="layui-font-12 layui-font-red">修改后随便点页面哪个地方就自动计算</span>
                                        </div>
                                        <div class="layui-input-wrap">
                                            <input type="number" lay-affix="number" min="1" step="20" name="add" v-model="addForm.add" class="layui-input" placeholder="比如：100" @change="onAddChange()" lay-filter="addForm_form_add">
                                        </div>
                                    </div>
                                    <span>&nbsp;%</span>
                                </div>
                            </div>
                            
                            <div class="layui-form-item">
                                <div class="layui-inline" style="width: 100%; display: flex; align-items: flex-end;">
                                    
                                    <div class=" layui-input-wrap" style="flex:auto">
                                        <div class="">
                                            对接后商品运算方式
                                        </div>
                                        <div class="layui-input-wrap">
                                            <select lay-append-to="body" name="yunsuan" lay-verify="required" v-model="addForm.yunsuan" lay-filter="addForm_form_yunsuan" >
                                                <option  value="*"  >
                                                    乘法
                                                </option>
                                                <option  value="+" >
                                                    加法
                                                </option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="layui-form-item">
                                <div class="layui-inline" style="width: 100%; display: flex; align-items: flex-end;">
                                    
                                    <div class=" layui-input-wrap" style="flex:auto">
                                        <div class="">
                                            搜索方案
                                        </div>
                                        <div class="layui-input-wrap">
                                            <select lay-append-to="body" name="search1" lay-verify="required" v-model="addForm.search1" lay-filter="addForm_form_search1" >
                                                <option  value="0"  >
                                                    搜索后清除搜索前勾选的数据
                                                </option>
                                                <option  value="1" >
                                                    搜索后保留搜索前勾选的数据
                                                </option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="layui-form-item">
                                <div class="layui-inline" style="width: 100%; display: flex; align-items: flex-end;">
                                    
                                    <div class=" layui-input-wrap" style="flex:auto">
                                        <div class="">
                                            对接整理方案
                                        </div>
                                        <div class="layui-input-wrap">
                                            <input type="text" name="premier" v-model="addForm.premier" class="layui-input" placeholder="比如：cid、sort" >
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            
                        </div>
                    </fieldset>
                    
                </form>
                
            </el-col>
            
            <el-col :xs="24" :sm="14" style="height: 90vh; overflow-y: auto;overflow-x: auto;">
                
                <div id="tableBoxID">
                    <div>
                        
                        <form class="layui-form layui-row layui-col-space16" lay-filter="table_search_form" @submit.prevent="doSearch()">
                          <div class="layui-col-md4" style="padding-bottom: 0;">
                            <div class="layui-input-wrap">
                              <input type="text" name="name" value="" placeholder="商品名称" class="layui-input" lay-affix="clear" @keydown.enter.prevent="doSearch()">
                            </div>
                          </div>
                          <div class="layui-col-md4" style="padding-bottom: 0;">
                            <div class="layui-input-wrap">
                              <input type="text" name="cid" placeholder="商品ID" lay-affix="clear" class="layui-input" @keydown.enter.prevent="doSearch()">
                            </div>
                          </div>
                          <div class="layui-col-md4" style="padding-bottom: 0;">
                            <div class="layui-input-wrap">
                              <input type="text" name="fenlei" placeholder="分类ID" lay-affix="clear" class="layui-input" @keydown.enter.prevent="doSearch()">
                            </div>
                          </div>
                          <div class="layui-btn-container layui-col-xs12">
                            <button type="button" class="layui-btn layui-btn-sm" style="margin-bottom: 0;" @click="doSearch()">搜索</button>
                            <button type="reset" class="layui-btn layui-btn-sm layui-btn-primary" style="margin-bottom: 0;" @click="resetSearch()">清理搜索条件</button>
                            <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" style="margin-bottom: 0;" @click="selectAllFiltered()">全选搜索结果</button>
                            <button type="button" class="layui-btn layui-btn-sm layui-btn-primary" style="margin-bottom: 0;" @click="clearSelected()">清空已选</button>
                            
                            <span class="layui-font-12 layui-font-green" style="margin-left:10px;">模糊搜索；表头复选框只勾选当前页</span>
                          </div>
                        </form>
                        <div>
                            共 {{classTotal}} 条&nbsp;|&nbsp;搜索结果 {{filteredTotal}} 条&nbsp;|&nbsp;
                            <span>
                                上游返回的价格可能是你的成本或者上游的系数，注意核对
                            </span>
                        </div>
                        
                    </div>
                    <table id="apiClassData_table" lay-filter="apiClassData_table" style="display:none;"></table>
                </div>
                
            </el-col>
            
        </el-row>
        
        <div id="saveBox">
            <div class="layui-panel">
                <div>
                    当前加价(<span class="layui-font-red">{{addForm.add}}%</span>)&nbsp;&nbsp;已选择：<span class="layui-font-blue">{{selectedCount}}</span> 个
                </div>
                <div>
                    <button type="button" class="layui-btn layui-btn-sm layui-bg-blue animate__animated animate__wobble " :class="{'layui-btn-disabled': saving}" :disabled="saving" @click="saveSubmit()">
                        <i class="layui-icon layui-icon-senior"></i>确认对接
                    </button>
                </div>
            </div>
        </div>
        
    </div>
</body>

</html>

<script>
    // 上游商品列表不放进 Vue 响应式：上万条数据做深层 Proxy 很慢，layui 渲染时往行对象写 LAY_* 字段还会反复触发响应
    const TABLE_ID = 'apiClassData_tableID';
    const classStore = {
        all: [],              // 上游返回的全部商品
        filtered: [],         // 当前搜索结果
        selected: new Map(),  // 已勾选商品：cid -> 行对象
        curr: 1,              // 表格当前页
        limit: 100,           // 表格每页条数
        reqSeq: 0,            // 商品列表请求序号，丢弃切换货源前发出的旧响应
    };
    const toStr = v => (v === undefined || v === null) ? '' : String(v);
    // 上游字段原样进 HTML 会被注入脚本，模板统一转义
    const escHtml = v => toStr(v).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'})[c]);
    const rowKey = row => toStr(row.cid);
    const netError = loadIndex => {
        layer.close(loadIndex);
        layer.msg('网络异常，请重试', {icon: 2});
    };

    const app = Vue.createApp({
        data(){
            return{
                hid: '',
                huoyuanConfig_form: {
                    hid: '',
                    postType: '1',
                    path: '/api.php?act=getclass',
                    dataT: 'data',
                    yesCode: '1',
                },
                huoyuanConfig_form_defalut: {
                    postType: '1',
                    path: '/api.php?act=getclass',
                    dataT: 'data',
                    yesCode: '1',
                },
                huoyuanData: {
                    data: [],
                },
                fenleiData: {
                    data: [],
                },
                classTotal: 0,
                filteredTotal: 0,
                selectedCount: 0,
                saving: false,
                saveBox_height: 0,
                addForm: {
                    fenlei: 0,
                    add: 120,
                    yunsuan: '*',
                    premier: 'cid',
                    search1: 0,// 搜索是否保留已勾选数据方案
                },
            }
        },
        mounted(){
            const _this = this;
            
            let loadIndex = layer.load(0);
            $("#djTool").ready(()=>{
                layer.close(loadIndex);
                setTimeout(()=>{
                    $("#djTool").show();
                    // 显示后才量得到底部操作栏高度
                    _this.saveBox_height = $("#saveBox").outerHeight() || 0;
                },300)
                _this.getHuoyuan();
                _this.getFenlei();
            })
            
            layui.use(()=>{
                _this.bindEvents();
            })
        },
        methods: {
            formRender(){
                const _this = this;
                layui.use(()=>{
                    layui.form.val('huoyuanConfig_form_filter',_this.huoyuanConfig_form);
                    layui.form.val('addForm_form_filter',_this.addForm);
                    setTimeout(()=>{
                        layui.form.render();
                    },0)
                });
            },
            // 所有 layui / jQuery 事件只绑定一次；原来在表格 done 里绑定，每次重绘都会叠加
            bindEvents(){
                const _this = this;
                
                layui.form.on('select(huoyuanConfig_form_huoyuan)',(data)=>{
                    if(data.value != _this.huoyuanConfig_form.hid){
                        _this.huoyuanConfig_form.hid = data.value;
                        _this.applyHuoyuanDefault(data.value);
                        _this.formRender();
                        _this.getApiClass(_this.huoyuanConfig_form.hid);
                    }
                })
                layui.form.on('select(huoyuanConfig_form_postType)',(data)=>{
                    if(data.value != _this.huoyuanConfig_form.postType){
                        _this.huoyuanConfig_form.postType = data.value;
                        _this.formRender();
                    }
                })
                layui.form.on('select(addForm_form_fenlei)',(data)=>{
                    if(data.value != _this.addForm.fenlei){
                        _this.addForm.fenlei = data.value;
                        _this.formRender();
                    }
                })
                layui.form.on('select(addForm_form_yunsuan)',(data)=>{
                    if(data.value != _this.addForm.yunsuan){
                        _this.addForm.yunsuan = data.value;
                        _this.formRender();
                    }
                })
                layui.form.on('select(addForm_form_search1)',(data)=>{
                    if(data.value != _this.addForm.search1){
                        _this.addForm.search1 = data.value;
                        _this.formRender();
                    }
                })
                layui.form.on('input-affix(addForm_form_add)',(data)=>{
                    _this.addForm.add = data.elem.value;
                    _this.onAddChange();
                })
                
                layui.table.on('checkbox(apiClassData_table)', function(obj){
                    if(obj.type == 'all'){
                        // 表头复选框只作用于当前页
                        (layui.table.cache[TABLE_ID] || []).forEach(row => {
                            if(row && typeof row === 'object' && !Array.isArray(row)){
                                _this.setSelected(row, obj.checked);
                            }
                        });
                    }else{
                        _this.setSelected(obj.dataCache || obj.data, obj.checked);
                    }
                    _this.selectedCount = classStore.selected.size;
                });
                
                // 事件委托：不再给每一行单独绑定
                $(document).on('mouseenter', '.apiClassData_table_name', function(){
                    layer.tips("<div style='word-wrap: break-word;'>"+$('<div>').text(toStr(this.dataset.content).trim()).html()+"</div>", this,{
                        tips: [1,'#16b777'],
                        time: 0,
                    });
                }).on('mouseenter', '.apiClassData_table_djstatus', function(){
                    layer.tips("<div style='word-wrap: break-word;'>已对接本商品的本地商品ID ↓<hr style='margin: 0;' />"+$('<div>').text(toStr(this.dataset.status2_cid)).html()+"</div>", this,{
                        tips: [3,'#16b777'],
                        time: 0,
                    });
                }).on('mouseleave', '.apiClassData_table_name, .apiClassData_table_djstatus', function(){
                    layer.closeAll('tips');
                });
            },
            // 按货源类型套用商品列表默认值：原生 /api/v1/open 与 29兼容 的路径、成功码、数据字段完全不同
            applyHuoyuanDefault(hid){
                const _this = this;
                const hy = (_this.huoyuanData.data || []).find(i => String(i.hid) === String(hid));
                const ckjk = hy && hy.ckjk ? String(hy.ckjk) : '';
                if(ckjk.indexOf('/api/v1/open/') === 0){
                    _this.huoyuanConfig_form.path = '/api/v1/open/classlist';
                    _this.huoyuanConfig_form.dataT = 'data.data';
                    _this.huoyuanConfig_form.yesCode = '0';
                }else{
                    _this.huoyuanConfig_form.path = _this.huoyuanConfig_form_defalut.path;
                    _this.huoyuanConfig_form.dataT = _this.huoyuanConfig_form_defalut.dataT;
                    _this.huoyuanConfig_form.yesCode = _this.huoyuanConfig_form_defalut.yesCode;
                }
            },
            getHuoyuan(){
                const _this = this;
                let loadIndex = layer.load(0);
                axios.post('/api/duijie.php?act=huoyuanGet',{
                    
                },{emulateJSON:true}).then(r=>{
                    layer.close(loadIndex);
                    if(r.data.code == 1){
                        _this.huoyuanData.data = r.data.data || [];
                        if(!_this.huoyuanData.data.length){
                            layer.msg('暂无货源，请先添加货源');
                            return;
                        }
                        
                        _this.huoyuanConfig_form.hid = _this.huoyuanData.data[0].hid;
                        _this.applyHuoyuanDefault(_this.huoyuanConfig_form.hid);
                        _this.formRender();
                        _this.getApiClass(_this.huoyuanConfig_form.hid);
                    }else{
                        layer.msg(r.data.msg?r.data.msg:"异常，请重试！");
                    }
                }).catch(()=>netError(loadIndex))
            },
            getApiClass(hid){
                layer.closeAll('msg');
                const _this = this;
                if(!hid){
                    layer.msg('参数不足');
                    return false;
                }
                
                const seq = ++classStore.reqSeq;
                _this.setClassData([]);
                
                layui.use(()=>{
                    let data = layui.form.val('huoyuanConfig_form_filter');
                    
                    let loadIndex = layer.load(0);
                    axios.post('/api/duijie.php?act=apiClassGet',data,{emulateJSON:true}).then(r=>{
                        layer.close(loadIndex);
                        // 请求期间已切换货源，丢弃旧结果
                        if(seq !== classStore.reqSeq){
                            return;
                        }
                        if(r.data.code == 1){
                            const rows = Array.isArray(r.data.data) ? r.data.data : Object.values(r.data.data || {});
                            _this.setClassData(rows.filter(i => i && typeof i === 'object' && !Array.isArray(i)));
                        }else{
                            layer.msg(r.data.msg?r.data.msg:"异常，请重试！");
                        }
                    }).catch(()=>netError(loadIndex))
                })
            },
            setClassData(rows){
                classStore.all = rows;
                classStore.selected.clear();
                this.selectedCount = 0;
                this.classTotal = rows.length;
                this.applyFilter();
            },
            // 本地搜索：过滤数据后重绘第一页；原来是对上万行逐行 find + css 显隐
            applyFilter(){
                const field = layui.form.val('table_search_form') || {};
                const kwName = toStr(field.name).trim();
                const kwCid = toStr(field.cid).trim();
                const kwFenlei = toStr(field.fenlei).trim();
                classStore.filtered = (kwName || kwCid || kwFenlei)
                    ? classStore.all.filter(item => toStr(item.name).includes(kwName) && toStr(item.cid).includes(kwCid) && toStr(item.fenlei).includes(kwFenlei))
                    : classStore.all;
                this.filteredTotal = classStore.filtered.length;
                this.renderClassTable(1);
            },
            doSearch(){
                if(this.addForm.search1 != 1){
                    // 搜索后清除搜索前勾选的数据
                    this.clearSelected(false);
                }
                this.applyFilter();
            },
            resetSearch(){
                // reset 按钮的点击回调先于表单重置执行，等输入框清空后再搜索
                setTimeout(() => this.doSearch(), 0);
            },
            setSelected(row, checked){
                if(!row){
                    return;
                }
                // 换页重绘时 layui 按 LAY_CHECKED 回显勾选
                row.LAY_CHECKED = !!checked;
                if(checked){
                    classStore.selected.set(rowKey(row), row);
                }else{
                    classStore.selected.delete(rowKey(row));
                }
            },
            selectAllFiltered(){
                classStore.filtered.forEach(row => this.setSelected(row, true));
                this.selectedCount = classStore.selected.size;
                this.renderClassTable(classStore.curr);
            },
            clearSelected(rerender = true){
                classStore.selected.forEach(row => {
                    row.LAY_CHECKED = false;
                });
                classStore.selected.clear();
                this.selectedCount = 0;
                if(rerender){
                    this.renderClassTable(classStore.curr);
                }
            },
            onAddChange(){
                if(!(Number(this.addForm.add) > 0)){
                    this.addForm.add = 1;
                }
                // 只重绘当前页的对接系数
                this.renderClassTable(classStore.curr);
            },
            // 与后端 save 一致：上游价格 × 加价百分比
            calcPrice(price){
                const p = Number(price);
                if(price === undefined || price === null || price === '' || isNaN(p)){
                    return '上游未返回价格';
                }
                return (p * (Number(this.addForm.add) / 100)).toFixed(3);
            },
            // 本地分页：DOM 里只有当前页，上万条也不卡
            renderClassTable(curr){
                const _this = this;
                const boxWidth = $("#tableBoxID").width();
                layui.use(()=>{
                    layui.table.render({
                        elem: '#apiClassData_table',
                        id: TABLE_ID,
                        cellExpandedMode: 'tips',
                        // 容器还隐藏时宽度为 0，交给 layui 自适应
                        width: boxWidth > 10 ? boxWidth - 10 : undefined,
                        data: classStore.filtered,
                        page: {
                            curr: curr || 1,
                            layout: ['count', 'prev', 'page', 'next', 'limit', 'skip'],
                        },
                        limit: classStore.limit,
                        limits: [50, 100, 200, 500],
                        text: {
                            none: '暂无数据',
                        },
                        cols: [[
                            {
                                type: 'checkbox',
                                fixed: 'left',
                            },
                            {
                                field: 'cid',
                                title: '云ID',
                                width: 70,
                                align: "center",
                                templet: d => escHtml(d.cid),
                            },
                            {
                                field: 'price',
                                title: '对接系数',
                                width: 100,
                                align: "center",
                                templet: d => _this.calcPrice(d.price),
                            },
                            {
                                field: 'name',
                                title: '商品名称',
                                minWidth: 200,
                                templet: d => `<div class="apiClassData_table_name" data-content="${escHtml(toStr(d.content).trim() || '暂无说明')}">${escHtml(d.name)}</div>`,
                            },
                            {
                                field: 'fenlei',
                                title: '云分类ID',
                                width: 100,
                                align: "center",
                                templet: d => d.fenlei === undefined ? '上游未返回分类ID' : escHtml(d.fenlei),
                            },
                            {
                                field: 'price',
                                title: '云端成本/系数',
                                width: 100,
                                align: "center",
                                templet: d => d.price === undefined ? '上游未返回价格' : escHtml(d.price),
                            },
                            {
                                field: 'status2',
                                title: '对接状态',
                                width: 80,
                                align: "center",
                                templet: d => d.status2 != '未对接'
                                    ? `<div class="apiClassData_table_djstatus" data-status2_cid="${escHtml((d.status2_cid || []).join(','))}" style="text-decoration: underline;">${escHtml(d.status2)}</div>`
                                    : `<div>${escHtml(d.status2)}</div>`,
                            },
                        ]],
                        even: true,
                        size: 'sm',
                        done: function(res, curr){
                            classStore.curr = curr;
                            classStore.limit = this.limit;
                        },
                    })
                })
            },
            getFenlei(){
                const _this = this;
                let loadIndex = layer.load(0);
                axios.post('/api/duijie.php?act=fenleiGet',{
                    
                },{emulateJSON:true}).then(r=>{
                    layer.close(loadIndex);
                    if(r.data.code == 1){
                        _this.fenleiData.data = r.data.data || [];
                        if(!_this.fenleiData.data.length){
                            layer.msg('暂无分类，请先添加分类');
                            return;
                        }
                        _this.addForm.fenlei = _this.fenleiData.data[0].id;
                        _this.formRender();
                    }else{
                        layer.msg(r.data.msg?r.data.msg:"异常，请重试！");
                    }
                }).catch(()=>netError(loadIndex))
            },
            saveSubmit(){
                const _this = this;
                if(_this.saving){
                    return false;
                }
                const list = Array.from(classStore.selected.values());
                if(!list.length){
                    layer.msg("请先选择需要对接的商品！");
                    return false;
                }
                
                if(!(Number(_this.addForm.add) > 0)){
                    layer.msg("加价百分比必须大于0");
                    return false;
                }
                
                const premier = _this.addForm.premier;
                list.sort((a, b) => (Number(b[premier]) || 0) - (Number(a[premier]) || 0));
                // 只提交后端用到的字段，去掉 status2_cid、LAY_* 等，上万条时请求体小很多
                const payload = list.map(i => ({cid: i.cid, name: i.name, content: i.content, price: i.price}));
                
                _this.saving = true;
                let loadIndex = layer.load(0);
                axios.post("/api/duijie.php?act=save",{
                    fenlei:_this.addForm.fenlei,
                    add: _this.addForm.add,
                    hid: _this.huoyuanConfig_form.hid,
                    yunsuan:  _this.addForm.yunsuan,
                    list: JSON.stringify(payload),
                },{emulateJSON:true}).then(r=>{
                    layer.close(loadIndex);
                    if(r.data.code == 1){
                        layer.msg(`成功 ${r.data.okNum} 个，失败 ${r.data.errorNum} 个`);
                    }else{
                        layer.msg(r.data.msg?r.data.msg:"异常，请重试！");
                    }
                }).catch(()=>netError(loadIndex)).finally(()=>{
                    _this.saving = false;
                })
            },
        },
    })
    // -----------------------------
    app.use(ElementPlus)
    for (const [key, component] of Object.entries(ElementPlusIconsVue)) {
        app.component(key, component)
    }
    var vm = app.mount('#djTool');
    // -----------------------------
</script>