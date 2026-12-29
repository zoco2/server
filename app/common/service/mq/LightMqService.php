<?php

namespace app\common\service\mq;

use app\common\job\Job;
use app\common\job\RetryOnDnsFailure;
use app\common\service\ConfigService;
use AliyunMNS\Client;
use AliyunMNS\Exception\MnsException;
use AliyunMNS\Requests\SendMessageRequest;
use think\facade\Log;

/**
 * 阿里云轻量消息队列（原 MNS）封装。
 *
 * 只负责收发与序列化，不关心具体业务；任务执行由调用方（worker / 命令）负责。
 */
class LightMqService
{
    public const RECEIVE_KEY_MESSAGE_ID = 'message_id';
    public const RECEIVE_KEY_RECEIPT_HANDLE = 'receipt_handle';
    public const RECEIVE_KEY_MESSAGE_BODY = 'message_body';
    public const RECEIVE_KEY_PAYLOAD = 'payload';
    /** 消息被接收的次数，用于判断是否达到重试上限 */
    public const RECEIVE_KEY_DEQUEUE_COUNT = 'dequeue_count';

    private Client $client;

    /** SDK 1.x 在 PHP 8.4 延迟加载隐式可空参数。仅在同步 SDK 调用内兼容此诊断。 */
    private static function sdk(callable $operation): mixed
    {
        if (PHP_VERSION_ID < 80400) {
            return $operation();
        }
        $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$previous) {
            if ($level === E_DEPRECATED && str_starts_with($message, 'AliyunMNS\\')
                && str_contains($message, 'Implicitly marking parameter')) {
                return true;
            }
            return $previous ? $previous($level, $message, $file, $line) : false;
        });
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /** 在构造 SDK、解析命令行覆盖和实际收发时校验，避免显式队列绕开环境隔离。 */
    public static function assertQueue(string $queueName): void
    {
        $development = (bool)config('mns.development');
        $environment = (string)config('mns.environment');
        if ($environment !== ($development ? 'development' : 'production')) {
            throw new \RuntimeException('MNS 环境标识无效，请核对 APP_ENV');
        }
        if ($queueName === '' || trim($queueName) !== $queueName) {
            throw new \RuntimeException('未指定有效的 MNS 队列名');
        }
        if (!$development) {
            if (strcasecmp($queueName, 'zoco-test') === 0
                || strcasecmp($queueName, (string)config('mns.development_queue')) === 0) {
                throw new \RuntimeException('生产环境禁止使用开发队列');
            }
            if (!config('mns.endpoint')) {
                throw new \RuntimeException('生产 MNS 未配置 ENDPOINT，不能启动消息收发');
            }
            return;
        }

        if ($queueName !== config('mns.default_queue')
            || !preg_match('/\A[A-Za-z][A-Za-z0-9-]{0,255}\z/', $queueName)
            || strcasecmp($queueName, 'zoco') === 0
            || strcasecmp($queueName, (string)config('mns.production_queue')) === 0) {
            throw new \RuntimeException('开发环境仅允许访问独立的 DEV_MNS 队列，禁止使用生产队列');
        }
        if (!preg_match('~\Ahttps://[0-9]+\.mns\.[a-z0-9-]+\.aliyuncs\.com/?\z~i', (string)config('mns.endpoint'))
            || !config('mns.access_key_id') || !config('mns.access_key_secret')) {
            throw new \RuntimeException('请补齐 DEV_MNS 的 HTTPS 地址和开发专用凭据');
        }
    }

    /**
     * @throws \RuntimeException MNS 未安装或配置不完整
     */
    public function __construct()
    {
        self::assertQueue((string)config('mns.default_queue'));
        $endpoint = (string)config('mns.endpoint');
        $accessKeyId = (string)config('mns.access_key_id');
        $accessKeySecret = (string)config('mns.access_key_secret');

        // 仅保留生产站点原有的存储凭据兼容。开发库可能含有从线上导入的配置。
        if (!config('mns.development') && $endpoint !== '' && ($accessKeyId === '' || $accessKeySecret === '')) {
            $aliyun = ConfigService::get('storage', 'aliyun', []);
            if (is_array($aliyun)) {
                $accessKeyId = $accessKeyId !== '' ? $accessKeyId : (string)($aliyun['access_key'] ?? '');
                $accessKeySecret = $accessKeySecret !== '' ? $accessKeySecret : (string)($aliyun['secret_key'] ?? '');
            }
        }

        if ($endpoint === '' || $accessKeyId === '' || $accessKeySecret === '') {
            throw new \RuntimeException('MNS 配置不完整，请配置 mns.endpoint、mns.access_key_id、mns.access_key_secret');
        }

        $this->client = self::sdk(static function () use ($endpoint, $accessKeyId, $accessKeySecret) {
            if (!class_exists(Client::class)) {
                throw new \RuntimeException('未安装 MNS SDK，请执行 composer require aliyun/aliyun-mns-php-sdk');
            }
            return new Client($endpoint, $accessKeyId, $accessKeySecret);
        });
    }

    /**
     * 发送原始消息。
     *
     * @param string $queueName 队列名
     * @param mixed  $body      消息体，非字符串会被 JSON 序列化
     * @param int    $delaySeconds 延迟可见秒数
     * @return array<string,mixed>
     */
    public function sendMessage(string $queueName, $body, int $delaySeconds = 0): array
    {
        self::assertQueue($queueName);
        $payload = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE);
        if ($payload === false || $payload === null) {
            throw new \RuntimeException('消息序列化失败');
        }
        try {
            $response = self::sdk(fn () => $this->client->getQueueRef($queueName)
                ->sendMessage(new SendMessageRequest($payload, $delaySeconds, 8)));
            return [
                'queue' => $queueName,
                'message_id' => (string)$response->getMessageId(),
                'delay' => $delaySeconds,
                'sent_at' => time(),
            ];
        } catch (MnsException $e) {
            throw new \RuntimeException('发送消息失败: ' . $e->getMessage());
        }
    }

    /**
     * 投递 Job。
     *
     * @param string $queueName 队列名
     * @param Job    $job       任务实例
     * @param int    $delaySeconds 延迟秒数
     * @return array<string,mixed>
     */
    public function dispatchJob(string $queueName, Job $job, int $delaySeconds = 0): array
    {
        $payload = $job->getPayload();
        try {
            $result = $this->sendMessage($queueName, $payload, $delaySeconds);
        } catch (\RuntimeException $error) {
            // cURL 28 也可能是已送达后的读超时。仅接受明确的 DNS 失败，复用同一份载荷和预占轮次。
            if (!$job instanceof RetryOnDnsFailure || !preg_match(
                '/\A(?:发送消息失败[:：]\s*)?cURL error (?:28: Resolving timed out\b|6: Could not resolve host\b)/i',
                $error->getMessage()
            )) {
                throw $error;
            }
            Log::channel('mns')->warning(sprintf('[mns] DNS retry job=%s id=%s pid=%d', get_class($job), $job->getId(), getmypid()));
            usleep(200000);
            $result = $this->sendMessage($queueName, $payload, $delaySeconds);
        }
        return [
            'job_id' => $job->getId(),
            'job_class' => get_class($job),
            'queue' => $queueName,
            'delay' => $delaySeconds,
            'message_id' => (string)($result['message_id'] ?? ''),
        ];
    }

    /**
     * 拉取单条消息。
     *
     * @param string $queueName    队列名
     * @param int    $waitSeconds  长轮询等待秒数
     * @param bool   $autoDelete   是否接收即删除；需要失败重试时必须传 false
     * @return array<string,mixed>|null 队列为空返回 null
     */
    public function receiveMessage(string $queueName, int $waitSeconds = 3, bool $autoDelete = true): ?array
    {
        self::assertQueue($queueName);
        try {
            $response = self::sdk(fn () => $this->client->getQueueRef($queueName)->receiveMessage($waitSeconds));
            $receiptHandle = (string)$response->getReceiptHandle();
            if ($autoDelete && $receiptHandle !== '') {
                $this->deleteMessage($queueName, $receiptHandle);
            }
            $rawBody = $response->getMessageBody();
            $messageBody = is_string($rawBody)
                ? $rawBody
                : (string)json_encode($rawBody, JSON_UNESCAPED_UNICODE);
            $payload = json_decode($messageBody, true);
            if (!is_array($payload)) {
                $payload = [];
            }

            return [
                self::RECEIVE_KEY_MESSAGE_ID => method_exists($response, 'getMessageId') ? (string)$response->getMessageId() : '',
                self::RECEIVE_KEY_RECEIPT_HANDLE => $receiptHandle,
                self::RECEIVE_KEY_MESSAGE_BODY => $messageBody,
                self::RECEIVE_KEY_PAYLOAD => $payload,
                self::RECEIVE_KEY_DEQUEUE_COUNT => method_exists($response, 'getDequeueCount') ? (int)$response->getDequeueCount() : 0,
            ];
        } catch (MnsException $e) {
            // 队列为空是正常状态，不作为错误抛出
            if ($this->isQueueEmptyException($e)) {
                return null;
            }
            Log::channel('mns')->error(sprintf('[mns.receive] fail queue=%s error=%s', $queueName, $e->getMessage()));
            throw new \RuntimeException('消费消息失败: ' . $e->getMessage());
        }
    }

    /**
     * 删除消息；任务执行成功后调用。
     */
    public function deleteMessage(string $queueName, string $receiptHandle): void
    {
        self::assertQueue($queueName);
        try {
            self::sdk(fn () => $this->client->getQueueRef($queueName)->deleteMessage($receiptHandle));
        } catch (MnsException $e) {
            Log::channel('mns')->error(sprintf('[mns.delete] fail queue=%s error=%s', $queueName, $e->getMessage()));
            throw new \RuntimeException('删除消息失败: ' . $e->getMessage());
        }
    }

    /**
     * 从消息体还原 Job 实例。
     *
     * @throws \RuntimeException 任务类非法或未继承 Job
     */
    public static function restoreJob(array $payload): Job
    {
        $jobClass = $payload['data']['job'] ?? '';
        if (!is_string($jobClass) || $jobClass === '' || !class_exists($jobClass)) {
            throw new \RuntimeException('非法的 Job 类: ' . (is_string($jobClass) ? $jobClass : gettype($jobClass)));
        }
        if (!is_subclass_of($jobClass, Job::class)) {
            throw new \RuntimeException('Job 类必须继承 ' . Job::class . ': ' . $jobClass);
        }
        return $jobClass::fromPayload($payload);
    }

    /**
     * 兼容不同 SDK 版本的「队列为空」错误码/文案。
     */
    private function isQueueEmptyException(MnsException $e): bool
    {
        $normalized = preg_replace('/[^a-z]/', '', strtolower((string)$e->getMessage())) ?? '';
        if (str_contains($normalized, 'messagenotexist')) {
            return true;
        }
        if (method_exists($e, 'getMnsErrorCode')) {
            $code = strtolower((string)$e->getMnsErrorCode());
            if ($code !== '' && str_contains($code, 'messagenotexist')) {
                return true;
            }
        }
        return false;
    }
}
