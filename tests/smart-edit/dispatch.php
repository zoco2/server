<?php

declare(strict_types=1);

namespace think\facade {
    final class Log
    {
        public static array $warnings = [];
        public static function channel(string $name): self { return new self(); }
        public function warning(string $line): void { self::$warnings[] = $line; }
    }
}

namespace {
    use app\common\job\Job;
    use app\common\job\SmartEditDubbingJob;
    use app\common\job\SmartEditGroupExpandJob;
    use app\common\job\SmartEditSubmitJob;
    use app\common\service\mq\LightMqService;
    use think\facade\Log;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    function request(): object { return (object)['tenantId' => 3]; }
    function check(bool $condition, string $message): void
    {
        if (!$condition) throw new LogicException($message);
    }

    final class FakeQueue extends LightMqService
    {
        public array $sent = [];
        public function __construct(private array $errors) {}
        public function sendMessage(string $queueName, $body, int $delaySeconds = 0): array
        {
            $this->sent[] = [$queueName, $body, $delaySeconds];
            if ($this->errors) throw new RuntimeException(array_shift($this->errors));
            return ['message_id' => 'offline'];
        }
    }

    $dns = '发送消息失败: cURL error 28: Resolving timed out after 3000 milliseconds for https://mns.invalid/?signature=private';
    $data = ['task_ids' => [570], 'attempt' => 1, 'billing_attempt' => 2, 'model_hub_clip_index' => 1];
    $single = new SmartEditSubmitJob($data);
    foreach ([$single, new SmartEditGroupExpandJob(['batch_no' => 'SB1']), new SmartEditDubbingJob(['batch_no' => 'SB2'])] as $job) {
        $queue = new FakeQueue([$dns]);
        $result = $queue->dispatchJob('offline', $job, 10);
        check(count($queue->sent) === 2 && $queue->sent[0] === $queue->sent[1]
            && $result['job_id'] === $job->getId() && $queue->sent[1][1]['data']['data'] === $job->getData()
            && $queue->sent[1][1]['data']['tenant_id'] === 3 && $queue->sent[1][2] === 10,
            'A DNS retry must keep job id, payload, tenant, billing attempt, clip cursor and delay');
    }
    $other = new class extends Job { public function handle(): void {} };
    foreach ([
        [$other, [$dns], 1],
        [$single, [$dns, $dns], 2],
        [$single, ['发送消息失败: cURL error 6: Could not resolve host: mns.invalid', 'second failure'], 2],
        [$single, ['发送消息失败: cURL error 28: Operation timed out after 3000 milliseconds'], 1],
        [$single, ['发送消息失败: cURL error 28: Connection timed out'], 1],
        [$single, ['AccessDenied'], 1],
        [$single, ['生产 MNS 未配置 ENDPOINT，不能启动消息收发'], 1],
    ] as [$job, $errors, $count]) {
        $queue = new FakeQueue($errors);
        try {
            $queue->dispatchJob('offline', $job);
            throw new LogicException('A terminal failure must reach the caller');
        } catch (RuntimeException $error) {
            check($error->getMessage() === end($errors) && count($queue->sent) === $count, 'Unexpected redelivery');
        }
    }
    check(count(Log::$warnings) === 5 && !str_contains(implode('', Log::$warnings), 'private'), 'Unsafe or missing retry log');
    echo "PASS smart edit DNS retries, message identity, queue isolation and uncertain delivery\n";
}
