<?php
$title = '提交订单';
require_once('head.php');
$addsalt = md5(mt_rand(0, 999) . time());
$_SESSION['addsalt'] = $addsalt;

?>

<script src="assets/js/aes.js"></script>

<style>
    .el-col {
        margin-bottom: 5px;
    }

    .lioverhide {
        width: 300px
    }

    .zdyClass {
        margin-left: 0 !important;
        margin-right: 0;
        width: fit-content;
    }

    .zdyClass input {
        top: 2px;
        position: relative;
    }

    .zdyClass span {
        margin-left: 0px;
    }

    .layui-form-checkbox {
        width: -webkit-fill-available;
    }

    .layui-form-checkbox div {
        overflow: auto;
        width: -webkit-fill-available;
        text-overflow: inherit;
    }

    .layui-anim {
        animation-duration: 3s;
        -webkit-animation-duration: 3s;
    }

    .layer_AI_IR {
        color: #ffffff;
        background-color: rgb(33 31 31 / 80%);
        border: 1px solid #16b777;
    }

    .layer_AI_IR .layui-layer-title {
        color: #ffffff;
    }

    #AI_IR_DEMO .el-collapse .el-collapse-item__header {
        padding: 0 10px;
        height: 30px;
        line-height: 30px;
    }

    #AI_IR_DEMO .el-collapse .el-collapse-item__content {
        color: #ffffff;
        font-size: 12px;
        transform-origin: left top;
        padding-bottom: 0;
        padding: 2px 8px;
    }
</style>

