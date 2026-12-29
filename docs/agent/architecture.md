# 架构与子系统契约

这份文档描述当前行为，不描述计划。改到某个子系统时，先读对应条目，再顺着源码链接确认。行为、接口、状态转换或失败语义发生变化时，在同一个提交里更新本页。

## 请求生命周期

- 入口是 `public/index.php`，ThinkPHP 8 单应用。
- 全局中间件在 `app/middleware.php`：
  - `LoadConfig`：未安装时跳转 `/install`；从 `config` 表加载配置到 `Config::set(..., 'sys')`；响应加 `no-store`。
  - `AuthUser`：恢复登录用户。
- 路由在 `route/app.php`：
  - 不在 `CheckLogin` 组内的入口：`/install`、`/login`、`/verifycode`、`/auth/totp`、`/oidc/*`、`/cron`、`/api/*`、`/mcp`、`/qqbot/webhook`。
  - 后台页面：`CheckLogin` + `ViewOutput`。
  - `/api/*`：`AuthApi`，校验 `uid + timestamp + sign`。
  - `/mcp`：`AuthMcp`，校验 `Authorization: Bearer <uid>:<apikey>`。
- Controller 只做参数、权限、视图/JSON；业务逻辑在 `app/service`，厂商适配在 `app/lib/{dns,deploy,cert}`。

## DNS 账户与解析

- 入口：`app/lib/DnsHelper.php`、`app/lib/DnsInterface.php`、`app/lib/dns/*.php`。
- 注册：`DnsHelper::$dns_config[<type>]` 同时描述表单字段和能力开关（`status`、`redirect`、`log`、`weight`、`page`、`add`、`sort`、`remark`）。
- 实例化：
  - `DnsHelper::getModel($aid)` 从 `account` 表读配置。
  - `DnsHelper::getModel2($account)` 从 join 后的域名行读 `type`、`config`、`name`、`thirdid`。
- 契约：域名列表、记录 CRUD、启停、线路、TTL、日志；失败返回 `false`，原因放在 `getError()`。
- 本地表：`domain`、`domain_alias`、`domain_category`、`permission`。解析记录本身以厂商为准，本地只存必要映射。
- 特殊路径：Cloudflare 的 hostname、tunnel、fallback 在 `app/service/CloudflareEnhanceService.php` 和 `app/controller/Cloudflare.php`；改动不能影响其他 provider。
- 验证：`tests/` 里没有 DNS provider 的网络测试。改 provider 时用假 `http_request` 覆盖请求形状和错误分支，并在真实账号上手工验证一次。

## 证书签发

- 入口：`app/lib/CertHelper.php`、`app/lib/CertInterface.php`、`app/lib/cert/*.php`、`app/lib/acme/*`。
- 流程：`CertOrderService` 创建/恢复订单；`CertTaskService` 推进 ACME 授权、签发、续期；`app/command/Certtask.php` 是 cron 入口。
- 表：`cert_account`、`cert_order`、`cert_domain`、`cert_cname`。
- 状态：订单状态见 `cert_order.status`；不要把“接口失败”写成“订单完成/已吊销”。
- DNS-01：`app/utils/CertDnsUtils.php` 调用对应 DNS provider；CNAME 复用 `cert_cname`。
- 验证：ACME 相关改动要覆盖订单恢复和失败重试；不要用真实 Let's Encrypt 生产环境做自动测试。

## 证书部署

- 入口：`app/lib/DeployHelper.php`、`app/lib/DeployInterface.php`、`app/lib/deploy/*.php`、`app/service/CertDeployService.php`。
- 注册：`DeployHelper::$deploy_config[<type>]` 描述表单（`inputs`）和任务参数（`taskinputs`）；类型名就是类名，文件名为小写类型名。
- 执行：`CertDeployService` 读取 `cert_deploy`，校验订单已完成签发，加锁，调用 `deploy()`，记录日志；失败按 `[60,300,600,1800,3600]` 秒重试，最多 6 次。
- 锁：`lockTaskData()` 在事务里对任务行 `lock(true)`，`islock=1` 且锁未超过 1 小时时拒绝并发执行。
- `$info` 契约：
  - `deploy()` 可以通过 `$info` 返回需要持久化的状态，服务会在 `finally` 里写回 `cert_deploy.info`。
  - `$info['config']` 会合并回任务 `config`，用于保存部署过程中发现的配置（例如服务与证书的绑定）。
  - 部署中断时，把“下次要补做的动作”写进 `$info`；下一次任务先完成它，再走正常流程。
- 日志：`setLogger()` 注入；错误信息超过 300 字符会截断。
- 验证：每个 provider 至少覆盖首次部署、重复部署、同名替换、失败回滚；外部不可逆操作必须先导出/备份。

