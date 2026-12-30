<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use RuntimeException;
use WpOrg\Requests\Exception as RequestException;
use WpOrg\Requests\Requests;

class ModelHubBillingClient
{
    protected string $baseUrl;
    protected string $apiKey;

    public function __construct(string $baseUrl, string $apiKey)
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);
        $apiKey = trim($apiKey);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || $apiKey === '' || preg_match('/[\r\n\x00]/', $apiKey)) {
            throw new InvalidArgumentException('Model Hub 地址或密钥配置无效');
        }
        $this->baseUrl = $baseUrl . '/v1';
        $this->apiKey = $apiKey;
    }

    public static function configured(): static
    {
        $key = trim((string)env('model_hub.api_key', ''));
        if ($key === '') {
            throw new InvalidArgumentException('请在 Server 配置 Model Hub 的 API Key');
        }
        return new static((string)env('model_hub.base_url', 'http://127.0.0.1:8080'), $key);
    }

    protected function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'application/json'];
    }

    protected static function options(): array
    {
        return ['connect_timeout' => 5, 'timeout' => 30, 'follow_redirects' => false, 'max_bytes' => 64 * 1024];
    }

    public static function isRoute(mixed $provider, mixed $model): bool
    {
        return is_string($provider) && preg_match('/\A[a-z0-9_-]{1,64}\z/', $provider) === 1
            && is_string($model) && preg_match('/\A[a-zA-Z0-9._:-]{1,160}\z/', $model) === 1;
    }

    public function catalog(): array
    {
        try {
            $response = Requests::get($this->baseUrl . '/billing/catalog', $this->headers(), ['max_bytes' => 4 * 1024 * 1024] + self::options());
        } catch (RequestException $e) {
            throw new RuntimeException('无法连接 Model Hub 获取计费目录', 0, $e);
        }
        if ((int)$response->status_code !== 200) {
            throw new RuntimeException('读取 Model Hub 计费目录失败（HTTP ' . (int)$response->status_code . '）');
        }
        // 在 JSON 类型层面区分空列表和空对象，损坏的返回不能覆盖本地目录。
        $catalog = json_decode($response->body);
        if (!is_array($catalog->models ?? null) || !is_array($catalog->skus ?? null)) {
            throw new RuntimeException('Model Hub 计费目录格式无效');
        }
        $data = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        if (($response->headers['x-local-model-hub'] ?? '') === 'catalog-and-quote') {
            $data['catalog_only'] = true;
        }
        return $data;
    }

    public function quote(string $provider, array $spec): array
    {
        try {
            $response = Requests::post($this->baseUrl . '/billing/quote', $this->headers() + [
                'Content-Type' => 'application/json', 'X-Model-Hub-Provider' => $provider,
            ], json_encode($spec, JSON_THROW_ON_ERROR), self::options());
        } catch (RequestException $e) {
            throw new RuntimeException('无法连接 Model Hub 获取报价', 0, $e);
        }
        $body = json_decode($response->body, true);
        if ((int)$response->status_code !== 200) {
            $code = $body['error']['code'] ?? '';
            $detail = is_string($code) && preg_match('/\A[a-zA-Z0-9_.-]{1,48}\z/', $code) ? '，' . $code : '';
            throw new RuntimeException('Model Hub 报价失败（HTTP ' . (int)$response->status_code . $detail . '）');
        }
        $prompt = ($spec['capability'] ?? '') === 'video_prompt';
        $mode = $body['billing_mode'] ?? '';
        $field = $prompt ? 'reserved_amount_nano' : 'estimated_amount_nano';
        $amount = self::parseNano($body[$field] ?? null);
        if ($amount === null
            || ($prompt && !in_array($mode, ['token_usage', 'upstream_bill_review'], true))
            || !is_string($body['sku_id'] ?? null) || $body['sku_id'] === ''
            || !is_int($body['price_version'] ?? null) || $body['price_version'] < 1 || ($body['provider'] ?? null) !== $provider) {
            throw new RuntimeException('Model Hub 未返回有效报价');
        }
        $body[$field] = $amount;
        $result = array_intersect_key($body, array_flip([
            $field, 'sku_id', 'price_version', 'provider', 'reference_image_count', 'first_frame_image_count',
        ]));
        if ($prompt) {
            $result['billing_mode'] = $mode;
            if (is_int($body['estimated_tokens'] ?? null) && $body['estimated_tokens'] > 0) {
                $result['estimated_tokens'] = $body['estimated_tokens'];
            }
        }
        if (isset($body['reference_video_duration_ms']) && is_int($body['reference_video_duration_ms']) && $body['reference_video_duration_ms'] > 0
            && isset($body['reference_video_reserved_seconds']) && is_int($body['reference_video_reserved_seconds']) && $body['reference_video_reserved_seconds'] > 0) {
            $result['reference_video_duration_ms'] = $body['reference_video_duration_ms'];
            $result['reference_video_reserved_seconds'] = $body['reference_video_reserved_seconds'];
        }
        return $result;
    }

    /** 只接受本网关账号对应调用的终态账单；暂缺、非终态或数据不一致均保留预占。 */
    public function finalCharge(string $id): ?array
    {
        if (!preg_match('/\A(?:req|vid)_[A-Za-z0-9_-]{1,96}\z/', $id)) {
            return null;
        }
        try {
            $response = Requests::get($this->baseUrl . '/billing/charges/' . $id, $this->headers(), self::options());
        } catch (RequestException) {
            return null;
        }
        $bill = json_decode($response->body, true);
        $amount = self::parseNano($bill['charged_amount_nano'] ?? null);
        if ((int)$response->status_code !== 200 || ($bill['id'] ?? null) !== $id
            || !is_string($bill['request_id'] ?? null) || !preg_match('/\Areq_[A-Za-z0-9_-]{1,96}\z/', $bill['request_id'])
            || (str_starts_with($id, 'req_') && $bill['request_id'] !== $id)
            || !in_array($bill['status'] ?? null, ['settled', 'released'], true)
            || $amount === null || ($bill['status'] === 'released' && $amount !== 0)) {
            return null;
        }
        $bill['charged_amount_nano'] = $amount;
        $result = array_intersect_key($bill, array_flip(['id', 'request_id', 'status', 'charged_amount_nano']));
        $tokens = $bill['usage']['total_tokens'] ?? null;
        if (is_int($tokens) && $tokens >= 0 && ($bill['usage']['complete'] ?? true) === true) {
            $result['usage'] = ['total_tokens' => $tokens];
        }
        return $result;
    }

    /** 只接受规范的非负十进制字符串，往返比较同时排除溢出、符号、小数与前导零。 */
    protected static function parseNano(mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        $amount = (int)$value;
        return $amount >= 0 && (string)$amount === $value ? $amount : null;
    }

    /** 展示预估与最终实扣共用本单的舍入规则，预占始终向上取整。 */
    public static function chargePoints(int $nano, array $quote): float
    {
        return self::points($nano, ($quote['round_up_points'] ?? false) === true);
    }

    /** 一分人民币等于一点，十万纳元等于 0.01 点；先做整数舍入。 */
    public static function points(int $nano, bool $reserve): float
    {
        $remainder = $nano % 100000;
        $hundredths = intdiv($nano, 100000) + (int)($reserve ? $remainder > 0 : $remainder >= 50000);
        return $hundredths / 100;
    }
}
