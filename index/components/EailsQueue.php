<?php
include_once('../../confing/common.php');
// 控制权限：只有站长(uid 1)登录后可看，其他情况一律当 404
if ($islogin != 1 || $userrow['uid'] != "1") {
    http_response_code(404);
    exit();
}
include_once('jscss.php');

?>

<div id="EailsQueue" class="layui-padding-2 layui-font-red" style="display:none;">
	<div v-if="!emailsListGetStatus" class="layui-font-12 layui-font-blue">
		获取中...
	</div>
	<div v-else>
		<div class="layui-font-14 layui-font-green" v-if="!emailsList.length">
			无待发送的邮件
		</div>
		<div v-else>
			<button class="layui-btn layui-btn-xs layui-bg-red" @click="emailsListClean"
				style="margin-bottom: 5px; float: right;">清理</button>
			<table class="layui-table" lay-size="sm" style="margin: 0;">
				<thead>
					<th>
						类型
					</th>
					<th>
						状态
					</th>
					<th>
						接收人
					</th>
					<th>
						内容
					</th>
					<th>
						备注
					</th>
					<th>
						进程
					</th>
					<th>
						创建时间
					</th>
				</thead>
				<tbody>
					<tr v-for="(item,index) in emailsList" :key="index">
					    
						<td style="width: 50px;minWidth: 50px">
							{{ item.type }}
						</td>
						<td style="width: 50px; min-width: 50px;">
							{{ statusText(item.status) }}
						</td>
						<td style="width: 140px">
							{{ item.j }}
						</td>
						<td  style="minWidth: 180px">
							<div style="width: 80px; white-space: nowrap; overflow-x: hidden; text-overflow: ellipsis;">
								{{ item.f_t }}
							</div>
						</td>
						<td style="width: 120px; min-width: 120px;">
							{{ item.status_t?item.status_t:'无' }}
						</td>
						<td style="width: 50px; min-width: 50px;">
							{{ item.cpid }}
						</td>
						<td style="width: 140px;min-width: 140px;">
							{{ item.addtime }}
						</td>
						
					</tr>
				</tbody>
			</table>
		</div>
	</div>
</div>

<script>
    const app = Vue.createApp({
        data(){
            return{
    			emailsList: [],
    			emailsListGetStatus: false,
    			emailsListGetTimer: null,
    			emailsListGetLoading: false,
            }
        },
		mounted() {
			const _this = this;
			
            let loadIndex = layer.load(0);
              $("#EailsQueue").ready(()=>{
                  layer.close(loadIndex);
                  $("#EailsQueue").show();
                  _this.emailsListGet();
			        _this.emailsListGetTimer = setInterval(_this.emailsListGet, 3000);
              })
             
		},
		beforeUnmount() {
			clearInterval(this.emailsListGetTimer);
		},
		methods: {
			// 邮件状态：0 等待发送，2 发送中，1 已发送，-1/-2 发送失败等待重试，-3 已放弃（不再重试）
			statusText(status) {
				switch (String(status)) {
					case '0':
						return '等待发送';
					case '2':
						return '发送中';
					case '1':
						return '已发送';
					case '-1':
					case '-2':
						return '发送失败，等待重试';
					case '-3':
						return '发送失败，已放弃';
					default:
						return '未知(' + status + ')';
				}
			},
			emailsListGet() {
				const _this = this;
				// 上一次请求还没回来就不重复请求
				if (_this.emailsListGetLoading) {
					return;
				}
				_this.emailsListGetLoading = true;
				let loadIndex = !_this.emailsListGetStatus ? layer.load(0) : 0;
				$.post("/apiadmin.php?act=emailsListGet", {}, {
					emulateJSON: true
				}).then(r => {
					_this.emailsListGetLoading = false;
					layer.close(loadIndex);
					_this.emailsListGetStatus = true;
					if (r.code === 1) {
						_this.emailsList = r.data;
					} else {
						layer.msg('获取失败');
					}
				}, () => {
					_this.emailsListGetLoading = false;
					layer.close(loadIndex);
					_this.emailsListGetStatus = true;
				})
			},
			emailsListClean: function () {
				const _this = this;
				let loadIndex = layer.msg('清理中', {
					icon: 16,
					shade: 0.01,
					time: 0,
				});
				$.post("/apiadmin.php?act=emailsListGet", {
					type: "clean",
				}, {
					emulateJSON: true
				}).then(r => {
					layer.close(loadIndex);
					_this.emailsListGetStatus = true;
					layer.close(loadIndex);
					if (r.code === 1) {
						layer.msg('清理成功');
						_this.emailsListGet();
					} else {
						layer.msg('清理失败');
					}
				})
			},
		},
    })
    // -----------------------------
    app.use(ElementPlus)
    for (const [key, component] of Object.entries(ElementPlusIconsVue)) {
        app.component(key, component)
    }
    var vm = app.mount('#EailsQueue');
    // -----------------------------
</script>