<?php
$title = '工单系统';
require_once('head.php');
?>
<style>
    .liclass {
        font-size: 14px;
        text-indent: 2em;
        margin: 5px;
    }

    .null {
        font-size: 18px;
        text-align: center;
    }

    .infinite {
        animation-duration: 1.5s;
        animation-iteration-count: infinite;
    }
</style>

<div class="layui-padding-1" id="gdlist" style="display: none;">

    <!--提交工单版块-->
    <div class="" id="tjgdID" style="display:none;padding:10px;">
        <div class="">
            <span style="color:dodgerblue;text-indent:2em">
                1，反馈问题时务必按格式反馈！否则将不会处理！</span><br>
            <span style="color:red;text-indent:2em">
                2，订单问题请填写清楚有问题的订单ID，账号密码课程，
                以及有什么问题，尽量简洁清楚！</span><br><br>

            <el-form ref="form" :model="form" label-width="80px" :rules="rules">
                <el-form-item label="工单分类">
                    <el-select v-model="form.region" placeholder="请选择.." :teleported="false" :popper-append-to-body="false" style="width:180px;">
                        <el-option label="申请收录" value="申请收录"></el-option>
                        <el-option label="订单问题" value="订单问题"></el-option>
                        <el-option label="充值问题" value="充值问题"></el-option>
                        <el-option label="代理问题" value="代理问题"></el-option>
                        <el-option label="提出意见" value="提出意见"></el-option>
                        <el-option label="bug反馈" value="bug反馈"></el-option>
                    </el-select>
                </el-form-item>

                <el-form-item label="工单标题" prop="title">
                    <el-input v-model="form.title"></el-input>
                </el-form-item>

                <el-form-item label="工单内容">
                    <el-input type="textarea" :autosize="{ minRows: 6, maxRows: 10}" v-model="form.content" placeholder="请按照格式填写！"></el-input>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="submit">提交工单</el-button>
                    <!--<el-button @click="show = !show">取消</el-button>-->
                </el-form-item>
            </el-form>
        </div>
    </div>
    <!--提交工单版块-->

    <div class="col-sm-12">
        <div>
            <div class="clearfix layui-panel layui-padding-1">
                <div class="panel-heading font-bold " style="border-top-left-radius: 8px; border-top-right-radius: 8px;">工单提交
                    <button type="button" class="layui-btn layui-bg-blue layui-btn-sm" style="margin-left:10px;" @click="tjgdID_open">提交工单</button>
                </div>

            </div>

            <div class="text item layui-panel">

                <!--工单列表模块-->
                <div class="table-responsive" lay-size="sm" v-if="show==false">
                    <el-table ref="multipleTable" :data="order" size="small" empty-text="啊哦！一条工单都没有哦！" highlight-current-row border>

                        <el-table-column label="主控" width="100" align="center">
                            <template #default="scope">

                                <el-dropdown split-button type="primary" size="small" @click.stop="commandvalue({gid:scope.row.gid,type:'hf'},scope.row)">
                                    {{/已完结|忽略/i.test(scope.row.state)?'查看':'回复'}}
                                    <template #dropdown>
                                        <el-dropdown-menu>
                                            <el-dropdown-item :disabled="/已完结|忽略/i.test(scope.row.state)" @click="commandvalue({gid:scope.row.gid,type:'wj'})">
                                                <p style="margin: 0;">
                                                    {{/已完结/i.test(scope.row.state)?'已':''}}完结
                                                </p>
                                            </el-dropdown-item>
                                            <?php if($userrow["uid"] == 1){ ?>
                                                <el-dropdown-item :disabled="/已完结|忽略/i.test(scope.row.state)" @click="commandvalue({gid:scope.row.gid,type:'bcl'})">
                                                    <p style="margin: 0;">
                                                        {{/忽略/i.test(scope.row.state)?'已忽略':'忽略'}}
                                                    </p>
                                                </el-dropdown-item>
                                                <el-dropdown-item @click="shan(scope.row.gid)">
                                                    <p style="margin: 0;">
                                                        删除
                                                    </p>
                                                </el-dropdown-item>
                                            <?php } ?>
                                        </el-dropdown-menu>
                                    </template>
                                </el-dropdown>

                            </template>
                        </el-table-column>
                        <el-table-column property="status" label="状态" width="80" align="center">
                            <template #default="scope">
                                <el-tag size="small" v-if="scope.row.state=='待回复'" effect="plain">{{scope.row.state}}</el-tag>
                                <el-tag type="success" size="small" v-else-if="scope.row.state=='已回复'" effect="plain">{{scope.row.state}}</el-tag>
                                <el-tag type="info" size="small" v-else-if="scope.row.state=='已关闭'" effect="plain">{{scope.row.state}}</el-tag>
                                <el-tag type="danger" size="small" v-else-if="scope.row.state=='已驳回'" effect="plain">{{scope.row.state}}</el-tag>
                                <el-tag type="warning" size="small" v-else="" effect="plain">{{scope.row.state}}</el-tag>
                            </template>
                        </el-table-column>
                        <?php if ($userrow['uid'] == 1) { ?>
                            <!--<el-table-column property="uid" label="UID" width="50"></el-table-column>-->

                        <?php } ?>

                        <el-table-column property="region" label="分类" width="80" show-overflow-tooltip></el-table-column>
                        <el-table-column property="title" label="标题" show-overflow-tooltip></el-table-column>


                        <el-table-column property="addtime" label="添加时间" width="160">
                            <template #default="scope">
                                {{new_date(scope.row.addtime, 'yyyy-MM-dd HH:mm:ss')}}
                            </template>

                        </el-table-column>

                        <el-table-column property="gid" label="ID" width="58" align="center"></el-table-column>
                    </el-table>

                    <div id="huifu_id" style="display: none;height: 100%;">
                        <!--{{now_gongdan.gid}}-->
                        <!--{{now_gongdan.answer}}-->
                        <div style="display: flex; flex-direction: column; height: 100%;">
                            <ul class="layui-padding-3" style="flex: 1; overflow: auto; overflow-y: auto;" id="huifuT_content_id">
                                <li v-for="(item,index) in now_gongdan.answer" :key="index" style="display: inline-block; width: 100%;margin-bottom: 10px;" :style="{textAlign:isMine(item)?'right':'left'}">
                                    <div style="margin : 0 0 2px;">
                                        {{isMine(item) ? '我' : (item.uid === '1' ? '官方' : '用户')}}
                                    </div>
                                    <div style="display: inline-block; border-radius: 10px; padding: 10px; text-align: left; max-width: 70%;position: relative;" :class="isMine(item)?'layui-bg-green':'layui-bg-blue'">
                                        <i v-if="!isMine(item)" class="layui-edge layui-edge-top" style="left: 3px; top: -9px; position: absolute; border-bottom-color: #1e9fff;"></i>
                                        <i v-else class="layui-edge layui-edge-top" style="right: 3px; top: -9px; position: absolute; border-bottom-color: #16baaa;"></i>
                                        <span style="white-space: pre-line; word-wrap: break-word;">{{ item.content }}</span>
                                    </div>
                                    <div style="font-size: 12px; color: #bbb; padding-left: 5px;">
                                        {{ new_date(item.time)}}
                                    </div>
                                </li>
                            </ul>

                            <div class="layui-input-group layui-form">
                                <div class="ban" style="position: absolute; top: -20px; right: 15px; z-index: 1; font-size: 12px;scale: .8;">
                                    {{ huifugongdan_t.length }} 字
                                </div>
                                <div v-if="now_gongdan_new_answer_count" @click="huifuT_content_id_scrollTop_bottom();now_gongdan_new_answer_count=0;" class="animate__animated animate__flipInY infinite" style="position: absolute; top: -30px; right: 90px; z-index: 1; font-size: 12px;scale: .8; cursor: pointer;">
                                    <i class="fa-solid fa-location-pin" style="font-size: 30px;"></i>
                                    <span style="color: rgb(255, 255, 255); position: absolute; left: 50%; top: 50%; transform: translate(-50%, -60%); z-index: 1;">
                                        {{now_gongdan_new_answer_count}}
                                    </span>
                                </div>
                                <textarea :disabled="/已完结|忽略/i.test(now_gongdan.state)" rows="1" name="" placeholder="请输入消息..." v-model="huifugongdan_t" class="layui-textarea" style="resize: none; overflow: auto; min-height: 40px;" lay-affix="clear"></textarea>
                                <div class="layui-btn layui-bg-blue  layui-btn-sm" style="cursor: pointer;" @click="huifugongdan">
                                    <i class="layui-icon layui-icon-release"></i>
                                </div>
                            </div>
                        </div>
                    </div>


                </div>
                <!--工单列表模块-->

            </div>
        </div>
    </div>
