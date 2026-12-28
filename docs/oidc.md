# OIDC 单点登录

本项目支持标准 OpenID Connect（Authorization Code + PKCE）登录，可对接 Keycloak、Authentik、Authelia、Google、Microsoft Entra ID 等提供商。

> OIDC 只负责身份认证。用户等级、域名权限仍由「用户管理」在本地分配，不会根据 IdP 的组或角色自动提权。

## 前置条件

- 站点已通过 HTTPS 访问（OIDC 的 Issuer、JWKS、Token 端点必须是 HTTPS；仅 localhost 调试允许 HTTP）。
- 服务器时间准确，误差建议不超过 60 秒。
- 服务器能访问 IdP 的 discovery、JWKS、Token 和 UserInfo 地址。
- PHP 已启用 `curl`、`openssl`、`mbstring` 扩展。
- 服务器 PHP 已配置可用的 CA 证书（`openssl.cafile` / `curl.cainfo` 或系统 CA），否则 HTTPS 的 discovery/JWKS 请求会失败。

## 配置步骤

### 1. 在 IdP 创建客户端

在 OIDC 提供商中新建一个 Web 应用 / OIDC Client，回调地址填写：

```text
https://你的域名/oidc/callback
```

如果站点部署在反向代理后面，或自动生成的地址不正确，可以设置 `[APP] HOST`：

```ini
[APP]
HOST = https://dns.example.com
```

也可以在上方配置页的「回调地址覆盖」中单独填写完整回调地址。

### 2. 填写 OIDC 配置

进入「系统设置 > 登录设置 > OIDC 单点登录」，填写：

| 字段 | 说明 |
| --- | --- |
| 启用 OIDC | 开启后登录页显示 OIDC 按钮 |
| 按钮名称 | 登录页按钮文字，默认「OIDC 登录」 |
| Issuer | IdP 的 Issuer，例如 `https://keycloak.example.com/realms/main` |
| Client ID | IdP 分配的客户端 ID |
| Client Secret | IdP 分配的客户端密钥；已保存时留空表示不修改 |
| Scopes | 默认 `openid profile email`，必须包含 `openid` |
| Token 认证方式 | 默认 `client_secret_post`；部分 IdP 需要 `client_secret_basic`；公共客户端选 `none` |
| 回调地址 | 复制到 IdP 的白名单 |
| 回调地址覆盖 | 仅反向代理导致自动地址错误时填写 |
| 自动创建用户 | 首次 OIDC 登录时自动创建普通用户，默认开启 |
| 仅 OIDC 登录 | 禁用账号密码登录，开启前必须至少有一个管理员已绑定 OIDC |

保存前可以点击「测试连接」，确认 discovery 能正常拉取。

### 3. 绑定管理员账号

1. 先使用账号密码登录后台。
2. 打开右上角用户菜单 →「修改密码」。
3. 在「OIDC 登录」面板点击「绑定当前 OIDC 账户」，完成 IdP 授权。
4. 退出后即可使用 OIDC 登录。
5. 如需开启「仅 OIDC 登录」，请先确认上一步已完成，再开启开关。

> 开启「仅 OIDC 登录」后，系统会校验至少一个启用的管理员已绑定当前 Issuer，否则拒绝保存，避免把自己锁在门外。

## 账号绑定规则

- 绑定键是 `(issuer, sub)`，其中 `sub` 是 IdP 返回的稳定用户标识；不会用 email 自动匹配本地账号。
- 已绑定用户直接登录；被封禁的用户仍会被拒绝。
- 自动创建的用户是 `level=1` 普通用户，不会自动获得任何域名权限，需要管理员在「用户管理」中分配。
- 自动创建用户的密码是随机值，用户不知道密码；如需改为密码登录，请管理员重置密码。
- 一个本地用户在同一 Issuer 下只能绑定一个 OIDC 账户；不同 Issuer 可以分别绑定。
- 删除本地用户时，会同步删除其 OIDC 绑定。

## 仅 OIDC 登录与恢复

开启「仅 OIDC 登录」后，登录页只显示 OIDC 按钮，密码登录接口也会被服务端拒绝。

