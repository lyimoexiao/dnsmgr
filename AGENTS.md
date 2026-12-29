# Notes for coding agents

本仓库是 [netcccyun/dnsmgr](https://github.com/netcccyun/dnsmgr) 的自用 Mod（fork）。人和 agent 一起维护它。这份文件是入口，不是全部规则。

## 先读

| 你要做的事 | 先读 |
| --- | --- |
| 改任何子系统 | [架构与契约](docs/agent/architecture.md) |
| 写或审代码 | [代码规范与评审清单](docs/agent/code-standards.md) |
| 写回归测试 | [测试指南](docs/agent/testing.md) |
| 发布、镜像、在线更新 | [CI 与发布](docs/ci.md) |
| 避免重复踩坑 | [LESSONS.md](LESSONS.md) |

改到某个子系统前，先读 `docs/agent/architecture.md` 里的对应条目，再顺着源码链接确认现状。文档与代码不一致时，以代码为准，并在同一个提交里修文档。

## 仓库是什么

ThinkPHP 8 + PHP 8.2 的聚合 DNS 管理面板。上游功能全部保留；本 Mod 增加 OIDC 单点登录、OpenSSH 私钥部署、绿联 NAS（UGOS Pro）证书部署，并把在线更新改为跟随本仓库 GitHub Releases。

## 常用命令

```bash
composer install --ignore-platform-req=ext-ssh2   # 本地没有 ext-ssh2 时
php tests/run.php                                  # 全部回归测试
php -l path/to/file.php                            # 改过的 PHP 文件
composer validate --no-check-publish
composer audit --locked --no-dev
php think route:list
php think certtask                                 # 手动跑计划任务
php think reset oidc_only                          # OIDC 锁死时恢复密码登录
```

本地起服务：

```bash
php -S 127.0.0.1:8000 -t public public/router.php
```

全新安装后如果要用脚本登录后台，先把 `dnsmgr_config.vcode` 设为 `0`，否则登录接口会要求验证码：

```bash
php -r '$p=new PDO("sqlite:database/dnsmgr.db"); $p->exec("REPLACE INTO dnsmgr_config (key,value) VALUES (\"vcode\",\"0\")");'
php think clear
```

## 不可破坏的契约

- **版本**：`config/app.php` 的 `upstream_version` + `mod_suffix` 组成对外版本，例如 `2.22.0-mod1`；Git 标签 `v2.22.0-mod1`；Release 包名包含 `dnsmgr-mod`（更新服务优先选它，其次任意 `.zip`），zip 是根目录结构。
- **在线更新**：`UpdateService` 只读 `update_repository` 指向的 GitHub Releases；任何代码路径都不得再请求上游 `auth.cccyun.cc` 或旧更新接口。
- **数据库**：`config/app.php` 的 `dbversion` 是升级开关；`app/sql/install.sql` 和 `update.sql` 只写 MySQL 语法，SQLite 由 `DbHelper` 转换；升级语句必须可重复执行。
- **Provider**：DNS / 证书 / 部署 provider 实现 `DnsInterface` / `CertInterface` / `DeployInterface`；文件名是小写类型名，注册在 `DnsHelper::$dns_config`、`CertHelper::$cert_config`、`DeployHelper::$deploy_config`。不要把某个厂商的特殊规则写进共享代码。
- **部署状态**：`DeployInterface::deploy($fullchain, $privatekey, $config, &$info)` 的 `$info` 会持久化到 `cert_deploy.info`；用它记录中断状态和下次要补做的动作，不要把失败吞成成功。
- **认证**：密码登录必须保留；开启“仅 OIDC 登录”前必须有已绑定 OIDC 的管理员；不得绕过最后一个管理员保护。恢复命令是 `php think reset oidc_only`。
- **密钥**：私钥、密码、API key、TOTP secret 不进日志、不进提交、不进测试夹具。临时密钥文件用随机名、`0600`，用完删除。

## 改动规则

- 一个提交只做一件事。修 bug、重构、格式化分开。
- 修一个 provider 的 bug，先 grep 同类 provider 和同一路径的所有调用方；同类一起修，不只修截图里的那个。
- 读失败、解析失败、接口报错都是“未知”，不是“空”“没有”“已是最新”。保留上一次已知值，或明确报错。
- 不覆盖用户显式设置：迁移、默认值、重新保存配置前先读用户值。
- 新行为带测试；测试不联网；测试要在旧代码上失败；失败路径和回滚路径也要覆盖。
- 改 Web UI 用浏览器看 console 和失败请求，不要只看 HTML。
- 多个会话并行时各自用独立 worktree；不要 checkout、commit 或清理别的会话的工作区。
- CI 失败先修；不要用“本地通过”“和 main 一样”跳过。
- 提交正文写清：跑了什么、结果是什么、没跑什么。不要写“应该没问题”。

## 完成标准

一个改动只有满足下面各项才算完成。在提交正文里逐项说明，没跑的就写“未跑”：

1. 新测试在旧代码上失败，在新代码上通过；写明失败输出。
2. `php tests/run.php` 全部通过；改过的文件 `php -l` 无错误。
3. 涉及数据库的改动，分别在 MySQL 和 SQLite 上验证安装/升级路径。
4. 涉及外部服务的改动，用假服务或录制数据覆盖成功、失败、超时和回滚。
5. 涉及 UI 的改动，用浏览器确认页面、console 和网络请求。
6. 明确写出没有验证的部分（例如“未在真实绿联 NAS 上验证”）。

## 发布

1. 同步上游后更新 `upstream_version`；每次 Mod 发版递增 `mod_suffix`。
2. 提交并推送 `main`，等 CI 和 Security 全绿。
3. 只在全绿提交上打标签并推送：`git tag v2.22.0-mod2 && git push origin v2.22.0-mod2`；标签不是 Release，资产存在后再宣布版本。
4. `Release` 和 `Docker Build` 会自动创建 Release、打包 `dnsmgr-mod-*.zip`、推送 GHCR 镜像。
5. 用真实安装验证一次在线更新，不要只看 workflow 成功。
