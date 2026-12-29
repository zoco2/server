<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use RuntimeException;
use think\cache\Driver;
use think\cache\driver\File;
use think\facade\Cache;

final class ModelHubCatalogService
{
    private const CACHE_KEY = 'model_hub:platform_catalog:v1';
    private const EMPTY_SNAPSHOT = ['synced_at' => null, 'models' => [], 'skus' => []];
    private const MAX_BILLING_AMOUNT_NANO = 1_000_000_000_000_000_000;
    private const TOKENS_PER_PRICE_UNIT = 1_000_000;
    private const VIDEO_VARIANTS = [
        'ark' => [
            '864x480' => '480p', '480x864' => '480p',
            '1280x720' => '720p', '720x1280' => '720p', '960x960' => '720p',
            '1920x1080' => '1080p', '1080x1920' => '1080p',
        ],
        'bailian' => [
            '832x480' => '480p', '480x832' => '480p', '624x624' => '480p',
            '1280x720' => '720p', '720x1280' => '720p', '960x960' => '720p',
            '1104x832' => '720p', '832x1104' => '720p', '1088x832' => '720p', '832x1088' => '720p',
            '1920x1080' => '1080p', '1080x1920' => '1080p', '1440x1440' => '1080p',
            '1648x1248' => '1080p', '1248x1648' => '1080p', '1632x1248' => '1080p', '1248x1632' => '1080p',
        ],
    ];

    // HappyWan 的像素档和自适应档使用独立的百炼报价规则。
    private const HAPPYWAN_VARIANTS = [
        '480p' => '480p', '854x480' => '480p', '752x560' => '480p', '640x640' => '480p',
        '560x752' => '480p', '480x854' => '480p', '992x432' => '480p',
        '720p' => '720p', '1280x720' => '720p', '1112x834' => '720p', '960x960' => '720p',
        '834x1112' => '720p', '720x1280' => '720p', '1470x630' => '720p',
        '1080p' => '1080p', '1920x1080' => '1080p', '1664x1248' => '1080p', '1440x1440' => '1080p',
        '1248x1664' => '1080p', '1080x1920' => '1080p', '2206x946' => '1080p',
    ];

    public static function cached(): array
    {
        $snapshot = self::catalogCache()->get(self::CACHE_KEY);
        if (!is_array($snapshot) || !is_int($snapshot['synced_at'] ?? null)
            || !is_array($snapshot['models'] ?? null) || !is_array($snapshot['skus'] ?? null)) {
            return self::EMPTY_SNAPSHOT;
        }
        return array_intersect_key($snapshot, self::EMPTY_SNAPSHOT);
    }

    public static function snapshot(?ModelHubBillingClient $client = null): array
    {
        $snapshot = self::cached();
        return $snapshot['synced_at'] === null ? self::sync($client) : $snapshot;
    }

    public static function videoPickerSnapshot(ModelHubBillingClient $client): array
    {
        $catalog = self::cached();
        $age = time() - (int)$catalog['synced_at'];
        if ($age <= 300) {
            return $catalog;
        }
        try {
            return self::sync($client);
        } catch (RuntimeException $error) {
            // 只供选择器显示规格，不改写同步时间。实际报价和扣费仍走原校验。
            if ($age > 1800 || !$catalog['models'] || !$catalog['skus']) {
                throw $error;
            }
            return $catalog;
        }
    }

    public static function sync(?ModelHubBillingClient $client = null): array
    {
        $catalog = ($client ?? ModelHubBillingClient::configured())->catalog();
        if (!is_array($catalog['models'] ?? null) || !array_is_list($catalog['models'])
            || !is_array($catalog['skus'] ?? null) || !array_is_list($catalog['skus'])) {
            throw new RuntimeException('Model Hub 计费目录格式无效');
        }
        $snapshot = ['synced_at' => time(), 'models' => $catalog['models'], 'skus' => $catalog['skus']];
        // 模型与 SKU 共用一份目录，远端失败时保留上次同步结果。
        if (!self::catalogCache()->set(self::CACHE_KEY, $snapshot, 0)) {
            throw new RuntimeException('Model Hub 目录缓存写入失败');
        }
        return $snapshot;
    }

    private static function catalogCache(): Driver
    {
        $cache = Cache::store();
        if (!$cache instanceof File) {
            return $cache;
        }
        $options = Cache::getStoreConfig(Cache::getDefaultDriver());
        if (!empty($options['path'])) {
            return $cache;
        }
        // 多应用模式默认按应用分开文件缓存，平台同步和生成报价需要同一份目录。
        $app = app();
        $path = $app->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'model_hub_catalog';
        return new File($app, ['path' => $path] + $options);
    }

