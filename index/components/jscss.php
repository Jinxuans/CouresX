
<meta name="robots" content="noindex, nofollow">
    
<!--fontawesome图标-->
<link rel="stylesheet" href="/assets/toc/font-awesome.min.css?v=6.6.0&sv=<?= $conf['version'] ?>" media="all">

<!--jquery-->
<script src="/assets/toc/jquery.min.js?v=3.7.1&sv=<?= $conf['version'] ?>"></script>

<!--layui-->
<link rel="stylesheet" href="/assets/toc/layui.min.css?v=2.9.16&sv=<?= $conf['version'] ?>" media="all">
<script src="/assets/toc/layui.min.js?v=2.9.16&sv=<?= $conf['version'] ?>"></script>

<!--Vue3-->
<script src="/assets/toc/vue3.min.js?sv=<?= $conf['version'] ?>"></script>
<!--element-plus-->
<link href="/assets/toc/element-plus.min.css?sv=<?= $conf['version'] ?>" rel="stylesheet">
<script src="/assets/toc/element-plus.min.js?sv=<?= $conf['version'] ?>"></script>
<script src="/assets/toc/element-plus_icons-vue.min.js?sv=<?= $conf['version'] ?>"></script>

<!--axios-->
<script src="/assets/toc/axios.min.js?v=1.6.8?sv=<?= $conf['version'] ?>"></script>
<script src="/assets/toc/axios_toc.min.js?sv=<?= $conf['version'] ?>"></script>

<!--自定义字体（网站设置里开启才有）-->
<?= site_font_links($conf) ?>

<!--动画-->
<link rel="stylesheet" href="/assets/css/animate.css?sv=<?= $conf['version'] ?>" media="all">

<link rel="stylesheet" href="../layuiadmin/style/admin.css?v=1.1.0" media="all">
<link rel="stylesheet" href="/assets/css/toc.css?sv=<?= $conf['version'] ?>" media="all">

<!--nprogress-->
<link href="/assets/toc/nprogress.css?v=0.2.0" rel="stylesheet">
<script src="/assets/toc/nprogress.js?v=0.2.0" ></script>
<style>
    #nprogress{
        z-index: 99999999999999999999;
        position: fixed;
    }
</style>

<!--defaultTools-->
<script  src="/assets/toc/tool.min.js?sv=<?= $conf['version'] ?>"></script>

<script>
    $(document).ready(() => {
        NProgress.start();
        $(window).on('load', () => {
            NProgress.done();
        });
        setTimeout(() => {
            NProgress.done();
        }, 600);
    });
</script>
    
<!--检测主题切换-->
<script>
    
    $(document).ready(()=>{
        if (localStorage.getItem('theme') === null) {
            const themesAll = <?php
                $themesArr = json_decode((string)$conf['themesData'], true);
                echo json_encode(is_array($themesArr) ? $themesArr : array());
            ?>;
            let themesData_default = themesAll.filter(i=>i.id == <?= json_encode((string)$conf['themesData_default']) ?>)[0] || themesAll[0];
            if (themesData_default) {
                localStorage.setItem('theme', JSON.stringify({
                    id: themesData_default.id,
                    url: themesData_default.url
                }));
            }
        }
        let themeLinkClassEl = document.querySelectorAll('link.themeLink');
        if(!themeLinkClassEl.length && localStorage.getItem('theme') !== null){
            let new_themeLink = document.createElement('link');
            new_themeLink.classList.add('themeLink');
            new_themeLink.rel = 'stylesheet';
            new_themeLink.media = 'all';
            new_themeLink.href = JSON.parse(localStorage.getItem('theme')).url;
            document.head.appendChild(new_themeLink);
        }
        window.addEventListener('storage', function(event) {
            if(event.key == 'theme'){
                let themeLinkClassEl = document.querySelectorAll('link.themeLink');
                if(!themeLinkClassEl.length){
                    let new_themeLink = document.createElement('link');
                    new_themeLink.classList.add('themeLink');
                    new_themeLink.rel = 'stylesheet';
                    new_themeLink.media = 'all';
                    new_themeLink.href = JSON.parse(localStorage.getItem('theme')).url;
                    document.head.appendChild(new_themeLink);
                }
                themeLinkClassEl.forEach(function(link) {
                    link.href = JSON.parse(event.newValue).url;
                });
            }
        });
    })
</script>

<!--自定义-->
<?php
if ($conf["webVfx_open"] == '1') {
    preg_match_all('/<link.*?rel="stylesheet".*?>/', $conf["webVfx"], $matches);
    echo implode('', $matches[0]);
}
?>

<!--预制css-->
<style>
    <?= site_font_family_css($conf) ?>

    html {
        font-weight: 400;
        font-style: normal;
    }

    body {
        font-weight: 400;
        font-style: normal;
        min-height: 100vh;
    }

    .layui-icon {
        font-family: layui-icon, inherit !important;
    }

    .layui-code {
        font-family: inherit;
    }

    .layui-fixbar {
        width: max-content;
        height: max-content;
        bottom: 10px;
    }

    .layui-fixbar .layui-fixbar-top {
        background: transparent;
        color: #2F363C;
    }


    .el-select-dropdown__item {
        max-width: 92vw;
        overflow: auto;
        text-overflow: unset;
    }

    .layui-icon {
        font-size: inherit;
    }
    
    .layui-tab-bar .layui-icon{
        font-size: 16px !important;
    }

    .el-notification__group {
        flex: auto;
    }
    
    .layui-table-view .layui-table[lay-size=sm] .layui-table-cell{
        height: 40px;
        line-height: 30px;
    }
</style>