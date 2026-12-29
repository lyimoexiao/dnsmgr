# 彩虹聚合DNS管理系统（自用 Mod）

<div align="center">

[![Upstream](https://img.shields.io/badge/upstream-netcccyun%2Fdnsmgr-blue?style=flat&logo=github)](https://github.com/netcccyun/dnsmgr)
[![Fork](https://img.shields.io/badge/fork-lyimoexiao%2Fdnsmgr-green?style=flat&logo=github)](https://github.com/lyimoexiao/dnsmgr)
[![GHCR](https://img.shields.io/badge/ghcr.io-lyimoexiao%2Fdnsmgr-2496ED?style=flat&logo=docker)](https://github.com/lyimoexiao/dnsmgr/pkgs/container/dnsmgr)
[![CI](https://github.com/lyimoexiao/dnsmgr/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/lyimoexiao/dnsmgr/actions/workflows/ci.yml)
[![Security](https://github.com/lyimoexiao/dnsmgr/actions/workflows/security.yml/badge.svg?branch=main)](https://github.com/lyimoexiao/dnsmgr/actions/workflows/security.yml)

</div>

> 基于 [netcccyun/dnsmgr](https://github.com/netcccyun/dnsmgr) 的自用 Mod，不是上游官方版本。保留上游全部功能，只维护本仓库的增量改动；上游问题、功能请求和捐赠请前往上游项目。
>
> 上游原版镜像不包含本 Mod 改动，请使用本仓库源码或 GHCR 镜像。

## 快速开始

Docker（推荐，支持 amd64/arm64）：

```bash
docker run --name dnsmgr -dit -p 8081:80 \
  -v /var/dnsmgr:/app/www \
  ghcr.io/lyimoexiao/dnsmgr:latest
```

访问 `http://服务器IP:8081`，按页面提示完成安装。

源码部署、Nginx/Apache 伪静态、docker-compose 和升级步骤见 [部署与升级](docs/deploy.md)。

## 本 Mod 增强了什么

| 能力 | 说明 |
| --- | --- |
| OIDC 单点登录 | Authorization Code + PKCE、JWKS 验签；支持仅 OIDC、TOTP 和管理员防锁死。详见 [OIDC 文档](docs/oidc.md)。 |
| SSH 证书部署 | 支持 PEM 与 OpenSSH 私钥（RSA/ECDSA/Ed25519，含私钥密码）。 |
| 绿联 NAS 部署 | 支持 UGOS Pro 证书导入、同名续期替换和服务切换。 |
| 在线更新 | 读取本仓库 GitHub Releases，不再请求上游更新服务器。 |
| 镜像与 CI | GHCR amd64/arm64；PHP 8.2/8.3 CI、Composer audit、Trivy、Dependabot。 |

详细说明见 [Mod 功能说明](docs/mod.md) 和 [CI / 安全 / GHCR / 发版](docs/ci.md)。

## 版本与发版

版本格式：`v<upstream_version>-<mod_suffix>`，例如 `v2.22.0-mod2`。

发版时更新 `config/app.php` 的 `upstream_version` / `mod_suffix`，推送 `v*` 标签；`Release` 和 `Docker Build` 会自动打包并发布。完整流程见 [docs/ci.md](docs/ci.md)。

## 同步上游

```bash
git remote add upstream https://github.com/netcccyun/dnsmgr.git   # 首次
git fetch upstream
git merge upstream/main
```

合并后重新执行 `composer install`，并运行 `php tests/run.php`。常见冲突文件：`composer.lock`、`.github/workflows/`、`README.md`、`app/sql/update.sql`、`config/app.php`。

## 上游功能

- 多用户管理，可按域名分配解析权限
- API 接口，方便 IDC 系统对接
- 容灾切换（ping/TCP/HTTP，自动暂停或修改解析）
- 定时切换解析
- Cloudflare 优选 IP
- SSL 证书申请与自动部署
- 邮件、微信公众号、Telegram、钉钉、飞书、企业微信通知
- MCP 接口，供 AI Agent 管理解析、容灾和证书

支持的 DNS 平台：阿里云、腾讯云、华为云、百度云、西部数码、火山引擎、DNSLA、Cloudflare、AWS Route 53、Namesilo、Dynadot、PowerDNS 等 20+ 平台。

## 环境要求

- PHP 8.2+
- MySQL 5.6+ 或 SQLite
- 扩展：`curl`、`ftp`、`gd`、`mbstring`、`openssl`、`pdo`、`sockets`、`ssh2`、`zip` 等，以 `composer.json` 为准
- Web 运行目录：`public`，伪静态使用 ThinkPHP 规则

## 文档

- [OIDC 单点登录](docs/oidc.md)
- [部署与升级](docs/deploy.md)
- [Mod 功能说明](docs/mod.md)
- [CI / 安全扫描 / GHCR / 在线更新](docs/ci.md)
- [Agent 开发文档](AGENTS.md)

## 致谢与许可

- 上游项目：[netcccyun/dnsmgr](https://github.com/netcccyun/dnsmgr)
- 上游作者：消失的彩虹海 · [blog.cccyun.cn](https://blog.cccyun.cn)
- License：[MIT](LICENSE)
- 界面截图和完整上游功能说明见上游 README。

本仓库是个人自用 Mod，不提供商业支持。使用前请备份数据库、`.env` 和证书私钥；上游核心功能的问题请反馈给上游项目。