<div class="layui-padding-1" id="app" style="display:none;height: 97vh;">

    <el-row :gutter="10" style="height: 100%;">
        <el-col :xs="24" :sm="12" style="margin-bottom:10px;">
            <div class="layui-card">
                <div class="layui-card-header" style="display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        批量提交&nbsp;
                        <button v-if="qd_notice" type="button" class="layui-btn layui-btn-primary layui-btn-xs" @click="qd_notice_open">渠道推荐</button>
                    </div>
                    <div style="position: relative;">
                        <span style="scale: .8; display: inline-block;color:#8b8181">
                            <i class="layui-icon layui-icon-rmb">
                            </i> <span>{{user_money}}</span>
                        </span>
                        <div style="position: absolute; right: 0; top: -12px;">
                            <div class="layui-anim layui-anim-fadeout layui-font-red" v-if="useMoneyAnim">- {{user_use_money?user_use_money.toFixed(3):0}}</div>
                        </div>
                    </div>
                </div>
                <blockquote class="layui-elem-quote layui-quote-nm layui-font-12" style="padding:5px;margin: 5px;">
                    1. 尽量用手机号作为账号，查课失败时请多次重试！<br />
                    2. 若账号信息正确时查课失败，请尝试切换其它渠道！<br />
                </blockquote>
                <div class="layui-card-body" style="padding: 5px;">

                    <form class="form-horizontal devform">
                        
                        <div style="margin-bottom:5px;">
                            <?php if ($conf['flkg'] == '1' && $conf['fllx'] == '1') { ?>
                                <div class="">
                                    <!--<label class="col-sm-2 control-label">项目分类</label>-->
                                    <el-select v-model="fid" @change="fenlei(fid)" popper-class="lioverhide" :popper-append-to-body="false" filterable placeholder="请点击选择渠道，支持搜索" style="scroll 99%;width:100%">
                                        <el-option label="全部分类" value="">
                                            <div style="position: relative;">
                                                <div style="float: left; width: 92%; overflow: auto;">全部分类</div>
                                            </div>
                                        </el-option>
                                        <?php
                                        $a = $DB->query('select * from taixue_wangke_fenlei where status=1  ORDER BY `sort` ASC');
                                        while ($rs = $DB->fetch($a)) {
                                        ?>

                                            <el-option label="<?= hx($rs['name']); ?>" :value="<?= (int)$rs['id']; ?>">
                                                <div style="position: relative;">
                                                    <div v-pre style="float: left; width: 92%; overflow: auto;"><?= hx($rs['name']); ?></div>
                                                </div>
                                            </el-option>


                                        <?php } ?>


                                    </el-select>
                                </div>
                            <?php } elseif ($conf['flkg'] == '1' && $conf['fllx'] == '2') { ?>
                                <div class="">
                                    <!--<label class="col-sm-2 control-label"></label>-->
                                    <div class="col-xs-12" style="padding:5px 0;">
                                        <el-radio-group v-model="fid" size="small" @input="fenlei(fid)" style="width: 100%;">
                                            <el-row :gutter="5" style="width: 100%;">
                                                <el-col :xs="<?= 24 / (int)$conf["xs_flhnum"] ?>" :sm="<?= 24 / (int)$conf["pc_flhnum"] ?>">
                                                    <el-radio label="" border style="width: 100%;">全部</el-radio>
                                                </el-col>
                                                <el-col :xs="<?= 24 / (int)$conf["xs_flhnum"] ?>" :sm="<?= 24 / (int)$conf["pc_flhnum"] ?>" v-for="item in fenleiList" :key="item.id">
                                                    <el-radio :label="item.id" border style="width: 100%;">{{item.name}}</el-radio>
                                                </el-col>
                                            </el-row>
                                        </el-radio-group>
                                    </div>
                                </div>
                            <?php } ?>
                        </div>
                        
                        <div class="" style="margin-bottom:10px;">
                            <!--<label class="col-sm-2 control-label">平台</label>-->
                            <div class="">
                                <!--<select class="form-control" v-model="cid" @change="tips(cid);">-->
                                <el-select id="select"  v-model="cid" @change="tips(cid)" popper-class="lioverhide" :popper-append-to-body="false" filterable placeholder="先选渠道，再选平台，支持搜索" style="scroll 99%;width:100%">

                                    <el-option v-for="class2 in class1" :key="class2.cid" :label="class2.name+'('+class2.price+'积分)'" :value="class2.cid">
                                        <div style="position: relative;">
                                            <div style="float: left; width: 92%; overflow: auto;">{{ class2.name }}</div>
                                            <div style="color: rgb(132, 146, 166); font-size: 13px; z-index: 1; position: absolute; right: 0;">{{ parseFloat(class2.price)?class2.price:"免费"}}</div>
                                        </div>
                                    </el-option>

                                </el-select>
                            </div>
                        </div>

                        <!--<div class="form-group" v-if="activems==true">-->
                        <!--  <label class="col-sm-2 control-label" for="checkbox1">是否秒刷</label>-->
                        <!--  <div class="col-sm-9">-->
                        <!--    <div class="checkbox checkbox-success" @change="tips2">-->
                        <!--      <input style="    margin-left: 0px;" type="checkbox" v-model="miaoshua">-->
                        <!--      <label for="checkbox1" id="miaoshua"></label>-->
                        <!--    </div>-->
                        <!--  </div>-->
                        <!--</div>-->
                        <!--单学时备注定位点  在下面的v-if里面按格式添加cid即可-->
                        <div class="form-group " v-if="nochake==1">
                            <!--<div class="col-sm-2 col-xs-3 control-label" style="margin-top:9px">份数</div>-->
                            <!--<div class="col-sm-9 col-xs-8">-->
                            <!--  <el-input-number v-model="shu" :min="1" :max="100"></el-input-number>-->
                            <!--</div>-->
                            <!--<div class="col-sm-2 col-xs-3 control-label" style="margin-top:9px">课程名称</div>-->
                            <!--<div class="col-sm-9 col-xs-8">-->
                            <!--  <el-input v-model="bei" placeholder="请输入要刷的课程" style="margin-top:9px"></el-input>-->
                            <!--</div>-->
                        </div>
                        <!--单学时备注定位点-->

                        <div class="" style="margin-bottom:10px;">
                            <div class="" style="position:relative;">
                                <el-input
                                    v-model="userinfo"
                                    :rows="8"
                                    type="textarea"
                                    :placeholder="nowGlass.nocheck?'无查下单格式：\r\n学校 账号 密码 课程\r\n或：账号 密码 课程':'下单格式：学校 账号 密码\r\n一行一个账号\r\n多个账号下单必须换行\r\n格式示例：\r\n北京大学 123 123\r\n清华大学 123 123'" @input="aiInput('input')" @blur="aiInput('blur')"
                                  />
                                <!--<textarea rows="5" class="layui-textarea" style="height:140px;" v-model="userinfo" :placeholder="nowGlass.nocheck?'无查下单格式：\r\n学校 账号 密码 课程\r\n或：账号 密码 课程':'下单格式：学校 账号 密码\r\n一行一个账号\r\n多个账号下单必须换行\r\n格式示例：\r\n北京大学 123 123\r\n清华大学 123 123'" @input="aiInput('input')" @blur="aiInput('blur')">-->
                                <!--</textarea>-->
                                <span class="layui-font-12 layui-font-blue" style="position: absolute; top: 0px; right: 5px; scale: .9;pointer-events: none;color: #959c9f !important;">AI纠正</span>
                            </div>
                        </div>
                        
                        <template v-if="class1.length > 0">
                            <div class="" style="margin-bottom:10px; text-align: right;" v-if="nowGlass.nocheck">
                                <button type="button" @click="add" class="layui-btn layui-bg-blue" :class="{'layui-btn-disabled': submitting}" :disabled="submitting">
                                    <i class="layui-icon layui-icon-release"></i> 提交
                                </button>
                            </div>
                            <div style="margin-bottom:10px;text-align: right;" v-else class="">
                                <button type="button" @click="get" class="layui-btn layui-bg-blue" :class="{'layui-btn-disabled': querying}" :disabled="querying">
                                    <i class="layui-icon layui-icon-search"></i> 查课
                                </button>
                                <button class="layui-btn" :class="{'layui-btn-disabled': nochake != 1 || submitting || querying}" :disabled="submitting || querying" style="margin-left: 6px;" type="button" @click="add">
                                    <i class="layui-icon layui-icon-release"></i> 提交
                                </button>
                                <!--<button class="btn btn-label btn-round btn-warning" type="reset"  value="重置"><label><i class="mdi mdi-delete-empty"></i></label> 重置</button>-->
                            </div>
                        </template>
                        
                        <div class="" v-if="!xdsmopen">
                            <fieldset class="layui-elem-field" v-if="content">
                                <legend style="width:auto;font-size:14px;border-bottom: 0;margin-bottom: 0;">说明</legend>
                                <div class="layui-field-box" style="padding-top: 5px;">
                                    <pre style="white-space: pre-wrap;">{{ content }}</pre>
                                </div>
                            </fieldset>
                        </div>

                    </form>

                </div>
            </div>
        </el-col>

        <el-col :xs="24" :sm="12" style="margin-bottom:10px;" id="resultBox">

            <div class="layui-card">
                <div class="layui-card-header">
                    查询结果&nbsp;&nbsp;<span v-show="loadTime" class="layui-font-12 layui-font-green">耗时：{{ loadTime.toFixed(2)}}s</span>
                    <!--<a class="layui-btn layui-btn-primary layui-btn-primary layui-btn-xs" @click="selectAll()">全选</a>-->
                </div>
                <div class="layui-card-body">
                    <div v-show="!row.length" class="layui-font-green">
                        {{ nowGlass.nocheck?'无查下单':'请先查课' }}
                    </div>
                    <form v-show="row.length" class="form-horizontal devform" style="max-height: 87vh; overflow: auto;">
                        <div class="panel-group" id="accordion" role="tablist" aria-multiselectable="true">
                            <!--<div v-for="(rs,rs_key) in row" :key="rs_key">-->
                            <!--    <div v-for="(res,res_key) in rs.data" :key="res_key" >-->
                            <!--            <input type="checkbox" :name="res.name" :title="res.name">-->
                            <!--    </div>-->
                            <!--</div>-->

                            <el-collapse v-model='active_rs_key' class="layui-form">
                                <el-collapse-item v-for="(rs,rs_key) in row" :key="rs_key" :name="rs_key">
                                    <template #title>
                                        <div style="display: flex; align-items: center; font-size: 14px; white-space: nowrap; overflow: hidden;height: 100%;">
                                            <!-- 点复选框不要顺带折叠/展开 -->
                                            <div v-if="rs.ok" @click.stop>
                                                <input lay-filter="selectAll" :data-key="rs_key" type="checkbox" value="0">
                                            </div>
                                            <div style="margin:0 5px;">
                                                <b :style="{color: rs.ok ? '#67C23A' : 'red'}">{{rs.msg}}</b>
                                            </div>
                                            <div style="overflow-x: auto; overflow-y: hidden;height: 100%;">
                                                <b>{{rs.userName}}</b> {{ rs.userinfo }}
                                            </div>

                                        </div>
                                    </template>
                                    <div v-for="(res,res_key) in rs.data" :key="res_key" style="margin-bottom: 5px; font-size: 13px; padding-left: 10px; display: flex; align-items: center;">
                                        
                                        <input type="checkbox" name="checkbox" :class="'checkboxC' + rs_key" :title="res.name" :value="res.name" :data-top="rs_key" :data-now="res_key" lay-filter="demo-checkbox-filter" :disabled="isBadCourse(res)">
                                        
                                        &nbsp;&nbsp;
                                        <el-tooltip v-if="res.id" class="item" effect="dark" :content="res.id?('ID：'+res.id):''" placement="top-end">
                                            <span class="layui-btn layui-btn-xs layui-btn-primary" style="border: 0;cursor: pointer;">
                                                <i class="layui-icon layui-icon-eye"></i>
                                            </span>
                                        </el-tooltip>

                                        <!--<label class="layui-table lyear-checkbox checkbox-inline checkbox-success">-->
                                        <!--    <li>-->
                                        <!--        <input type="checkbox" name="checkbox" :title="res.name" :value="res.name" :data-data="JSON.stringify({res:res,rs:rs})" lay-filter="demo-checkbox-filter" >-->
                                        <!--<input style="margin-left: 0px;position:relative;top: 2px;" :checked="checked" name="checkbox" type="checkbox" :value="res.name" @click="checkResources(rs.userinfo,rs.userName,rs.data,res.name,res.id,res.state)">-->
                                        <!--<span style="margin-left: 3px;" v-if="res.name">{{res.name}}{{res.id}}</span>-->
                                        <!--        <span v-if="res.state"> [{{res.state}}] </span>-->
                                        <!--    </li>-->
                                        <!--</label>-->
                                    </div>
                                </el-collapse-item>
                            </el-collapse>

                            <!--<div v-for="(rs,key) in row">-->
                            <!--  <div class="panel panel-default">-->
                            <!--    <div class="panel-heading" role="tab" id="headingOne">-->
                            <!--      <h4 class="panel-title">-->
                            <!--        <a role="button" data-toggle="collapse" data-parent="#accordion" :href="'#'+key"-->
                            <!--          aria-expanded="true">-->
                            <!--          <b>{{rs.userName}}</b> {{rs.userinfo}} <span v-if="rs.msg=='查询成功'"><b-->
                            <!--              style="color: green;">{{rs.msg}}</b></span><span v-else-if="rs.msg!='查询成功'"><b-->
                            <!--              style="color: red;">{{rs.msg}}</b></span>-->
                            <!--        </a>-->
                            <!--      </h4>-->
                            <!--    </div>-->

                            <!--    <div :id="key" class="panel-collapse collapse in" role="tabpanel" aria-labelledby="headingOne">-->
                            <!--      <div class="panel-body">-->
                            <!--        <div v-for="(res,key) in rs.data">-->
                            <!--          <label class="layui-table lyear-checkbox checkbox-inline checkbox-success">-->
                            <!--            <li><input style="margin-left: 0px;" :checked="checked" name="checkbox" type="checkbox"-->
                            <!--                :value="res.name"-->
                            <!--                @click="checkResources(rs.userinfo,rs.userName,rs.data,res.name,res.id)"><span>{{res.name}}-->
                            <!--              </span><span v-if="res.id!=''"> [课程ID:{{res.id}}] </span></li>-->
                            <!--          </label>-->
                            <!--        </div>-->
                            <!--      </div>-->
                            <!--    </div>-->
                            <!--  </div>-->
                            <!--</div>-->

                        </div>
                    </form>

                </div>
            </div>

        </el-col>
    </el-row>

    <div id="qd_notice_ID" style="display: none;" class="layui-padding-2">
        <!-- 渠道推荐：站长(uid 1)在网站设置里写的内容，支持 HTML -->
        <p><?php echo $conf['qd_notice'] ?>
        </p>
    </div>

    <!--AI_IR-->
    <!--<div class="layui-padding-2 layui-font-12" id="AI_IR_DEMO" style="display:none;min-width: 250px;max-width: 250px;max-height: calc(100vh - 70px);">-->
    <!--    <div v-if="!cid">-->
    <!--        请选择一个商品-->
    <!--    </div>-->
    <!--    <div v-else style="display: flex; flex-direction: column;max-height: calc(100vh - 70px);">-->
    <!--        <div>-->
    <!--            当前商品：{{ nowGlass.name }}-->
    <!--        </div>-->
    <!--        <hr />-->
    <!--        <div style="margin-bottom: 5px;">-->
    <!--            智能推荐：-->
    <!--        </div>-->
    <!--        <div style="flex: auto;overflow-y: auto;">-->
    <!--            <el-collapse :value="['1']">-->
    <!--                <el-collapse-item title="排名前五" name="1">-->
    <!--                    <template v-for="(item,index) in AI_IR_C_class" :key="item.cid">-->
    <!--                        <li>-->
    <!--                            {{ item.name }}-->
    <!--                        </li>-->
    <!--                        <hr />-->
    <!--                    </template>-->
    <!--                </el-collapse-item>-->
    <!--            </el-collapse>-->
    <!--        </div>-->

    <!--    </div>-->
    <!--</div>-->