如果 IdP 故障、Client Secret 配错或管理员 OIDC 绑定丢失，可在服务器项目根目录执行：

```bash
# 恢复账号密码登录（不会关闭 OIDC，只是重新允许密码登录）
php think reset oidc_only

# 清除某个用户的全部 OIDC 绑定
php think reset oidc 用户名

# 重置某个用户的密码
php think reset pwd 用户名 新密码

# 关闭某个用户的 TOTP
php think reset totp 用户名
```

解除「仅 OIDC 登录」后，用管理员账号密码登录即可重新配置。

## 常见 IdP 配置示例

### Keycloak

- Client authentication：开启
- Standard flow：开启
- Valid redirect URIs：`https://你的域名/oidc/callback`
- Web origins：按需填写站点域名
- Issuer 示例：`https://keycloak.example.com/realms/你的realm`

### Authentik

- Provider type：OIDC Provider
- Redirect URI：`https://你的域名/oidc/callback`
- Client type：Confidential
- Issuer 示例：`https://authentik.example.com/application/o/你的应用slug/`

### Google

- Application type：Web application
- Authorized redirect URI：`https://你的域名/oidc/callback`
- Issuer：`https://accounts.google.com`
- Scopes：`openid profile email`

### Microsoft Entra ID

- Redirect URI：`https://你的域名/oidc/callback`
- Issuer 示例：`https://login.microsoftonline.com/你的租户ID/v2.0`
- Token 认证方式通常使用 `client_secret_post`

## 故障排查

| 现象 | 排查方向 |
| --- | --- |
| 登录页没有 OIDC 按钮 | 检查是否启用、Issuer/Client ID/Secret 是否完整、`user_oidc` 表是否已升级 |
| `OIDC discovery 返回的 issuer 与配置不一致` | Issuer 必须与 discovery 返回的 `issuer` 完全一致（仅忽略末尾 `/`） |
| `OIDC 服务返回 HTTP 400（invalid_grant）` | 检查回调地址是否与 IdP 白名单完全一致、服务器时间是否准确、Code 是否被重复使用 |
| `OIDC id_token 签名验证失败` | 检查 IdP 是否轮换了签名密钥；确认服务器能访问 JWKS；确认使用的是 RS/ES 系列算法 |
| `OIDC id_token audience 校验失败` | Client ID 填错，或 IdP 返回的 audience 不是该客户端 |
| `OIDC 登录会话已过期` | 在 IdP 停留超过 10 分钟，或浏览器丢失了会话 Cookie；重新点击 OIDC 登录 |
| 反向代理后回调地址是 http 或内网地址 | 设置 `[APP] HOST`，或填写「回调地址覆盖」 |
| 开启仅 OIDC 后无法登录 | 在服务器执行 `php think reset oidc_only` |

## 安全说明

- 登录使用 Authorization Code + PKCE(S256)、一次性 `state` 和 `nonce`。
- `id_token` 使用 discovery 文档声明的 JWKS 验签，校验 `iss/aud/azp/exp/nbf/iat/nonce/sub`，拒绝 `none`、HS*、PS*、EdDSA 等不支持的算法。
- 只允许 HTTPS 的 IdP 端点（localhost 调试除外），TLS 证书校验开启。
- OIDC 登录成功后会重建 session id。
- 绑定/解绑使用 session CSRF token，并且只允许已登录用户操作。
- Client Secret 与现有 SMTP 密码、API 密钥一样存放在 `config` 表中，请保护好数据库和备份文件。
- 不建议在公网 HTTP 站点上启用 OIDC，授权码和 Token 可能在传输中泄露。

## 当前限制

- 单实例只支持一个 OIDC 提供商（数据库结构已按 issuer 预留多提供商能力）。
- 不做 IdP 组/角色到本地管理员/权限的自动映射。
- 不保存 refresh token，不做 RP-initiated logout。
- 不支持 `form_post` 响应模式，使用标准 `query` 回调。
- 不支持 JWE 加密的 `id_token`（仅支持签名的 JWS）。
