<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

final class ModelHubImageClient extends ModelHubBillingClient
{
    private const SIZE_PRESETS = [
        'bailian' => [
            'qwen-image-3.0-pro' => ['1024x1024', '1280x720', '720x1280', '1536x1536', '2048x2048'],
        ],
        'ark' => [
            'doubao-seedream-5-0-pro-260628' => ['1K', '1.5K', '2K'],
            'doubao-seedream-5-0-flash-260915' => ['1K', '1.5K', '2K'],
        ],
    ];

    /** 按供应商和模型列出可选分辨率，且每个选项都有可结算的 SKU。 */
    public function textImageModels(): array
    {
        $catalog = ModelHubCatalogService::snapshot($this);
        $priced = [];
        foreach ($catalog['skus'] as $sku) {
            if (($sku['capability'] ?? null) === 'image' && ($sku['enabled'] ?? false) === true
                && is_string($sku['model'] ?? null) && is_string($sku['variant'] ?? null)) {
                $priced[$sku['model']][strtolower($sku['variant'])] = true;
            }
        }

        $models = [];
        foreach ($catalog['models'] as $entry) {
            $model = $entry['id'] ?? null;
            if (!is_string($model) || !isset($priced[$model])) {
                continue;
            }
            foreach ((array)($entry['providers'] ?? []) as $offer) {
                $provider = $offer['id'] ?? null;
                $metadata = $offer['model_metadata']['image'] ?? [];
                if (!self::isRoute($provider, $model) || !is_array($offer['capabilities'] ?? null)
                    || !in_array('image', $offer['capabilities'], true) || ($metadata['features']['text'] ?? true) === false) {
                    continue;
                }
                // 优先使用网关声明。只为供应商已公开规格的旧目录补上预设。
                $sizes = $metadata['limits']['sizes'] ?? self::SIZE_PRESETS[$provider][$model] ?? [];
                if (!is_array($sizes) || !array_is_list($sizes)) {
                    continue;
                }
                $rates = $priced[$model];
                $sizes = array_values(array_unique(array_filter($sizes, static fn($size): bool =>
                    self::isSize($size) && (isset($rates['']) || isset($rates[strtolower($size)]))
                    && ModelHubCatalogService::hasMediaQuote($catalog, 'image', $provider, $model, $size))));
                if ($sizes !== []) {
                    $modelOffer = [
                        'provider' => $provider,
                        'provider_name' => is_string($offer['name'] ?? null) && $offer['name'] !== '' ? $offer['name'] : $provider,
                        'model' => $model,
                        'sizes' => $sizes,
                    ];
                    if (($metadata['features']['reference_image'] ?? null) === true) {
                        $modelOffer['reference_image'] = true;
                    }
                    $models[] = $modelOffer;
                }
            }
        }
        return $models;
    }

    public static function isSize(mixed $size): bool
    {
        return is_string($size) && strlen($size) <= 64
            && preg_match('/\A(?:[1-9][0-9]*x[1-9][0-9]*|[1-9][0-9]*(?:\.[0-9]+)?K)\z/i', $size) === 1;
    }

    public function requireAvailableSize(string $provider, string $model, string $size, bool $withReference = false): void
    {
        foreach ($this->textImageModels() as $offer) {
            if ($offer['provider'] === $provider && $offer['model'] === $model && in_array($size, $offer['sizes'], true)) {
                if ($withReference && empty($offer['reference_image'])) {
                    throw new InvalidArgumentException('所选模型暂不支持参考图片');
                }
                return;
            }
        }
        throw new InvalidArgumentException('所选供应商、模型或生图分辨率当前不可用');
    }

    public function submit(string $key, string $provider, string $model, string $prompt, ?string $size, string $webhookId, ?string $referenceImage = null): array
    {
        $headers = $this->headers() + ['Content-Type' => 'application/json',
            'X-Model-Hub-Provider' => $provider, 'Idempotency-Key' => $key];
        if ($webhookId !== '') {
            $headers['X-Model-Hub-Webhook-ID'] = $webhookId;
        }
        $payload = [
            'model' => $model, 'prompt' => $prompt, 'n' => 1, 'response_format' => 'url',
        ];
        if ($size !== null) {
            $payload['size'] = $size;
        }
        if ($referenceImage !== null) {
            $payload['reference_image'] = $referenceImage;
        }
        $response = Requests::post($this->baseUrl . '/images/tasks', $headers, json_encode($payload, JSON_THROW_ON_ERROR), self::options());
        if ((int)$response->status_code === 202) {
            return self::task($response) ?? ['image_status' => 'submission_unknown'];
        }

        $http = (int)$response->status_code;
        $body = json_decode($response->body, true);
        $error = ModelHubVideoClient::errorCode($body['error'] ?? null);
        $rejected = $error !== '' && (($http >= 400 && $http < 500 && !in_array($http, [408, 409, 499], true))
            || ($http === 503 && in_array($error, ['request_log_unavailable', 'billing_unavailable'], true)));
        $receipt = ['image_status' => $rejected ? 'failed' : 'submission_unknown', 'error_code' => $error,
            'submission_rejected' => $rejected, 'model_hub_request_id' => (string)($response->headers['x-request-id'] ?? '')];
        return $rejected ? $receipt + self::errorMessage($body['error'] ?? null) : $receipt;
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

    private static function errorMessage(mixed $error): array
    {
        $message = is_array($error) ? ($error['message'] ?? null) : null;
        if (!is_string($message)) {
            return [];
        }
        // 供应商报错可能带上传照片的签名链接，展示前去除链接及凭证。
        $message = preg_replace('~https?://[^\s<>"\x27]+~iu', '[链接已隐藏]', $message) ?? '';
        $message = preg_replace('/\b(?:Bearer|Basic)\s+[^\s,;]+|(?:sk-|whsec_)[a-z0-9_-]+|\b(?:api[_ -]?key|token|secret)\s*[:=]\s*[^\s,;]+/iu',
            '[凭证已隐藏]', $message) ?? '';
        $message = trim(preg_replace('/[\x00-\x20\x7f]+/', ' ', $message) ?? '');
        return $message === '' ? [] : ['error_message' => mb_substr($message, 0, 500, 'UTF-8')];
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
            return $result + ['error_code' => ModelHubVideoClient::errorCode($body['error'] ?? null) ?: 'image_failed']
                + self::errorMessage($body['error'] ?? null);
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
