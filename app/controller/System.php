<?php

namespace app\controller;

use app\BaseController;
use app\lib\oidc\OidcClient;
use app\service\OidcService;
use Exception;
use think\facade\Db;
use think\facade\View;
use think\facade\Cache;
use app\service\OptimizeService;
use app\service\CertTaskService;
use app\service\ExpireNoticeService;
use app\service\ScheduleService;
use app\service\UpdateService;

class System extends BaseController
{
    public function set()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        $params = input('post.');
        if (isset($params['mail_type']) && isset($params['mail_name2']) && $params['mail_type'] > 0) {
            $params['mail_name'] = $params['mail_name2'];
            unset($params['mail_name2']);
        }
        if (array_key_exists('qqbot_appid', $params) || array_key_exists('qqbot_appsecret', $params)) {
            $oldId = config_get('qqbot_appid', '');
            $oldSecret = config_get('qqbot_appsecret', '');
            $newId = array_key_exists('qqbot_appid', $params) ? (string) $params['qqbot_appid'] : $oldId;
            $newSecret = array_key_exists('qqbot_appsecret', $params) ? (string) $params['qqbot_appsecret'] : $oldSecret;
            if ($newId !== $oldId || $newSecret !== $oldSecret) {
                $params['qqbot_openid'] = '';
            }
        }

