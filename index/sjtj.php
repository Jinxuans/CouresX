<?php
include('head.php');
if ($islogin != 1 || $userrow['uid'] != 1) {
	exit("<script language='javascript'>window.location.href='login.php';</script>");
}
?>
<div class="app-content-body ">
	<div class="wrapper-md control" id="userindex">
		<div class="row">
			<div class="col-lg-6">
            <div class="card" style="box-shadow: 18px 18px 30px #d1d9e6, -18px -18px 30px #fff;border-radius: 8px;">
              <div class="panel-heading font-bold bg-white">数据统计</div>
              <div class="card-body">
                <div class="table-responsive">
                  <table class="table table-hover">
                          <li class="list-group-item"><i class="glyphicon glyphicon-yen"></i>总用户:<span class="badge label label-black">
								<?php
									$a = $DB->count("select count(*) from taixue_wangke_user ");
									echo $a."人";
									?>
								</span></span></li>
                          <li class="list-group-item"><i class="glyphicon glyphicon-yen"></i>今日新增用户<span class="badge label label-black">
								    <?php
									$a = $DB->count("select count(*) from taixue_wangke_user where addtime>'$jtdate'  ");
									echo $a."人";
									?>
								</span></span></li>
                          <li class="list-group-item"><i class="glyphicon glyphicon-ok"></i>今日订单<span class="badge label label-black">
                              <?php
									// 今日订单数和销售额一次查出（addtime 走 (addtime(19),cid) 索引范围，不对时间列套函数）
									$todayRow = $DB->get_row("select count(*) as n, sum(fees) as s from taixue_wangke_order where addtime>'$jtdate'  ");
									echo (int)$todayRow['n']."条";
									?>
                          </span></span></li>
                          <li class="list-group-item"><i class="glyphicon glyphicon-yen"></i>今日销售<span class="badge label label-black">
                              <?php
									echo round((float)$todayRow['s'], 2)."元";
									?>
                          </span></span></li>
			            </div>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </div>
          
          <div class="col-lg-6">
            <div class="card" style="box-shadow: 18px 18px 30px #d1d9e6, -18px -18px 30px #fff;border-radius: 8px;">
              <div class="panel-heading font-bold bg-white">单个统计</div>
              <div class="card-body">
                <div class="table-responsive">
                  <table class="table table-striped">
								<thead>
									<tr>
										<th>ID</th>
										<th>平台名称</th>
										<th>今日单量</th>
										<th>总单量</th>
									</tr>
								</thead>
								<tbody>
										
									<?php
									// 今日单量、总单量各一次 GROUP BY cid，在 PHP 里按 cid 对上商品，避免每个商品 2 次 COUNT
									$todayCnt = array();
									$allCnt = array();
									$q1 = $DB->query("select cid,count(*) as n from taixue_wangke_order where addtime>'$jtdate' group by cid");
									while ($q1 && ($r1 = $DB->fetch($q1))) {
										$todayCnt[(int)$r1['cid']] = (int)$r1['n'];
									}
									$q2 = $DB->query("select cid,count(*) as n from taixue_wangke_order group by cid");
									while ($q2 && ($r2 = $DB->fetch($q2))) {
										$allCnt[(int)$r2['cid']] = (int)$r2['n'];
									}
									$b = $DB->query("select cid,name from taixue_wangke_class where status!=0 order by cid");
									while ($rs = $DB->fetch($b)) {
										$cidKey = (int)$rs['cid'];
										$count1 = isset($todayCnt[$cidKey]) ? $todayCnt[$cidKey] : 0;
										$count2 = isset($allCnt[$cidKey]) ? $allCnt[$cidKey] : 0;
										echo "<tr>
										        <td>" . hx($rs['cid']) . "</td>
										        <td>" . hx($rs['name']) . "</td>
										        <td>" . $count1 . "</td>
										        <td>" . $count2 . "</td>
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
          <div class="row">
			    
	</div>
</div>
</div>

<?php include($root.'/index/components/footer.php'); ?>

</html>