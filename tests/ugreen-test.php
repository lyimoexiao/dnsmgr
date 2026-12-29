<?php

/**
 * 绿联NAS（UGOS Pro）证书部署流程回归测试。
 *
 * 不连接真实 NAS：在测试内模拟 UGOS 的登录、证书列表、导入、导出、删除和
 * 服务配置接口，覆盖首次导入、cover 覆盖、删除后重建、服务切换、中断恢复
 * 和失败回滚等场景。
 */

require __DIR__ . '/../vendor/autoload.php';

use app\lib\deploy\ugreen;

function check($cond, $name)
{
    if (!$cond) {
        throw new RuntimeException($name . ' failed');
    }
    echo "  " . $name . " OK\n";
}

function makeCert($cn, $days, $caPem = null, $caKey = null)
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => $cn], $key, ['digest_alg' => 'sha256']);
    $cert = openssl_csr_sign($csr, $caPem, $caKey, $days, ['digest_alg' => 'sha256']);
    openssl_x509_export($cert, $pem);
    openssl_pkey_export($key, $keyPem);
    $parsed = openssl_x509_parse($pem, true);
    return [
        'leaf' => $pem,
        'key' => $keyPem,
        'subject' => $cn,
        'expires' => $parsed['validTo_time_t'],
    ];
}

function jsonResponse($data, $headers = [])
{
    return ['code' => 200, 'headers' => $headers, 'body' => json_encode($data)];
}

function errorResponse($code, $msg)
{
    return jsonResponse(['code' => $code, 'msg' => $msg]);
}

function decodeSealed($cipher, $privateKey)
{
    $raw = base64_decode($cipher);
    $size = intval(openssl_pkey_get_details($privateKey)['bits'] / 8);
    $out = '';
    for ($offset = 0; $offset < strlen($raw); $offset += $size) {
        openssl_private_decrypt(substr($raw, $offset, $size), $dec, $privateKey, OPENSSL_PKCS1_PADDING);
        $out .= $dec;
    }
    return $out;
}

$state = [
    'certs' => [],
    'settings' => ['webserver' => ['UGREEN'], 'ftps' => ['UGREEN'], 'webdav' => ['UGREEN'], 'UGREENlink' => ['UGLINK']],
    'token' => 'session-token',
    'coverSupported' => false,
    'failImport' => 0,
    'actions' => [],
];

$checkKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$tokenKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$state['checkPublicPem'] = openssl_pkey_get_details($checkKey)['key'];
$state['tokenPublicPem'] = openssl_pkey_get_details($tokenKey)['key'];

$caKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$caCsr = openssl_csr_new(['commonName' => 'Test CA'], $caKey, ['digest_alg' => 'sha256']);
$caCert = openssl_csr_sign($caCsr, null, $caKey, 365, ['digest_alg' => 'sha256']);
openssl_x509_export($caCert, $caPem);
openssl_pkey_export($caKey, $caKeyPem);

$defaultCert = makeCert('UGREEN', 365, $caPem, $caKey);
$defaultCert['isDefault'] = 1;

function resetState($withExisting, $existing, $defaultCert)
{
    global $state;
    $state['certs'] = [$defaultCert['subject'] => $defaultCert];
    $state['settings'] = ['webserver' => ['UGREEN'], 'ftps' => ['UGREEN'], 'webdav' => ['UGREEN'], 'UGREENlink' => ['UGLINK']];
    $state['coverSupported'] = false;
    $state['failImport'] = 0;
    $state['actions'] = [];
    if ($withExisting) {
        $state['certs'][$existing['subject']] = $existing;
        $state['settings']['webserver'] = [$existing['subject']];
    }
}

function refreshBeUsed()
{
    global $state;
    foreach ($state['certs'] as &$cert) {
        $cert['beUsed'] = [];
        foreach ($state['settings'] as $service => $value) {
            $values = is_array($value) ? $value : [$value];
            foreach ($values as $item) {
                if (is_string($item) && strcasecmp($item, $cert['subject']) === 0) {
                    $cert['beUsed'][] = $service;
                    break;
                }
            }
        }
    }
}

function setting($name)
{
    global $state;
    $value = $state['settings'][$name] ?? null;
    return is_array($value) ? reset($value) : $value;
}

