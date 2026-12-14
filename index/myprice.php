<?php
$mod = 'blank';
$title = '价格列表';
require_once ('head.php');
?>
<script src="assets/js/price-table.js"></script>

<div class="app-content-body" id="priceID" style="display: none;">
  <div class=" control layui-padding-1">
    <div class="row">
      <div class="col-sm-12">
        <div class=" panel-default">
          <!-- 商品数量多，表格由前端按页从接口取，不在服务端一次输出 -->
          <price-table :columns="cols"></price-table>
        </div>
      </div>
    </div>
  </div>
</div>

<script type="text/javascript" src="https://lib.baomitu.com/perfect-scrollbar/1.4.0/perfect-scrollbar.min.js"></script>
<script type="text/javascript" src="assets/LightYear/js/main.min.js"></script>
<script src="assets/js/aes.js"></script>

<?php include($root.'/index/components/footer.php'); ?>

<script>
    const app = Vue.createApp({
        data(){
            return{
                cols: [
                    { key: 'cid', label: 'ID', center: true, width: '40px' },
                    { key: 'price', label: '我的', center: true, width: '50px' },
                    { key: 'name', label: '平台名称' },
                    { key: 'levels' },
                ],
            }
        },
        mounted() {
            document.getElementById('priceID').style.display = '';
        },
    })
    // -----------------------------
    app.component('price-table', PriceTable)
    app.use(ElementPlus)
    for (const [key, component] of Object.entries(ElementPlusIconsVue)) {
        app.component(key, component)
    }
    var vm = app.mount('#priceID');
    // -----------------------------
</script>
