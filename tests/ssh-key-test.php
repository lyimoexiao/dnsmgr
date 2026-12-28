<?php

/**
 * SSH 私钥格式转换回归测试。
 *
 * 不连接真实服务器，只验证 PEM / OpenSSH 私钥能被转换成 libssh2 可用的
 * 未加密 PEM，并导出对应的 OpenSSH 公钥。
 */

require __DIR__ . '/../vendor/autoload.php';

use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\RSA;

$object = new \app\lib\deploy\ssh([]);
$method = new ReflectionMethod($object, 'loadKeyPair');
$method->setAccessible(true);

$cases = [
    'RSA OpenSSH' => [
        'key' => RSA::createKey(2048),
        'passphrase' => 'test-pass',
        'public_prefix' => 'ssh-rsa',
        'private_header' => 'BEGIN RSA PRIVATE KEY',
    ],
    'ECDSA OpenSSH' => [
        'key' => EC::createKey('nistp256'),
        'passphrase' => 'test-pass',
        'public_prefix' => 'ecdsa-sha2-nistp256',
        'private_header' => 'BEGIN PRIVATE KEY',
    ],
    'Ed25519 OpenSSH' => [
        'key' => EC::createKey('Ed25519'),
        'passphrase' => 'test-pass',
        'public_prefix' => 'ssh-ed25519',
        'private_header' => 'BEGIN PRIVATE KEY',
    ],
];

foreach ($cases as $name => $case) {
    $openSsh = $case['key']->withPassword($case['passphrase'])->toString('OpenSSH');
    [$privateKeyPem, $publicKey] = $method->invoke($object, $openSsh, $case['passphrase']);

    if (!str_contains($privateKeyPem, $case['private_header'])) {
        throw new RuntimeException($name . ' 私钥转换格式不正确');
    }
    if (!str_starts_with(trim($publicKey), $case['public_prefix'] . ' ')) {
        throw new RuntimeException($name . ' 公钥导出格式不正确');
    }
    if (!openssl_pkey_get_private($privateKeyPem)) {
        throw new RuntimeException($name . ' 转换后的 PEM 无法被 OpenSSL 读取');
    }
    echo $name . " OK\n";
}

$pemKey = RSA::createKey(2048)->withPassword(false)->toString('PKCS1');
[$privateKeyPem, $publicKey] = $method->invoke($object, $pemKey, '');
if (!str_starts_with(trim($publicKey), 'ssh-rsa ')
    || !openssl_pkey_get_private($privateKeyPem)) {
    throw new RuntimeException('PEM 私钥兼容性测试失败');
}
echo "PEM RSA OK\n";
echo "SSH key conversion OK\n";