## 认证、用户与 OIDC

- 入口：`app/controller/Auth.php`、`app/service/LoginService.php`、`app/service/OidcService.php`、`app/lib/oidc/*`、`app/lib/TOTP.php`、`app/middleware/AuthUser.php`、`app/middleware/CheckLogin.php`。
- 密码登录始终保留；只有 `oidc_disable_password=1` 时才隐藏/拒绝密码入口。
- OIDC：Authorization Code + PKCE、`state`/`nonce`、discovery、JWKS 验签；首次登录可自动建 `level=1` 用户；不按 email 自动关联本地账号。
- 管理员保护：不能解绑/删除/停用/降级最后一个已绑定 OIDC 的管理员；开启仅 OIDC 前必须至少有一个已绑定管理员。
- 恢复：
  - `php think reset oidc_only` 恢复密码登录。
  - `php think reset oidc <user>` 清除绑定。
  - `php think reset totp <user>` 关闭 TOTP。
- 验证：改动登录路径要同时跑密码、OIDC、TOTP 三条路径，以及“最后一个管理员”的拒绝路径。

## 数据库与安装

- 安装：`app/controller/Install.php` 写 `.env`，执行 `app/sql/install.sql`；SQLite 文件默认 `database/dnsmgr.db`。
- 升级：`Index::db_update()` 比较 `config('app.dbversion')` 与 `config` 表的 `version`；执行 `app/sql/update.sql`，逐条 `try/catch`，成功后写回版本。
- SQL 兼容：`install.sql` / `update.sql` 只维护 MySQL 语法一份；`DbHelper` 负责转换到 SQLite。升级语句必须幂等，因为失败会被忽略并继续。
- 表：`config`、`account`、`domain`、`user`、`user_oidc`、`permission`、`log`、`dmtask`、`dmlog`、`optimizeip`、`cert_account`、`cert_order`、`cert_domain`、`cert_deploy`、`cert_cname`、`sctask`、`domain_alias`、`domain_category`。
- 注意：`dmtask` 依赖 Swoole + MySQL；SQLite 下进程只保持空闲。
- 验证：全新安装（MySQL/SQLite）和从上一版本升级各跑一次；`php tests/run.php` 不覆盖安装路径，CI 的 SQLite smoke test 覆盖一部分。

## 计划任务

- Web cron：`GET /cron?key=<cron_key>`，仅当 `cron_type=1`；执行 `ScheduleService`、`OptimizeService`，然后 `CertTaskService`、`ExpireNoticeService`。
- CLI：`php think certtask` 做同样的事；`php think dmtask` 跑容灾监控（Swoole）。
- 并发：部署任务用 `CertDeployService::lockTaskData()` 防重入；不要绕过锁直接跑同一任务。
- 验证：改任务调度要覆盖“同一任务并发触发”和“上次中断后恢复”。

## 在线更新与发布

- 版本：`config/app.php` 的 `upstream_version` + `mod_suffix`；`UpdateService::currentVersionText()` 拼出对外版本。
- 检查：`UpdateService::checkUpdate()` 读 `https://api.github.com/repos/<update_repository>/releases/latest`；成功缓存 30 分钟；仓库没有 Release（404）时缓存 5 分钟并回退为“已是最新”；其他错误直接抛出。手动检测 `force=1` 跳过缓存。
- 比较：先比上游语义版本，再比 `modN`；`2.22.0-mod2 > 2.22.0-mod1`，`2.23.0-mod0 > 2.22.0-mod99`。
- 下载：Release 资产优先选名称含 `dnsmgr-mod` 且以 `.zip` 结尾的文件；没有时回退到任意 `.zip`。zip 是根目录结构；解压覆盖站点根目录，不删除旧文件。
- 发布：`.github/workflows/release.yml` 在 `v*` 标签上打包；`.github/workflows/docker-build.yml` 构建 amd64/arm64 并推送 GHCR。
- 验证：`tests/update-version-test.php` 覆盖版本比较；发版后用真实 Release 验证下载 URL 和 zip 结构。

## 集成面

- API：`/api/*`，`AuthApi` 校验 `uid + timestamp + sign`，签名是 `md5(uid . timestamp . apikey)`，时间戳允许 ±300 秒；返回 JSON。
- MCP：`/mcp`，`AuthMcp` 校验 Bearer `<uid>:<apikey>`；工具注册在 `app/lib/mcp/ToolRegistry.php`。
- QQ bot：`/qqbot/webhook`，`app/lib/QqBot.php` 校验回调签名；不要绕过现有校验。
- 这些入口和后台共用用户权限，但认证方式不同；改权限时三条路径都要检查。
