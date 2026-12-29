# 部署与升级

本页保留完整的源码、Docker 和 docker-compose 部署步骤；只想快速跑起来可以看 [README 的快速开始](../README.md#快速开始)。

## 源码部署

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
   - 需要 `curl`、`ftp`、`gd`、`mbstring`、`openssl`、`pdo`、`sockets`、`ssh2`、`zip` 等扩展

4. 设置网站运行目录为 `public`，伪静态使用 ThinkPHP 规则。
5. 访问站点，按提示完成安装。
6. 已有站点升级：部署新代码后访问一次后台首页，触发 `update.sql`；首次使用 OIDC 前确认 `user_oidc` 表已创建。

### 伪静态规则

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

## Docker 部署（推荐）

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

## docker-compose 部署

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

## 升级与备份

- 升级前备份数据库、`.env` 和证书私钥。
- 源码部署：拉取新代码后重新 `composer install`，访问后台首页触发数据库升级。
- Docker 部署：拉取新镜像后重建容器；数据在挂载的 `/app/www` 和外部数据库中。
- 在线更新：见 [CI 与在线更新](ci.md#release-与在线更新)。
