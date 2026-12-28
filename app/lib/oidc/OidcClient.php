<?php

namespace app\lib\oidc;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;

/**
 * 通用 OIDC 客户端：discovery、授权跳转、Token 交换、JWKS 与 id_token 校验。
 */
class OidcClient
{
    private const CACHE_TTL = 3600;
    private const HTTP_TIMEOUT = 10;

    private array $config;
    private ?array $discovery = null;

    public function __construct(array $config)
    {
        $scopes = trim((string)($config['scopes'] ?? 'openid profile email'));
        $scopeList = preg_split('/\s+/', $scopes, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!in_array('openid', $scopeList, true)) {
            array_unshift($scopeList, 'openid');
        }

        $this->config = [
            'issuer' => self::normalizeIssuer((string)($config['issuer'] ?? '')),
            'client_id' => trim((string)($config['client_id'] ?? '')),
            'client_secret' => (string)($config['client_secret'] ?? ''),
            'scopes' => implode(' ', $scopeList),
            'redirect_uri' => trim((string)($config['redirect_uri'] ?? '')),
            'token_auth_method' => (string)($config['token_auth_method'] ?? 'client_secret_post'),
        ];

        if (!in_array($this->config['token_auth_method'], ['client_secret_post', 'client_secret_basic', 'none'], true)) {
            $this->config['token_auth_method'] = 'client_secret_post';
        }
        if ($this->config['issuer'] === '') {
            throw new Exception('OIDC 未配置 Issuer');
        }
        if ($this->config['client_id'] === '') {
            throw new Exception('OIDC 未配置 Client ID');
        }
        if ($this->config['redirect_uri'] === '') {
            throw new Exception('OIDC 未配置回调地址');
        }
        if ($this->config['token_auth_method'] !== 'none' && $this->config['client_secret'] === '') {
            throw new Exception('OIDC 未配置 Client Secret');
        }

        self::assertSafeUrl($this->config['issuer'], false);
        self::assertSafeUrl($this->config['redirect_uri'], true);
        $issuerParts = parse_url($this->config['issuer']);
        if (!is_array($issuerParts) || isset($issuerParts['query']) || isset($issuerParts['fragment'])) {
            throw new Exception('OIDC Issuer 不能包含查询参数或片段');
        }
    }

    public static function normalizeIssuer(string $issuer): string
    {
        return rtrim(trim($issuer), '/');
    }

    /**
     * 拉取并缓存 OIDC discovery 文档。
     */
    public static function discoverIssuer(string $issuer, bool $force = false): array
    {
        $issuer = self::normalizeIssuer($issuer);
        if ($issuer === '') {
            throw new Exception('OIDC Issuer 不能为空');
        }
        self::assertSafeUrl($issuer, false);
        $parts = parse_url($issuer);
        if (!is_array($parts) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new Exception('OIDC Issuer 不能包含查询参数或片段');
        }

        $cacheKey = 'oidc_discovery_' . hash('sha256', $issuer);
        if (!$force) {
            $cached = self::cacheGet($cacheKey);
            if (is_array($cached)) {
                try {
                    return self::validateDiscovery($cached, $issuer);
                } catch (Exception $e) {
                    // 缓存失效时重新拉取
                }
            }
        }

        $data = self::requestJson('GET', $issuer . '/.well-known/openid-configuration');
        $data = self::validateDiscovery($data, $issuer);
        self::cacheSet($cacheKey, $data);
        return $data;
    }

    public function discover(bool $force = false): array
    {
        if ($this->discovery !== null && !$force) {
            return $this->discovery;
        }
        $this->discovery = self::discoverIssuer($this->config['issuer'], $force);
        return $this->discovery;
    }

    public function authorizationUrl(string $state, string $nonce, string $verifier): string
    {
        $discovery = $this->discover();
        $params = [
            'response_type' => 'code',
            'client_id' => $this->config['client_id'],
            'redirect_uri' => $this->config['redirect_uri'],
            'scope' => $this->config['scopes'],
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64UrlEncode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ];
        $endpoint = (string)$discovery['authorization_endpoint'];
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?')
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(string $code, string $verifier, string $redirectUri): array
    {
        $discovery = $this->discover();
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $this->config['client_id'],
            'code_verifier' => $verifier,
        ];
        $headers = ['Accept' => 'application/json'];

        if ($this->config['token_auth_method'] === 'client_secret_basic') {
            $headers['Authorization'] = 'Basic ' . base64_encode(
                rawurlencode($this->config['client_id']) . ':' . rawurlencode($this->config['client_secret'])
            );
        } elseif ($this->config['token_auth_method'] === 'client_secret_post') {
            $params['client_secret'] = $this->config['client_secret'];
        }

        $data = self::requestJson('POST', (string)$discovery['token_endpoint'], [
            'form_params' => $params,
            'headers' => $headers,
        ]);

        if (!empty($data['error'])) {
            $error = is_string($data['error']) ? $data['error'] : 'unknown_error';
            throw new Exception('OIDC 换取 Token 失败：' . $error);
        }
        if (empty($data['id_token']) || !is_string($data['id_token'])) {
            throw new Exception('OIDC 未返回 id_token');
        }
        return $data;
    }

