<?php
$title = '提交订单';
require_once('head.php');
$addsalt = md5(mt_rand(0, 999) . time());
$_SESSION['addsalt'] = $addsalt;

// 项目分类：开关打开时 fllx=1 下拉、fllx=2 单选，分类名交给 Vue 按文本输出
$fllx = $conf['flkg'] == '1' ? (string)$conf['fllx'] : '';
$fenleiList = array();
if ($fllx === '1' || $fllx === '2') {
    $q = $DB->query("select id,name from taixue_wangke_fenlei where status=1 ORDER BY `sort` ASC");
    while ($q && ($rs = $DB->fetch($q))) {
        $fenleiList[] = array('id' => (int)$rs['id'], 'name' => (string)$rs['name']);
    }
}
?>

<script src="assets/js/aes.js"></script>

<style>
    .lioverhide {
        width: 300px
    }

    .course .el-checkbox {
        height: auto;
        min-height: 32px;
        white-space: normal;
    }

    .course .el-checkbox__label {
        white-space: normal;
        word-break: break-all;
    }
</style>

<div class="layui-padding-1" id="app" style="display:none;">
    <div class="layui-card">
        <div class="layui-card-header">订单提交</div>
        <div class="layui-card-body">
            <el-form label-width="80px" @submit.prevent>
                <el-form-item label="项目分类" v-if="fllx === '1'">
                    <el-select v-model="fid" @change="fenlei" filterable placeholder="全部分类" style="width:100%">
                        <el-option label="全部分类" value=""></el-option>
                        <el-option v-for="item in fenleiList" :key="item.id" :label="item.name" :value="item.id"></el-option>
                    </el-select>
                </el-form-item>
                <el-form-item label="项目分类" v-else-if="fllx === '2'">
                    <el-radio-group v-model="fid" @change="fenlei">
                        <el-radio value="">全部</el-radio>
                        <el-radio v-for="item in fenleiList" :key="item.id" :value="item.id">{{ item.name }}</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="选择平台">
                    <el-select v-model="cid" filterable @change="tips" popper-class="lioverhide" placeholder="点击选择下单平台" style="width:100%">
                        <el-option v-for="c in class1" :key="c.cid" :label="c.name + '(' + c.price + '积分)'" :value="c.cid"></el-option>
                    </el-select>
                </el-form-item>
                <el-form-item label="信息填写">
                    <el-input v-model="userinfo" placeholder="请输入下单信息：学校 账号 密码（空格分开）" clearable @keyup.enter="get"></el-input>
                </el-form-item>
                <el-form-item label="网课说明">
                    <el-input v-model="content" type="textarea" :rows="3" placeholder="请选择商品查看说明" readonly></el-input>
                </el-form-item>
                <el-form-item>
                    <button type="button" class="layui-btn layui-bg-blue" @click="get"><i class="layui-icon layui-icon-search"></i> 立即查询</button>
                    <button type="button" class="layui-btn" @click="add"><i class="layui-icon layui-icon-release"></i> 提交订单</button>
                </el-form-item>
            </el-form>
        </div>
    </div>

    <div class="layui-card">
        <div class="layui-card-header">
            查询结果&nbsp;
            <button v-if="courses.length" type="button" class="layui-btn layui-btn-primary layui-btn-xs" @click="selectAll">{{ allChecked ? '取消全选' : '全选' }}</button>
        </div>
        <div class="layui-card-body">
            <div v-if="!row.length" class="layui-font-gray">请先查课</div>
            <div v-for="(rs, i) in row" :key="i" class="course">
                <div style="margin-bottom:5px;">
                    <b>{{ rs.userName }}</b> {{ rs.userinfo }}
                    <b :style="{ color: rs.code == 1 ? '#67C23A' : 'red' }">{{ rs.msg }}</b>
                </div>
                <div v-for="(res, j) in courseList(rs)" :key="j" style="padding-left:10px;">
                    <el-checkbox :model-value="isChecked(rs, res)" @change="toggle(rs, res)">
                        {{ res.name }}<span v-if="res.credit"> - {{ res.credit }}</span><span v-if="res.id" class="layui-font-gray"> [课程ID:{{ res.id }}]</span>
                    </el-checkbox>
                </div>
            </div>
        </div>
    </div>

    <div class="layui-card">
        <div class="layui-card-header">注意事项</div>
        <div class="layui-card-body">
            <ul class="layui-timeline">
                <li class="layui-timeline-item">
                    <i class="layui-icon layui-timeline-axis">&#xe63f;</i>
                    <div class="layui-timeline-content layui-text">
                        <p>请务必查看项目下单须知和说明，防止出现错误！</p>
                    </div>
                </li>
                <li class="layui-timeline-item">
                    <i class="layui-icon layui-timeline-axis">&#xe63f;</i>
                    <div class="layui-timeline-content layui-text">
                        <p>同商品重复下单，请修改密码后再下！</p>
                    </div>
                </li>
                <li class="layui-timeline-item">
                    <i class="layui-icon layui-timeline-axis">&#xe63f;</i>
                    <div class="layui-timeline-content layui-text">
                        <p>默认下单格式为学校、账号、密码(空格分开)！</p>
                    </div>
                </li>
                <li class="layui-timeline-item">
                    <i class="layui-icon layui-timeline-axis">&#xe63f;</i>
                    <div class="layui-timeline-content layui-text">
                        <p>查课出问题及时反馈！</p>
                    </div>
                </li>
            </ul>
        </div>
    </div>
