<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use RuntimeException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/** 只向配置的网关发送请求。视频地址始终由网关任务 ID 构造。 */
final class ModelHubVideoClient
{
    private const MEDIA_LIMIT = 32 * 1024 * 1024;
    private const VIDEO_STATES = ['queued', 'in_progress', 'completed', 'failed'];

    private string $endpoint;
    private string $apiKey;

    public function __construct(string $baseUrl, string $apiKey)
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);
        $apiKey = trim($apiKey);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || $apiKey === '' || preg_match('/[\r\n\x00]/', $apiKey)
        ) {
            throw new InvalidArgumentException('Model Hub 地址或密钥配置无效');
        }

        $this->endpoint = $baseUrl . '/v1/videos';
        $this->apiKey = $apiKey;
    }

    public function submit(string $key, string $provider, string $model, string $prompt, string $webhookId): array
    {
        $headers = $this->headers() + [
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $key,
            'X-Model-Hub-Provider' => $provider,
        ];
        if ($webhookId !== '') {
            $headers['X-Model-Hub-Webhook-ID'] = $webhookId;
        }
        $response = Requests::post($this->endpoint, $headers, json_encode([
            'model' => $model,
            'prompt' => $prompt,
        ], JSON_THROW_ON_ERROR), self::options());
        return $this->receipt($response, 202);
    }

    public function status(string $videoId): array
    {
        $response = Requests::get($this->endpoint . '/' . self::videoId($videoId), $this->headers(), self::options());
        return $this->receipt($response, 200, $videoId);
    }

    /** @return array{body:string,type:string} */
    public function content(string $videoId): array
    {
        $response = Requests::get(
            $this->endpoint . '/' . self::videoId($videoId) . '/content',
            ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'video/*, application/octet-stream'],
            ['max_bytes' => self::MEDIA_LIMIT, 'timeout' => 90] + self::options()
        );
        $type = strtolower(trim(explode(';', (string)($response->headers['content-type'] ?? ''), 2)[0]));
        if ((int)$response->status_code !== 200 || !in_array($type, ['video/mp4', 'video/quicktime', 'video/webm', 'application/octet-stream'], true)) {
            throw new RuntimeException('视频暂时无法下载');
        }
        if ($response->body === '' || strlen($response->body) >= self::MEDIA_LIMIT) {
            throw new RuntimeException('视频无可预览内容或超出 32 MB 测试限制');
        }
        return ['body' => $response->body, 'type' => $type === 'application/octet-stream' ? 'video/mp4' : $type];
    }

    public static function isVideoId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\Avid_[a-zA-Z0-9_-]{1,80}\z/', $id) === 1;
    }

    public static function errorCode(mixed $error): string
    {
        $code = is_array($error) ? $error['code'] ?? null : $error;
        return is_string($code) && preg_match('/\A[a-zA-Z0-9_.-]{1,48}\z/', $code) ? $code : '';
    }

    private static function videoId(string $id): string
    {
        if (!self::isVideoId($id)) {
            throw new InvalidArgumentException('视频任务号无效');
        }
        return $id;
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'application/json'];
    }

    private static function options(): array
    {
        return ['connect_timeout' => 5, 'timeout' => 30, 'follow_redirects' => false, 'max_bytes' => 64 * 1024];
    }

    private function receipt(Response $response, int $successStatus, string $expectedVideoId = ''): array
    {
        $body = json_decode($response->body, true);
        $state = $body['status'] ?? '';
        $id = $body['id'] ?? null;
        $httpStatus = (int)$response->status_code;
        $requestId = (string)($response->headers['x-request-id'] ?? '');
        $result = ['model_hub_request_id' => preg_match('/\A[a-zA-Z0-9._:-]{1,128}\z/', $requestId) ? $requestId : ''];
        if ($httpStatus === $successStatus && self::isVideoId($id)
            && ($expectedVideoId === '' || $id === $expectedVideoId) && in_array($state, self::VIDEO_STATES, true)
        ) {
            return $result + [
                'video_id' => $id,
                'video_status' => $state,
                'error_code' => self::errorCode($body['error'] ?? null),
                'accepted_submission' => $successStatus === 202,
            ];
        }

        $error = self::errorCode($body['error'] ?? null);
        $location = (string)($response->headers['location'] ?? '');
        if ($expectedVideoId === '' && preg_match('#\A/v1/videos/(vid_[a-zA-Z0-9_-]{1,80})\z#', $location, $match)) {
            $result['video_id'] = $match[1];
        }
        // 只有提交能明确被拒绝。查询失败无法证明原任务在供应商侧失败。
        $rejected = $expectedVideoId === '' && $error !== '' && (
            ($httpStatus >= 400 && $httpStatus < 500 && !in_array($httpStatus, [408, 499], true))
            || ($httpStatus === 503 && in_array($error, ['billing_unavailable', 'request_log_unavailable'], true))
        );
        return $result + [
            'video_status' => $rejected ? 'failed' : 'submission_unknown',
            'error_code' => $error,
        ];
    }
}
