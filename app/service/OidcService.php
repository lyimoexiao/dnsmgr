<?php

namespace app\service;

use app\lib\oidc\OidcClient;
use Exception;
use think\facade\Db;
use think\facade\Log;

/**
 * OIDC 登录、账号绑定与自动创建本地用户。
 */
class OidcService
{
    private const STATE_TTL = 600;
    private const MAX_STATES = 5;

    public static function isEnabled(): bool
    {
        return config_get('oidc_enabled', '0') == '1';
    }

    public static function isAvailable(): bool
    {
        if (!self::isEnabled()) {
            return false;
        }
        if ((string)config_get('sys_key', '') === '') {
            return false;
        }
        if (!self::tableReady()) {
            return false;
        }
        try {
            new OidcClient(self::config());
            return true;
        } catch (Exception $e) {
            return false;
        }
    }

    public static function isAutoCreateEnabled(): bool
    {
        return config_get('oidc_auto_create', '1') == '1';
    }

    public static function isPasswordLoginDisabled(): bool
    {
        return config_get('oidc_disable_password', '0') == '1';
    }

    public static function tableReady(): bool
    {
        try {
            return checkTableExists('user_oidc');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function config(): array
    {
        return [
            'issuer' => (string)config_get('oidc_issuer', ''),
            'client_id' => (string)config_get('oidc_client_id', ''),
            'client_secret' => (string)config_get('oidc_client_secret', ''),
            'scopes' => (string)config_get('oidc_scopes', 'openid profile email'),
            'redirect_uri' => self::callbackUrl(),
            'token_auth_method' => (string)config_get('oidc_token_auth_method', 'client_secret_post'),
        ];
    }

    public static function defaultCallbackUrl(): string
    {
        $base = trim((string)config('app.app_host'));
        if ($base === '') {
            $base = (string)request()->root(true);
        }
        return rtrim($base, '/') . '/oidc/callback';
    }

    public static function callbackUrl(): string
    {
        $override = trim((string)config_get('oidc_redirect_uri', ''));
        return $override !== '' ? $override : self::defaultCallbackUrl();
    }

    public static function issuerHash(?string $issuer = null): string
    {
        if ($issuer === null) {
            $issuer = (string)config_get('oidc_issuer', '');
        }
        $issuer = OidcClient::normalizeIssuer($issuer);
        return $issuer === '' ? '' : hash('sha256', $issuer);
    }

    public static function hasBoundAdmin(): bool
    {
        return self::hasBoundAdminForIssuer((string)config_get('oidc_issuer', ''));
    }

    public static function hasBoundAdminForIssuer(string $issuer): bool
    {
        if (!self::tableReady()) {
            return false;
        }
        $issuerHash = self::issuerHash($issuer);
        if ($issuerHash === '') {
            return false;
        }
        try {
            return Db::name('user_oidc')->alias('uo')
                ->join('user u', 'u.id = uo.uid')
                ->where('uo.issuer_hash', $issuerHash)
                ->where('u.level', 2)
                ->where('u.status', 1)
                ->count() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 仅 OIDC 登录开启时，判断该用户是否是当前 Issuer 下最后一个可登录的管理员。
     */
    public static function isLastBoundAdmin(int $uid): bool
    {
        if (!self::isPasswordLoginDisabled() || !self::tableReady()) {
            return false;
        }
        $issuerHash = self::issuerHash();
        if ($issuerHash === '') {
            return false;
        }
        $user = Db::name('user')->where('id', $uid)->find();
        if (!$user || (int)$user['level'] !== 2) {
            return false;
        }
        $hasBinding = Db::name('user_oidc')
            ->where('uid', $uid)
            ->where('issuer_hash', $issuerHash)
            ->count() > 0;
        if (!$hasBinding) {
            return false;
        }
        try {
            $other = Db::name('user_oidc')->alias('uo')
                ->join('user u', 'u.id = uo.uid')
                ->where('uo.issuer_hash', $issuerHash)
                ->where('uo.uid', '<>', $uid)
                ->where('u.level', 2)
                ->where('u.status', 1)
                ->count();
        } catch (\Throwable $e) {
            return false;
        }
        return $other === 0;
    }

    /**
     * 开启“仅 OIDC 登录”前必须满足：配置完整、表已升级、至少一个管理员已绑定。
     */
    public static function canEnableOidcOnly(array $config): bool
    {
        if ((string)config_get('sys_key', '') === '') {
            return false;
        }
        if (!self::tableReady()) {
            return false;
        }
        try {
            new OidcClient($config);
        } catch (Exception $e) {
            return false;
        }
        return self::hasBoundAdminForIssuer((string)($config['issuer'] ?? ''));
    }

    public function buildAuthorizeUrl(string $flow, ?int $uid = null): string
    {
        if (!in_array($flow, ['login', 'bind'], true)) {
            throw new Exception('OIDC 登录流程参数无效');
        }

        $config = self::config();
        $client = new OidcClient($config);
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));

        $url = $client->authorizationUrl($state, $nonce, $verifier);
        $this->storeState($state, [
            'nonce' => $nonce,
            'verifier' => $verifier,
            'redirect_uri' => $config['redirect_uri'],
            'issuer_hash' => self::issuerHash($config['issuer']),
            'client_hash' => hash('sha256', (string)$config['client_id']),
            'created_at' => time(),
            'flow' => $flow,
            'uid' => $uid ?? 0,
        ]);
        return $url;
    }

    public function handleCallback(string $code, string $state, ?int $loggedInUid, string $clientIp = ''): array
    {
        $entry = $this->consumeState($state);
        $config = self::config();

        if (($entry['issuer_hash'] ?? '') !== self::issuerHash($config['issuer'])
            || ($entry['client_hash'] ?? '') !== hash('sha256', (string)$config['client_id'])) {
            throw new Exception('OIDC 配置已变更，请重新登录');
        }

        $config['redirect_uri'] = (string)($entry['redirect_uri'] ?? $config['redirect_uri']);
        $client = new OidcClient($config);
        $token = $client->exchangeCode($code, (string)($entry['verifier'] ?? ''), $config['redirect_uri']);
        $claims = $client->verifyIdToken((string)$token['id_token'], (string)($entry['nonce'] ?? ''));

        $accessToken = isset($token['access_token']) && is_string($token['access_token']) ? $token['access_token'] : '';
        $userInfo = [];
        if ($accessToken !== '') {
            try {
                $userInfo = $client->getUserInfo($accessToken);
            } catch (Exception $e) {
                Log::error('[OIDC] userinfo 获取失败：' . $e->getMessage());
            }
        }

        $claimsSub = (string)($claims['sub'] ?? '');
        if (isset($userInfo['sub']) && is_string($userInfo['sub']) && $userInfo['sub'] !== ''
            && !hash_equals($claimsSub, $userInfo['sub'])) {
            throw new Exception('OIDC userinfo 与 id_token 的用户标识不一致');
        }
        if ($claimsSub === '') {
            throw new Exception('OIDC 用户标识为空');
        }

        $issuer = OidcClient::normalizeIssuer((string)($claims['iss'] ?? $config['issuer']));
        $identity = [
            'issuer' => $issuer,
            'subject' => $claimsSub,
            'email' => $this->firstString([$userInfo['email'] ?? null, $claims['email'] ?? null]),
            'name' => $this->firstString([$userInfo['name'] ?? null, $claims['name'] ?? null]),
            'nickname' => $this->firstString([
                $userInfo['nickname'] ?? null,
                $userInfo['preferred_username'] ?? null,
                $claims['nickname'] ?? null,
                $claims['preferred_username'] ?? null,
                $userInfo['name'] ?? null,
                $claims['name'] ?? null,
            ]),
            'preferred_username' => $this->firstString([
                $userInfo['preferred_username'] ?? null,
                $claims['preferred_username'] ?? null,
            ]),
        ];

        if (($entry['flow'] ?? '') === 'bind') {
            $bindUid = (int)($entry['uid'] ?? 0);
            if ($loggedInUid === null || $loggedInUid !== $bindUid) {
                throw new Exception('登录状态已变化，请重新登录后再绑定');
            }
            $this->bindUser($bindUid, $identity, $clientIp);
            return ['type' => 'bind', 'identity' => $identity];
        }

        $binding = $this->findBinding($issuer, $claimsSub);
        if ($binding) {
            $user = Db::name('user')->where('id', $binding['uid'])->find();
            if (!$user) {
                Db::name('user_oidc')->where('id', $binding['id'])->delete();
                throw new Exception('绑定的本地用户不存在，请联系管理员');
            }
            if ((int)$user['status'] !== 1) {
                throw new Exception('此用户已被封禁');
            }
            try {
                $this->updateBindingProfile($binding, $identity);
            } catch (Exception $e) {
                Log::error('[OIDC] 更新绑定信息失败：' . $e->getMessage());
            }
            return ['type' => 'login', 'user' => $user, 'identity' => $identity, 'is_new' => false];
        }

        if (!self::isAutoCreateEnabled()) {
            throw new Exception('该 OIDC 账户尚未绑定本站用户，请先使用用户名密码登录并在“修改密码”页面绑定，或联系管理员');
        }

        $user = $this->createUser($identity, $clientIp);
        return ['type' => 'login', 'user' => $user, 'identity' => $identity, 'is_new' => true];
    }

    public function unbind(int $uid, int $bindingId, string $clientIp = ''): void
    {
        if (!self::tableReady()) {
            throw new Exception('数据库未升级，请先访问后台首页完成升级');
        }
        $binding = Db::name('user_oidc')->where('id', $bindingId)->where('uid', $uid)->find();
        if (!$binding) {
            throw new Exception('未找到该 OIDC 绑定');
        }
        if ((string)$binding['issuer_hash'] === self::issuerHash() && self::isLastBoundAdmin($uid)) {
            throw new Exception('仅 OIDC 登录已启用，不能解绑最后一个管理员的 OIDC 绑定');
        }
        Db::name('user_oidc')->where('id', $bindingId)->where('uid', $uid)->delete();
        $this->writeLog(
            $uid,
            '解绑OIDC',
            'Issuer:' . self::issuerLabel((string)$binding['issuer'])
            . ', SubjectHash:' . substr((string)$binding['subject_hash'], 0, 16)
            . ', IP:' . $clientIp
        );
    }

    public function listBindings(int $uid): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return Db::name('user_oidc')->where('uid', $uid)->order('id', 'asc')->select()->toArray();
    }

    public function hasBinding(int $uid, string $issuerHash): bool
    {
        if (!self::tableReady() || $issuerHash === '') {
            return false;
        }
        return Db::name('user_oidc')->where('uid', $uid)->where('issuer_hash', $issuerHash)->count() > 0;
    }

    private function findBinding(string $issuer, string $subject): ?array
    {
        if (!self::tableReady()) {
            throw new Exception('数据库未升级，请先访问后台首页完成升级');
        }
        return Db::name('user_oidc')
            ->where('issuer_hash', self::issuerHash($issuer))
            ->where('subject_hash', hash('sha256', $subject))
            ->find();
    }

    private function bindUser(int $uid, array $identity, string $clientIp = ''): void
    {
        if (!self::tableReady()) {
            throw new Exception('数据库未升级，请先访问后台首页完成升级');
        }
        $user = Db::name('user')->where('id', $uid)->find();
        if (!$user) {
            throw new Exception('当前用户不存在');
        }
        if ((int)$user['status'] !== 1) {
            throw new Exception('当前用户已被封禁');
        }

        $issuerHash = self::issuerHash($identity['issuer']);
        $subjectHash = hash('sha256', $identity['subject']);
        $now = date('Y-m-d H:i:s');

        $existing = Db::name('user_oidc')
            ->where('issuer_hash', $issuerHash)
            ->where('subject_hash', $subjectHash)
            ->find();
        if ($existing) {
            if ((int)$existing['uid'] === $uid) {
                $this->updateBindingProfile($existing, $identity);
                return;
            }
            throw new Exception('该 OIDC 账户已绑定其他用户');
        }

        $userBinding = Db::name('user_oidc')
            ->where('uid', $uid)
            ->where('issuer_hash', $issuerHash)
            ->find();
        if ($userBinding) {
            throw new Exception('当前账号已绑定其他 OIDC 账户，请先解绑');
        }

        try {
            Db::name('user_oidc')->insert([
                'uid' => $uid,
                'issuer' => $this->truncate($identity['issuer'], 255),
                'issuer_hash' => $issuerHash,
                'subject' => $this->truncate($identity['subject'], 255),
                'subject_hash' => $subjectHash,
                'email' => $this->truncate($identity['email'], 255),
                'nickname' => $this->truncate($identity['nickname'], 100),
                'addtime' => $now,
                'lasttime' => $now,
            ]);
        } catch (Exception $e) {
            $existing = Db::name('user_oidc')
                ->where('issuer_hash', $issuerHash)
                ->where('subject_hash', $subjectHash)
                ->find();
            if ($existing && (int)$existing['uid'] === $uid) {
                $this->updateBindingProfile($existing, $identity);
                return;
            }
            Log::error('[OIDC] 绑定账号失败：' . $e->getMessage());
            throw new Exception('绑定 OIDC 账户失败，请稍后重试');
        }

        $this->writeLog(
            $uid,
            '绑定OIDC',
            'Issuer:' . self::issuerLabel($identity['issuer'])
            . ', SubjectHash:' . substr($subjectHash, 0, 16)
            . ', IP:' . $clientIp,
            $now
        );
    }

    private function createUser(array $identity, string $clientIp = ''): array
    {
        if (!self::tableReady()) {
            throw new Exception('数据库未升级，请先访问后台首页完成升级');
        }

        $issuerHash = self::issuerHash($identity['issuer']);
        $subjectHash = hash('sha256', $identity['subject']);

        try {
            $user = Db::transaction(function () use ($identity, $issuerHash, $subjectHash) {
                $username = $this->uniqueUsername($this->usernameBase($identity));
                $password = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
                $now = date('Y-m-d H:i:s');
                $uid = Db::name('user')->insertGetId([
                    'username' => $username,
                    'password' => $password,
                    'is_api' => 0,
                    'apikey' => null,
                    'level' => 1,
                    'regtime' => $now,
                    'lasttime' => $now,
                    'status' => 1,
                ]);
                if (!$uid) {
                    throw new Exception('创建本地用户失败');
                }
                Db::name('user_oidc')->insert([
                    'uid' => $uid,
                    'issuer' => $this->truncate($identity['issuer'], 255),
                    'issuer_hash' => $issuerHash,
                    'subject' => $this->truncate($identity['subject'], 255),
                    'subject_hash' => $subjectHash,
                    'email' => $this->truncate($identity['email'], 255),
                    'nickname' => $this->truncate($identity['nickname'], 100),
                    'addtime' => $now,
                    'lasttime' => $now,
                ]);
                $user = Db::name('user')->where('id', $uid)->find();
                if (!$user) {
                    throw new Exception('创建本地用户失败');
                }
                return $user;
            });
        } catch (Exception $e) {
            $existing = $this->findBinding($identity['issuer'], $identity['subject']);
            if ($existing) {
                $user = Db::name('user')->where('id', $existing['uid'])->find();
                if ($user && (int)$user['status'] === 1) {
                    return $user;
                }
            }
            Log::error('[OIDC] 自动创建用户失败：' . $e->getMessage());
            throw new Exception('自动创建本地用户失败，请联系管理员');
        }

        $this->writeLog(
            (int)$user['id'],
            'OIDC自动创建用户',
            'Issuer:' . self::issuerLabel($identity['issuer'])
            . ', SubjectHash:' . substr($subjectHash, 0, 16)
            . ', IP:' . $clientIp
        );
        return $user;
    }

    private function updateBindingProfile(array $binding, array $identity): void
    {
        Db::name('user_oidc')->where('id', $binding['id'])->update([
            'email' => $this->truncate($identity['email'], 255),
            'nickname' => $this->truncate($identity['nickname'], 100),
            'lasttime' => date('Y-m-d H:i:s'),
        ]);
    }

    private function storeState(string $state, array $entry): void
    {
        $states = session('oidc_states');
        if (!is_array($states)) {
            $states = [];
        }
        $now = time();
        foreach ($states as $key => $value) {
            if (!is_array($value) || (int)($value['created_at'] ?? 0) < $now - self::STATE_TTL) {
                unset($states[$key]);
            }
        }
        $states[$state] = $entry;
        if (count($states) > self::MAX_STATES) {
            uasort($states, static function (array $a, array $b): int {
                return ((int)($a['created_at'] ?? 0)) <=> ((int)($b['created_at'] ?? 0));
            });
            $states = array_slice($states, -self::MAX_STATES, null, true);
        }
        session('oidc_states', $states);
    }

    private function consumeState(string $state): array
    {
        $states = session('oidc_states');
        if (!is_array($states) || !isset($states[$state]) || !is_array($states[$state])) {
            throw new Exception('OIDC 登录会话已过期，请重新登录');
        }
        $entry = $states[$state];
        unset($states[$state]);
        session('oidc_states', $states);

        if ((int)($entry['created_at'] ?? 0) < time() - self::STATE_TTL) {
            throw new Exception('OIDC 登录会话已过期，请重新登录');
        }
        if (!in_array($entry['flow'] ?? '', ['login', 'bind'], true)) {
            throw new Exception('OIDC 登录会话无效，请重新登录');
        }
        return $entry;
    }

    private function usernameBase(array $identity): string
    {
        $raw = $this->firstString([
            $identity['preferred_username'] ?? null,
            $identity['email'] ?? null,
            $identity['nickname'] ?? null,
            $identity['name'] ?? null,
        ]);
        if (str_contains($raw, '@')) {
            $raw = strstr($raw, '@', true) ?: $raw;
        }
        $raw = preg_replace('/[^A-Za-z0-9_.-]+/u', '_', $raw) ?? '';
        $raw = trim($raw, '_.-');
        if ($raw === '') {
            $raw = 'oidc_' . substr(hash('sha256', (string)($identity['subject'] ?? '')), 0, 8);
        }
        return mb_substr($raw, 0, 50);
    }

    private function uniqueUsername(string $base): string
    {
        $base = $base !== '' ? $base : 'oidc_user';
        $username = $base;
        $i = 1;
        while (Db::name('user')->where('username', $username)->find()) {
            $i++;
            $suffix = '_' . $i;
            $username = mb_substr($base, 0, 64 - strlen($suffix)) . $suffix;
            if ($i > 100) {
                $username = 'oidc_' . substr(bin2hex(random_bytes(4)), 0, 8);
                break;
            }
        }
        return $username;
    }

    private function firstString(array $values): string
    {
        foreach ($values as $value) {
            if (is_string($value)) {
                $value = trim($value);
                if ($value !== '') {
                    return $value;
                }
            } elseif (is_numeric($value)) {
                return (string)$value;
            }
        }
        return '';
    }

    private function truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }

    public static function issuerLabel(string $issuer): string
    {
        $issuer = OidcClient::normalizeIssuer($issuer);
        $parts = parse_url($issuer);
        if (is_array($parts) && !empty($parts['host'])) {
            $label = (string)$parts['host'];
            if (!empty($parts['path'])) {
                $label .= (string)$parts['path'];
            }
            return mb_substr($label, 0, 80);
        }
        return mb_substr($issuer, 0, 80);
    }

    private function writeLog(int $uid, string $action, string $data, ?string $time = null): void
    {
        try {
            Db::name('log')->insert([
                'uid' => $uid,
                'action' => $action,
                'data' => mb_substr($data, 0, 500),
                'addtime' => $time ?? date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::error('[OIDC] 写入操作日志失败：' . $e->getMessage());
        }
    }
}
