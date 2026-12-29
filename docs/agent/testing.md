# 测试指南

本仓库没有 PHPUnit。回归测试是 `tests/*-test.php` 独立脚本，由 `tests/run.php` 逐个发现并在独立 PHP 进程中执行。

## 运行

```bash
composer install --ignore-platform-req=ext-ssh2
php tests/run.php
```

只跑一个文件：

```bash
php tests/ugreen-test.php
```

CI 在 PHP 8.2 和 8.3 上各跑一次 `php tests/run.php`；PHP 8.3 额外跑 SQLite 全新安装 smoke test。

## 新增测试

1. 文件名以 `-test.php` 结尾，例如 `tests/foo-test.php`。
2. 不需要改 CI、`composer.json` 或 `tests/run.php`。
3. 失败时用非零退出码退出；未捕获的异常会自然产生非零退出码。
4. 输出保持简短：每个断言一行，最后一行总结。

不要依赖测试执行顺序。每个文件在独立进程里运行，但同一文件内的全局状态仍然共享。

## 基本结构

```php
<?php

require __DIR__ . '/../vendor/autoload.php';

use app\lib\deploy\foo;

function check($cond, $name)
{
    if (!$cond) {
        throw new RuntimeException($name . ' failed');
    }
    echo "  " . $name . " OK\n";
}

// ... 测试
echo "Foo OK\n";
```

## 假 HTTP

provider 通过全局函数 `http_request()` 发请求。测试在加载 provider 类之前定义同名函数，就能完全拦住网络：

```php
function http_request($url, $data = null, $referer = null, $cookie = null, $headers = null, $proxy = false, $method = null, $timeout = 10)
{
    // 按 URL/方法返回假响应；未知 URL 必须报错，不能静默成功
}
```

要点：

- 参数顺序必须和 `app/common.php` 里的真实函数一致，否则测试会在错误的位置读到值。
- 未知 URL、未知方法、缺少认证头都返回错误或抛异常；不要给一个“万能成功”响应。
- 需要模拟状态时，用文件顶部的 `$state` 数组记录证书、配置、调用顺序；每个场景前重置。
- 不要在测试里 `require app/common.php`，否则会和假函数重名。
- 断言请求形状（路径、query、multipart 字段、认证头），不只断言最终结果。

`tests/ugreen-test.php` 是一个完整例子：假 UGOS 服务覆盖登录、证书列表、导入、删除、服务切换、失败注入和回滚。

## 加密与证书

- 用 `openssl_pkey_new()`、`openssl_csr_new()`、`openssl_csr_sign()` 现场生成 CA 和叶证书，避免提交过期证书夹具。
- 需要固定时间点时，给方法传时间戳，不要 `sleep()` 等真实时间。
- TOTP 用 RFC 6238 向量：`tests/totp-test.php` 里的密钥和时间点是标准值。
- 私钥、密码、token 用测试专用假值；不要把真实凭据写进测试或日志。

## 临时文件

- 用 `tempnam(sys_get_temp_dir(), 'prefix')`，不要硬编码 `/tmp`。
- 测试结束前 `unlink()`/`rmdir()`；失败路径也要清理。
- 需要 `ZipArchive` 的测试在 CI 的扩展列表里已有 `zip`；本地缺扩展时要明确跳过还是失败，不要静默通过。

## 该覆盖什么

每个 provider/服务至少考虑：

- 首次成功；
- 重复执行（幂等）；
- 同名/同资源已存在；
- 外部接口返回业务错误；
- 网络失败/超时；
- 部分成功后失败，是否能回滚；
- 进程中断后再次执行，是否能恢复；
- 用户显式配置与默认值冲突。

只测 happy path 的测试不算完成。

## 手工验证

自动测试不能替代真实设备。涉及真实面板、NAS、DNS 厂商、ACME 的改动，至少在一台真实环境验证一次，并在提交正文写：

- 用了什么设备/服务、什么版本；
- 验证了哪些路径；
- 哪些没有验证。

不要把真实地址、账号、密码、私钥写进提交或测试。
