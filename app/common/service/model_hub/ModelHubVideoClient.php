<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use RuntimeException;
use WpOrg\Requests\Exception as RequestException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/** 只向配置的网关发送请求。视频地址始终由网关任务 ID 构造。 */
final class ModelHubVideoClient
{
    private const MEDIA_LIMIT = 32 * 1024 * 1024;
    private const VIDEO_STATES = ['queued', 'in_progress', 'completed', 'failed'];

    private string $baseUrl;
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

        $this->baseUrl = $baseUrl . '/v1';
        $this->apiKey = $apiKey;
    }

    /** 公开目录按供应商分别声明规格，同一模型在不同供应商可以有不同的尺寸或时长。 */
    public function textVideoModels(): array
    {
        try {
            $response = Requests::get($this->baseUrl . '/models', $this->headers(), ['max_bytes' => 2 * 1024 * 1024] + self::options());
        } catch (RequestException $error) {
            throw new RuntimeException('无法连接 Model Hub 获取视频模型目录', 0, $error);
        }
        if ((int)$response->status_code !== 200) {
            throw new RuntimeException('读取 Model Hub 视频模型目录失败（HTTP ' . (int)$response->status_code . '）');
        }
        $catalog = json_decode($response->body, true);
        if (!is_array($catalog['data'] ?? null) || !array_is_list($catalog['data'])) {
            throw new RuntimeException('Model Hub 模型目录格式无效');
        }

        $models = [];
        foreach ($catalog['data'] as $entry) {
            $model = $entry['id'] ?? null;
            foreach ((array)($entry['providers'] ?? []) as $offer) {
                $provider = $offer['id'] ?? null;
                $video = $offer['model_metadata']['video'] ?? [];
                $limits = $video['limits'] ?? [];
                if (!self::isRoute($provider, $model) || !is_array($offer['capabilities'] ?? null)
                    || !in_array('video', $offer['capabilities'], true) || ($video['features']['text'] ?? false) !== true
                    || !is_array($limits['sizes'] ?? null) || !is_int($limits['min_seconds'] ?? null)
                    || !is_int($limits['max_seconds'] ?? null) || $limits['min_seconds'] <= 0
                    || $limits['max_seconds'] < $limits['min_seconds']) {
                    continue;
                }
                $sizes = array_values(array_unique(array_filter($limits['sizes'], self::isSize(...))));
                if ($sizes !== []) {
                    $models[] = [
                        'provider' => $provider,
                        'provider_name' => is_string($offer['name'] ?? null) && $offer['name'] !== '' ? $offer['name'] : $provider,
                        'model' => $model,
                        'sizes' => $sizes,
                        'min_seconds' => $limits['min_seconds'],
                        'max_seconds' => $limits['max_seconds'],
                    ];
                }
            }
        }
        return $models;
    }

    public static function isRoute(mixed $provider, mixed $model): bool
    {
        return is_string($provider) && preg_match('/\A[a-z0-9_-]{1,64}\z/', $provider) === 1
            && is_string($model) && preg_match('/\A[a-zA-Z0-9._:-]{1,160}\z/', $model) === 1;
    }

    public static function isSize(mixed $size): bool
    {
        return is_string($size) && strlen($size) <= 64 && preg_match('/\A[1-9][0-9]*x[1-9][0-9]*\z/', $size) === 1;
    }

    public function submit(string $key, string $provider, string $model, string $prompt, string $size, int $seconds, string $webhookId): array
    {
        $headers = $this->headers() + [
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $key,
            'X-Model-Hub-Provider' => $provider,
        ];
        if ($webhookId !== '') {
            $headers['X-Model-Hub-Webhook-ID'] = $webhookId;
        }
        $response = Requests::post($this->baseUrl . '/videos', $headers, json_encode([
            'model' => $model,
            'prompt' => $prompt,
            'size' => $size,
            'seconds' => $seconds,
        ], JSON_THROW_ON_ERROR), self::options());
        return $this->receipt($response, 202);
    }

    public function status(string $videoId): array
    {
        $response = Requests::get($this->baseUrl . '/videos/' . self::videoId($videoId), $this->headers(), self::options());
        return $this->receipt($response, 200, $videoId);
    }

    /** @return array{body:string,type:string} */
    public function content(string $videoId): array
    {
        $response = Requests::get(
            $this->baseUrl . '/videos/' . self::videoId($videoId) . '/content',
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