    public function verifyIdToken(string $idToken, string $nonce): array
    {
        $discovery = $this->discover();
        $jwks = $this->fetchJwks(false);
        try {
            return JwtVerifier::verify($idToken, $jwks, (string)$discovery['issuer'], $this->config['client_id'], $nonce);
        } catch (JwtKeyNotFoundException $e) {
            // IdP 可能刚轮换了签名密钥，强制刷新一次 JWKS 再验。
            $jwks = $this->fetchJwks(true);
            return JwtVerifier::verify($idToken, $jwks, (string)$discovery['issuer'], $this->config['client_id'], $nonce);
        }
    }

    public function getUserInfo(string $accessToken): array
    {
        $discovery = $this->discover();
        $endpoint = $discovery['userinfo_endpoint'] ?? '';
        if (!is_string($endpoint) || $endpoint === '') {
            return [];
        }
        return self::requestJson('GET', $endpoint, [
            'headers' => [
                'Authorization' => 'Bearer ' . $accessToken,
                'Accept' => 'application/json',
            ],
        ]);
    }

    private function fetchJwks(bool $force = false): array
    {
        $discovery = $this->discover();
        $uri = (string)$discovery['jwks_uri'];
        $cacheKey = 'oidc_jwks_' . hash('sha256', $uri);

        if (!$force) {
            $cached = self::cacheGet($cacheKey);
            if (is_array($cached) && isset($cached['keys']) && is_array($cached['keys'])) {
                return $cached;
            }
        }

        $data = self::requestJson('GET', $uri);
        if (empty($data['keys']) || !is_array($data['keys'])) {
            throw new Exception('OIDC JWKS 数据无效');
        }
        self::cacheSet($cacheKey, $data);
        return $data;
    }

    private static function validateDiscovery(array $data, string $issuer): array
    {
        $discoveredIssuer = self::normalizeIssuer((string)($data['issuer'] ?? ''));
        if ($discoveredIssuer !== $issuer) {
            throw new Exception('OIDC discovery 返回的 issuer 与配置不一致');
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $field) {
            if (empty($data[$field]) || !is_string($data[$field])) {
                throw new Exception('OIDC discovery 缺少 ' . $field);
            }
            self::assertSafeUrl($data[$field], false);
        }
        if (!empty($data['userinfo_endpoint'])) {
            if (!is_string($data['userinfo_endpoint'])) {
                throw new Exception('OIDC discovery 的 userinfo_endpoint 无效');
            }
            self::assertSafeUrl($data['userinfo_endpoint'], false);
        }
        return $data;
    }

    private static function requestJson(string $method, string $url, array $options = []): array
    {
        $client = new Client([
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => self::HTTP_TIMEOUT,
            'connect_timeout' => 5,
            'verify' => true,
        ]);

        $headers = [
            'User-Agent' => 'dnsmgr-oidc/1.0',
            'Accept' => 'application/json',
        ];
        if (isset($options['headers']) && is_array($options['headers'])) {
            $headers = array_merge($headers, $options['headers']);
        }
        $options['headers'] = $headers;

        try {
            $response = $client->request($method, $url, $options);
        } catch (GuzzleException $e) {
            throw new Exception('无法连接 OIDC 服务：' . \guzzle_error($e));
        }

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();
        $data = json_decode($body, true);

        if ($status < 200 || $status >= 300) {
            $error = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : '';
            throw new Exception('OIDC 服务返回 HTTP ' . $status . ($error !== '' ? '（' . $error . '）' : ''));
        }
        if (!is_array($data)) {
            throw new Exception('OIDC 服务返回数据格式不正确');
        }
        return $data;
    }

    private static function assertSafeUrl(string $url, bool $allowAnyHttpHost): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new Exception('OIDC URL 格式不正确');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new Exception('OIDC URL 格式不正确');
        }

        $scheme = strtolower((string)$parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new Exception('OIDC URL 必须使用 http 或 https');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new Exception('OIDC URL 不能包含用户信息或片段');
        }
        if ($scheme === 'http' && !$allowAnyHttpHost && !self::isLoopbackHost((string)$parts['host'])) {
            throw new Exception('OIDC URL 必须使用 HTTPS（localhost 调试除外）');
        }
    }

    private static function isLoopbackHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        return $host === 'localhost' || $host === '127.0.0.1' || $host === '::1';
    }

    private static function cacheGet(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function cacheSet(string $key, array $value): void
    {
        try {
            Cache::set($key, $value, self::CACHE_TTL);
        } catch (\Throwable $e) {
            // 缓存不可用时不影响 OIDC 主流程
        }
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
