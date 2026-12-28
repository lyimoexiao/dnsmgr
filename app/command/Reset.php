<?php

declare(strict_types=1);

namespace app\command;

use Exception;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;
use think\facade\Db;
use think\facade\Cache;

class Reset extends Command
{
    protected function configure()
    {
        // 指令配置
        $this->setName('reset')
            ->addArgument('type', Argument::REQUIRED, '操作类型,pwd:重置密码,totp:关闭TOTP,oidc:清除OIDC绑定,oidc_only:恢复密码登录')
            ->addArgument('username', Argument::OPTIONAL, '用户名（oidc_only 可省略）')
            ->addArgument('password', Argument::OPTIONAL, '密码')
            ->setDescription('重置密码/关闭TOTP/清除OIDC绑定/恢复密码登录');
    }

    protected function execute(Input $input, Output $output)
    {
        $type = trim((string)$input->getArgument('type'));

        if ($type === 'oidc_only') {
            config_set('oidc_disable_password', '0');
            Cache::delete('configs');
            $output->writeln('已恢复账号密码登录');
            return;
        }

        $username = trim((string)$input->getArgument('username'));
        if ($username === '') {
            $output->writeln('请指定用户名');
            return;
        }

        $user = Db::name('user')->where('username', $username)->find();
        if (!$user) {
            $output->writeln('用户 ' . $username . ' 不存在');
            return;
        }
        if ($type == 'pwd') {
            $password = $input->getArgument('password');
            if (empty($password)) $password = '123456';
            Db::name('user')->where('id', $user['id'])->update(['password' => password_hash($password, PASSWORD_DEFAULT)]);
            $output->writeln('用户 ' . $username . ' 密码重置成功');
        } elseif ($type == 'totp') {
            Db::name('user')->where('id', $user['id'])->update(['totp_open' => 0, 'totp_secret' => null]);
            $output->writeln('用户 ' . $username . ' TOTP关闭成功');
        } elseif ($type == 'oidc') {
            if (!checkTableExists('user_oidc')) {
                $output->writeln('数据库未升级，user_oidc 表不存在');
                return;
            }
            $count = Db::name('user_oidc')->where('uid', $user['id'])->delete();
            $output->writeln('用户 ' . $username . ' 的 OIDC 绑定已清除（' . $count . ' 条）');
        } else {
            $output->writeln('未知操作类型：' . $type);
        }
    }
}
