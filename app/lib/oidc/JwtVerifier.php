<?php

namespace app\lib\oidc;

use Exception;

/**
 * 校验 OpenID Connect id_token（JWS）。
 *
 * 只接受 RS/ES 系列非对称签名算法，公钥必须来自 discovery 文档声明的 JWKS。
 */
class JwtVerifier
{
    private const ALLOWED_ALGS = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512'];
    private const CLOCK_SKEW = 60;

    /**
     * @param string $jwt      id_token
     * @param array  $jwks     discovery 返回的 JWKS
     * @param string $issuer   期望的 issuer
     * @param string $clientId 期望的 audience
     * @param string $nonce    本次授权请求生成的 nonce
     * @return array id_token payload
     */
    public static function verify(string $jwt, array $jwks, string $issuer, string $clientId, string $nonce): array
    {
        [$header, $payload, $signature, $signedData] = self::parse($jwt);

        $alg = $header['alg'] ?? '';
        if (!is_string($alg) || !in_array($alg, self::ALLOWED_ALGS, true)) {
            throw new Exception('OIDC id_token 使用了不支持的签名算法');
        }
        if (!empty($header['crit'])) {
            throw new Exception('OIDC id_token 包含不支持的 crit 头');
        }

        $kid = $header['kid'] ?? '';
        if (!is_string($kid)) {
            $kid = '';
        }
        $key = self::findKey($jwks, $kid, $alg);
        if (!$key) {
            throw new JwtKeyNotFoundException('OIDC 签名密钥未找到');
        }
        if (!self::verifySignature($alg, $signedData, $signature, $key)) {
            throw new Exception('OIDC id_token 签名验证失败');
        }

        self::validateClaims($payload, $issuer, $clientId, $nonce);
        return $payload;
    }

