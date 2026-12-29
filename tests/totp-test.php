<?php

/**
 * TOTP 回归测试。
 *
 * 使用 RFC 6238 的 SHA1 测试密钥，校验 code() 在固定时间点的输出。
 */

require __DIR__ . '/../vendor/autoload.php';

use app\lib\TOTP;

function check($cond, $name)
{
    if (!$cond) {
        throw new RuntimeException($name . ' failed');
    }
    echo "  " . $name . " OK\n";
}

$totp = TOTP::create('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');

check($totp->code(59) === '287082', 'timestamp 59');
check($totp->code(1111111109) === '081804', 'timestamp 1111111109');
check($totp->verify('287082', 59), 'verify matches code');

echo "TOTP OK\n";
