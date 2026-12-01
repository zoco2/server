<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use WpOrg\Requests\Requests;

final class ModelHubImageClient
{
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

        $this->endpoint = $baseUrl . '/v1/images/generations';
        $this->apiKey = $apiKey;
    }

    /** @return array{status: 'success'|'failed'|'unknown', usage_units?: int, result: array} */
    public function generate(string $model, string $prompt): array
    {
        $response = Requests::post($this->endpoint, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Model-Hub-Provider' => 'bailian',
        ], json_encode([
            'model' => $model,
            'prompt' => $prompt,
            'n' => 1,
            'response_format' => 'url',
        ], JSON_THROW_ON_ERROR), [
            'connect_timeout' => 5,
            'timeout' => 120,
            'follow_redirects' => false,
            'max_bytes' => 64 * 1024,
        ]);

        $result = ['model_hub_request_id' => (string)($response->headers['x-request-id'] ?? '')];
        $body = json_decode($response->body, true);
        $status = (int)$response->status_code;
        $errorCode = $body['error']['code'] ?? '';
        if (is_string($errorCode) && $errorCode !== '') {
            $result['error_code'] = $errorCode;
            // 网关在派单前返回计费或日志错误时，可以直接退回预占。
            $failed = ($status >= 400 && $status < 500 && !in_array($status, [408, 499], true))
                || ($status === 503 && in_array($errorCode, ['billing_unavailable', 'request_log_unavailable'], true));
            return ['status' => $failed ? 'failed' : 'unknown', 'result' => $result];
        }

        $items = $body['data'] ?? null;
        if ($status !== 200 || !is_array($items) || !array_is_list($items) || count($items) !== 1) {
            return ['status' => 'unknown', 'result' => $result];
        }
        $item = $items[0];
        $url = $item['url'] ?? null;
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return ['status' => 'unknown', 'result' => $result];
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return ['status' => 'unknown', 'result' => $result];
        }

        // 返回已交付图片的链接，按已确认张数结算。签名链接无需携带网关密钥。
        $image = ['url' => $url];
        if (is_string($item['id'] ?? null) && $item['id'] !== '') {
            $image['id'] = $item['id'];
        }
        $result['images'] = [$image];
        return ['status' => 'success', 'usage_units' => count($result['images']), 'result' => $result];
    }
}
