<?php

/**
 * 阿里云轻量消息队列（原 MNS）配置。
 *
 * 本地与生产分开取值，不能因缺少单个字段而混用两套配置。
 */
$normalize = static fn ($value): string => match (strtolower(trim((string)$value))) {
    'local', 'development', 'dev' => 'development',
    'production', 'prod' => 'production',
    default => 'invalid',
};
$processEnv = getenv('APP_ENV');
$environment = $normalize(env('app.env', $processEnv === false ? 'production' : $processEnv));
// 文件与部署进程声明冲突时，禁止按加载顺序误选另一个环境的队列。
foreach ([$processEnv, getenv('PHP_APP_ENV')] as $declared) {
    if ($declared !== false && $environment !== $normalize($declared)) {
        $environment = 'invalid';
    }
}
$development = $environment === 'development';
$section = $development ? 'dev_mns' : 'mns';

return [
    'environment' => $environment,
    'development' => $development,
    // Endpoint，例如 https://1234567890123456.mns.cn-hangzhou.aliyuncs.com
    'endpoint' => trim((string)env($section . '.endpoint', '')),
    // 仅本机 PHP 开发服可选择在请求内向 IMS 提交复刻剪辑。实际渲染仍异步进行。
    'remix_inline' => PHP_SAPI === 'cli-server'
        && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'
        && env('mns.remix_inline', false) === true
        && trim((string)env($section . '.endpoint', '')) === '',
    'access_key_id' => trim((string)env($section . '.access_key_id', '')),
    'access_key_secret' => trim((string)env($section . '.access_key_secret', '')),
    'default_queue' => trim((string)env($section . '.default_queue', $development ? '' : 'zoco')),
    'production_queue' => trim((string)env('mns.default_queue', 'zoco')),
    'development_queue' => trim((string)env('dev_mns.default_queue', '')),
    // 消费失败的最大接收次数，达到后记入 failed_jobs 并移出队列
    'max_retry' => (int)env($section . '.max_retry', 3),
];