        $oidcStringKeys = ['oidc_issuer', 'oidc_client_id', 'oidc_client_secret', 'oidc_scopes', 'oidc_name', 'oidc_redirect_uri', 'oidc_token_auth_method'];
        foreach ($oidcStringKeys as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }
            if (!is_string($params[$key])) {
                unset($params[$key]);
                continue;
            }
            $params[$key] = trim($params[$key]);
        }
        if (array_key_exists('oidc_client_secret', $params) && $params['oidc_client_secret'] === '') {
            unset($params['oidc_client_secret']);
        }
        if (isset($params['oidc_issuer'])) {
            $params['oidc_issuer'] = OidcClient::normalizeIssuer($params['oidc_issuer']);
        }
        if (isset($params['oidc_name']) && $params['oidc_name'] === '') {
            $params['oidc_name'] = 'OIDC 登录';
        }
        if (isset($params['oidc_token_auth_method'])
            && !in_array($params['oidc_token_auth_method'], ['client_secret_post', 'client_secret_basic', 'none'], true)) {
            $params['oidc_token_auth_method'] = 'client_secret_post';
        }
        foreach (['oidc_enabled', 'oidc_auto_create', 'oidc_disable_password'] as $key) {
            if (array_key_exists($key, $params)) {
                $params[$key] = $params[$key] === '1' ? '1' : '0';
            }
        }

        $oidcFormSubmitted = array_key_exists('oidc_enabled', $params)
            || array_key_exists('oidc_issuer', $params)
            || array_key_exists('oidc_disable_password', $params);
        $oidcEnabled = $params['oidc_enabled'] ?? config_get('oidc_enabled', '0');
        $oidcDisablePassword = $params['oidc_disable_password'] ?? config_get('oidc_disable_password', '0');
        if ($oidcDisablePassword === '1') {
            if ($oidcEnabled !== '1') {
                return json(['code' => -1, 'msg' => '请先启用 OIDC 登录，再开启仅 OIDC 登录']);
            }
            if ($oidcFormSubmitted) {
                $redirectUri = $params['oidc_redirect_uri'] ?? (string)config_get('oidc_redirect_uri', '');
                if ($redirectUri === '') {
                    $redirectUri = OidcService::defaultCallbackUrl();
                }
                $newConfig = [
                    'issuer' => $params['oidc_issuer'] ?? (string)config_get('oidc_issuer', ''),
                    'client_id' => $params['oidc_client_id'] ?? (string)config_get('oidc_client_id', ''),
                    'client_secret' => $params['oidc_client_secret'] ?? (string)config_get('oidc_client_secret', ''),
                    'scopes' => $params['oidc_scopes'] ?? (string)config_get('oidc_scopes', 'openid profile email'),
                    'redirect_uri' => $redirectUri,
                    'token_auth_method' => $params['oidc_token_auth_method'] ?? (string)config_get('oidc_token_auth_method', 'client_secret_post'),
                ];
                if (!OidcService::canEnableOidcOnly($newConfig)) {
                    return json(['code' => -1, 'msg' => '开启或保持仅 OIDC 登录前，请确保 OIDC 配置完整且至少一个管理员已绑定 OIDC；如需更换 Issuer，请先关闭仅 OIDC 登录']);
                }
            }
        }

        foreach ($params as $key => $value) {
            if (empty($key)) {
                continue;
            }
            config_set($key, $value);
        }
        Cache::delete('configs');
        return json(['code' => 0, 'msg' => 'succ']);
    }

    public function loginset()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        View::assign('oidc_callback', OidcService::callbackUrl());
        View::assign('oidc_available', OidcService::isAvailable());
        View::assign('oidc_table_ready', OidcService::tableReady());
        View::assign('oidc_bound_admin', OidcService::hasBoundAdmin());
        View::assign('oidc_secret_placeholder', config_get('oidc_client_secret') ? '已设置，留空保持不变' : '请输入 Client Secret');
        return View::fetch();
    }

    public function oidcdiscover()
    {
        if (!checkPermission(2)) return json(['code' => -1, 'msg' => '无权限']);
        $issuer = input('post.issuer', '', 'trim');
        if (!is_string($issuer) || $issuer === '') {
            return json(['code' => -1, 'msg' => '请填写 Issuer']);
        }
        try {
            $data = OidcClient::discoverIssuer($issuer, true);
            return json(['code' => 0, 'data' => [
                'issuer' => $data['issuer'] ?? '',
                'authorization_endpoint' => $data['authorization_endpoint'] ?? '',
                'token_endpoint' => $data['token_endpoint'] ?? '',
                'userinfo_endpoint' => $data['userinfo_endpoint'] ?? '',
                'jwks_uri' => $data['jwks_uri'] ?? '',
                'scopes_supported' => is_array($data['scopes_supported'] ?? null) ? $data['scopes_supported'] : [],
                'id_token_signing_alg_values_supported' => is_array($data['id_token_signing_alg_values_supported'] ?? null) ? $data['id_token_signing_alg_values_supported'] : [],
            ]]);
        } catch (Exception $e) {
            return json(['code' => -1, 'msg' => $e->getMessage()]);
        }
    }

    public function noticeset()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        View::assign('qqbot_webhook', rtrim($this->request->root(true), '/') . '/qqbot/webhook');
        View::assign('qqbot_bind', config_get('qqbot_openid') ? 1 : 0);
        return View::fetch();
    }

    public function proxyset()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        return View::fetch();
    }

    public function mailtest()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        $mail_name = config_get('mail_recv') ? config_get('mail_recv') : config_get('mail_name');
        if (empty($mail_name)) return json(['code' => -1, 'msg' => '您还未设置邮箱！']);
        $result = \app\utils\MsgNotice::send_mail($mail_name, '邮件发送测试。', '这是一封测试邮件！<br/><br/>来自：' . $this->request->root(true));
        if ($result === true) {
            return json(['code' => 0, 'msg' => '邮件发送成功！']);
        } else {
            return json(['code' => -1, 'msg' => '邮件发送失败！' . $result]);
        }
    }

    public function tgbottest()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        $tgbot_token = config_get('tgbot_token');
        $tgbot_chatid = config_get('tgbot_chatid');
        if (empty($tgbot_token) || empty($tgbot_chatid)) return json(['code' => -1, 'msg' => '请先保存设置']);
        $content = "<strong>消息发送测试</strong>\n\n这是一封测试消息！\n\n来自：" . $this->request->root(true);
        $result = \app\utils\MsgNotice::send_telegram_bot($content);
        if ($result === true) {
            return json(['code' => 0, 'msg' => '消息发送成功！']);
        } else {
            return json(['code' => -1, 'msg' => '消息发送失败！' . $result]);
        }
    }

    public function webhooktest()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        $webhook_url = config_get('webhook_url');
        if (empty($webhook_url)) return json(['code' => -1, 'msg' => '请先保存设置']);
        $content = "这是一封测试消息！\n来自：" . $this->request->root(true);
        $result = \app\utils\MsgNotice::send_webhook('消息发送测试', $content);
        if ($result === true) {
            return json(['code' => 0, 'msg' => '消息发送成功！']);
        } else {
            return json(['code' => -1, 'msg' => '消息发送失败！' . $result]);
        }
    }

    public function customwebhooktest()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        $custom_webhook_url = config_get('custom_webhook_url');
        if (empty($custom_webhook_url)) return json(['code' => -1, 'msg' => '请先保存设置']);
        $content = "这是一封测试消息！\n来自：" . $this->request->root(true);
        $result = \app\utils\MsgNotice::send_custom_webhook('消息发送测试', $content);
        if ($result === true) {
            return json(['code' => 0, 'msg' => '消息发送成功！']);
        } else {
            return json(['code' => -1, 'msg' => '消息发送失败！' . $result]);
        }
    }

    public function proxytest()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        $proxy_server = input('post.proxy_server', '', 'trim');
        $proxy_port = input('post.proxy_port/d', 0);
        $proxy_user = input('post.proxy_user', '', 'trim');
        $proxy_pwd = input('post.proxy_pwd', '', 'trim');
        $proxy_type = input('post.proxy_type', 'http', 'trim');
        
        try {
            check_proxy('https://dl.amh.sh/ip.htm', $proxy_server, $proxy_port, $proxy_type, $proxy_user, $proxy_pwd);
        } catch (Exception $e) {
            try {
                check_proxy('https://myip.ipip.net/', $proxy_server, $proxy_port, $proxy_type, $proxy_user, $proxy_pwd);
            } catch (Exception $e) {
                return json(['code' => -1, 'msg' => $e->getMessage()]);
            }
        }
        return json(['code' => 0]);
    }
    

    public function cronset()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        if (config_get('cron_key') === null) {
            config_set('cron_key', random(10));
            Cache::delete('configs');
        }
        View::assign('is_user_www', isset($_SERVER['USER']) && $_SERVER['USER'] == 'www');
        View::assign('siteurl', request()->root(true));
        return View::fetch();
    }

    public function checkupdate()
    {
        if (!checkPermission(2)) return json(['code' => -1, 'msg' => '无权限']);
        try {
            $force = input('post.force/d') == 1;
            $data = (new UpdateService())->checkUpdate($force);
            return json(['code' => 0, 'data' => $data]);
        } catch (Exception $e) {
            return json(['code' => -1, 'msg' => $e->getMessage()]);
        }
    }

    public function update()
    {
        if (!checkPermission(2)) return $this->alert('error', '无权限');
        $service = new UpdateService();
        View::assign('current_version', $service->currentVersion());
        View::assign('current_version_text', $service->currentVersionText());
        View::assign('env', $service->checkEnv());
        View::assign('use_mirror', config_get('update_use_mirror', '1'));
        return View::fetch();
    }

    public function doupdate()
    {
        if (!checkPermission(2)) return json(['code' => -1, 'msg' => '无权限']);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        $useMirror = input('post.mirror', '1') == '1';
        config_set('update_use_mirror', $useMirror ? '1' : '0');
        Cache::delete('configs');
        try {
            $versionText = (new UpdateService())->update($useMirror);
            return json(['code' => 0, 'msg' => '更新成功，当前最新版本：' . $versionText . '。请刷新页面，如有数据库结构变更将自动升级。']);
        } catch (Exception $e) {
            return json(['code' => -1, 'msg' => $e->getMessage()]);
        }
    }

    public function cron()
    {
        if (function_exists("set_time_limit")) {
            @set_time_limit(0);
        }
        if (function_exists("ignore_user_abort")) {
            @ignore_user_abort(true);
        }
        if (isset($_SERVER['HTTP_USER_AGENT']) && str_contains($_SERVER['HTTP_USER_AGENT'], 'Baiduspider')) exit;
        $key = input('get.key', '');
        $cron_key = config_get('cron_key');
        if (config_get('cron_type', '0') != '1' || empty($cron_key)) exit('未开启当前方式');
        if (!is_string($key) || !hash_equals((string)$cron_key, $key)) exit('访问密钥错误');

        (new ScheduleService())->execute();
        $res = (new OptimizeService())->execute();
        if (!$res) {
            (new CertTaskService())->execute();
            (new ExpireNoticeService())->task();
        }
        echo 'success!';
    }
}