    public static function hasMediaQuote(
        array $snapshot,
        string $capability,
        string $provider,
        string $model,
        string $size,
        int $referenceImageCount = 0,
    ): bool {
        try {
            self::resolvePrice($snapshot, $capability, $provider, $model, $size, $referenceImageCount);
            return true;
        } catch (InvalidArgumentException | RuntimeException) {
            return false;
        }
    }

    public static function videoReferenceSku(
        array $snapshot,
        string $provider,
        string $model,
        string $size,
        int $imageCount,
        int $videoCount,
        int $audioCount,
        ?float $referenceVideoSeconds = null
    ): array {
        $variant = self::videoVariant($provider, $model, $size);
        if ($variant === null || !ModelHubBillingClient::isRoute($provider, $model)) {
            throw new InvalidArgumentException('Model Hub 视频规格无效');
        }

        foreach ($snapshot['models'] as $entry) {
            if (($entry['id'] ?? null) !== $model) {
                continue;
            }
            foreach ((array)($entry['providers'] ?? []) as $offer) {
                if (($offer['id'] ?? null) !== $provider || !in_array('video', (array)($offer['capabilities'] ?? []), true)) {
                    continue;
                }
                $metadata = $offer['model_metadata']['video'] ?? [];
                $limits = $metadata['limits'] ?? [];
                $features = $metadata['features'] ?? [];
                if (!in_array($size, (array)($limits['sizes'] ?? []), true)) {
                    throw new InvalidArgumentException('所选 Model Hub 模型不支持此视频尺寸');
                }
                foreach (['image' => [$imageCount, '图片'], 'video' => [$videoCount, '视频'], 'audio' => [$audioCount, '音频']] as $type => [$count, $label]) {
                    $maximum = $limits['max_reference_' . $type . 's'] ?? 0;
                    if ($count > 0 && (($features['reference_' . $type] ?? false) !== true || !is_int($maximum) || $maximum < $count)) {
                        throw new InvalidArgumentException('所选 Model Hub 模型不支持当前参考' . $label . '数量');
                    }
                }
                if ($videoCount > 0 && (int)($limits['max_reference_video_seconds'] ?? 0) < 1) {
                    throw new InvalidArgumentException('所选 Model Hub 模型未配置参考视频时长');
                }
                if ($referenceVideoSeconds !== null && ($videoCount === 0 ||
                    $referenceVideoSeconds > (int)$limits['max_reference_video_seconds'])) {
                    throw new InvalidArgumentException('参考视频总时长超出所选模型限制');
                }
                if ($audioCount > 0 && $imageCount + $videoCount === 0 && ($features['reference_audio_only'] ?? false) !== true) {
                    throw new InvalidArgumentException('所选 Model Hub 模型的参考音频须搭配参考图或参考视频');
                }
                $sku = self::pickSku($snapshot, $model, 'video', $videoCount > 0 ? $variant . '-with-video' : $variant,
                    allowDefault: $videoCount === 0);
                self::rates($sku, 'video', includeVideoInput: $videoCount > 0);
                if ($videoCount > 0) {
                    $sku['max_reference_video_seconds'] = (int)$limits['max_reference_video_seconds'];
                }
                return $sku;
            }
        }
        throw new InvalidArgumentException('所选 Model Hub 视频模型暂不可用');
    }

    /** 仅适用于按实际输入与输出总秒数计价的 SKU，自动时长和 Token 定价仍只展示预占。 */
    public static function estimateReferenceVideo(array $sku, float $inputSeconds, int $outputSeconds): ?int
    {
        $price = self::rates($sku, 'video', includeVideoInput: true)['upstream_video_seconds'] ?? null;
        if ($price === null || $outputSeconds <= 0) {
            return null;
        }
        // 与网关的毫秒计量对齐，先拆出整秒，避免单价与总毫秒数直接相乘溢出。
        $ms = (int)round($inputSeconds * 1000);
        $remaining = $ms % 1000;
        $amount = self::multiplyPrice($price, $outputSeconds + intdiv($ms, 1000))
            + intdiv($price, 1000) * $remaining
            + intdiv(($price % 1000) * $remaining + 500, 1000);
        if ($amount > self::MAX_BILLING_AMOUNT_NANO) {
            throw new RuntimeException('Model Hub 预估金额超出可计费范围');
        }
        return $amount;
    }

