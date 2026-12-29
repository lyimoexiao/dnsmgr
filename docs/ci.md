# CI、安全扫描与 GHCR 镜像

本 fork 保持 **public**。仓库内的 GitHub Actions 负责 PHP CI、安全扫描和多架构镜像发布。

## 工作流一览

| 工作流 | 文件 | 触发方式 | 作用 |
| --- | --- | --- | --- |
| `CI` | `.github/workflows/ci.yml` | push `main`、PR、手动 | PHP 8.2/8.3 语法检查、Composer 校验/安装、回归测试、ThinkPHP 启动、SQLite 全新安装 |
| `Security` | `.github/workflows/security.yml` | push `main`、PR、每周一、手动 | Composer audit、Dependency review、Trivy 扫描 |
| `Docker Build` | `.github/workflows/docker-build.yml` | 手动、推送 `v*` 标签 | 构建 amd64/arm64 镜像并推送到 GHCR |
| `Release` | `.github/workflows/release.yml` | 推送 `v*` 标签 | 打包根目录结构的 zip、内置 vendor，并创建 GitHub Release |

Dependabot 配置在 `.github/dependabot.yml`，会检查 Composer、GitHub Actions 和 Docker 基础镜像。

## 本地回归测试

安装依赖后运行：

```bash
php tests/run.php
```

`tests/run.php` 会自动发现并逐个执行 `tests/*-test.php`，每个文件在独立 PHP 进程中运行。新增功能测试只要按 `*-test.php` 命名，不需要修改 CI 或测试入口。

## GHCR 镜像

镜像地址：

```text
ghcr.io/lyimoexiao/dnsmgr
```

标签：

- `latest`：最近一次手动构建或 `v*` 标签构建
- `sha-<完整提交 SHA>`：对应提交
- `v*`：推送版本标签时额外生成

拉取：

```bash
docker pull ghcr.io/lyimoexiao/dnsmgr:latest
```

运行方式与 README 中的官方镜像一致：

```bash
docker run --name dnsmgr -dit -p 8081:80 \
  -v /var/dnsmgr:/app/www \
  ghcr.io/lyimoexiao/dnsmgr:latest
```

### 触发构建

在 GitHub Actions 页面手动运行，或使用 `gh`：

```bash
gh workflow run docker-build.yml --repo lyimoexiao/dnsmgr --ref main
gh run list --repo lyimoexiao/dnsmgr --workflow docker-build.yml
gh run watch --repo lyimoexiao/dnsmgr
```

也可以推送版本标签自动构建：

```bash
git tag v2.22.0-mod1
git push origin v2.22.0-mod1
```

### 认证与权限

- 构建使用仓库自带的 `GITHUB_TOKEN`，workflow 已声明 `packages: write`，无需额外 Secrets。
- 源码按当前提交 SHA 从 GitHub 归档下载，镜像内容与触发构建的分支/标签一致。
- 本仓库当前的 GHCR 包为 public，可直接匿名拉取；仓库本身也保持 public，不自动改可见性。如果以后把包改为 private，需要先 `docker login ghcr.io`。
- 如果推送时报 `permission denied`，检查 `Settings → Actions → General → Workflow permissions` 是否允许读写权限，以及 Package 是否允许该仓库写入。

## Release 与在线更新

本 Mod 的在线更新不再请求上游 `auth.cccyun.cc`，而是读取本仓库的 GitHub Releases：

- 配置项：`config/app.php` 中的 `update_repository`（默认 `lyimoexiao/dnsmgr`）
- 版本项：`config/app.php` 中的 `upstream_version` + `mod_suffix`，格式为 `<upstream_version>-<mod_suffix>`，例如 `2.22.0-mod1`
- 检查接口：`GET https://api.github.com/repos/<update_repository>/releases/latest`
- 下载资产：Release 中名称包含 `dnsmgr-mod` 的 `.zip`

发版流程：

1. 同步上游后更新 `config/app.php` 的 `upstream_version`；每次 Mod 发版递增 `mod_suffix`（如 `mod2`）。
2. 提交并推送 `main`。
3. 打标签并推送：

   ```bash
   git tag v2.22.0-mod2
   git push origin v2.22.0-mod2
   ```

4. `Release` workflow 会执行 `composer install --no-dev`，打包并创建 Release，资产名类似 `dnsmgr-mod-v2.22.0-mod2.zip`。
5. 后台「在线更新」和仪表盘版本信息会读取本仓库最新 Release；更新时下载 zip 并覆盖站点根目录，服务器不需要重新执行 Composer。

注意：

- Release 包是根目录结构，并内置 `vendor`；不要改用 GitHub 自动生成的 Source code zip 作为更新包，因为它会多一层目录。
- Release 包排除 `.git`、`.github`、`tests`、`runtime`、`database` 和 `.env`。
- 在线更新会覆盖代码文件，不会删除旧文件；更新前请备份数据库、`.env` 和证书私钥。
- 在线更新会校验证书，服务器需要配置 CA（`openssl.cafile` / `curl.cainfo` 或系统 CA）。
- GitHub API 未认证请求有速率限制，服务端会缓存最新 Release 信息 30 分钟；手动「检测更新」会强制刷新。
- 如果仓库改名，需要同步修改 `config/app.php` 的 `update_repository`。

## 安全扫描

### Composer audit

检查 `composer.lock` 中的已知漏洞：

```bash
composer audit --locked --no-dev
```

### Dependency review

在 Pull Request 中检查新增/变更依赖，默认阻止引入 high 及以上严重级别的漏洞。需要仓库启用 Dependency Graph。

### Trivy

扫描依赖漏洞、泄露密钥和 Dockerfile 配置问题，并把 SARIF 上传到仓库的 Security 标签页。

- 扫描范围：仓库文件系统
- 严重级别：`CRITICAL,HIGH`
- 已忽略 `DS-0002`（容器以 root 启动 nginx/supervisord 的基线配置），原因见 `.trivyignore`

### GitHub 原生安全功能

建议在仓库的 Security 设置中保持开启：

- Dependabot alerts
- Dependabot security updates
- Secret scanning
- Secret scanning push protection

GitHub CodeQL 目前不支持 PHP，因此本仓库不使用 CodeQL；PHP 侧的依赖漏洞由 Composer audit、Dependency review 和 Trivy 覆盖。

## 本地验证

```bash
composer validate --no-check-publish
composer install --no-interaction --prefer-dist --ignore-platform-req=ext-ssh2
find . -path ./vendor -prune -o -name '*.php' -print0 | xargs -0 -n1 -P4 php -l
php think list
php think route:list
composer audit --locked --no-dev
```

## Fork 工作流索引说明

GitHub 对 fork 的 Actions 工作流索引可能延迟。如果合并到 `main` 后 Actions 页面仍显示 “No workflows found”，通常是索引延迟；推送一次 `.github/workflows/` 下的真实变更（而不是空提交）后等待几分钟，或在 Actions 页面点击启用工作流。
