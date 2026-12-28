<?php

namespace app\service;

use Exception;
use think\facade\Db;

/**
 * 统一写入后台登录 Cookie，账号密码与 OIDC 登录共用。
 */
class LoginService
{
    public function loginUser(array $user, string $action = '登录后台', string $data = ''): void
    {
        $sysKey = (string)config_get('sys_key', '');
        if ($sysKey === '') {
            throw new Exception('系统密钥未配置，无法登录');
        }
        if (empty($user['id']) || empty($user['password'])) {
            throw new Exception('用户信息不完整，无法登录');
        }

        $now = date('Y-m-d H:i:s');
        Db::name('log')->insert([
            'uid' => $user['id'],
            'action' => $action,
            'data' => mb_substr($data, 0, 500),
            'addtime' => $now,
        ]);
        Db::name('user')->where('id', $user['id'])->update(['lasttime' => $now]);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $session = md5($user['id'] . $user['password']);
        $expiretime = time() + 2562000;
        $token = authcode("user\t{$user['id']}\t{$session}\t{$expiretime}", 'ENCODE', $sysKey);
        cookie('user_token', $token, [
            'expire' => $expiretime,
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => request()->isSsl(),
        ]);
    }
}
