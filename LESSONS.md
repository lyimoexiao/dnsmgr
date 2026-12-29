# Lessons from merged work

本仓库的代码由人和 agent 一起维护。每次修复、发版或线上问题之后，把“本可以更早发现”的点记在这里。格式：规则 → 为什么 → 证据（提交/日期）。

同一类问题出现 3 次，就搬到 [docs/agent/code-standards.md](docs/agent/code-standards.md)，并在本文件标记“已移入规范”。

这份文件不是 changelog，只记会改变下次做法的教训。

## 2026-12-28 · 在线更新必须切断上游

- 规则：fork 的版本检查只能读本仓库 Releases；改版本显示时，把所有入口一起改。
- 为什么：仪表盘、更新页、`UpdateService` 都可能各自请求上游；只改一处会留下一半流量。
- 证据：`f71488d` 之前，仪表盘仍请求 `auth.cccyun.cc` 的 JSONP；改成 `/version` 本地接口 + `UpdateService` 本仓库 Release 后，grep `auth.cccyun.cc` 才归零。

## 2026-12-28 · Docker 多架构不要用 QEMU 硬扛

- 规则：amd64/arm64 用原生 runner 并行构建，再合并 manifest；不要为了省事回到 QEMU。
- 为什么：QEMU 构建 arm64 在 14 分钟内都没完成；原生 arm64 只用 1m31s。
- 证据：`d9c9509`；`docker-build.yml` 的 `Build amd64` / `Build arm64` / `Merge multi-arch manifest`。

## 2026-12-28 · OpenSSH 私钥不是 PEM

- 规则：SSH 部署支持 `-----BEGIN OPENSSH PRIVATE KEY-----` 时，要先转成 ext-ssh2 能读的未加密 PEM，并覆盖 RSA/ECDSA/Ed25519 和带密码的私钥。
- 为什么：ext-ssh2 不认 OpenSSH 新格式；只测 RSA PEM 会漏掉大多数现代密钥。
- 证据：`763a8ef`；`tests/ssh-key-test.php` 覆盖 4 种输入。

## 2026-12-29 · 外部不可逆操作要有回滚和断点

- 规则：删除/覆盖外部资源前先导出；服务切换先切备用；失败要恢复；进程可能中断，所以把待补动作写进 `$info`。
- 为什么：绿联 UGOS 不允许直接导入同名证书（8306），只能先删；删除后导入失败会把站点置于无证书状态。
- 证据：`616dac1`；`ugreen.php` 的 `exportCertificate()` → 切备用 → 删除 → 导入 → 切回；`ugreen_pending` 处理中断。

## 2026-12-29 · 一个功能模块的测试不要变成一条 CI 步骤

- 规则：CI 只跑一个测试入口，测试文件按命名自动发现；新增功能测试不改 workflow。
- 为什么：每加一个模块就加一条 `php tests/xxx-test.php`，CI 会变成功能清单，容易漏加、重复加、顺序耦合。
- 证据：`2ac75bf`；`tests/run.php` 替代三条独立步骤。

## 2026-12-29 · 本地登录验证先处理验证码

- 规则：新装 SQLite 站点的 `vcode` 默认为 `1`；用脚本登录前先设为 `0` 并清缓存，或按验证码流程取码。
- 为什么：直接 POST 登录会因缺少验证码抛 `TypeError`，后续请求全部“未登录”，看起来像权限问题。
- 证据：本地验证时 `dnsmgr_config.vcode=1` 导致 `Captcha::check(null)`；设为 `0` 后登录和 `/version` 验证通过。

## 2026-12-28 · Docker tag 不接受 `+`

- 规则：Mod 版本用 `-modN`，不要用 `+modN`；Git 标签、Docker 标签、Release 资产名统一。
- 为什么：SemVer 构建元数据用 `+`，但 Docker tag 会被 metadata-action 清洗成 `-`，导致本地标签和远端不一致。
- 证据：`f71488d` 的版本规则；GHCR 标签 `v2.22.0-mod1`。

## 2026-12-28 · 包可见性不等于仓库可见性

- 规则：GHCR 包改成 public 后，用匿名 token 拉 manifest 验证，不要只看仓库是 public。
- 为什么：GitHub Package 有自己的可见性设置；仓库 public 不代表匿名能拉镜像。
- 证据：`1d5276d`；用 `https://ghcr.io/token?scope=repository:...:pull` 验证 tags 和 manifest。