function http_request($url, $data = null, $referer = null, $cookie = null, $headers = null, $proxy = false, $method = null, $timeout = 10)
{
    global $state, $checkKey, $tokenKey, $caPem;
    $path = parse_url($url, PHP_URL_PATH);
    parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
    $method = $method ?: ($data ? 'POST' : 'GET');
    $headers = $headers ?: [];

    if ($path === '/ugreen/v1/verify/check') {
        return jsonResponse(['code' => 200, 'data' => []], ['x-rsa-token' => [base64_encode($state['checkPublicPem'])]]);
    }
    if ($path === '/ugreen/v1/verify/login') {
        $password = decodeSealed($data['password'], $checkKey);
        if ($password !== 'secret') {
            return errorResponse(1003, 'bad password');
        }
        return jsonResponse([
            'code' => 200,
            'data' => [
                'token' => $state['token'],
                'public_key' => base64_encode($state['tokenPublicPem']),
                'auth_type' => 'header',
            ],
        ], ['Set-Cookie' => ['token=cookie-token; Path=/', 'token_uid=1000; Path=/']]);
    }

    if (($headers['x-ugreen-security-key'] ?? '') !== md5($state['token'])) {
        return errorResponse(1002, 'bad security key');
    }
    if (decodeSealed($headers['x-ugreen-token'] ?? '', $tokenKey) !== $state['token']) {
        return errorResponse(1002, 'bad token');
    }
    if (strpos($cookie ?? '', 'token=cookie-token') === false) {
        return errorResponse(1002, 'missing cookie');
    }

    switch ($path) {
        case '/ugreen/v1/security/ssl/list':
            refreshBeUsed();
            return jsonResponse(['code' => 200, 'data' => ['result' => array_values($state['certs'])]]);

        case '/ugreen/v1/security/ssl/getsettings':
            return jsonResponse(['code' => 200, 'data' => $state['settings']]);

        case '/ugreen/v1/security/ssl/settings':
            $state['actions'][] = 'settings';
            $state['settings'] = array_merge($state['settings'], $data);
            $state['settings']['UGREENlink'] = ['UGLINK'];
            return jsonResponse(['code' => 200, 'data' => []]);

        case '/ugreen/v1/security/ssl/import':
            $cover = intval($query['cover'] ?? 0);
            $leaf = '';
            $key = '';
            $chain = '';
            foreach ((array)$data as $part) {
                if (($part['filename'] ?? '') === 'cert.pem') {
                    $leaf = $part['contents'];
                } elseif (($part['filename'] ?? '') === 'privkey.pem') {
                    $key = $part['contents'];
                } elseif (($part['filename'] ?? '') === 'chain.pem') {
                    $chain = $part['contents'];
                }
            }
            $parsed = openssl_x509_parse($leaf, true);
            $subject = $parsed['subject']['CN'];
            $state['actions'][] = 'import:' . $subject . ':cover=' . $cover;
            if ($cover === 0 && $state['failImport'] > 0) {
                $state['failImport']--;
                return errorResponse(5000, 'import injected failure');
            }
            if (isset($state['certs'][$subject])) {
                if ($cover !== 1 || !$state['coverSupported']) {
                    return errorResponse(8306, 'certificate exists');
                }
                $state['certs'][$subject]['leaf'] = $leaf;
                $state['certs'][$subject]['key'] = $key;
                $state['certs'][$subject]['chain'] = $chain;
                $state['certs'][$subject]['expired'] = $parsed['validTo_time_t'];
            } else {
                $state['certs'][$subject] = [
                    'subject' => $subject,
                    'issuer' => 'Test CA',
                    'expired' => $parsed['validTo_time_t'],
                    'isDefault' => 0,
                    'leaf' => $leaf,
                    'key' => $key,
                    'chain' => $chain,
                ];
            }
            return jsonResponse(['code' => 200, 'data' => []]);

        case '/ugreen/v1/security/ssl/cert/delete':
            $subject = $query['cert'];
            $state['actions'][] = 'delete:' . $subject;
            if (!isset($state['certs'][$subject])) {
                return errorResponse(8305, 'certificate not found');
            }
            if (!empty($state['certs'][$subject]['isDefault'])) {
                return errorResponse(8307, 'default certificate');
            }
            foreach ($state['settings'] as $service => $value) {
                $values = is_array($value) ? $value : [$value];
                foreach ($values as $item) {
                    if (is_string($item) && strcasecmp($item, $subject) === 0) {
                        return errorResponse(8308, 'certificate in use');
                    }
                }
            }
            unset($state['certs'][$subject]);
            return jsonResponse(['code' => 200, 'data' => []]);

        case '/ugreen/v1/security/ssl/export':
            $subject = $query['cert'];
            if (!isset($state['certs'][$subject]) || empty($state['certs'][$subject]['leaf'])) {
                return errorResponse(8305, 'certificate not found');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'ugm');
            $zip = new ZipArchive();
            $zip->open($tmp, ZipArchive::OVERWRITE);
            $zip->addFromString('cert.pem', $state['certs'][$subject]['leaf']);
            $zip->addFromString('privkey.pem', $state['certs'][$subject]['key']);
            if (!empty($state['certs'][$subject]['chain'])) {
                $zip->addFromString('chain.pem', $state['certs'][$subject]['chain']);
            }
            $zip->close();
            $body = file_get_contents($tmp);
            unlink($tmp);
            return ['code' => 200, 'headers' => [], 'body' => $body];
    }

    return errorResponse(9404, 'unknown endpoint ' . $path);
}

