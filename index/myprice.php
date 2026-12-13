<?php
$mod = 'blank';
$title = '价格列表';
require_once ('head.php');
?>

<div class="app-content-body" id="priceID" style="display: none;">
  <div class=" control layui-padding-1">
    <div class="row">
      <div class="col-sm-12">
        <div class=" panel-default">
          <div class="table-responsive">
            <table class="layui-table" lay-size="sm" style="width: max-content;min-width: 100%;
            margin:0;">

              <thead>
                <tr>
                  <th class="center" style="width:40px;">ID</th>
                  <th class="center" style="width:50px;">我的
                  </th>
                  <th>平台名称</th>
                  <th v-for="(item,index) in row" :key="index">{{row.length?item.rate:''}}</th>
                  <!--<th>排序</th>-->
                </tr>
              </thead>
              
              <tbody>
                <?php
                // 我的价格和下单时实际扣的一致（运算方式 * / +、密价都算进去）
                $mijiaMap = hx_mijia_map($DB, $userrow['uid']);
                $result = $DB->query("select * from taixue_wangke_class where status=1 order by sort ");
                while ($rs = $DB->fetch($result)) {
                  // 其他等级的价格按该商品的运算方式换算；商品名按文本输出，v-pre 防止被 Vue 当模板解析
                  $rateExpr = ($rs['yunsuan'] == '+') ? "(" . json_encode((float)$rs['price']) . " + Number(item.rate))" : "(" . json_encode((float)$rs['price']) . " * Number(item.rate))";
                  echo "<tr >
                            <td class='center' v-pre>" . hx($rs['cid']) . "</td>
                        	    <td class='center' v-pre>" . hx(hx_class_price($rs, $userrow, $mijiaMap)) . "</td>
                        	    <td v-pre>" . hx($rs['name']) . "</td>
                      	  	<td  v-for='(item,key) in row' :key='key'>
                      	  	    {{ row.length? " . $rateExpr . ".toFixed(2) : '1' }}
                        	    </td>
                         </tr>";
                }
                ?>
              </tbody>
            </table>
          </div>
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
                row: [],
            }
        },
        mounted() {
          const _this = this;
            let loadIndex = layer.load(0);
                $("#priceID").ready(()=>{
                    layer.close(loadIndex);
                    $("#priceID").show();
                    _this.getDengji()
                })
        },
    methods: {
      getDengji: function () {
        const _this = this;
        layer.load(0);
        axios.post("/apiadmin.php?act=adddjlist", {
          emulateJSON: true
        }).then(function (r) {
            layer.closeAll('loading');
          if (r.data.code == 1) {
            _this.row = r.data.data;
            console.log('row', _this.row)
          } else {
            layer.msg(r.data.msg, {
              icon: 2
            });
          }
        });
      },
    },
    })
    // -----------------------------
    app.use(ElementPlus)
    for (const [key, component] of Object.entries(ElementPlusIconsVue)) {
        app.component(key, component)
    }
    var vm = app.mount('#priceID');
    // -----------------------------
</script>