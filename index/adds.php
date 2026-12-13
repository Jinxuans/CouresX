<?php
$title = '无查课交单';
require_once('head.php');
?>

<div class="layui-padding-1" id="app" style="display:none;">
    <div class="layui-card">
        <div class="layui-card-header">无查课交单</div>
        <div class="layui-card-body">
            <el-form label-width="80px" @submit.prevent>
                <el-form-item label="选择平台">
                    <el-select v-model="cid" filterable @change="tips" placeholder="请先选择平台" style="width:100%">
                        <el-option v-for="c in class1" :key="c.cid" :label="c.name + '（' + c.price + '元）'" :value="c.cid"></el-option>
                    </el-select>
                </el-form-item>
                <el-form-item label="说明" v-if="content">
                    <pre style="white-space: pre-wrap; margin: 0; line-height: 1.6;">{{ content }}</pre>
                </el-form-item>
                <el-form-item label="账号信息">
                    <el-input v-model="userinfo" type="textarea" :rows="8"></el-input>
                    <div class="layui-font-red" style="line-height: 1.8;">
                        一行一条账号信息，请务必保证课程名正确，下错不退<br>
                        格式如下：<br>
                        学校 学号 密码 课程<br>
                        手机 密码 课程
                    </div>
                </el-form-item>
                <el-form-item>
                    <button type="button" class="layui-btn layui-bg-blue" @click="add"><i class="layui-icon layui-icon-ok"></i> 立即提交</button>
                    <button type="button" class="layui-btn layui-btn-primary" @click="reset"><i class="layui-icon layui-icon-delete"></i> 清空数据</button>
                </el-form-item>
            </el-form>
        </div>
    </div>

    <div class="layui-card">
        <div class="layui-card-header">提交结果</div>
        <div class="layui-card-body">
            <div style="overflow-x: auto;">
                <table class="layui-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>平台 学校 账号 密码 课程名称</th>
                            <th>预计扣费</th>
                            <th>余额</th>
                            <th>操作时间</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="res in log.data" :key="res.id">
                            <td>{{ res.id }}</td>
                            <td>{{ res.text }}</td>
                            <td>{{ res.money }}</td>
                            <td>{{ res.smoney }}</td>
                            <td>{{ res.addtime }}</td>
                        </tr>
                        <tr v-if="!log.data.length">
                            <td colspan="5" class="layui-font-gray" style="text-align: center;">暂无记录</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <el-pagination v-if="log.last_page > 1" background layout="prev, pager, next" :page-count="log.last_page" v-model:current-page="logPage" @current-change="getlog"></el-pagination>
        </div>
    </div>
</div>

<?php include_once($root . '/index/components/footer.php'); ?>

<script>
    /* 鼠标特效 */
    var a_idx = 0;
    jQuery(document).ready(function($) {
        $("body").click(function(e) {
            var a = new Array("富强", "民主", "文明", "和谐", "自由", "平等", "公正", "法治", "爱国", "敬业", "诚信", "友善");
            var $i = $("<span />").text(a[a_idx]);
            a_idx = (a_idx + 1) % a.length;
            var x = e.pageX,
                y = e.pageY;
            $i.css({
                "z-index": 2147483647,
                "top": y - 20,
                "left": x,
                "position": "absolute",
                "font-weight": "bold",
                "color": "#ff6651"
            });
            $("body").append($i);
            $i.animate({
                "top": y - 180,
                "opacity": 0
            }, 1500, function() {
                $i.remove();
            });
        });
    });
</script>

<script>
    const app = Vue.createApp({
        data() {
            return {
                class1: [],
                cid: '',
                content: '',
                userinfo: '',
                busy: false,
                log: { data: [], current_page: 1, last_page: 0 },
                logPage: 1
            }
        },
        methods: {
            getclass() {
                const load = layer.load(0);
                axios.post('/apiadmin.php?act=getclass_pl').then(r => {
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
            // 商品说明可能来自上游，按文本显示
            tips(cid) {
                const c = this.class1.find(x => x.cid == cid);
                this.content = c && c.content != null ? String(c.content) : '';
            },
            reset() {
                this.cid = '';
                this.content = '';
                this.userinfo = '';
            },
            add() {
                if (!this.cid) {
                    layer.msg('请先选择平台');
                    return;
                }
                // 按行分割，去掉空行，行内的空格/制表符统一成单个空格
                const lines = this.userinfo.split(/\r\n|\n|\r/).map(l => l.trim().replace(/\s+/g, ' ')).filter(l => l !== '');
                if (!lines.length) {
                    layer.msg('请填写信息');
                    return;
                }
                if (this.busy) {
                    return;
                }
                layer.confirm("检测到有<b style='color:red'>" + lines.length + "</b>条账号信息，具体扣费以提交结果为准", {
                    title: '温馨提示',
                    icon: 3,
                    btn: ['确定交单', '取消']
                }, index => {
                    layer.close(index);
                    this.busy = true;
                    const load = layer.load(0);
                    axios.post('/apiadmin.php?act=add_pl', {
                        cid: this.cid,
                        userinfo: lines.join('\n')
                    }, { emulateJSON: true }).then(r => {
                        layer.close(load);
                        this.busy = false;
                        if (r.data && r.data.code == 1) {
                            this.userinfo = '';
                            layer.alert(r.data.msg, { icon: 1, title: '提交结果' });
                            this.getlog(1);
                        } else {
                            layer.alert(r.data && r.data.msg ? r.data.msg : '提交失败', { icon: 2, title: '提交结果' });
                        }
                    }).catch(() => {
                        layer.close(load);
                        this.busy = false;
                        layer.alert('服务器错误', { icon: 2 });
                    });
                });
            },
            getlog(page) {
                const load = layer.load(0);
                axios.post('/apiadmin.php?act=loglist1', { page: page }, { emulateJSON: true }).then(r => {
                    layer.close(load);
                    if (r.data && r.data.code == 1) {
                        this.log = r.data;
                        this.logPage = r.data.current_page;
                    } else {
                        layer.msg(r.data && r.data.msg ? r.data.msg : '获取提交记录失败', { icon: 2 });
                    }
                }).catch(() => {
                    layer.close(load);
                    layer.msg('获取提交记录失败', { icon: 2 });
                });
            }
        },
        mounted() {
            $('#app').show();
            this.getclass();
            this.getlog(1);
        }
    });
    app.use(ElementPlus);
    var vm = app.mount('#app');
</script>