function deploy($cert, $config = [], &$info = null, &$logs = null)
{
    $logs = [];
    $info = $info ?? [];
    $client = new ugreen(['url' => 'https://nas.example.com:9443', 'username' => 'admin', 'password' => 'secret']);
    $client->setLogger(function ($line) use (&$logs) {
        $logs[] = $line;
    });
    $client->deploy($cert['leaf'], $cert['key'], $config, $info);
    return $logs;
}

function expectException($fn, $needle, $name)
{
    try {
        $fn();
    } catch (Exception $e) {
        if (strpos($e->getMessage(), $needle) === false) {
            throw new RuntimeException($name . ' wrong exception: ' . $e->getMessage());
        }
        echo "  " . $name . " OK\n";
        return $e;
    }
    throw new RuntimeException($name . ' did not throw');
}

$old = makeCert('nas.example.com', 10, $caPem, $caKey);
$new = makeCert('nas.example.com', 60, $caPem, $caKey);

echo "fresh import\n";
resetState(false, null, $defaultCert);
deploy($new);
check(isset($state['certs']['nas.example.com']), 'cert added');
check($state['certs']['nas.example.com']['expired'] === $new['expires'], 'expiry');
check(setting('webserver') === 'UGREEN', 'settings untouched');

echo "cover renewal\n";
resetState(true, $old, $defaultCert);
$state['coverSupported'] = true;
deploy($new);
check($state['certs']['nas.example.com']['expired'] === $new['expires'], 'replaced');
check(!in_array('delete:nas.example.com', $state['actions'], true), 'no delete');
check(setting('webserver') === 'nas.example.com', 'assignment kept');
check(in_array('import:nas.example.com:cover=1', $state['actions'], true), 'cover used');

echo "rotation renewal\n";
resetState(true, $old, $defaultCert);
deploy($new);
check($state['certs']['nas.example.com']['expired'] === $new['expires'], 'replaced');
check(in_array('delete:nas.example.com', $state['actions'], true), 'deleted old');
check(setting('webserver') === 'nas.example.com', 'assignment restored');
check(in_array('import:nas.example.com:cover=0', $state['actions'], true), 'fresh import used');

echo "already up to date\n";
$logs = deploy($new);
check(in_array('证书 nas.example.com 已是最新，无需更新', $logs, true), 'skip log');

echo "pending recovery\n";
$state['settings']['webserver'] = ['UGREEN'];
$info = ['ugreen_pending' => ['subject' => 'nas.example.com', 'expires' => $new['expires'], 'services' => ['webserver']]];
deploy($new, [], $info);
check(setting('webserver') === 'nas.example.com', 'pending restored');
check(($info['ugreen_pending'] ?? null) === null, 'pending cleared');

echo "UGREENlink protection\n";
resetState(false, null, $defaultCert);
$uglinkOld = makeCert('UGLINK', 30, $caPem, $caKey);
$uglinkNew = makeCert('UGLINK', 90, $caPem, $caKey);
$state['certs']['UGLINK'] = $uglinkOld;
$state['settings']['UGREENlink'] = ['UGLINK'];
expectException(function () use ($uglinkNew) {
    deploy($uglinkNew);
}, '无法自动替换', 'rejects UGREENlink');

echo "default certificate\n";
resetState(false, null, $defaultCert);
expectException(function () use ($defaultCert) {
    $fake = $defaultCert;
    // 同名证书有效期不同才会进入替换逻辑
    $stateCert = $defaultCert;
    $stateCert['expired'] = $defaultCert['expires'] - 100;
    $GLOBALS['state']['certs']['UGREEN'] = $stateCert;
    deploy($fake);
}, '系统默认证书', 'rejects default');

echo "no replace\n";
resetState(true, $old, $defaultCert);
expectException(function () use ($new) {
    deploy($new, ['replace' => '0']);
}, '不替换同名证书', 'rejects replace=0');

echo "restore on import failure\n";
resetState(true, $old, $defaultCert);
$state['failImport'] = 1;
$info = [];
expectException(function () use ($new, &$info) {
    deploy($new, [], $info);
}, '已恢复原证书', 'reports restore');
check(isset($state['certs']['nas.example.com']), 'old cert restored');
check($state['certs']['nas.example.com']['expired'] === $old['expires'], 'old expiry restored');
check(setting('webserver') === 'nas.example.com', 'assignment restored');
check(($info['ugreen_pending'] ?? null) === null, 'pending cleared after restore');

echo "all flows ok\n";
