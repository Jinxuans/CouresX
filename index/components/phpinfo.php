<?php
$mod = 'blank';
$title = 'phpinfo';

include_once('../../confing/common.php');
// 只有站长(uid 1)登录后可看，其他情况一律当 404，不暴露这个页面的存在
if ($islogin != 1 || $userrow['uid'] != 1) {
    http_response_code(404);
    exit();
}
include_once('jscss.php');
?>


<?php phpinfo(); ?>