    public static function quote(string $provider, array $spec, ?ModelHubBillingClient $client = null): array
    {
        $capability = $spec['capability'] ?? null;
        $model = $spec['model'] ?? null;
        $size = $spec['size'] ?? '';
        $referenceImageCount = $spec['reference_image_count'] ?? 0;
        if (!in_array($capability, ['image', 'video'], true)
            || !is_string($model) || !is_string($size) || !is_int($referenceImageCount) || $referenceImageCount < 0
            || ($capability !== 'video' && $referenceImageCount !== 0)) {
            throw new InvalidArgumentException('Model Hub 报价规格无效');
        }
        [$sku, $variant, $limits, $rates] = self::resolvePrice(
            self::snapshot($client), $capability, $provider, $model, $size, $referenceImageCount
        );

        if ($capability === 'image') {
            $quantity = self::parseQuantity($spec['n'] ?? 1);
            $maximum = $limits['max_images'] ?? 0;
            if ($quantity === null || isset($spec['seconds']) || ($maximum > 0 && $quantity > $maximum)) {
                throw new InvalidArgumentException('Model Hub 生图报价规格无效');
            }
            // 大图档位按较高单价预留，最终账单按供应商返回的实际图片尺寸结算。
            $amount = self::multiplyPrice(max($rates), $quantity);
        } else {
            $seconds = self::parseQuantity($spec['seconds'] ?? null);
            $minimum = $limits['min_seconds'] ?? 0;
            $maximum = $limits['max_seconds'] ?? 0;
            if ($seconds === null || $seconds > 4294967295 || $seconds < $minimum
                || ($maximum > 0 && $seconds > $maximum) || isset($spec['n'])) {
                throw new InvalidArgumentException('Model Hub 视频报价规格无效');
            }
            $amount = isset($rates['video_seconds'])
                ? self::multiplyPrice($rates['video_seconds'], $seconds)
                : self::estimateVideoTokenPrice($rates['video_output_tokens'], $seconds, $variant);
        }

        return [
            'estimated_amount_nano' => $amount,
            'sku_id' => $sku['id'],
            'price_version' => $sku['version'],
            'provider' => $provider,
        ];
    }

    private static function resolvePrice(array $snapshot, string $capability, string $provider, string $model, string $size,
        int $referenceImageCount = 0): array
    {
        if (!in_array($capability, ['image', 'video'], true) || !ModelHubBillingClient::isRoute($provider, $model)) {
            throw new InvalidArgumentException('Model Hub 报价规格无效');
        }
        $limits = self::routeLimits($snapshot, $model, $provider, $capability, $referenceImageCount);
        if ($capability === 'image') {
            $variant = strtolower(trim($size));
            if ($variant !== '' && !ModelHubImageClient::isSize($variant)) {
                throw new InvalidArgumentException('Model Hub 生图报价规格无效');
            }
        } else {
            $variant = self::videoVariant($provider, $model, $size);
            $sizes = $limits['sizes'] ?? [];
            if ($variant === null || !is_array($sizes) || ($sizes !== [] && !in_array($size, $sizes, true))) {
                throw new InvalidArgumentException('Model Hub 视频报价规格无效');
            }
        }
        $sku = self::pickSku($snapshot, $model, $capability, $variant);
        return [$sku, $variant, $limits, self::rates($sku, $capability)];
    }

    public static function supportsVideoProvider(string $provider): bool
    {
        return isset(self::VIDEO_VARIANTS[$provider]);
    }

    private static function videoVariant(string $provider, string $model, string $size): ?string
    {
        if ($provider === 'bailian' && $model === 'happywan') {
            return self::HAPPYWAN_VARIANTS[$size] ?? null;
        }
        return self::VIDEO_VARIANTS[$provider][$size] ?? null;
    }

