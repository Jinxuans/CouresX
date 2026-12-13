<p align="center"><img src="CourseXLogo.png" alt="CourseX" height="80"></p>

# CouresX

基于 [time-demon/couresX](https://github.com/time-demon/couresX) 修改的社区维护版本。原仓库已经删除，原作者也不再维护；这个仓库会继续修 bug、做优化。

> 本项目仅供 PHP 商城类系统的学习和研究。不提供货源，不破解任何第三方平台。**请勿用于违法用途或商业经营。** 使用者要自己承担部署、运营产生的一切法律责任，维护者不负任何责任。

## 和原版相比的主要改动

- 修复了大量 bug，兼容 PHP 8（mysqli 异常模式、`file_get_contents('')` 报错等）
- 安全加固：OAuth 登录增加 state 校验，修复 SQL 注入和 XSS，后台接口加了权限校验和 Referer 校验
- 安装器：安装后写入 `install/install.lock` 锁定，配置写入前先做语法校验
- 后台任务：新增 `redis/supervisor.php` 守护进程，负责保活和优雅启停，可以在后台【Redis监控】里管理
- 定时任务加了互斥锁，防止同一类任务重叠运行
- 删除了原版里写死的授权码、第三方接口地址、默认支付网关和个人联系方式

## 运行环境

| 项目 | 要求 |
|---|---|
| PHP | ≥ 7.2（推荐 8.x），需要 `mysqli`、`curl`、`redis` 扩展，并且有命令行 PHP（后台任务要用） |
| MySQL | ≥ 5.6.5 |
| Redis | 必需 |
| Web 服务器 | Nginx 或 Apache |

## 安装

1. 把代码放到站点根目录，确保 `confing/`、`install/`、`redis/logs/` 这几个目录可写。
2. 配置伪静态：
   - Nginx：参考 [`nginx.htaccess`](nginx.htaccess)（其中也包含禁止访问 `redis/logs/` 的规则）
   - Apache：直接使用自带的 `.htaccess`
3. 访问站点首页，会自动跳转到安装页，按提示填写数据库信息。
4. 安装完成后执行一次 [`sql/runner_indexes.sql`](sql/runner_indexes.sql)，给订单表加索引。
5. 配置定时任务，按需定时访问 `cron.php?act=add`、`add2`、`ziying`、`update` 到 `update5`。
6. 进入后台，填写站点、支付、邮件（SMTP）、聚合登录等配置。

需要重新安装时：删除 `install/install.lock`，再把 `install/index.zip` 解压到 `install/` 目录。

## 本地开发须知

`confing/config.php` 在仓库里是空白模板，安装器会把数据库账号写进这个文件。clone 下来后请先执行：

```bash
git update-index --skip-worktree confing/config.php
```

这样本地的真实配置就不会被误提交。

## 目录结构

```
├── api/              接口（对接、卡密、游客等）
├── Checkorder/       订单查询与上游对接
├── confing/          公共配置、数据库、聚合登录
├── epay/             易支付
├── index/            用户端与管理后台页面
├── install/          安装器
├── redis/            Redis 队列消费者与后台守护进程
├── sql/              数据库补充脚本
├── PHPMailer/        邮件（第三方库）
├── layuiadmin/       后台 UI（第三方库）
└── assets/           前端静态资源（第三方库）
```

## 许可证

本项目以 [GPL-3.0](LICENSE) 发布。原版代码的版权归原作者 time-demon 所有。

内置的第三方组件各自沿用原来的许可证，包括 PHPMailer（LGPL-2.1）、layui / layuiadmin、Vue、Element Plus、ECharts、Font Awesome 等，具体以各组件文件里的声明为准。
