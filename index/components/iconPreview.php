<?php
$mod = 'blank';
$title = '内置图标预览';

include_once('../../confing/common.php');
// 只有站长(uid 1)登录后可看，其他情况一律当 404
if ($islogin != 1 || $userrow['uid'] != 1) {
    http_response_code(404);
    exit();
}
include_once('jscss.php');
?>
<!--iconPreview.php-->

<div id="iconPreviewEL" class="layui-padding-2" style="display: none;">
    <div class="layui-panel layui-padding-2">
        2
    </div>
</div>

<script>
    const iconPreviewApp = Vue.createApp({
        data() {
            return {
                a: 22
            }
        },
        mounted() {
            let loadIndex = layer.load(0);
            $("#iconPreviewEL").ready(() => {

                layer.close(loadIndex);
                $("#iconPreviewEL").show();

            })
        },
        methods: {

        },
    })
    const iconPreviewVM = iconPreviewApp.mount('#iconPreviewEL');
</script>