    private static function routeLimits(array $snapshot, string $model, string $provider, string $capability, int $referenceImageCount): array
    {
        foreach ($snapshot['models'] as $entry) {
            if (($entry['id'] ?? null) !== $model) {
                continue;
            }
            foreach ((array)($entry['providers'] ?? []) as $offer) {
                if (($offer['id'] ?? null) === $provider && in_array($capability, (array)($offer['capabilities'] ?? []), true)) {
                    $metadata = $offer['model_metadata'][$capability] ?? [];
                    $limits = (array)($metadata['limits'] ?? []);
                    if ($referenceImageCount > 0) {
                        $maximum = $limits['max_reference_images'] ?? null;
                        if (($metadata['features']['reference_image'] ?? false) !== true || !is_int($maximum) || $maximum < 1) {
                            throw new InvalidArgumentException('当前目录未确认所选模型支持参考图，请同步 Model Hub 目录或更换模型');
                        }
                        if ($referenceImageCount > $maximum) {
                            throw new InvalidArgumentException('所选视频模型最多支持 ' . $maximum . ' 张参考图');
                        }
                        return $limits;
                    }
                    if (($metadata['features']['text'] ?? true) !== false) {
                        return $limits;
                    }
                }
            }
        }
        throw new InvalidArgumentException('所选 Model Hub 供应商、模型或能力暂不可用');
    }

    private static function pickSku(array $snapshot, string $model, string $capability, string $variant, bool $allowDefault = true): array
    {
        $exact = null;
        $default = null;
        foreach ($snapshot['skus'] as $sku) {
            if (($sku['model'] ?? null) !== $model || ($sku['capability'] ?? null) !== $capability) {
                continue;
            }
            $size = $sku['variant'] ?? null;
            if ($size === $variant) {
                $exact = $sku;
                break;
            }
            if ($size === '') {
                $default = $sku;
            }
        }
        // 公开目录可能未返回停用规则。提交时由在线报价核对该规格和版本。
        $selected = $exact ?? ($allowDefault ? $default : null);
        if (($selected['enabled'] ?? null) !== true || !is_string($selected['id'] ?? null) || $selected['id'] === ''
            || !is_int($selected['version'] ?? null) || $selected['version'] < 1) {
            throw new RuntimeException('所选 Model Hub 模型或规格暂无可用报价');
        }
        return $selected;
    }

    private static function rates(array $sku, string $capability, bool $includeVideoInput = false): array
    {
        $allowed = $capability === 'image' ? ['images', 'images_large'] : ['video_seconds', 'video_output_tokens'];
        if ($capability === 'video' && $includeVideoInput) {
            $allowed[] = 'upstream_video_seconds';
        }
        $prices = [];
        foreach ((array)($sku['rates'] ?? []) as $rate) {
            $metric = $rate['metric'] ?? null;
            $price = self::parseNano($rate['price_nano'] ?? null);
            if (!in_array($metric, $allowed, true) || $price === null || isset($prices[$metric])) {
                throw new RuntimeException('Model Hub SKU 单价格式无效');
            }
            $prices[$metric] = $price;
        }
        if ($capability === 'image' ? !isset($prices['images']) || (isset($prices['images_large']) && ($sku['image_large_above_pixels'] ?? 0) <= 0)
            : count($prices) !== 1) {
            throw new RuntimeException('Model Hub SKU 单价格式无效');
        }
        return $prices;
    }

    private static function estimateVideoTokenPrice(int $price, int $seconds, string $variant): int
    {
        // 与 Model Hub 保持同一预算：像素上限、30 fps、每 1024 像素一个 Token 向上取整。
        $pixels = match ($variant) {
            '480p' => 450_000,
            '720p' => 1_050_000,
            '1080p' => 2_400_000,
        };
        $tokens = intdiv($seconds * $pixels * 30 + 1023, 1024);
        $unit = self::TOKENS_PER_PRICE_UNIT;
        $remaining = $tokens % $unit;
        // 先拆分整百万和余量，避免乘法转成浮点数。只在最后一步四舍五入到纳元。
        $amount = self::multiplyPrice($price, intdiv($tokens, $unit))
            + self::multiplyPrice(intdiv($price, $unit), $remaining)
            + intdiv(($price % $unit) * $remaining + intdiv($unit, 2), $unit);
        if ($amount > self::MAX_BILLING_AMOUNT_NANO) {
            throw new RuntimeException('Model Hub 预估金额超出可计费范围');
        }
        return $price > 0 ? max(1, $amount) : 0;
    }

    private static function multiplyPrice(int $price, int $quantity): int
    {
        if ($price > 0 && $quantity > intdiv(self::MAX_BILLING_AMOUNT_NANO, $price)) {
            throw new RuntimeException('Model Hub 预估金额超出可计费范围');
        }
        return $price * $quantity;
    }

    private static function parseQuantity(mixed $value): ?int
    {
        $quantity = is_int($value) ? $value : self::parseNano($value);
        return $quantity !== null && $quantity > 0 ? $quantity : null;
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