    private static function parse(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new Exception('OIDC id_token 格式不正确');
        }
        $header = self::jsonDecodeBase64Url($parts[0]);
        $payload = self::jsonDecodeBase64Url($parts[1]);
        return [$header, $payload, self::base64UrlDecode($parts[2]), $parts[0] . '.' . $parts[1]];
    }

    private static function findKey(array $jwks, string $kid, string $alg): ?array
    {
        $keys = $jwks['keys'] ?? null;
        if (!is_array($keys)) {
            return null;
        }

        $matches = [];
        foreach ($keys as $key) {
            if (!is_array($key) || !self::isKeyAllowedForAlg($key, $alg)) {
                continue;
            }
            if ($kid !== '') {
                if (is_string($key['kid'] ?? null) && $key['kid'] === $kid) {
                    return $key;
                }
                continue;
            }
            $matches[] = $key;
        }

        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            throw new Exception('OIDC JWKS 中存在多个可用签名密钥，无法确定使用哪一个');
        }
        return null;
    }

    private static function isKeyAllowedForAlg(array $key, string $alg): bool
    {
        if (!empty($key['alg']) && $key['alg'] !== $alg) {
            return false;
        }
        if (!empty($key['use']) && $key['use'] !== 'sig') {
            return false;
        }
        if (!empty($key['key_ops'])) {
            if (!is_array($key['key_ops']) || !in_array('verify', $key['key_ops'], true)) {
                return false;
            }
        }

        if (str_starts_with($alg, 'RS')) {
            return ($key['kty'] ?? '') === 'RSA'
                && is_string($key['n'] ?? null) && $key['n'] !== ''
                && is_string($key['e'] ?? null) && $key['e'] !== '';
        }

        $curve = match ($alg) {
            'ES256' => 'P-256',
            'ES384' => 'P-384',
            'ES512' => 'P-521',
            default => '',
        };
        return $curve !== ''
            && ($key['kty'] ?? '') === 'EC'
            && ($key['crv'] ?? '') === $curve
            && is_string($key['x'] ?? null) && $key['x'] !== ''
            && is_string($key['y'] ?? null) && $key['y'] !== '';
    }

    private static function verifySignature(string $alg, string $signedData, string $signature, array $key): bool
    {
        $publicKey = self::buildPublicKey($key);
        if ($publicKey === '') {
            return false;
        }
        if (str_starts_with($alg, 'ES')) {
            $signature = self::joseToDerSignature($signature, $alg);
        }

        $result = @openssl_verify($signedData, $signature, $publicKey, self::opensslAlgorithm($alg));
        if ($result === false) {
            throw new Exception('OIDC id_token 签名验证失败，当前 PHP OpenSSL 不支持该签名算法');
        }
        return $result === 1;
    }

    private static function validateClaims(array $payload, string $issuer, string $clientId, string $nonce): void
    {
        $tokenIssuer = $payload['iss'] ?? '';
        if (!is_string($tokenIssuer) || rtrim($tokenIssuer, '/') !== rtrim($issuer, '/')) {
            throw new Exception('OIDC id_token issuer 校验失败');
        }

        $audiences = $payload['aud'] ?? null;
        if (!is_array($audiences)) {
            $audiences = [$audiences];
        }
        $audiences = array_values(array_filter($audiences, 'is_string'));
        if (!in_array($clientId, $audiences, true)) {
            throw new Exception('OIDC id_token audience 校验失败');
        }
        if (count($audiences) > 1 && ($payload['azp'] ?? '') !== $clientId) {
            throw new Exception('OIDC id_token azp 校验失败');
        }

        $now = time();
        if (!isset($payload['exp']) || !is_numeric($payload['exp']) || (int)$payload['exp'] < $now - self::CLOCK_SKEW) {
            throw new Exception('OIDC id_token 已过期');
        }
        if (isset($payload['nbf']) && is_numeric($payload['nbf']) && (int)$payload['nbf'] > $now + self::CLOCK_SKEW) {
            throw new Exception('OIDC id_token 尚未生效');
        }
        if (isset($payload['iat']) && is_numeric($payload['iat']) && (int)$payload['iat'] > $now + self::CLOCK_SKEW) {
            throw new Exception('OIDC id_token 签发时间异常');
        }

        $tokenNonce = $payload['nonce'] ?? '';
        if (!is_string($tokenNonce) || $nonce === '' || !hash_equals($nonce, $tokenNonce)) {
            throw new Exception('OIDC id_token nonce 校验失败');
        }

        $subject = $payload['sub'] ?? '';
        if (!is_string($subject) || $subject === '') {
            throw new Exception('OIDC id_token 缺少用户标识 sub');
        }
    }

    private static function buildPublicKey(array $key): string
    {
        if (($key['kty'] ?? '') === 'RSA' && isset($key['n'], $key['e'])) {
            return self::rsaPublicKeyFromComponents(
                self::base64UrlDecode((string)$key['n']),
                self::base64UrlDecode((string)$key['e'])
            );
        }
        if (($key['kty'] ?? '') === 'EC' && isset($key['crv'], $key['x'], $key['y'])) {
            return self::ecPublicKeyFromComponents(
                (string)$key['crv'],
                self::base64UrlDecode((string)$key['x']),
                self::base64UrlDecode((string)$key['y'])
            );
        }
        return '';
    }

    private static function rsaPublicKeyFromComponents(string $modulus, string $exponent): string
    {
        $sequence = self::asn1Sequence(
            self::asn1Integer($modulus) .
            self::asn1Integer($exponent)
        );
        $algorithm = self::asn1Sequence(
            self::asn1ObjectIdentifier('1.2.840.113549.1.1.1') .
            self::asn1Null()
        );
        return self::pemEncode(
            self::asn1Sequence($algorithm . self::asn1BitString($sequence)),
            'PUBLIC KEY'
        );
    }

    private static function ecPublicKeyFromComponents(string $curve, string $x, string $y): string
    {
        $curveOid = match ($curve) {
            'P-256' => '1.2.840.10045.3.1.7',
            'P-384' => '1.3.132.0.34',
            'P-521' => '1.3.132.0.35',
            default => '',
        };
        if ($curveOid === '') {
            return '';
        }
        $algorithm = self::asn1Sequence(
            self::asn1ObjectIdentifier('1.2.840.10045.2.1') .
            self::asn1ObjectIdentifier($curveOid)
        );
        return self::pemEncode(
            self::asn1Sequence($algorithm . self::asn1BitString("\x04" . $x . $y)),
            'PUBLIC KEY'
        );
    }

    private static function joseToDerSignature(string $signature, string $alg): string
    {
        $expectedLength = match ($alg) {
            'ES256' => 64,
            'ES384' => 96,
            'ES512' => 132,
            default => 0,
        };
        if ($expectedLength === 0 || strlen($signature) !== $expectedLength) {
            throw new Exception('OIDC id_token ECDSA 签名长度不正确');
        }
        $half = intdiv($expectedLength, 2);
        return self::asn1Sequence(
            self::asn1Integer(substr($signature, 0, $half)) .
            self::asn1Integer(substr($signature, $half))
        );
    }

    private static function opensslAlgorithm(string $alg): int
    {
        return match ($alg) {
            'RS256', 'ES256' => OPENSSL_ALGO_SHA256,
            'RS384', 'ES384' => OPENSSL_ALGO_SHA384,
            'RS512', 'ES512' => OPENSSL_ALGO_SHA512,
            default => OPENSSL_ALGO_SHA256,
        };
    }

    private static function jsonDecodeBase64Url(string $value): array
    {
        $decoded = self::base64UrlDecode($value);
        $data = json_decode($decoded, true);
        if (!is_array($data)) {
            throw new Exception('OIDC id_token 内容格式不正确');
        }
        return $data;
    }

    private static function base64UrlDecode(string $value): string
    {
        $value .= str_repeat('=', (4 - strlen($value) % 4) % 4);
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new Exception('OIDC id_token 编码格式不正确');
        }
        return $decoded;
    }

    private static function asn1Sequence(string $value): string
    {
        return "\x30" . self::asn1Length(strlen($value)) . $value;
    }

    private static function asn1Integer(string $value): string
    {
        $value = ltrim($value, "\x00");
        if ($value === '') {
            $value = "\x00";
        }
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }
        return "\x02" . self::asn1Length(strlen($value)) . $value;
    }

    private static function asn1BitString(string $value): string
    {
        return "\x03" . self::asn1Length(strlen($value) + 1) . "\x00" . $value;
    }

    private static function asn1Null(): string
    {
        return "\x05\x00";
    }

    private static function asn1ObjectIdentifier(string $oid): string
    {
        $parts = array_map('intval', explode('.', $oid));
        if (count($parts) < 2) {
            return '';
        }
        $body = chr($parts[0] * 40 + $parts[1]);
        foreach (array_slice($parts, 2) as $part) {
            $bytes = [chr($part & 0x7f)];
            $part >>= 7;
            while ($part > 0) {
                array_unshift($bytes, chr(($part & 0x7f) | 0x80));
                $part >>= 7;
            }
            $body .= implode('', $bytes);
        }
        return "\x06" . self::asn1Length(strlen($body)) . $body;
    }

    private static function asn1Length(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xff) . $bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function pemEncode(string $der, string $label): string
    {
        return "-----BEGIN {$label}-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END {$label}-----\n";
    }
}
