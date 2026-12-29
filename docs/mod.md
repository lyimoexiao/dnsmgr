# Mod 功能说明

本页说明本仓库相对上游新增的运行功能。OIDC 的完整配置见 [OIDC 单点登录](oidc.md)；镜像、CI、发版和在线更新见 [CI 与发布](ci.md)。

## OIDC 单点登录

- 标准 OpenID Connect：Authorization Code + PKCE、`state`/`nonce`、discovery、JWKS 验签，支持 RS/ES 算法。
- 首次登录可自动创建 `level=1` 普通用户，不授予域名权限；不按 email 自动关联本地账号。
- 支持“仅 OIDC 登录”；开启前必须至少有一个已绑定 OIDC 的管理员。
- 最后一个已绑定 OIDC 的管理员不能被解绑、删除、停用或降级。
- 已开启 TOTP 的用户仍然需要输入动态口令。
- 恢复命令：

  ```bash
  php think reset oidc_only          # 恢复账号密码登录
  php think reset oidc <用户名>      # 清除某个用户的 OIDC 绑定
  php think reset totp <用户名>      # 关闭 TOTP
  php think reset pwd <用户名> <密码> # 重置密码
  ```

完整配置、IdP 示例和当前限制见 [docs/oidc.md](oidc.md)。

## SSH 证书部署私钥

SSH 证书部署支持两种私钥格式：

- PEM：`-----BEGIN RSA PRIVATE KEY-----` / `-----BEGIN PRIVATE KEY-----`
- OpenSSH：`-----BEGIN OPENSSH PRIVATE KEY-----`

支持 RSA、ECDSA、Ed25519，以及设置了私钥密码的 OpenSSH 私钥。私钥会在服务端转换为未加密 PEM 供 `ext-ssh2` 使用，临时密钥文件使用随机名、`0600` 权限，并在认证结束后删除。

## 绿联 NAS（UGOS Pro）证书部署

新增「绿联NAS」自动部署类型，用于把证书导入绿联 UGOS Pro 的「控制面板 → 安全性 → 证书」，并在续期时自动替换同名证书。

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

## 数据库

本 Mod 新增 `user_oidc` 表，`dbversion` 为 `1050`，兼容 MySQL 5.6+ 和 SQLite。升级代码后访问一次后台首页，会触发 `update.sql` 并写入新版本号。

## 在线更新与版本

- 版本格式：`v<upstream_version>-<mod_suffix>`，例如 `v2.22.0-mod1`。
- 在线更新读取本仓库 GitHub Releases，不再请求上游 `auth.cccyun.cc`。
- 更新包内置 `vendor`，解压后直接覆盖站点根目录，不需要在服务器上重新执行 Composer。
- 发版和更新细节见 [CI 与发布](ci.md#release-与在线更新)。

> 更新前请备份数据库、`.env` 和证书私钥。