</div>

<?php include_once($root . '/index/components/footer.php'); ?>

<script>
    const app = Vue.createApp({
        data() {
            return {
                fllx: <?= json_encode($fllx) ?>,
                fenleiList: <?= json_encode($fenleiList) ?>,
                fid: '',
                class1: [],
                cid: '',
                userinfo: '',
                content: '',
                row: [],
                check_row: [],
                busy: false
            }
        },
        computed: {
            // 查询结果里全部可选的课程
            courses() {
                const list = [];
                this.row.forEach(rs => this.courseList(rs).forEach(res => list.push({ rs, res })));
                return list;
            },
            allChecked() {
                return this.courses.length > 0 && this.check_row.length === this.courses.length;
            }
        },
        methods: {
            getclass() {
                const load = layer.load(0);
                axios.post('/apiadmin.php?act=getclass').then(r => {
                    layer.close(load);
                    if (r.data && r.data.code == 1) {
                        this.class1 = r.data.data;
                    } else {
                        layer.msg(r.data && r.data.msg ? r.data.msg : '获取平台列表失败', { icon: 2 });
                    }
                }).catch(() => {
                    layer.close(load);
                    layer.msg('获取平台列表失败，请刷新重试', { icon: 2 });
                });
            },
            fenlei(id) {
                const load = layer.load(0);
                axios.post('/apiadmin.php?act=getclassfl', { id: id }, { emulateJSON: true }).then(r => {
                    layer.close(load);
                    if (r.data && r.data.code == 1) {
                        this.class1 = r.data.data;
                        // 已选的平台不在这个分类里，清掉
                        if (!this.class1.some(c => c.cid == this.cid)) {
                            this.cid = '';
                            this.tips('');
                        }
                    } else {
                        layer.msg(r.data && r.data.msg ? r.data.msg : '获取平台列表失败', { icon: 2 });
                    }
                }).catch(() => {
                    layer.close(load);
                    layer.msg('获取平台列表失败，请刷新重试', { icon: 2 });
                });
            },
            // 选了平台：显示说明；之前的查询结果属于别的平台，清掉
            tips(cid) {
                const c = this.class1.find(x => x.cid == cid);
                this.content = c && c.content != null ? String(c.content) : '';
                this.row = [];
                this.check_row = [];
            },
            courseList(rs) {
                return rs.code == 1 && Array.isArray(rs.data) ? rs.data : [];
            },
            get() {
                const info = this.userinfo.trim().replace(/\s+/g, ' ');
                if (!this.cid || !info) {
                    layer.msg('所有项目不能为空');
                    return;
                }
                if (this.busy) {
                    return;
                }
                this.busy = true;
                this.row = [];
                this.check_row = [];
                const load = layer.load(0);
                axios.post('/apiadmin.php?act=get', {
                    cid: this.cid,
                    userinfo: info,
                    hash: getENC(<?= json_encode($addsalt) ?>)
                }, { emulateJSON: true }).then(r => {
                    layer.close(load);
                    this.busy = false;
                    if (r.data && typeof r.data === 'object') {
                        this.row.push(r.data);
                    } else {
                        layer.msg('查课失败，请稍后重试', { icon: 2 });
                    }
                }).catch(() => {
                    layer.close(load);
                    this.busy = false;
                    layer.msg('服务器错误', { icon: 2 });
                });
            },
            indexOf(rs, res) {
                return this.check_row.findIndex(x => x.data === res && x.userinfo === rs.userinfo);
            },
            isChecked(rs, res) {
                return this.indexOf(rs, res) !== -1;
            },
            pick(rs, res) {
                return { userinfo: rs.userinfo, userName: rs.userName || '', data: res };
            },
            toggle(rs, res) {
                const i = this.indexOf(rs, res);
                if (i === -1) {
                    this.check_row.push(this.pick(rs, res));
                } else {
                    this.check_row.splice(i, 1);
                }
            },
            selectAll() {
                this.check_row = this.allChecked ? [] : this.courses.map(c => this.pick(c.rs, c.res));
            },
            add() {
                if (!this.check_row.length) {
                    layer.msg(this.courses.length ? '请先选择课程' : '请先查课');
                    return;
                }
                if (this.busy) {
                    return;
                }
                this.busy = true;
                const load = layer.load(0);
                axios.post('/apiadmin.php?act=add', {
                    cid: this.cid,
                    data: this.check_row
                }, { emulateJSON: true }).then(r => {
                    layer.close(load);
                    this.busy = false;
                    if (r.data && r.data.code == 1) {
                        this.row = [];
                        this.check_row = [];
                        layer.msg(r.data.msg || '提交成功', { icon: 1, time: 2000 });
                    } else {
                        layer.msg(r.data && r.data.msg ? r.data.msg : '提交失败', { icon: 2 });
                    }
                }).catch(() => {
                    layer.close(load);
                    this.busy = false;
                    layer.msg('服务器错误', { icon: 2 });
                });
            }
        },
        mounted() {
            $('#app').show();
            this.getclass();
        }
    });
    app.use(ElementPlus);
    var vm = app.mount('#app');
</script>
