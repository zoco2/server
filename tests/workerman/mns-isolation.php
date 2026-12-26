<?php

declare(strict_types=1);

// 仅加载业务配置和队列服务。测试进程不启动 ThinkPHP，不加载 .env、数据库或真实 SDK。
namespace AliyunMNS\Requests {
    final class SendMessageRequest
    {
        public function __construct(public string $body, public int $delay, public int $priority) {}
    }
}

namespace AliyunMNS {
    use AliyunMNS\Requests\SendMessageRequest;

    final class Client
    {
        public static array $connections = [];
        public static array $queues = [];
        public static array $operations = [];

        public function __construct(string $endpoint, string $id, string $secret)
        {
            self::$connections[] = [$endpoint, $id, $secret];
        }

        public function getQueueRef(string $queue): Queue
        {
            self::$queues[] = $queue;
            return new Queue();
        }
    }

    final class Queue
    {
        public function sendMessage(SendMessageRequest $request): Response
        {
            Client::$operations[] = ['send', $request->body, $request->delay];
            return new Response();
        }

        public function receiveMessage(int $wait): Response
        {
            Client::$operations[] = ['receive', $wait];
            return new Response();
        }

        public function deleteMessage(string $receipt): void
        {
            Client::$operations[] = ['delete', $receipt];
        }
    }

    final class Response
    {
        public function getReceiptHandle(): string { return 'receipt'; }
        public function getMessageId(): string { return 'msg'; }
        public function getMessageBody(): string { return '{"test":1}'; }
        public function getDequeueCount(): int { return 2; }
    }
}

namespace app\common\service {
    final class ConfigService
    {
        public static int $reads = 0;
        public static array $storage = [];

        public static function get(string $type, string $name, mixed $default = null): array
        {
            if ([$type, $name] !== ['storage', 'aliyun']) {
                throw new \LogicException('Unexpected storage access');
            }
            self::$reads++;
            return self::$storage;
        }
    }
}

namespace {
    use AliyunMNS\Client;
    use app\common\service\ConfigService;
    use app\common\service\mq\LightMqService;

    require dirname(__DIR__, 2) . '/app/common/service/mq/LightMqService.php';
    putenv('APP_ENV');
    putenv('PHP_APP_ENV');

    function env(string $key, mixed $default = null): mixed
    {
        return $GLOBALS['fixtureEnv'][$key] ?? $default;
    }

    function config(string $key, mixed $default = null): mixed
    {
        $values = $GLOBALS['fixtureConfig'];
        if ($key === 'mns') {
            return $values;
        }
        return str_starts_with($key, 'mns.') ? ($values[substr($key, 4)] ?? $default) : $default;
    }

    function configure(array $settings): void
    {
        Client::$connections = Client::$queues = Client::$operations = [];
        ConfigService::$reads = 0;
        ConfigService::$storage = ['access_key' => 'storage-id', 'secret_key' => 'storage-secret'];
        $GLOBALS['fixtureEnv'] = $settings;
        $GLOBALS['fixtureConfig'] = require dirname(__DIR__, 2) . '/config/mns.php';
    }

