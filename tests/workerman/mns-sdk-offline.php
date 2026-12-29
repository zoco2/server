<?php

declare(strict_types=1);

// 仅替换 HTTP 客户端。SDK 的自动加载、构造、请求序列化和 XML 解析均走项目的 Composer 依赖。
namespace GuzzleHttp {
    use GuzzleHttp\Exception\ConnectException;
    use GuzzleHttp\Promise\RejectedPromise;
    use GuzzleHttp\Promise\PromiseInterface;
    use GuzzleHttp\Promise\FulfilledPromise;
    use GuzzleHttp\Psr7\Response;
    use Psr\Http\Message\RequestInterface;

    final class Client
    {
        public static array $methods = [];
        public static bool $failDns = false;
        private string $encodedBody = '';

        public function __construct(array $options)
        {
            \check($options['base_uri'] === 'https://offline.mns.example.invalid', 'Unexpected MNS endpoint');
        }

        public function sendAsync(RequestInterface $request, array $options): PromiseInterface
        {
            \check($request->getUri()->getPath() === 'queues/sdk-test/messages', 'Unexpected MNS path');
            self::$methods[] = $request->getMethod();
            $query = $options['query'] ?? '';
            switch ($request->getMethod()) {
                case 'POST':
                    if (self::$failDns) {
                        return new RejectedPromise(new ConnectException(
                            'cURL error 28: Resolving timed out after 3000 milliseconds', $request
                        ));
                    }
                    $body = (string)$options['body'];
                    \check(str_contains($body, '<DelaySeconds>7</DelaySeconds>'), 'Missing delay');
                    \check(preg_match('~<MessageBody>([^<]+)</MessageBody>~', $body, $matches) === 1, 'Missing payload');
                    $this->encodedBody = $matches[1];
                    $response = new Response(201, [], '<Message><MessageId>offline-id</MessageId></Message>');
                    break;
                case 'GET':
                    \check($query === 'waitseconds=2', 'Unexpected wait time');
                    $response = $this->encodedBody === ''
                        ? new Response(404, [], '<Error><Code>MessageNotExist</Code><Message>MessageNotExist</Message></Error>')
                        : new Response(200, [], '<Message><MessageId>offline-id</MessageId><DequeueCount>1</DequeueCount>'
                            . '<MessageBody>' . $this->encodedBody . '</MessageBody><ReceiptHandle>receipt</ReceiptHandle></Message>');
                    break;
                case 'DELETE':
                    \check($query === 'ReceiptHandle=receipt', 'Unexpected receipt');
                    $this->encodedBody = '';
                    $response = new Response(204);
                    break;
                default:
                    throw new \LogicException('Unexpected SDK request');
            }
            return new FulfilledPromise($response);
        }
    }
}

namespace {
    use app\common\service\mq\LightMqService;
    use GuzzleHttp\Client;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    function config(string $key, mixed $default = null): mixed
    {
        return [
            'mns.environment' => 'production',
            'mns.development' => false,
            'mns.default_queue' => 'sdk-test',
            'mns.endpoint' => 'https://offline.mns.example.invalid',
            'mns.access_key_id' => 'invalid-fixture-id',
            'mns.access_key_secret' => 'invalid-fixture-secret',
        ][$key] ?? $default;
    }

    function check(bool $ok, string $reason): void
    {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }

    // 模拟 ThinkPHP。每个 SDK 操作结束后都必须恢复调用者的错误级别和处理器。
    $handler = static function (int $level, string $message, string $file, int $line): void {
        if (error_reporting() & $level) {
            throw new ErrorException($message, 0, $level, $file, $line);
        }
    };
    $assertRestored = static function () use ($handler): void {
        check(error_reporting() === E_ALL, 'SDK changed the error reporting mask');
        $current = set_error_handler($handler);
        restore_error_handler();
        check($current === $handler, 'SDK changed the error handler');
    };
    $previous = error_reporting(E_ALL);
    set_error_handler($handler);
    try {
        $service = new LightMqService();
        $assertRestored();
        $body = ['message' => '离线测试'];
        $sent = $service->sendMessage('sdk-test', $body, 7);
        $assertRestored();
        check($sent['message_id'] === 'offline-id', 'Send response');
        $message = $service->receiveMessage('sdk-test', 2, false);
        $assertRestored();
        check($message['payload'] === $body && $message['dequeue_count'] === 1, 'Receive response');
        $service->deleteMessage('sdk-test', $message['receipt_handle']);
        $assertRestored();
        check($service->receiveMessage('sdk-test', 2, false) === null, 'Expected empty queue after acknowledgement');
        $assertRestored();
        check(Client::$methods === ['POST', 'GET', 'DELETE', 'GET'], 'Unexpected HTTP sequence');
        Client::$failDns = true;
        try {
            $service->sendMessage('sdk-test', $body, 7);
            throw new LogicException('DNS failure was swallowed');
        } catch (RuntimeException $error) {
            check($error->getMessage() === '发送消息失败: cURL error 28: Resolving timed out after 3000 milliseconds',
                'The SDK no longer wraps DNS errors in the format recognized by the queue retry');
        }
        $assertRestored();
    } finally {
        restore_error_handler();
        error_reporting($previous);
    }
    echo 'PASS: MNS SDK offline on PHP ', PHP_VERSION, PHP_EOL;
}