</div>

<script type="text/javascript" src="assets/LightYear/js/main.min.js"></script>
<script src="assets/js/aes.js"></script>


<script>
    const app = Vue.createApp({
        data() {
            return {
                getorder_ok: false,
                uid: '<?= $userrow['uid'] === '1' ? true : false; ?>',
                myuid: <?= json_encode((string)$userrow['uid']) ?>,
                sending: false,
                row: null,
                show: false,
                ddsize: 'small',
                order: [],
                list: {
                    region: '',
                    title: '',
                    content: '',
                    answer: ''
                },
                form: {
                    title: '',
                    content: '',
                    region: '',
                },
                rules: {
                    region: [{
                        required: true,
                        message: '必填！',
                        trigger: 'blur'
                    }],
                    title: [{
                        required: true,
                        message: '必填！',
                        trigger: 'blur'
                    }],
                    content: [{
                        required: true,
                        message: '必填！',
                        trigger: 'blur'
                    }]
                },
                huifugongdan_t: '',
                now_gongdan: {
                    state: '',
                    gid: '',
                    answer: [],
                    uid: '',
                    time: 0,

                },
                now_gongdan_new_answer_count: 0,
                now_gongdan_get_timer: null,
            }
        },
        mounted() {
            const _this = this;
            _this.get();
            if (_this.getUrlParams().region) {
                $(document).ready(function() {
                    setTimeout(() => {
                        vm.tjgdID_open();
                    }, 300)
                })
                _this.form.region = _this.getUrlParams().region;
            }
        },
        methods: {
            tjgdID_open() {
                layui.use(function() {
                    layer.open({
                        id: 'tjgdID',
                        type: 1,
                        title: '提交工单',
                        area: ['360px'],
                        hideOnClose: true,
                        content: $("#tjgdID")
                    })
                })
            },
            new_date(time, type = "yyyy-MM-dd HH:mm:ss") {
                return layui.util.toDateString(time, type)
            },
            now_gongdan_get0(command) {
                const _this = this;

                // 定时器实现获取最新消息
                _this.now_gongdan_get(command, 1);
                _this.now_gongdan_get_timer = setInterval(() => {
                    _this.now_gongdan_get(command);
                }, 1500)

                // 监控当前滚动高度，若不为最下方，则获取到新消息后依然为当前滚动位置
                $('#huifuT_content_id').off('scroll').on('scroll', function() {
                    var scrollTopValue = $(this).scrollTop();
                    let scrollTop_height = 0;

                    $('#huifuT_content_id').find('li').each(function() {
                        scrollTop_height += $(this).outerHeight(true);
                    });


                    if (scrollTopValue - scrollTop_height > -410) {
                        _this.now_gongdan_new_answer_count = 0;
                    }
                });

            },
            // 转义后再拼进 layer 标题等 HTML 字符串
            esc(s) {
                return String(s === undefined || s === null ? '' : s)
                    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
            },
            // 是否是当前登录用户自己发的消息
            isMine(item) {
                return String(item.uid) === String(this.myuid);
            },
            // 把工单 content 解析成消息列表：每条 `正文ô发送人uid∫毫秒时间戳^`
            // 缺少 `∫` 的消息按工单创建人、创建时间处理
            parseContent(ticket) {
                const list = [];
                const segs = String(ticket.content || '').split('^');
                for (let i = 0; i < segs.length; i++) {
                    const seg = segs[i];
                    if (!seg) continue;
                    const p = seg.lastIndexOf('ô');
                    let text = seg;
                    let uid = String(ticket.uid);
                    let time = ticket.addtime;
                    if (p !== -1) {
                        text = seg.slice(0, p);
                        const meta = seg.slice(p + 1);
                        const q = meta.indexOf('∫');
                        if (q !== -1) {
                            uid = meta.slice(0, q);
                            time = meta.slice(q + 1);
                        } else if (meta) {
                            time = meta;
                        }
                    }
                    list.push({
                        content: text,
                        uid: uid,
                        time: time
                    });
                }
                return list;
            },
            // 获取单个工单的信息
            now_gongdan_get(command, first) {
                const _this = this;


                let scrollTop_height = 0;
                $('#huifuT_content_id').find('li').each(function() {
                    scrollTop_height += $(this).outerHeight(true);
                });
                let TopValue = $('#huifuT_content_id').scrollTop() - scrollTop_height;

                // 先清理（gid 是轮询和发送回复的key、answer 是已有消息，不能清）
                for (let i in _this.now_gongdan) {
                    if (i === 'answer' || i === 'gid') {} else {
                        _this.now_gongdan[i] = '';
                    }
                }

                if (first) {
                    _this.now_gongdan_new_answer_count = 0;
                }

                const cur_gd = _this.row.data.find(r => r.gid === command.gid);
                if (!cur_gd) {
                    return;
                }
                _this.now_gongdan.state = cur_gd.state;
                _this.now_gongdan.title = cur_gd.title;
                _this.now_gongdan.region = cur_gd.region;
                // var load = layer.load();
                data = {
                    list: _this.list
                };
                axios.post("/gd.php?act=gdlist", data, {
                    emulateJSON: true
                }).then((r) => {
                    // layer.close(load);
                    // 已经切到别的工单（或关闭了弹窗）时，丢弃这次迟到的响应
                    if (_this.now_gongdan.gid !== command.gid) {
                        return;
                    }
                    if (r.data.code == 1) {
                        _this.row = r.data;
                        _this.order = [];
                        for (var i = 0; r.data.data.length > i; i++) {
                            _this.order[i] = r.data.data[i];
                        }
                        _this.getorder_ok = true;
                        const this_gd = _this.row.data.find(r => r.gid === command.gid);
                        if (!this_gd) {
                            return;
                        }

                        _this.now_gongdan.state = this_gd.state;
                        _this.now_gongdan.region = this_gd.region;
                        _this.now_gongdan.title = this_gd.title;
                        // 消息只增不减，已有的按位置对应，只追加新增的；内容变短（被整体替换）时重建
                        const msgs = _this.parseContent(this_gd);
                        if (msgs.length < _this.now_gongdan.answer.length) {
                            _this.now_gongdan.answer = msgs;
                        } else {
                            for (let i = _this.now_gongdan.answer.length; i < msgs.length; i++) {
                                _this.now_gongdan.answer.push(msgs[i]);
                                if (!first) {
                                    _this.now_gongdan_new_answer_count++;
                                    if (!_this.isMine(msgs[i])) {
                                        audioPlay();
                                    }
                                }
                            }
                        }

                        if (first) {
                            _this.huifuT_content_id_scrollTop_bottom();
                        }

                        if (TopValue > -410) {
                            setTimeout(() => {
                                $('#huifuT_content_id').scrollTop($('#huifuT_content_id')[0].scrollHeight);
                                _this.now_gongdan_new_answer_count = 0;
                            }, 0)
                        }

                    } else {
                        layer.msg(r.data.msg, {
                            icon: 2
                        });
                    }
                });

            },
            huifuT_content_id_scrollTop_bottom() {
                const _this = this;
                let scrollTop_height = 0;
                setTimeout(() => {
                    $('#huifuT_content_id').find('li').each(function() {
                        scrollTop_height += $(this).height();
                    });

                    $('#huifuT_content_id').scrollTop(scrollTop_height + 5000)
                }, 0)
            },
            huifugongdan_open(command) {
                const _this = this;
                // 换一张工单：清掉上一张的消息、输入框和定时器，gid 立即指向当前工单
                clearInterval(_this.now_gongdan_get_timer);
                _this.now_gongdan.answer = [];
                _this.now_gongdan.gid = command.gid;
                _this.huifugongdan_t = '';
                _this.now_gongdan_get0(command);
                layui.use(function() {
                    layer.open({
                        id: 'huifugongdan_layui',
                        hideOnClose: false,
                        type: 1,
                        closeBtn: 1,
                        shade: .6, // 不显示遮罩
                        area: ['360px', '500px'],
                        title: `<span class="el-tag el-tag--info el-tag--light"><span class="el-tag__content">${_this.esc(_this.now_gongdan.state)}</span></span><font>【${_this.esc(_this.now_gongdan.region)}】</font>` + _this.esc(_this.now_gongdan.title),
                        content: $('#huifu_id'),
                        scrollbar: false,
                        end() {
                            clearInterval(_this.now_gongdan_get_timer);
                        },
                    });

                })
            },
            // 回复单个工单
            huifugongdan() {
                const _this = this;
                if(/已完结|忽略/i.test(_this.now_gongdan.state)){
                    _this.$message.error(`当前工单${_this.now_gongdan.state}，不支持回复！`);
                    return;
                }
                if (!_this.now_gongdan.gid) {
                    layer.msg('工单未加载完成，请稍后再试');
                    return;
                }
                if (_this.sending) {
                    return;
                }
                if (_this.huifugongdan_t) {
                    var load = layer.load();
                    _this.sending = true;
                    // 回复人由服务端按登录状态确定，不再提交 uid
                    axios.post("/gd.php?act=answer", {
                        gid: _this.now_gongdan.gid,
                        answer: _this.huifugongdan_t,
                    }).then(r=> {
                        layer.close(load);
                        _this.sending = false;
                        if (r.data.code == 1) {
                            _this.huifugongdan_t = '';
                            _this.now_gongdan_get({
                                gid: _this.now_gongdan.gid
                            });
                            _this.$message.success(r.data.msg);
                            // vm.get();
                        } else {
                            _this.$message.error(r.data.msg);
                        }
                    }).catch(() => {
                        layer.close(load);
                        _this.sending = false;
                        _this.$message.error('网络异常，请稍后重试');
                    });
                } else {
                    layer.msg('请输入消息')
                }

            },
            commandvalue(command,row) {
                const _this = this;
                console.log(command)
                //工单回复
                if (command.type == 'hf') {
                    _this.huifugongdan_open(command);
                }
                //完结工单
                if (command.type == 'wj') {
                    var load = layer.load();
                    axios.post("/gd.php?act=wjgd", {
                        gid: command.gid
                    }).then(r=> {
                        layer.close(load);
                        if (r.data.code == 1) {
                            _this.$message.success(r.data.msg);
                            vm.get();
                        } else {
                            _this.$message.error(r.data.msg);
                        }
                    });
                }
                //关闭工单
                if (command.type == 'gb') {
                    var load = layer.load();
                    axios.post("/gd.php?act=gbgd", {
                        gid: command.gid
                    }).then(r => {
                        layer.close(load);
                        if (r.data.code == 1) {
                            _this.$message.success(r.data.msg);
                            vm.get();
                        } else {
                            _this.$message.error(r.data.msg);
                        }
                    });
                }
                //不处理工单
                if (command.type == 'bcl') {
                    var load = layer.load();
                    axios.post("/gd.php?act=bclgd", {
                        gid: command.gid
                    }).then(r => {
                        layer.close(load);
                        if (r.data.code == 1) {
                            _this.$message.success(r.data.msg);
                            vm.get();
                        } else {
                            _this.$message.error(r.data.msg);
                        }
                    });
                }
            },

            //获取工单列表
            get: function() {
                const _this = this;
                var load = layer.load();
                data = {
                    list: _this.list
                };
                axios.post("/gd.php?act=gdlist", data, {
                    emulateJSON: true
                }).then(function(r) {
                    layer.close(load);
                    if (r.data.code == 1) {
                        _this.row = r.data;
                        _this.order = [];
                        if (r.data.data) {
                            for (var i = 0; r.data.data.length > i; i++) {
                                _this.order[i] = r.data.data[i];
                            }
                        }
                        $('#gdlist').show()
                    } else {
                        layer.msg(r.data.msg, {
                            icon: 2
                        });
                    }
                });
            },
            //提交工单
            submit: function() {
                const _this = this;
                var loading = layer.load();
                axios.post("/gd.php?act=addgd", {
                    title: _this.form.title,
                    region: _this.form.region,
                    content: _this.form.content,
                }).then(r => {
                    layer.close(loading);
                    if (r.data.code == 1) {
                        _this.$message.success("提交成功");
                        _this.get();
                        // 		_this.show = !_this.show;
                        layer.closeAll()
                    } else {
                        _this.$message.error(r.data.msg);
                    }
                });
            },
            //删除工单
            shan: function(gid) {
                const _this = this;
                layer.confirm('是否删除该工单？', {
                    icon: 3
                }, function(index) {
                    var loading = layer.load();
                    axios.post("/gd.php?act=shan", {
                        gid: gid
                    }).then(r=> {
                        layer.close(loading);
                        if (r.data.code == 1) {
                            _this.$message.success(r.data.msg);
                            // 			window.location.href = ""
                            _this.get();
                            layer.close(index);
                        } else {
                            _this.$message.error(r.data.msg);
                        }
                    });
                }, function() {});
            },
            getUrlParams: function() {
                var params = {};
                var regex = /[?&]([^=#]+)=([^&#]*)/g;
                var match;

                while ((match = regex.exec(location.href)) !== null) {
                    var paramName = decodeURIComponent(match[1]);
                    var paramValue = decodeURIComponent(match[2]);
                    params[paramName] = paramValue;
                }

                return params;
            }

        },
    })
    // -----------------------------
    app.use(ElementPlus)
    for (const [key, component] of Object.entries(ElementPlusIconsVue)) {
        app.component(key, component)
    }
    var vm = app.mount('#gdlist');
    // -----------------------------
</script>