</div>

<?php include_once($root . '/index/components/footer.php'); ?>

<script>
    layui.config({
        base: '../../layuiadmin/' //静态资源所在路径
    }).extend({
        index: 'lib/index' //主入口模块
    }).use(['index', 'console']);
</script>

<script>
    // 提示层居中
    const centerOffset = function() {
        return [Math.floor($(window).height() / 2) + 'px', Math.floor($(window).width() / 2) + 'px'];
    };
    // 课程名/ID/提示里带这些字的是上游返回的错误项，不能勾选
    const BAD_COURSE_RE = /错误|异常|失败/;

    const app = Vue.createApp({
        data(){
            return{
                fid: '',
                fenleiList: [],
                row: [],
                shu: '',
                bei: '',
                nochake: 0,
                check_row: [],
                userinfo: '',
                cid: '',
                class1: [],
                content: '',
                user_money: 0,
                qd_notice: <?= json_encode(!empty($conf['qd_notice_open'])) ?>,
                xdsmopen: <?= (int)$conf['xdsmopen'] ?>,
                loadTime: 0, // 查课加载时间
                user_use_money: 0,
                useMoneyAnim: false, // 扣费动画
                querying: false, // 查课中
                submitting: false, // 提交中
                fenleiSeq: 0, // 分类请求序号，丢弃快速切换时的旧响应
            }
        },
        computed: {
            // 当前商品；返回副本，不在 computed 里改 class1 的数据
            nowGlass(){
                const nowGlass = this.class1.find(i => i.cid == this.cid);
                return nowGlass ? Object.assign({}, nowGlass, { nocheck: Number(nowGlass.nocheck) }) : {};
            },
            active_rs_key() {
                return this.row.map((_, i) => i);
            },
        },
        methods: {
            aiInput(t = 'input') {
                const _this = this;
                if (t === 'input') {
                    _this.userinfo = _this.userinfo
                        .replace(/，/g, ',')
                        .replace(/；/g, ';')
                        .replace(/！/g, '!')
                        .replace(/？/g, '?')
                        .replace(/（/g, '(')
                        .replace(/）/g, ')')
                        .replace(/。/g, '.')
                        .replace(/——/g, '_')
                        .replace(/【/g, '[')
                        .replace(/】/g, ']')
                        .replace(/ {2,}/g, ' ')
                        .replace(/[\uD800-\uDBFF][\uDC00-\uDFFF]/g, '')
                        .replace(/[\u2600-\u27BF]/g, '')
                        .replace(/^\s+/, '')
                }
                if (t === 'blur') {
                    // 去首尾空白、空行和重复行
                    _this.userinfo = [...new Set(_this.splitLines(_this.userinfo))].join('\n');
                }
            },
            splitLines(text) {
                return String(text || '').split(/\r\n|\n|\r/).map(line => line.trim()).filter(line => line !== '');
            },
            isBadCourse(res) {
                return !res || BAD_COURSE_RE.test(res.name) || BAD_COURSE_RE.test(res.id) || BAD_COURSE_RE.test(res.msg);
            },
            // 清空查课结果和已选课程；换商品、换分类、重新查课、提交成功后都要清，避免把上一个商品的课程提交到当前商品
            resetResult() {
                this.row = [];
                this.check_row = [];
                this.nochake = 0;
                this.loadTime = 0;
            },
            money_get() {
                const _this = this;
                axios.post('/apiadmin.php?act=usermoney', {}, {
                    emulateJSON: true
                }).then(r => {
                    if (r.data.code === 1) {
                        _this.user_money = r.data.money;
                    } else {
                        layer.msg('余额获取失败！')
                    }
                }).catch(() => {
                    layer.msg('余额获取失败！')
                })
            },
            qd_notice_open() {
                if (!this.qd_notice) {
                    return;
                }
                layui.use(function() {
                    const title = '渠道推荐';
                    let timeNum = 20;
                    let timer = null;
                    layer.open({
                        type: 1,
                        title: title,
                        area: ['320px'], // 宽高
                        content: $('#qd_notice_ID'),
                        time: timeNum * 1000,
                        success: function(layero, index) {
                            // 原来读的是 Vue 实例上不存在的 time/title，标题显示成「undefinedNaN 秒后自动关闭」
                            const setText = function() {
                                layer.title(title + '&nbsp;&nbsp;&nbsp;&nbsp;<span class="layui-font-12"><font class="layui-font-red">' + timeNum + '</font> 秒后自动关闭</span>', index);
                            };
                            setText();
                            timer = setInterval(function() {
                                if (timeNum > 1) {
                                    timeNum--;
                                    setText();
                                }
                            }, 1000);
                        },
                        end: function() {
                            // 关闭后停掉倒计时，原来定时器一直跑
                            clearInterval(timer);
                        },
                    });
                })
            },
            get: async function() {
                const _this = this;
                if (_this.querying) {
                    return false;
                }
                const lines = _this.splitLines(_this.userinfo);
                if (_this.cid == '' || !lines.length) {
                    layer.msg("所有项目不能为空");
                    return false;
                }
                
                _this.resetResult();
                _this.querying = true;
                const cid = _this.cid;
                const startTime = Date.now();
                let okNum = 0;
                let loadIndex;
                try {
                    for (let i = 0; i < lines.length; i++) {
                        const info = lines[i];
                        layer.close(loadIndex);
                        loadIndex = layer.msg('查课中，第' + (i + 1) + '/' + lines.length + '条...', {
                            icon: 16,
                            shade: 0.01,
                            time: 0,
                        });
                        
                        let data;
                        try {
                            const hash = getENC(<?php echo json_encode($addsalt); ?>);
                            const response = await axios.post("/apiadmin.php?act=get", {
                                cid: cid,
                                userinfo: info,
                                hash
                            });
                            data = response.data && typeof response.data === 'object' ? response.data : { code: -1, msg: '返回数据异常' };
                        } catch (error) {
                            data = { code: -1, msg: '网络异常：' + (error && error.message ? error.message : error) };
                        }
                        
                        // 查课途中换了商品，后面的结果作废
                        if (cid !== _this.cid) {
                            return false;
                        }
                        
                        if (data.code == 1) {
                            okNum++;
                            if (!data.data || !data.data.length) {
                                data.data = [{
                                    name: '异常,请重试'
                                }]
                            }
                            data.ok = true;
                            data.msg = data.msg || '查询成功';
                        } else {
                            // 失败的账号也列出来，原来只弹一下就没了，最后一个账号失败时连勾选都绑不上
                            data = {
                                ok: false,
                                msg: data.msg || '查询失败',
                                userinfo: data.userinfo || info,
                                userName: data.userName || '',
                                data: [],
                            };
                        }
                        data.userinfo = data.userinfo || info;
                        _this.row.push(data);
                        // 边查边出结果，已返回的账号可以先勾选
                        _this.$nextTick(() => {
                            layui.form.render('checkbox');
                        });
                    }
                } finally {
                    layer.close(loadIndex);
                    _this.querying = false;
                }
                
                // 有一个成功就允许提交
                _this.nochake = okNum > 0 ? 1 : 0;
                _this.loadTime = (Date.now() - startTime) / 1000;
                _this.$nextTick(() => {
                    if ($(document).width() < 750) {
                        $(document).scrollTop($('#resultBox').offset().top - 100);
                    }
                });
                const failNum = lines.length - okNum;
                layer.msg(failNum ? '查询完成：成功 ' + okNum + ' 条，失败 ' + failNum + ' 条' : '查询成功', {
                    icon: okNum ? 1 : 2
                });
            },
            add() {
                const _this = this;
                if (_this.submitting || _this.querying) {
                    return false;
                }
                if (!_this.cid) {
                    layer.msg("请先选择平台");
                    return false;
                }
                const lines = _this.splitLines(_this.userinfo);
                if (!lines.length) {
                    layer.msg("请先填写账号信息");
                    return false;
                }
                
                let data;
                if (_this.nowGlass.nocheck) {
                    // 无查下单：学校 账号 密码 课程 / 账号 密码 课程；课程名里可以有空格
                    data = lines.map(line => {
                        const parts = line.split(/\s+/);
                        if (parts.length >= 4) {
                            return { userinfo: parts.slice(0, 3).join(' '), data: { name: parts.slice(3).join(' ') } };
                        }
                        if (parts.length === 3) {
                            return { userinfo: parts.slice(0, 2).join(' '), data: { name: parts[2] } };
                        }
                        return { userinfo: line, data: { name: '' } };
                    });
                } else {
                    if (_this.nochake != 1) {
                        layer.msg("请先查课");
                        return false;
                    }
                    // 原来没选课程也能提交
                    if (!_this.check_row.length) {
                        layer.msg("请先选择课程");
                        return false;
                    }
                    data = _this.check_row;
                }

                _this.submitting = true;
                let loadIndex = layer.msg('提交中，请耐心等待', {
                    icon: 16,
                    shade: 0.01,
                    time: 0,
                    offset: centerOffset
                });
                axios.post("/apiadmin.php?act=add", {
                    cid: _this.cid,
                    data: data,
                    shu: _this.shu,
                    bei: _this.bei,
                    userinfo: _this.userinfo,
                    nochake: _this.nochake
                }, {
                    emulateJSON: true
                }).then(function(r) {
                    layer.close(loadIndex);
                    if (r.data.code == 1) {
                        _this.resetResult();
                        // 余额不足时只提交了一部分，后端的提示要显示出来
                        layer.msg(r.data.msg || '提交成功', {
                            icon: 1,
                            time: 2000,
                            offset: centerOffset
                        });
                        _this.user_money = r.data.money;

                        _this.user_use_money = Number(r.data.money2) || 0;
                        _this.useMoneyAnim = false;
                        setTimeout(() => {
                            _this.useMoneyAnim = true;
                        }, 0)
                        setTimeout(()=>{
                            _this.user_use_money = 0;
                            _this.useMoneyAnim = false;
                        },3000)
                    } else {
                        layer.msg(r.data.msg, {
                            offset: centerOffset
                        });
                    }
                }).catch(function() {
                    layer.close(loadIndex);
                    layer.msg('网络异常，请到订单列表确认是否已提交');
                }).finally(function() {
                    _this.submitting = false;
                });
            },
            // 勾选/取消一门课程；z = 账号下标-课程下标
            toggleCourse(top, now, checked) {
                const z = top + '-' + now;
                this.check_row = this.check_row.filter(i => i.z !== z);
                if (!checked) {
                    return;
                }
                const rs = this.row[top];
                const course = rs && rs.data ? rs.data[now] : null;
                if (course && !this.isBadCourse(course)) {
                    this.check_row.push({
                        userinfo: rs.userinfo,
                        userName: rs.userName,
                        data: course,
                        z: z
                    });
                }
            },
            // 账号下的课程全选中时勾上该账号的全选框
            syncSelectAllBox(top) {
                const boxes = $('.checkboxC' + top).toArray().filter(el => !el.disabled);
                $('input[lay-filter="selectAll"][data-key="' + top + '"]').prop('checked', boxes.length > 0 && boxes.every(el => el.checked));
                layui.form.render('checkbox');
            },
            fenlei: function() {
                const _this = this;
                setTimeout(()=>{
                    const seq = ++_this.fenleiSeq;
                    var load = layer.load(0);
                    axios.post("/apiadmin.php?act=getclassfl", {
                        id: _this.fid
                    }, {
                        emulateJSON: true
                    }).then(function(r) {
                        layer.close(load);
                        if (seq !== _this.fenleiSeq) {
                            return;
                        }
                        if (r.data.code == 1) {
                            _this.class1 = r.data.data || [];
                            // 已选平台不在新分类里就清掉，避免拿旧平台查课/提交
                            if (!_this.class1.some(i => i.cid == _this.cid)) {
                                _this.cid = '';
                                _this.content = '';
                                _this.resetResult();
                            }
                        } else {
                            layer.msg(r.data.msg, {
                                icon: 2
                            });
                        }
                    }).catch(function() {
                        layer.close(load);
                        layer.msg('网络异常，请重试', {
                            icon: 2
                        });
                    });
                },0)

            },
            getclass() {
                const _this = this;
                var load = layer.load(0);
                axios.post("/apiadmin.php?act=getclass").then(function(r) {
                    layer.close(load);
                    _this.qd_notice_open();
                    if (r.data.code == 1) {
                        _this.class1 = r.data.data || [];
                    } else {
                        layer.msg(r.data.msg, {
                            icon: 2
                        });
                    }
                }).catch(function() {
                    layer.close(load);
                    layer.msg('网络异常，请刷新重试', {
                        icon: 2
                    });
                });

            },
            // 选平台：换了商品，之前的查课结果作废
            tips: function() {
                const _this = this;
                _this.resetResult();
                const nowGlass = _this.nowGlass;
                _this.content = nowGlass.content || '';
                _this.$notify.closeAll();
                if (_this.xdsmopen && nowGlass.cid) {
                    _this.$notify({
                        title: '说明',
                        // 商品说明可能来自上游，按文本显示
                        message: nowGlass.content ? nowGlass.content : '暂无',
                        position: 'bottom-left'
                    });
                }
            },
        },
        mounted() {
            const _this = this;

            let loadIndex = layer.load(0);
            $('#app').ready(() => {
                layer.close(loadIndex);
                $('#app').show();
                _this.getclass();
                _this.money_get();
            })
            
            // 勾选事件只绑一次；原来每次查课、且只在最后一个账号查课成功时才绑定
            layui.form.on('checkbox(demo-checkbox-filter)', function(data) {
                const top = data.elem.dataset.top;
                _this.toggleCourse(top, data.elem.dataset.now, data.elem.checked);
                _this.syncSelectAllBox(top);
            });
            // 账号全选：跳过报错的课程
            layui.form.on('checkbox(selectAll)', function(data) {
                const top = data.elem.dataset.key;
                const checked = data.elem.checked;
                $('.checkboxC' + top).each(function(index, el) {
                    if (el.disabled) {
                        return;
                    }
                    el.checked = checked;
                    _this.toggleCourse(top, el.dataset.now, checked);
                });
                layui.form.render('checkbox');
            });
            
            // 商品分类获取
            _this.fenleiList = <?php
                        $fenleiList_result = $DB->query('select * from taixue_wangke_fenlei where status=1  ORDER BY `sort` ASC');
                        $fenleiList = [];
                        while ($rs = $DB->fetch($fenleiList_result)) {
                            $fenleiList[] = [
                                "id" => $rs["id"],
                                "name" => $rs["name"],
                                "sort" => $rs["sort"],
                            ];
                        }
                        echo json_encode($fenleiList);
                        ?>;
                        
        }
    })
    // -----------------------------
    app.use(ElementPlus)
    for (const [key, component] of Object.entries(ElementPlusIconsVue)) {
        app.component(key, component)
    }
    var vm = app.mount('#app');
    // -----------------------------
    
</script>