<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

final class ModelHubImageClient extends ModelHubBillingClient
{
    public function submit(string $key, string $model, string $prompt, string $webhookId): array
    {
        $headers = $this->headers() + ['Content-Type' => 'application/json',
            'X-Model-Hub-Provider' => 'bailian', 'Idempotency-Key' => $key];
        if ($webhookId !== '') {
            $headers['X-Model-Hub-Webhook-ID'] = $webhookId;
        }
        $response = Requests::post($this->baseUrl . '/images/tasks', $headers, json_encode([
            'model' => $model, 'prompt' => $prompt, 'n' => 1, 'response_format' => 'url',
        ], JSON_THROW_ON_ERROR), self::options());
        if ((int)$response->status_code === 202) {
            return self::task($response) ?? ['image_status' => 'submission_unknown'];
        }

        $http = (int)$response->status_code;
        $body = json_decode($response->body, true);
        $error = ModelHubVideoClient::errorCode($body['error'] ?? null);
        $rejected = $error !== '' && (($http >= 400 && $http < 500 && !in_array($http, [408, 409, 499], true))
            || ($http === 503 && in_array($error, ['request_log_unavailable', 'billing_unavailable'], true)));
        return ['image_status' => $rejected ? 'failed' : 'submission_unknown', 'error_code' => $error,
            'submission_rejected' => $rejected, 'model_hub_request_id' => (string)($response->headers['x-request-id'] ?? '')];
    }

    public static function isTaskId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\Aimgt_[a-zA-Z0-9_-]{1,80}\z/', $id) === 1;
    }

    public function status(string $id): ?array
    {
        if (!self::isTaskId($id)) {
            throw new InvalidArgumentException('无效的网关图片任务号');
        }
        $response = Requests::get($this->baseUrl . '/images/tasks/' . $id, $this->headers(), self::options());
        return (int)$response->status_code === 200 ? self::task($response, $id) : null;
    }

    public function lookupByKey(string $key): ?array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            return null;
        }
        $response = Requests::get($this->baseUrl . '/images/tasks', $this->headers() + ['Idempotency-Key' => $key], self::options());
        return (int)$response->status_code === 200 ? self::task($response) : null;
    }

    private static function task(Response $response, ?string $expectedId = null): ?array
    {
        $body = json_decode($response->body, true);
        $id = $body['id'] ?? null;
        $requestId = $body['request_id'] ?? null;
        $state = $body['status'] ?? null;
        if (!self::isTaskId($id) || ($expectedId !== null && $id !== $expectedId)
            || !is_string($requestId) || !preg_match('/\Areq_[a-zA-Z0-9_-]{1,96}\z/', $requestId)
            || !in_array($state, ['queued', 'in_progress', 'completed', 'failed'], true)) {
            return null;
        }
        $result = ['gateway_image_task_id' => $id, 'model_hub_request_id' => $requestId, 'image_status' => $state];
        if ($state === 'failed') {
            return $result + ['error_code' => ModelHubVideoClient::errorCode($body['error'] ?? null) ?: 'image_failed'];
        }
        if ($state !== 'completed') {
            return $result;
        }
        $items = $body['data'] ?? null;
        $item = $items[0] ?? null;
        $url = $item['url'] ?? null;
        $parts = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
        if (!is_array($items) || !array_is_list($items) || count($items) !== 1 || !$parts
            || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            $result['image_status'] = 'submission_unknown';
            return $result;
        }
        $image = ['url' => $url];
        if (is_string($item['id'] ?? null) && $item['id'] !== '') {
            $image['id'] = $item['id'];
        }
        return $result + ['images' => [$image]];
    }
}