    function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new RuntimeException($message);
        }
    }

    function rejects(callable $operation, string $reason): void
    {
        try {
            $operation();
        } catch (RuntimeException | InvalidArgumentException $expected) {
            check(Client::$queues === [] && Client::$operations === [], "$reason reached the SDK queue");
            return;
        }
        throw new RuntimeException("$reason was accepted");
    }

    $production = [
        'mns.endpoint' => 'https://1000000000000001.mns.cn-beijing.aliyuncs.com',
        'mns.access_key_id' => 'prod-id', 'mns.access_key_secret' => 'prod-secret',
        'mns.default_queue' => 'prod-orders',
    ];
    $development = [
        'dev_mns.endpoint' => 'https://1000000000000002.mns.cn-beijing.aliyuncs.com',
        'dev_mns.access_key_id' => 'dev-id', 'dev_mns.access_key_secret' => 'dev-secret',
        'dev_mns.default_queue' => 'dev-orders',
    ];
    $local = ['app.env' => 'local'] + $production;

    // 即便同时有完整的线上 MNS 和存储凭据，开发配置也必须独立、完整。
    $invalid = [
        'missing section' => [],
        'reserved queue' => ['dev_mns.default_queue' => 'zoco'] + $development,
        'same queue' => ['dev_mns.default_queue' => 'prod-orders'] + $development,
        'case variant' => ['dev_mns.default_queue' => 'Zoco'] + $development,
        'invalid name' => ['dev_mns.default_queue' => 'dev/orders'] + $development,
        'wrong endpoint' => ['dev_mns.endpoint' => 'https://unrelated.invalid'] + $development,
        'insecure endpoint' => ['dev_mns.endpoint' => str_replace('https:', 'http:', $development['dev_mns.endpoint'])] + $development,
    ];
    foreach (array_keys($development) as $key) {
        $invalid["missing $key"] = array_diff_key($development, [$key => true]);
    }
    foreach ($invalid as $reason => $settings) {
        configure($local + $settings);
        rejects(static fn () => new LightMqService(), $reason);
        check(Client::$connections === [] && ConfigService::$reads === 0, "$reason loaded a client or storage");
    }

    configure($local + $development);
    $service = new LightMqService();
    check(ConfigService::$reads === 0 && Client::$connections === [[$development['dev_mns.endpoint'], 'dev-id', 'dev-secret']], 'Wrong dev credentials');
    check(config('mns.default_queue') === 'dev-orders', 'Job dispatch would use the wrong queue');
    foreach (['zoco', 'prod-orders', 'other-dev', ''] as $other) {
        rejects(static fn () => $service->sendMessage($other, 'payload'), 'foreign send');
        rejects(static fn () => $service->receiveMessage($other), 'foreign receive');
        rejects(static fn () => $service->deleteMessage($other, 'receipt'), 'foreign delete');
    }

    $sent = $service->sendMessage('dev-orders', ['test' => 1], 7);
    $received = $service->receiveMessage('dev-orders', 2, false);
    check($sent['message_id'] === 'msg' && $received['payload'] === ['test' => 1] && $received['dequeue_count'] === 2, 'Message contract');
    $service->deleteMessage('dev-orders', $received['receipt_handle']);
    check(Client::$queues === array_fill(0, 3, 'dev-orders'), 'Queue changed mid-flight');
    check(Client::$operations === [['send', '{"test":1}', 7], ['receive', 2], ['delete', 'receipt']], 'Delay or manual acknowledgement lost');

    configure(['app.env' => 'typo'] + $production + $development);
    rejects(static fn () => new LightMqService(), 'unknown environment');
    check(Client::$connections === [], 'Unknown environment selected production');

    foreach (['APP_ENV', 'PHP_APP_ENV'] as $key) {
        putenv("$key=production");
        configure($local + $development);
        rejects(static fn () => new LightMqService(), 'conflicting environment');
        check(Client::$connections === [], 'Process and file environments disagreed');
        putenv($key);
    }

    configure(['mns.default_queue' => 'dev-orders'] + $production + $development);
    rejects(static fn () => new LightMqService(), 'production sharing dev queue');
    check(Client::$connections === [], 'Production accepted conflicting queue configuration');

    configure($development);
    check(config('mns.default_queue') === 'zoco', 'Production default changed');
    rejects(static fn () => new LightMqService(), 'production missing endpoint');
    check(Client::$connections === [], 'Production used dev endpoint');

    configure(['app.env' => 'production', 'mns.endpoint' => $production['mns.endpoint']] + $development);
    ConfigService::$storage = [];
    rejects(static fn () => new LightMqService(), 'production missing credentials');
    check(Client::$connections === [], 'Production used dev credentials');

    configure(['mns.endpoint' => $production['mns.endpoint']] + $development);
    (new LightMqService())->sendMessage('zoco', 'probe');
    check(Client::$connections === [[$production['mns.endpoint'], 'storage-id', 'storage-secret']], 'Production storage compatibility');
    check(Client::$queues === ['zoco'], 'Wrong production default');

    configure($production);
    $service = new LightMqService();
    rejects(static fn () => $service->sendMessage('zoco-test', 'probe'), 'reserved development queue');
    rejects(static fn () => $service->receiveMessage('zoco-test'), 'reserved development queue');
    rejects(static fn () => $service->deleteMessage('zoco-test', 'receipt'), 'reserved development queue');

    configure($production + $development);
    $service = new LightMqService();
    rejects(static fn () => $service->sendMessage('dev-orders', 'probe'), 'production send to dev');
    rejects(static fn () => $service->receiveMessage('dev-orders'), 'production receive from dev');
    rejects(static fn () => $service->deleteMessage('dev-orders', 'receipt'), 'production delete from dev');
    $service->sendMessage(config('mns.default_queue'), 'probe');
    check(ConfigService::$reads === 0 && Client::$connections === [[$production['mns.endpoint'], 'prod-id', 'prod-secret']], 'Wrong production credentials');
    check(Client::$queues === ['prod-orders'], 'Wrong explicit production queue');

    echo "PASS: MNS development and production isolation (offline)\n";
}
