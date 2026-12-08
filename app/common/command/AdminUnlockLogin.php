<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\cache\AdminAccountSafeCache;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;

class AdminUnlockLogin extends Command
{
    protected function configure(): void
    {
        $this->setName('admin:unlock-login')
            ->setDescription('清除指定 IP 的 Platform 登录失败计数')
            ->addArgument('ip', Argument::REQUIRED, '服务端记录的 IPv4 或 IPv6 地址');
    }

    protected function execute(Input $input, Output $output): int
    {
        $ip = trim($input->getArgument('ip'));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $output->error('请输入有效的 IPv4 或 IPv6 地址。');
            return 1;
        }

        $runtimePath = $this->app->getRuntimePath();
        if ($this->app->config->get('cache.default') === 'file' && !$this->app->config->get('cache.stores.file.path')) {
            // 和 Platform HTTP 应用使用同一个默认文件缓存目录。
            $this->app->setRuntimePath($runtimePath . 'platformapi' . DIRECTORY_SEPARATOR);
        }

        try {
            $cleared = (new AdminAccountSafeCache())->relieve($ip);
        } finally {
            $this->app->setRuntimePath($runtimePath);
        }

        if (!$cleared) {
            $output->error("未清除 {$ip} 的失败计数，请核对服务端记录的 IP 和缓存权限。");
            return 1;
        }

        $output->info("已清除 {$ip} 的后台登录失败计数。");
        return 0;
    }
}
