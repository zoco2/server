<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use RuntimeException;
use think\facade\Cache;

final class ModelHubCatalogService
{
    private const CACHE_KEY = 'model_hub:platform_catalog:v1';
    private const EMPTY_SNAPSHOT = ['synced_at' => null, 'models' => [], 'skus' => []];

    public static function cached(): array
    {
        $snapshot = Cache::get(self::CACHE_KEY);
        if (!is_array($snapshot) || !is_int($snapshot['synced_at'] ?? null)
            || !is_array($snapshot['models'] ?? null) || !is_array($snapshot['skus'] ?? null)) {
            return self::EMPTY_SNAPSHOT;
        }
        return $snapshot;
    }

    public static function snapshot(?ModelHubBillingClient $client = null): array
    {
        $snapshot = self::cached();
        return $snapshot['synced_at'] === null ? self::sync($client) : $snapshot;
    }

    public static function sync(?ModelHubBillingClient $client = null): array
    {
        $catalog = ($client ?? ModelHubBillingClient::configured())->catalog(true);
        if (!is_array($catalog['models'] ?? null) || !array_is_list($catalog['models'])
            || !is_array($catalog['skus'] ?? null) || !array_is_list($catalog['skus'])) {
            throw new RuntimeException('Model Hub 计费目录格式无效');
        }
        $snapshot = ['synced_at' => time(), 'models' => $catalog['models'], 'skus' => $catalog['skus']];
        if (array_key_exists('media_quotes', $catalog)) {
            self::validateMediaQuotes($catalog['media_quotes']);
            $snapshot['media_quotes'] = $catalog['media_quotes'];
        }

        // 模型、SKU 和媒体报价使用同一份快照，远端失败时保留上次同步结果。
        if (!Cache::set(self::CACHE_KEY, $snapshot, 0)) {
            throw new RuntimeException('Model Hub 目录缓存写入失败');
        }
        return $snapshot;
    }

    public static function hasMediaQuote(
        array $snapshot,
        string $capability,
        string $provider,
        string $model,
        string $size,
    ): bool {
        if (!array_key_exists('media_quotes', $snapshot)) {
            return true;
        }
        $entry = self::mediaEntry($snapshot, $capability, $provider, $model, $size);
        return !empty($entry['amounts_nano']);
    }

    public static function quote(string $provider, array $spec, ?ModelHubBillingClient $client = null): array
    {
        $snapshot = self::snapshot($client);
        if (!array_key_exists('media_quotes', $snapshot)) {
            return ($client ?? ModelHubBillingClient::configured())->quote($provider, $spec);
        }

        $capability = $spec['capability'] ?? null;
        $model = $spec['model'] ?? null;
        $size = $spec['size'] ?? '';
        if (!in_array($capability, ['image', 'video'], true)
            || !ModelHubBillingClient::isRoute($provider, $model) || !is_string($size)) {
            throw new InvalidArgumentException('Model Hub 报价规格无效');
        }

        if ($capability === 'image') {
            $size = strtolower(trim($size));
            $quantity = $spec['n'] ?? 1;
            if (!in_array($quantity, [1, '1'], true) || isset($spec['seconds'])
                || ($size !== '' && !ModelHubImageClient::isSize($size))) {
                throw new InvalidArgumentException('Model Hub 生图报价规格无效');
            }
            $quantity = 1;
        } else {
            $quantity = $spec['seconds'] ?? null;
            if (is_string($quantity)) {
                $quantity = self::parseNano($quantity);
            }
            if (!is_int($quantity) || $quantity <= 0 || $quantity > 4294967295
                || isset($spec['n']) || !ModelHubVideoClient::isSize($size)) {
                throw new InvalidArgumentException('Model Hub 视频报价规格无效');
            }
        }

        $entry = self::mediaEntry($snapshot, $capability, $provider, $model, $size);
        $amount = self::parseNano($entry['amounts_nano'][$quantity] ?? null);
        if ($amount === null) {
            throw new RuntimeException('所选 Model Hub 模型或规格暂无可用报价');
        }
        return [
            'estimated_amount_nano' => $amount,
            'sku_id' => $entry['sku_id'],
            'price_version' => $entry['price_version'],
            'provider' => $entry['provider'],
        ];
    }

    private static function mediaEntry(array $snapshot, string $capability, string $provider, string $model, string $size): ?array
    {
        $image = $capability === 'image';
        $size = $image ? strtolower(trim($size)) : $size;
        $default = null;
        foreach ($snapshot['media_quotes'] as $entry) {
            if ($entry['capability'] !== $capability || $entry['provider'] !== $provider || $entry['model'] !== $model) {
                continue;
            }
            if ($entry['size'] === $size) {
                // 空金额的精确生图 SKU 表示停用，不能回退到默认价。
                return $entry;
            }
            if ($image && $entry['size'] === '') {
                $default = $entry;
            }
        }
        return $default;
    }

    private static function validateMediaQuotes(mixed $quotes): void
    {
        if (!is_array($quotes) || !array_is_list($quotes)) {
            throw new RuntimeException('Model Hub 媒体报价目录格式无效');
        }
        $seen = [];
        foreach ($quotes as $entry) {
            $capability = $entry['capability'] ?? null;
            $provider = $entry['provider'] ?? null;
            $model = $entry['model'] ?? null;
            $size = $entry['size'] ?? null;
            $amounts = $entry['amounts_nano'] ?? null;
            if (!in_array($capability, ['image', 'video'], true) || !is_string($provider) || $provider === ''
                || !is_string($model) || $model === '' || !is_string($size)
                || !is_string($entry['sku_id'] ?? null) || $entry['sku_id'] === ''
                || !is_int($entry['price_version'] ?? null) || $entry['price_version'] < 1
                || !is_array($amounts) || ($capability === 'image' && $size !== strtolower(trim($size)))
                || ($capability === 'video' && !ModelHubVideoClient::isSize($size))) {
                throw new RuntimeException('Model Hub 媒体报价目录格式无效');
            }
            $key = json_encode([$capability, $provider, $model, $size], JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                throw new RuntimeException('Model Hub 媒体报价目录包含重复规格');
            }
            $seen[$key] = true;
            foreach ($amounts as $quantity => $amount) {
                if (!is_int($quantity) || $quantity < 1 || $quantity > 4294967295
                    || ($capability === 'image' && $quantity !== 1) || self::parseNano($amount) === null) {
                    throw new RuntimeException('Model Hub 媒体报价目录金额无效');
                }
            }
        }
    }

    private static function parseNano(mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        $amount = (int)$value;
        return $amount >= 0 && (string)$amount === $value ? $amount : null;
    }
}
