<?php
include('../confing/common.php');
if ($islogin != 1 || $userrow['uid'] != 1) {
    exit("<script language='javascript'>alert('权限不足')</script>");
}
require_once __DIR__ . '/../redis/supervisorctl.php';
include('components/jscss.php');
?>

<!DOCTYPE html>


<div id="monitor" style="display: none;">
    <div class="layui-panel">
        <div style="padding: 15px;">
            <h3 class="center"><i class="layui-icon layui-icon-chart"></i> 监控中心</h3>
        </div>
    </div>
    <!--device().mobile-->
    <div class="layui-panel" style="margin:5px 0;">
        <div style="padding: 10px 13px;font-size:12px;">
            8秒自动更新一次
        </div>
    </div>
    <div class="layui-panel daemon" v-if="uid && daemon">
        <div class="daemon-head">
            <b>后台进程</b>
            <el-tag :type="daemonTag.type" size="small">{{ daemonTag.text }}</el-tag>
            <span class="daemon-muted" v-if="daemon.running">pid {{ daemon.pid }}<template v-if="daemon.user"> · {{ daemon.user }}</template> · 已运行 {{ duration(daemon.now - daemon.started) }}</span>
            <span class="daemon-gap"></span>
            <el-button v-if="!daemon.running" size="small" type="primary" :loading="busy" @click="control('start')">启动</el-button>
            <el-button v-if="daemon.running && daemon.state !== 'stopping'" size="small" :loading="busy" @click="control('restart')">重启</el-button>
            <el-button v-if="daemon.running && daemon.state !== 'stopping'" size="small" type="danger" plain :loading="busy" @click="control('stop')">停止</el-button>
            <el-button v-if="daemon.state === 'stopping' && daemon.stop && daemon.stop.after === 'stop'" size="small" :loading="busy" @click="control('start')">取消停止</el-button>
            <el-button size="small" plain @click="showLog = !showLog">{{ showLog ? '收起日志' : '运行日志' }}</el-button>
        </div>
        <div class="daemon-tip" v-if="daemonTip">{{ daemonTip }}</div>
        <div class="daemon-table" v-if="daemon.workers.length || daemon.ticks.length">
            <table class="layui-table" lay-size="sm">
                <thead>
                    <tr><th>任务</th><th>状态</th><th>重启</th><th>最近一次</th></tr>
                </thead>
                <tbody>
                    <tr v-for="w in daemon.workers" :key="w.name">
                        <td>{{ w.label }} <span class="daemon-muted">{{ w.name }}</span></td>
                        <td>{{ workerStatus(w) }}</td>
                        <td>{{ w.restarts }}</td>
                        <td>{{ w.exit_at ? clock(w.exit_at) + ' ' + w.exit : '-' }}</td>
                    </tr>
                    <tr v-for="t in daemon.ticks" :key="t.name">
                        <td>{{ t.label }} <span class="daemon-muted">{{ t.name }}</span></td>
                        <td>{{ tickStatus(t) }}</td>
                        <td>-</td>
                        <td>{{ t.at ? clock(t.at) + ' ' + t.text : '-' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="daemon-config">
            <span class="daemon-muted">进程数</span>
            <label v-for="(label, key) in consumers" :key="key">{{ label }}
                <el-input-number v-model="form[key]" :min="0" :max="daemon.max_procs[key]" size="small" controls-position="right"></el-input-number>
            </label>
            <label>入队间隔
                <el-input-number v-model="form.interval" :min="10" :max="3600" size="small" controls-position="right"></el-input-number> 秒
            </label>
            <el-button size="small" type="primary" plain :loading="busy" @click="saveConfig">{{ daemon.running ? '保存并重启' : '保存' }}</el-button>
        </div>
        <pre class="daemon-log" v-if="showLog">{{ daemon.log || '暂无' }}</pre>
    </div>
    <div class="monitorBox">

        <el-collapse style="min-height:100px" v-loading="!list.length" :value='!device().mobile?[0,1,2,3]:[0]' class="layui-collapse layui-row layui-col-space2">
            <el-row>
                <el-col :xs="24" :sm="8" :md="6" v-if="list.length>0" v-for="(item,index) in list" :key="index">
                    <el-collapse-item class=" layui-colla-item" :name="index" style="margin: 0 2px 5px;">
                        <template #title>
                            <i class="layui-icon layui-icon-loading-1 layui-anim layui-anim-rotate layui-anim-loop"></i>&nbsp;{{item.type}}&nbsp;&nbsp;&nbsp;&nbsp;<font style="color:red;">监控中</font>
                        </template>
                        <div style="max-height:400px;overflow: auto;">

                            <template v-if="index==1 && !uid">
                                <pre class="layui-code code-demo" lay-options="{theme: 'dark'}" style="white-space: pre-line;">
        						    权限不足 ，不允查看
        						</pre>
                            </template>
                            <template v-else>
                                <pre class="layui-code code-demo" lay-options="{theme: 'dark'}" style="white-space: pre-line;">
                                {{item.log?item.log:'暂无'}}
                                </pre>
                            </template>

                        </div>
                    </el-collapse-item>
                </el-col>
            </el-row>
        </el-collapse>

    </div>

</div>

<script src="https://lib.baomitu.com/axios/1.6.7/axios.min.js"></script>

<?php include($root.'/index/components/footer.php'); ?>

<script>
    function device() {
        return layui.device()
    }
    
    const app = Vue.createApp({
        data(){
            return{
                uid: <?= json_encode($islogin == 1 && !empty($userrow) && (int)$userrow['uid'] === 1) ?>,
                list: [],
                daemon: null,
                consumers: <?= json_encode(SVCTL_CONSUMERS, JSON_UNESCAPED_UNICODE) ?>,
                form: {},
                busy: false,
                showLog: false,
            }
        },
        computed: {
            daemonTag() {
                const map = {
                    running: ['success', '运行中'],
                    starting: ['warning', '启动中'],
                    stopping: ['warning', this.daemon.stop && this.daemon.stop.after === 'restart' ? '重启中' : '停止中'],
                    off: ['info', '已停止'],
                    down: ['danger', '未运行'],
                };
                const [type, text] = map[this.daemon.state] || ['info', this.daemon.state];
                return { type, text };
            },
            daemonTip() {
                const d = this.daemon;
                if (d.problem) {
                    return d.problem;
                }
                if (d.state === 'stopping') {
                    const what = d.stop && d.stop.after === 'restart' ? '重启' : '停止';
                    const left = d.stop && d.stop.deadline_at ? Math.max(0, d.stop.deadline_at - d.now) : d.stop_wait;
                    if (!d.pending.length) {
                        return `正在${what}，即将完成。`;
                    }
                    return `正在${what}：等待 ${d.pending.length} 个任务做完当前工作（${d.pending.join('、')}），最长再等 ${left} 秒，超时会被强制结束；期间不再处理新任务。`;
                }
                if (d.state === 'starting' && d.strays) {
                    return `启动中：正在等待 ${d.strays} 个残留进程做完手头的任务。`;
                }
                if (d.state === 'down') {
                    return '未运行：下一次网页请求会自动拉起（两次尝试至少间隔 30 秒），也可以点「启动」；失败原因见运行日志。';
                }
                if (d.state === 'off') {
                    return '已在后台停止，网站不会自动拉起，点「启动」恢复。';
                }
                return '';
            },
        },
        mounted() {
            const _this = this;
            $("#monitor").ready(()=>{
                $("#monitor").show();
                _this.fetchMonitor();
                setInterval(this.fetchMonitor, 8000);
            })
        },
        methods: {
            device() {
                return layui.device()
            },
            fetchMonitor: function() {
                const _this = this;
                if (_this.uid) {
                    _this.fetchDaemon();
                }
                axios.get('/redis/monitor.php')
                    .then(function(response) {
                        _this.list = response.data
                    })
                    .catch(function(error) {
                        layer.msg('数据加载失败！');
                        console.error('Error fetching monitor data:', error);
                    });
            },
            fetchDaemon() {
                axios.get('/redis/monitor.php', { params: { act: 'daemon' } })
                    .then(r => this.setDaemon(r.data.data))
                    .catch(error => console.error('Error fetching daemon status:', error));
            },
            setDaemon(data) {
                if (!data) {
                    return;
                }
                this.daemon = data;
                if (!Object.keys(this.form).length) {
                    this.form = Object.assign({}, data.config);
                }
            },
            post(op, body) {
                this.busy = true;
                return axios.post('/redis/monitor.php?act=daemon&op=' + op, body || new URLSearchParams(), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                })
                    .then(r => {
                        layer.msg(r.data.msg || (r.data.code === 1 ? '完成' : '失败'));
                        this.setDaemon(r.data.data);
                    })
                    .catch(() => layer.msg('请求失败'))
                    .finally(() => {
                        this.busy = false;
                    });
            },
            control(op) {
                if (op === 'start') {
                    this.post(op);
                    return;
                }
                const wait = this.daemon.stop_wait;
                const text = op === 'stop'
                    ? `停止后不再安排和同步订单，网站也不会自动拉起。会等正在执行的任务（包括进行中的上游请求）做完再退出，最长等 ${wait} 秒，超时强制结束。确定停止？`
                    : `重启会先等正在执行的任务（包括进行中的上游请求）做完，最长等 ${wait} 秒，超时强制结束，然后重新启动；等待期间不再处理新任务。确定重启？`;
                layer.confirm(text, index => {
                    layer.close(index);
                    this.post(op);
                });
            },
            saveConfig() {
                const body = new URLSearchParams();
                // 清空的输入框不提交，服务端保留原值
                Object.keys(this.form).forEach(key => {
                    const v = this.form[key];
                    if (v !== null && v !== undefined && v !== '') {
                        body.append(key, v);
                    }
                });
                const submit = () => this.post('config', body).then(() => {
                    this.form = Object.assign({}, this.daemon.config);
                });
                if (!this.daemon.running) {
                    submit();
                    return;
                }
                layer.confirm(
                    `保存后会重启后台任务：先通知所有任务停止，等正在执行的任务（包括进行中的上游请求）做完，最长等 ${this.daemon.stop_wait} 秒，超时强制结束，再按新配置重新启动；等待期间不再处理新任务。确定保存并重启？`,
                    index => {
                        layer.close(index);
                        submit();
                    }
                );
            },
            workerStatus(w) {
                const stopping = this.daemon.state === 'stopping';
                if (w.pid) {
                    return (stopping ? '等待当前任务做完 · pid ' : '运行中 · pid ') + w.pid;
                }
                return stopping ? '已退出' : '等待重启';
            },
            tickStatus(t) {
                if (t.pid && this.daemon.state === 'stopping') {
                    return '执行中，等待结束 · pid ' + t.pid;
                }
                return '每 ' + this.daemon.interval + ' 秒';
            },
            duration(sec) {
                sec = Math.max(0, sec | 0);
                const d = Math.floor(sec / 86400), h = Math.floor(sec % 86400 / 3600), m = Math.floor(sec % 3600 / 60);
                return d ? `${d}天${h}小时` : h ? `${h}小时${m}分` : m ? `${m}分${sec % 60}秒` : `${sec}秒`;
            },
            clock(ts) {
                const t = new Date(ts * 1000), p = n => String(n).padStart(2, '0');
                return `${p(t.getMonth() + 1)}-${p(t.getDate())} ${p(t.getHours())}:${p(t.getMinutes())}:${p(t.getSeconds())}`;
            },
        }
    })
    
    // -----------------------------
    app.use(ElementPlus)
    for (const [key, component] of Object.entries(ElementPlusIconsVue)) {
        app.component(key, component)
    }
    var vm = app.mount('#monitor');
    // -----------------------------
</script>
<style>
    #monitor {
        min-height: 100vh;
        margin: 10px;
    }

    .monitorBox {
        background: #fff;
    }

    .daemon {
        margin: 5px 0;
        padding: 10px 13px;
    }

    .daemon-head,
    .daemon-config {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    .daemon-head .el-button + .el-button {
        margin-left: 0;
    }

    .daemon-gap {
        flex: 1;
    }

    .daemon-muted {
        color: #999;
        font-size: 12px;
    }

    .daemon-tip {
        margin-top: 6px;
        color: #ff5722;
        font-size: 12px;
    }

    .daemon-table {
        overflow-x: auto;
    }

    .daemon-table .layui-table {
        margin: 8px 0 0;
    }

    .daemon-config {
        margin-top: 8px;
        font-size: 13px;
    }

    .daemon-config .el-input-number {
        width: 90px;
    }

    .daemon-log {
        margin: 8px 0 0;
        max-height: 320px;
        overflow: auto;
        padding: 10px;
        background: #1e1e1e;
        color: #ddd;
        font-size: 12px;
        white-space: pre-wrap;
        word-break: break-all;
    }

    .layui-collapse {
        border: 0;
    }

    .el-collapse-item {
        margin: 0 0 10px;
        border: 1px solid #ebeef5;
        border-top: 1px solid #ebeef5 !important;
    }

    .el-collapse-item__header {
        padding: 0 5px;
    }

    .el-collapse-item__content {
        padding-bottom: 0;
    }

    @media screen and (min-width: 768px) {
        .layui-col-sm3 {
            width: 24% !important;
        }
    }
</style>