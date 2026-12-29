# 彩虹聚合DNS管理系统（自用 Mod）

<div align="center">

[![Upstream](https://img.shields.io/badge/upstream-netcccyun%2Fdnsmgr-blue?style=flat&logo=github)](https://github.com/netcccyun/dnsmgr)
[![Fork](https://img.shields.io/badge/fork-lyimoexiao%2Fdnsmgr-green?style=flat&logo=github)](https://github.com/lyimoexiao/dnsmgr)
[![GHCR](https://img.shields.io/badge/ghcr.io-lyimoexiao%2Fdnsmgr-2496ED?style=flat&logo=docker)](https://github.com/lyimoexiao/dnsmgr/pkgs/container/dnsmgr)
[![CI](https://github.com/lyimoexiao/dnsmgr/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/lyimoexiao/dnsmgr/actions/workflows/ci.yml)
[![Security](https://github.com/lyimoexiao/dnsmgr/actions/workflows/security.yml/badge.svg?branch=main)](https://github.com/lyimoexiao/dnsmgr/actions/workflows/security.yml)
[![Docker](https://github.com/lyimoexiao/dnsmgr/actions/workflows/docker-build.yml/badge.svg?branch=main)](https://github.com/lyimoexiao/dnsmgr/actions/workflows/docker-build.yml)

</div>

> **本项目是上游项目 [netcccyun/dnsmgr](https://github.com/netcccyun/dnsmgr) 的自用 Mod（fork），不是上游官方版本。**
>
> 保留上游全部功能，并在其基础上增加 OIDC 单点登录、GHCR 多架构镜像、CI 与安全扫描等自用增强。上游项目的问题、功能请求和捐赠请前往上游仓库；本仓库只维护 Mod 差异。

## 项目定位

| 项目 | 地址 |
| --- | --- |
| 上游项目 | [netcccyun/dnsmgr](https://github.com/netcccyun/dnsmgr) |
| 本 Mod | [lyimoexiao/dnsmgr](https://github.com/lyimoexiao/dnsmgr) |
| 镜像 | `ghcr.io/lyimoexiao/dnsmgr` |
| 默认分支 | `main`（自用 Mod 版本） |
| 文档 | [OIDC 单点登录](docs/oidc.md) · [CI / 安全扫描 / GHCR](docs/ci.md) · [Agent 开发文档](AGENTS.md) |

- 本 Mod 以“够用、可维护”为原则，仅做增量增强，不改变上游核心业务逻辑。
- 仓库保持 public；本 Mod 的改动维护在 `main`，上游更新通过 `upstream` remote 合并。
- 自用 Mod 不承诺与上游实时同步；合并上游前请备份数据库、`.env` 和证书私钥，并在测试环境验证。

### 同步上游

```bash
git remote add upstream https://github.com/netcccyun/dnsmgr.git   # 首次
git fetch upstream
git merge upstream/main
```

常见冲突文件：

- `composer.lock`
- `.github/workflows/`
- `README.md`
- `app/sql/update.sql`
- `config/app.php`

合并后建议重新执行 `composer install`，并跑一遍 CI、安全扫描和 OIDC 登录回归测试。

## 与上游的差异（增强功能）

| 能力 | 上游 | 本 Mod |
| --- | --- | --- |
| OIDC 单点登录 | 无 | 标准 OIDC：Authorization Code + PKCE、`state`/`nonce`、discovery、JWKS 验签，支持 RS/ES 算法 |
| OIDC 账号 | 无 | 首次登录自动创建 `level=1` 普通用户（可关闭）；个人设置绑定/解绑；不按 email 自动关联本地账号 |
| SSH 证书部署 | 仅 PEM 私钥 | 支持 PEM 与 OpenSSH 私钥（RSA/ECDSA/Ed25519，含私钥密码） |
| SSL 证书自动部署 | 支持常见面板/云服务 | 新增绿联 NAS（UGOS Pro）：自动登录、导入证书，同名续期替换与服务切换 |
| 二次验证 | 支持 TOTP | OIDC 登录同样强制走现有 TOTP 流程 |
| 仅 OIDC 登录 | 无 | 可禁用账号密码登录；至少一个管理员绑定后才能开启；提供恢复命令 |
| 管理员防锁死 | 无 | 禁止解绑/删除/停用/降级最后一个已绑定 OIDC 的管理员 |
| 数据库 | `dbversion` 1049 | 新增 `user_oidc` 表，`dbversion` 1050；兼容 SQLite / MySQL 5.6+ |
| Docker 镜像 | Docker Hub / 华为云 SWR | GHCR `ghcr.io/lyimoexiao/dnsmgr`，amd64/arm64，手动触发或 `v*` 标签构建 |
| 镜像源码 | 上游 `main.zip` | 按当前提交 SHA 下载源码，镜像内容与触发构建的分支/标签一致 |
| CI | 无 | PHP 8.2/8.3 语法、Composer 校验/安装、回归测试、ThinkPHP 启动、SQLite 全新安装 |
| 安全扫描 | Dependabot（actions/composer） | Dependabot（含 Docker）+ Composer audit + Dependency review + Trivy SARIF + Secret scanning / Push protection |
| 依赖安全 | 锁定旧版本 | Guzzle 8.9.1、PHPMailer 7.5.0；`composer audit` 无已知漏洞 |
| 在线更新 | 上游 `auth.cccyun.cc` 更新服务器 | 本仓库 GitHub Releases（`v*` 标签），不再请求上游更新服务器 |
| 文档 | 上游 README | 新增 `docs/oidc.md`、`docs/ci.md`、`AGENTS.md` 和 `docs/agent/` |

> 仓库还启用了 Secret scanning、Secret scanning push protection、Dependabot alerts 和 Dependabot security updates；当前 Dependabot 开放告警为 0。

## OIDC 单点登录（本 Mod 新增）

在「系统设置 → 登录设置」中配置 OIDC。回调地址为：

```text
https://你的域名/oidc/callback
```

### 配置步骤

1. 在 IdP（Keycloak、Authentik、Authelia、Google、Microsoft Entra ID 等）创建 OIDC Client，并把上面的回调地址加入白名单。
2. 在后台填写 Issuer、Client ID、Client Secret、Scopes 等参数。
3. 先使用账号密码登录，在「修改密码」页面点击「绑定当前 OIDC 账户」完成管理员绑定。
4. 需要完全禁用密码登录时，再开启「仅 OIDC 登录」。

详细的 IdP 示例、参数说明和故障排查见 [docs/oidc.md](docs/oidc.md)。

### 行为说明

- 默认在首次 OIDC 登录时自动创建 `level=1` 普通用户，不授予任何域名权限；可在设置中关闭。
- 已绑定用户直接登录；已开启 TOTP 的用户仍需输入动态口令。
- 绑定键为 `(issuer, sub)`，不会用 email 自动匹配本地账号。
- 一个本地用户在同一 Issuer 下只能绑定一个 OIDC 账户；删除用户会同步删除绑定。
- 开启「仅 OIDC 登录」前必须至少有一个启用的管理员已绑定 OIDC。
- 最后一个已绑定 OIDC 的管理员不能被解绑、删除、停用或降级，避免把自己锁在门外。

### 恢复命令

```bash
# 恢复账号密码登录（不关闭 OIDC）
php think reset oidc_only

# 清除某个用户的全部 OIDC 绑定
php think reset oidc 用户名

# 重置某个用户的密码 / 关闭 TOTP
php think reset pwd 用户名 新密码
php think reset totp 用户名
```

### 当前限制

- 单个 OIDC 提供商（数据库结构已按 issuer 预留多提供商能力）。
- 不做 IdP 组/角色到本地管理员、域名权限的自动映射。
- 不保存 refresh token，不做 RP-initiated logout。
- 不支持 `form_post` 响应模式。
- 不支持 JWE 加密的 `id_token`（仅支持签名的 JWS）。

## 在线更新与发版

在线更新检查的是**本仓库 GitHub Releases**，不再请求上游 `auth.cccyun.cc` 更新服务器。

版本格式：`v<upstream_version>-<mod_suffix>`，例如 `v2.22.0-mod1`。

发版步骤：

1. 同步上游后更新 `config/app.php` 中的 `upstream_version`；每次 Mod 发版递增 `mod_suffix`（如 `mod2`）。
2. 提交并推送到 `main`。
3. 打标签并推送：

   ```bash
   git tag v2.22.0-mod2
   git push origin v2.22.0-mod2
   ```

4. `Release` workflow 会打包 `dnsmgr-mod-v2.22.0-mod2.zip` 并创建 GitHub Release；`Docker Build` workflow 同时构建并发布 GHCR 镜像。
5. 后台「在线更新」和仪表盘版本信息会读取本仓库最新 Release；下载更新包后直接覆盖站点根目录，不需要在服务器上重新执行 Composer。

> `Release` 包内置 `vendor`，并排除 `.git`、`.github`、`tests`、`runtime`、`database` 和 `.env`。更新前请备份数据库和 `.env`。

## SSH 证书部署私钥

SSH 证书部署支持两种私钥格式：

- PEM：`-----BEGIN RSA PRIVATE KEY-----` / `-----BEGIN PRIVATE KEY-----`
- OpenSSH：`-----BEGIN OPENSSH PRIVATE KEY-----`

支持 RSA、ECDSA、Ed25519，以及设置了私钥密码的 OpenSSH 私钥。私钥会在服务端转换为未加密 PEM 供 `ext-ssh2` 使用，临时密钥文件使用随机名、`0600` 权限，并在认证结束后删除。

## 绿联 NAS（UGOS Pro）证书部署

本 Mod 新增「绿联NAS」自动部署类型，用于把证书导入绿联 UGOS Pro 的「控制面板 → 安全性 → 证书」，并在续期时自动替换同名证书。

### 配置

在「SSL 证书 → 自动部署账户」添加「绿联NAS」：

- 面板地址：`https://NAS地址:9443`（HTTP 默认端口 `9999`），不要带 `/ugreen` 等后缀。
- 登录账号 / 密码：需要管理员账号。
- 二次验证密钥：账号开启身份验证器（TOTP）二次验证时填写，Base32 密钥。

自动部署任务的设置：

- **同名证书处理**：默认「自动替换」。绿联 UGOS 不允许直接导入同名证书（错误码 `8306`），续期时会先删除旧证书再导入。
- **备用证书CN**：证书已分配给 WebServer/FTPS/WebDAV 时，会先把服务临时切到备用证书，删除并导入新证书后再切回；留空时优先使用系统默认证书（`UGREEN`）。切换期间 HTTPS/FTPS 可能短暂中断。
- 系统默认证书（`UGREEN`、`uglink`）不能替换或删除；`UGREENlink` 服务也不参与自动切换。
- 首次导入后如果证书还没有分配给服务，需要在「服务配置」手动选择一次；后续续期会自动沿用分配。

### 访问令牌说明

绿联的「访问令牌」（`ugpoa_v1...`）是 OpenCLI（`/ugreen/opencli/v1/`）的凭据，不是控制面板的登录会话。实测把它放到控制面板证书接口 `/ugreen/v1/security/ssl/*` 会返回：

```json
{"code":1010,"msg":"Token不可为空!","debug":"token format is invalid"}
```

OpenCLI 暴露的方法里没有证书导入；与证书相关的只有 `ctlserv.Internal/GetCertKey`（查询证书路径）、`GetTLSStatus`、`GetNginxInfo` 等只读方法。因此目前无法用访问令牌完成证书部署；自动部署仍需管理员账号密码（可配合 TOTP 密钥）。

## 功能特性（上游）

以下为上游原有功能，本 Mod 全部保留：

- 多用户管理，可为每个用户分配不同的域名解析权限；
- 提供 API 接口，可获取域名单独的登录链接，方便各种 IDC 系统对接；
- 容灾切换功能，支持 ping、tcp、http(s) 检测协议并自动暂停/修改域名解析，并支持发送通知；
- 定时切换功能，设置在指定时间/周期，自动修改/开启/暂停/删除域名解析；
- CF 优选 IP 功能，支持获取最新的 Cloudflare 优选 IP，并自动更新到解析记录；
- SSL 证书申请与自动部署功能，支持从 Let's Encrypt 等渠道申请 SSL 证书，并自动部署到各种面板、云服务商、服务器等；
- 支持邮件、微信公众号、Telegram、钉钉、飞书、企业微信等多种通知渠道；
- 提供 MCP 接口，可通过 AI Agent 管理域名解析、容灾切换、SSL 证书等功能。

支持的域名解析平台：阿里云、腾讯云、华为云、百度云、西部数码、火山引擎、DNSLA、CloudFlare、AWS Route 53、Namesilo、Dynadot、PowerDNS。

## 部署方式

### 源码部署（本 Mod）

> 上游 Release 包不包含本 Mod 改动；需要 OIDC、GHCR、CI 等增强请使用本仓库源码或 GHCR 镜像。

1. 克隆本仓库：

   ```bash
   git clone https://github.com/lyimoexiao/dnsmgr.git
   cd dnsmgr
   ```

2. 安装依赖：

   ```bash
   composer install --no-dev
   ```

3. 运行环境：

   - PHP 8.2+（以 `composer.json` 为准）
   - MySQL 5.6+ 或 SQLite
   - 需要 `curl`、`ftp`、`gd`、`mbstring`、`openssl`、`pdo`、`sockets`、`ssh2` 等扩展（见 `composer.json`）

4. 设置网站运行目录为 `public`，伪静态为 `ThinkPHP`。
5. 访问站点，按提示完成安装。
6. 已有站点升级：部署新代码后访问一次后台首页，触发 `update.sql`；首次使用 OIDC 前确认 `user_oidc` 表已创建。

#### 伪静态规则

Nginx：

```nginx
location ~* (runtime|application)/ {
    return 403;
}
location / {
    if (!-e $request_filename) {
        rewrite ^(.*)$ /index.php?s=$1 last; break;
    }
}
```

Apache：

```apache
<IfModule mod_rewrite.c>
  Options +FollowSymlinks -Multiviews
  RewriteEngine On

  RewriteCond %{REQUEST_FILENAME} !-d
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteRule ^(.*)$ index.php/$1 [QSA,PT,L]
</IfModule>
```

### Docker 部署（推荐）

本 Mod 镜像发布在 GHCR，支持 `linux/amd64` 和 `linux/arm64`：

```bash
docker pull ghcr.io/lyimoexiao/dnsmgr:latest

docker run --name dnsmgr -dit -p 8081:80 \
  -v /var/dnsmgr:/app/www \
  ghcr.io/lyimoexiao/dnsmgr:latest
```

如果 GHCR 包为 private，先登录：

```bash
docker login ghcr.io
```

镜像标签：

- `latest`：最近一次手动构建或 `v*` 标签构建
- `sha-<完整提交 SHA>`：对应提交
- `v*`：推送版本标签时生成

访问并安装好后，如果容灾切换未自动启动，重启容器即可：

```bash
docker restart dnsmgr
```

> 上游原版镜像 `netcccyun/dnsmgr` 和 `swr.cn-east-3.myhuaweicloud.com/netcccyun/dnsmgr` 不包含本 Mod 的 OIDC/CI 改动。

### docker-compose 部署

```yaml
services:
  dnsmgr-web:
    container_name: dnsmgr-web
    stdin_open: true
    tty: true
    ports:
      - 8081:80
    volumes:
      - ./web:/app/www
    image: ghcr.io/lyimoexiao/dnsmgr:latest
    depends_on:
      - dnsmgr-mysql
    networks:
      - dnsmgr-network

  dnsmgr-mysql:
    container_name: dnsmgr-mysql
    restart: always
    ports:
      - 3306:3306
    volumes:
      - ./mysql/conf/my.cnf:/etc/mysql/my.cnf
      - ./mysql/logs:/logs
      - ./mysql/data:/var/lib/mysql
    environment:
      - MYSQL_ROOT_PASSWORD=123456
      - TZ=Asia/Shanghai
    image: mysql:5.7
    networks:
      - dnsmgr-network

networks:
  dnsmgr-network:
    driver: bridge
```

运行前创建目录：

```bash
mkdir -p ./web
mkdir -p ./mysql/conf
mkdir -p ./mysql/logs
mkdir -p ./mysql/data
```

`mysql/conf/my.cnf`：

```ini
[mysqld]
sql_mode=STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION
```

登录 MySQL 容器创建数据库：

```bash
docker exec -it dnsmgr-mysql /bin/bash
mysql -uroot -p123456
create database dnsmgr;
```

在 install 界面连接 IP 填写 `dnsmgr-mysql`。

## 演示截图

> 以下截图为上游原版界面；本 Mod 新增的 OIDC 配置、OIDC 登录和个人设置绑定界面见 [docs/oidc.md](docs/oidc.md)。

添加域名账户

![](https://p0.meituan.net/csc/090508cdc7aaabd185ba9c76a8c099f9283946.png)

域名管理列表

![](https://p0.meituan.net/csc/60bf3f607d40f30f152ad1f6ee3be098357839.png)

域名 DNS 解析管理，支持解析批量操作

![](https://p0.meituan.net/csc/f99c599d4febced404c88672dd50d62c212895.png)

用户管理添加用户，支持为用户开启 API 接口

![](https://p0.meituan.net/csc/d1bd90bedca9b6cbc5da40286bdb5cd5228438.png)

CF 优选 IP 功能，添加优选 IP 任务

![](https://p1.meituan.net/csc/da70c76753aee4bce044d16fadd56e5f217660.png)

SSL 证书申请功能

![](https://blog.cccyun.cn/content/uploadfile/202412/QQ%E6%88%AA%E5%9B%BE20241221154857.png)

![](https://blog.cccyun.cn/content/uploadfile/202412/QQ%E6%88%AA%E5%9B%BE20241221154652.png?a)

SSL 证书自动部署功能

![](https://blog.cccyun.cn/content/uploadfile/202412/QQ%E6%88%AA%E5%9B%BE20241221154702.png)

![](https://blog.cccyun.cn/content/uploadfile/202412/QQ%E6%88%AA%E5%9B%BE20241221154804.png)

## 上游与致谢

本 Mod 基于 [netcccyun/dnsmgr](https://github.com/netcccyun/dnsmgr)，核心功能、界面和大部分文档来自上游。

- 上游作者：消失的彩虹海（https://blog.cccyun.cn）
- 上游仓库：https://github.com/netcccyun/dnsmgr
- License：Apache-2.0（沿用上游）
- 支持上游：欢迎给上游项目 Star、反馈或捐赠；本仓库只维护 Mod 差异，不代为接收捐赠。

## 免责声明

- 本项目为个人自用 Mod，不是上游官方项目，不提供商业支持。
- 使用前请备份数据库、`.env` 和证书私钥；建议先在测试环境验证。
- 因使用本 Mod 造成的任何损失，由使用者自行承担；上游核心功能的问题请反馈给上游项目。
