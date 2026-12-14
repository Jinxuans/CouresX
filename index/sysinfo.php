<?php
$title = '系统信息与更新';
require_once('head.php');

if ($islogin != 1 || $userrow['uid'] != 1) {
    alert("您的账号无权限！", "index.php");
    exit();
}
?>

<style>
    .sys-plan li {
        list-style: disc;
        margin-left: 18px;
        line-height: 1.9;
        word-break: break-all;
    }

    .sys-errors {
        margin: 10px 0 0;
        padding: 8px 12px;
        border: 1px solid var(--el-color-danger-light-5, #fab6b6);
        border-radius: 4px;
        color: var(--el-color-danger, #f56c6c);
        white-space: pre-wrap;
        word-break: break-all;
    }
</style>

<div class="layui-padding-1" id="sysinfo" style="display:none;">
    <div class="layui-card">
        <div class="layui-card-header">系统信息</div>
        <div class="layui-card-body">
            <div v-if="loading" class="layui-font-gray">加载中...</div>
            <div v-else-if="loadError" class="layui-font-red">
                {{ loadError }} <a href="javascript:;" class="layui-font-blue" @click="load">重试</a>
            </div>
            <table v-else class="layui-table" lay-size="sm" style="margin:0;">
                <colgroup>
                    <col width="140">
                    <col>
                </colgroup>
                <tbody>
                    <tr>
                        <td>程序版本</td>
                        <td>{{ info.app_version }}</td>
                    </tr>
                    <tr>
                        <td>数据库结构版本</td>
                        <td>
                            {{ info.db_schema }}
                            <span v-if="info.db_schema < info.code_schema" class="layui-font-orange">（代码要求 {{ info.code_schema }}，需要升级）</span>
                            <span v-else class="layui-font-green">（已是最新）</span>
                        </td>
                    </tr>
                    <tr>
                        <td>PHP 版本</td>
                        <td>{{ info.php }}</td>
                    </tr>
                    <tr>
                        <td>MySQL 版本</td>
                        <td>{{ info.mysql }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="layui-card" v-if="!loading && !loadError">
        <div class="layui-card-header">数据库升级</div>
        <div class="layui-card-body">
            <template v-if="info.plan.length">
                <p>拉取新代码后，数据库还有下面这些变更没有执行：</p>
                <ul class="sys-plan">
                    <li v-for="(item, i) in info.plan" :key="i">{{ item }}</li>
                </ul>
                <p class="layui-font-gray layui-font-12" style="margin:8px 0;">
                    可以重复执行，已完成的步骤会跳过，不会删除数据。数据多时加索引、整理旧数据要花一些时间，建议在访问少的时候执行；
                    数据很多或页面执行超时的话，在站点根目录运行 <code>php upgrade.php</code>，效果相同。
                </p>
                <button type="button" class="layui-btn layui-btn-sm" :class="{'layui-btn-disabled': upgrading}" :disabled="upgrading" @click="upgrade">
                    {{ upgrading ? '升级中，请勿关闭页面...' : '执行数据库升级' }}
                </button>
            </template>
            <p v-else class="layui-font-green">数据库已是最新，没有待执行的变更。</p>
            <div v-if="errors.length" class="sys-errors">{{ errors.join('\n') }}</div>
        </div>
    </div>
</div>

<?php include($root . '/index/components/footer.php'); ?>

<script>
    const app = Vue.createApp({
        data() {
            return {
                loading: true,
                loadError: '',
                info: { plan: [] },
                upgrading: false,
                errors: [],
            }
        },
        mounted() {
            document.getElementById('sysinfo').style.display = '';
            this.load();
        },
        methods: {
            load() {
                this.loading = true;
                this.loadError = '';
                axios.post('/apiadmin.php?act=sys_info', {}, { emulateJSON: true }).then(r => {
                    if (r.data && r.data.code == 1) {
                        this.info = r.data.data;
                    } else {
                        this.loadError = (r.data && r.data.msg) || '读取系统信息失败';
                    }
                }).catch(() => {
                    this.loadError = '网络错误，读取系统信息失败';
                }).finally(() => {
                    this.loading = false;
                });
            },
            upgrade() {
                if (this.upgrading) {
                    return;
                }
                layer.prompt({
                    title: '请输入管理二验密码',
                    formType: 1
                }, (pass2, index) => {
                    layer.close(index);
                    this.upgrading = true;
                    this.errors = [];
                    const load = layer.load(0);
                    axios.post('/apiadmin.php?act=sys_upgrade', { pass2: pass2 }, { emulateJSON: true }).then(r => {
                        if (r.data && r.data.code == 1) {
                            layer.msg(r.data.msg || '数据库升级完成', { icon: 1 });
                        } else {
                            layer.msg((r.data && r.data.msg) || '数据库升级失败', { icon: 2 });
                            this.errors = (r.data && Array.isArray(r.data.errors)) ? r.data.errors : [];
                        }
                    }).catch(() => {
                        // 请求断开不代表升级停了：服务端忽略断开继续执行，稍后刷新看结果
                        layer.msg('请求中断，升级可能仍在后台执行，请稍后刷新本页查看结果', { icon: 0, time: 5000 });
                    }).finally(() => {
                        layer.close(load);
                        this.upgrading = false;
                        this.load();
                    });
                });
            },
        },
    });
    app.use(ElementPlus);
    app.mount('#sysinfo');
</script>
