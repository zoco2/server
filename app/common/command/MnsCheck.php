<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\mq\LightMqService;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;

/** 部署前使用目标机器的配置做检查，不收发消息，也不输出凭据。 */
final class MnsCheck extends Command
{
    protected function configure(): void
    {
        $this->setName('mns:check')
            ->addArgument('environment', Argument::REQUIRED, 'production 或 development')
            ->setDescription('检查目标环境的 MNS 配置和 SDK，不访问队列');
    }

    protected function execute(Input $input, Output $output): int
    {
        $expected = (string)$input->getArgument('environment');
        if (!in_array($expected, ['production', 'development'], true)
            || $expected !== config('mns.environment')) {
            $output->writeln('<error>MNS 环境与目标不一致，请检查 [APP] ENV 和进程环境变量。</error>');
            return 1;
        }
        if ($expected === 'production') {
            foreach (['endpoint', 'default_queue', 'access_key_id', 'access_key_secret'] as $key) {
                if (trim((string)env('dev_mns.' . $key, '')) !== '') {
                    $output->writeln('<error>生产环境不应携带 DEV_MNS 配置。</error>');
                    return 1;
                }
            }
        }
        try {
            new LightMqService();
        } catch (\Throwable) {
            $output->writeln('<error>MNS 检查未通过，请核对队列名、地址、凭据和 SDK。</error>');
            return 1;
        }
        $output->writeln("MNS {$expected} 配置与 SDK 检查通过，未验证云端权限。");
        return 0;
    }
}
