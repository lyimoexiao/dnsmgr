<?php

namespace app\controller;

use app\BaseController;
use app\service\LoginService;
use app\service\OidcService;
use Exception;
use think\facade\Log;

class Oidc extends BaseController
{
    public function login()
    {
        if ($this->request->islogin) {
            return redirect('/');
        }
        if (!OidcService::isAvailable()) {
            return $this->alert('error', 'OIDC 登录未启用、配置不完整或数据库未升级', '/login');
        }

        try {
            return redirect((new OidcService())->buildAuthorizeUrl('login'));
        } catch (Exception $e) {
            Log::error('[OIDC] 发起登录失败：' . $e->getMessage());
            return $this->alert('error', $this->userMessage($e), '/login');
        }
    }

    public function callback()
    {
        $error = input('get.error', '');
        $errorDescription = input('get.error_description', '');
        $code = input('get.code', '');
        $state = input('get.state', '');

        if (is_array($error) || is_array($errorDescription) || is_array($code) || is_array($state)) {
            return $this->alert('error', 'OIDC 回调参数无效', $this->backUrl());
        }

        if ($error !== '') {
            if ($error === 'access_denied') {
                $message = '您已取消 OIDC 登录';
            } else {
                $detail = $errorDescription !== '' ? $errorDescription : $error;
                $message = 'OIDC 登录失败：' . $this->sanitizeText($detail);
            }
            return $this->alert('error', $message, $this->backUrl());
        }

        if ($code === '' || $state === '') {
            return $this->alert('error', 'OIDC 回调缺少必要参数，请重新登录', $this->backUrl());
        }

        try {
            $loggedInUid = $this->request->islogin ? (int)$this->request->user['id'] : null;
            $result = (new OidcService())->handleCallback($code, $state, $loggedInUid, $this->clientip);

            if ($result['type'] === 'bind') {
                return $this->alert('success', 'OIDC 账户绑定成功', '/setpwd');
            }

            $user = $result['user'];
            $identity = $result['identity'];

            if (isset($user['totp_open']) && $user['totp_open'] == 1 && !empty($user['totp_secret'])) {
                session('pre_login_user', $user['id']);
                session('pre_login_source', 'oidc');
                session('totp_fail_count', null);
                return redirect('/login?totp=1');
            }

            (new LoginService())->loginUser(
                $user,
                'OIDC登录后台',
                'Issuer:' . OidcService::issuerLabel((string)$identity['issuer']) . ', IP:' . $this->clientip
            );
            return redirect('/');
        } catch (Exception $e) {
            Log::error('[OIDC] 回调处理失败：' . $e->getMessage());
            return $this->alert('error', $this->userMessage($e), $this->backUrl());
        }
    }

    /**
     * 已登录用户发起 OIDC 绑定，使用 POST + session CSRF token 防止 CSRF。
     */
    public function bind_start()
    {
        if (!OidcService::isAvailable()) {
            return $this->alert('error', 'OIDC 登录未启用、配置不完整或数据库未升级', '/setpwd');
        }
        if (!$this->validCsrf(input('post._token', ''))) {
            return $this->alert('error', '页面已过期，请刷新后重试', '/setpwd');
        }

        try {
            $uid = (int)$this->request->user['id'];
            $issuerHash = OidcService::issuerHash();
            if ((new OidcService())->hasBinding($uid, $issuerHash)) {
                return $this->alert('error', '当前账号已绑定该 OIDC 提供商', '/setpwd');
            }
            return redirect((new OidcService())->buildAuthorizeUrl('bind', $uid));
        } catch (Exception $e) {
            Log::error('[OIDC] 发起绑定失败：' . $e->getMessage());
            return $this->alert('error', $this->userMessage($e), '/setpwd');
        }
    }

    public function unbind()
    {
        if (!$this->validCsrf(input('post._token', ''))) {
            return json(['code' => -1, 'msg' => '页面已过期，请刷新后重试']);
        }

        $bindingId = input('post.id/d');
        if ($bindingId <= 0) {
            return json(['code' => -1, 'msg' => '参数错误']);
        }

        try {
            (new OidcService())->unbind((int)$this->request->user['id'], (int)$bindingId, $this->clientip);
            session('oidc_csrf', bin2hex(random_bytes(16)));
            return json(['code' => 0, 'msg' => '解绑成功']);
        } catch (Exception $e) {
            Log::error('[OIDC] 解绑失败：' . $e->getMessage());
            return json(['code' => -1, 'msg' => $this->userMessage($e)]);
        }
    }

    private function validCsrf($token): bool
    {
        $expected = session('oidc_csrf');
        return is_string($expected) && $expected !== ''
            && is_string($token) && $token !== ''
            && hash_equals($expected, $token);
    }

    private function backUrl(): string
    {
        return $this->request->islogin ? '/setpwd' : '/login';
    }

    private function userMessage(Exception $e): string
    {
        $message = $this->sanitizeText($e->getMessage());
        return $message !== '' ? $message : 'OIDC 登录失败，请稍后重试';
    }

    private function sanitizeText(string $text): string
    {
        $text = strip_tags($text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        $text = trim($text);
        return mb_substr($text, 0, 200);
    }
}
