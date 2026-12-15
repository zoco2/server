<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use WpOrg\Requests\Exception as RequestException;
use WpOrg\Requests\Requests;

final class ModelHubAudioClient extends ModelHubBillingClient
{
    public const CAPABILITY = 'audio_generation';

    public function models(): array
    {
        return array_map(static function (array $offer): array {
            $quote = $offer['quote'];
            unset($offer['quote']);
            return $offer + ['reserved_points' => number_format(self::points($quote['estimated_amount_nano'], true), 2, '.', '')];
        }, $this->pricedOffers());
    }

    public function generationQuote(string $provider, string $model): array
    {
        foreach ($this->pricedOffers() as $offer) {
            if ($offer['provider'] === $provider && $offer['model'] === $model) {
                return $offer['quote'];
            }
        }
        throw new InvalidArgumentException('所选 Model Hub 音频模型未上线或没有启用按次计费。');
    }

    private function pricedOffers(): array
    {
        $catalog = $this->catalog();
        $prices = [];
        foreach ($catalog['skus'] as $sku) {
            if (($sku['capability'] ?? null) !== self::CAPABILITY || ($sku['enabled'] ?? null) !== true
                || ($sku['variant'] ?? null) !== '' || !is_string($sku['model'] ?? null)
                || !is_string($sku['id'] ?? null) || $sku['id'] === ''
                || !is_int($sku['version'] ?? null) || $sku['version'] < 1) {
                continue;
            }
            $rates = $sku['rates'] ?? null;
            if (!is_array($rates) || count($rates) !== 1 || ($rates[0]['metric'] ?? null) !== 'requests') {
                continue;
            }
            $amount = self::parseNano($rates[0]['price_nano'] ?? null);
            if ($amount !== null) {
                $prices[$sku['model']] = [
                    'estimated_amount_nano' => $amount,
                    'sku_id' => $sku['id'],
                    'price_version' => $sku['version'],
                ];
            }
        }

        $offers = [];
        foreach ($catalog['models'] as $entry) {
            $model = $entry['id'] ?? null;
            if (!is_string($model) || !isset($prices[$model])) {
                continue;
            }
            foreach ((array)($entry['providers'] ?? []) as $offer) {
                $provider = $offer['id'] ?? null;
                if (!self::isRoute($provider, $model) || !in_array(self::CAPABILITY, (array)($offer['capabilities'] ?? []), true)) {
                    continue;
                }
                $offers[] = [
                    'provider' => $provider,
                    'provider_name' => $offer['name'] ?? $provider,
                    'model' => $model,
                    'display_name' => $offer['model_metadata'][self::CAPABILITY]['display_name'] ?? $entry['display_name'] ?? $model,
                    'quote' => $prices[$model] + ['provider' => $provider],
                ];
            }
        }
        return $offers;
    }

    public function submit(string $provider, string $model, string $prompt): array
    {
        try {
            $response = Requests::post($this->baseUrl . '/audio/generations', $this->headers() + [
                'Content-Type' => 'application/json',
                'X-Model-Hub-Provider' => $provider,
            ], json_encode(['model' => $model, 'prompt' => $prompt], JSON_THROW_ON_ERROR), [
                'timeout' => 180,
            ] + self::options());
        } catch (RequestException) {
            return ['audio_status' => 'submission_unknown', 'error_code' => 'upstream_unknown'];
        }

        $body = json_decode($response->body, true);
        $status = (int)$response->status_code;
        $requestId = (string)($response->headers['x-request-id'] ?? '');
        $receipt = [];
        if (preg_match('/\Areq_[A-Za-z0-9_-]{1,36}\z/D', $requestId) === 1) {
            $receipt['model_hub_request_id'] = $requestId;
        }

        if ($status === 200) {
            $url = $body['content']['audios'][0]['url'] ?? null;
            if (($body['model'] ?? null) === $model && ($body['output_format'] ?? null) === 'wav'
                && self::isAudioUrl($url)) {
                return $receipt + ['audio_status' => 'success', 'audio_url' => $url, 'output_format' => 'wav'];
            }
            return $receipt + ['audio_status' => 'failed', 'error_code' => 'invalid_audio_response'];
        }

        $code = $body['error']['code'] ?? null;
        $code = is_string($code) && preg_match('/\A[a-z0-9_]{1,48}\z/D', $code) === 1 ? $code : 'audio_generation_failed';
        // 这些错误来自网关的路由或预占检查，尚未派发生成。
        $rejected = in_array($status, [400, 401, 402, 403, 422, 501], true) && in_array($code, [
            'invalid_request_error', 'invalid_billing_estimate', 'unauthorized', 'provider_required',
            'provider_unavailable', 'not_implemented', 'insufficient_balance', 'billing_account_required',
            'price_not_configured',
        ], true);
        if ($rejected) {
            return $receipt + ['audio_status' => 'failed', 'error_code' => $code, 'submission_rejected' => true];
        }
        return $receipt + [
            'audio_status' => $receipt === [] ? 'submission_unknown' : 'failed',
            'error_code' => $code,
        ];
    }

    private static function isAudioUrl(mixed $url): bool
    {
        if (!is_string($url) || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']);
    }
}
