<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaJob;
use app\common\model\minidrama\MiniDramaProduct;
use app\common\service\model_hub\ModelHubBillingClient;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\model_hub\ModelHubMediaWebhook;
use app\common\service\model_hub\ModelHubRuntimeService;
use InvalidArgumentException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaProductImages
{
    public const ACTION = 'product_image';

    public static function quote(string $provider, string $model, string $size): array
    {
        self::requireSquare($size);
        $quote = MiniDramaRoleImages::findQuote(ModelHubImageClient::configured(), $provider, $model, $size, true, localEstimate: true);
        return ['reserved_points' => number_format(ModelHubBillingClient::points($quote['estimated_amount_nano'], true), 2, '.', '')];
    }

    public static function submit(
        int $user,
        int $productId,
        int $referenceAssetId,
        string $requestId,
        string $provider,
        string $model,
        string $size
    ): array {
        if (!preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            throw new InvalidArgumentException('请求号格式无效');
        }
        self::requireSquare($size);
        $product = MiniDramaLibrary::product($user, $productId);
        $key = 'minidrama-product-image:' . $requestId;
        $callKey = hash('sha256', (int)request()->tenantId . ':' . $user . ':' . $key);
        $prior = self::replay($user, $callKey, $productId, $referenceAssetId, $provider, $model, $size);
        if ($prior !== null) {
            return MiniDramaRoleImages::imageStatus($prior);
        }

        $referenceUrl = MiniDramaRoleImages::uploadedReferenceUrl('product', $user, $productId, $referenceAssetId);
        $prompt = self::prompt($product);
        [$webhookId] = ModelHubMediaWebhook::config();
        $client = ModelHubImageClient::configured();
        $quote = MiniDramaRoleImages::findQuote($client, $provider, $model, $size, true);
        [$job, $call] = Db::transaction(static function () use (
            $user, $productId, $referenceAssetId, $key, $callKey, $prompt, $provider, $model, $size, $quote, $webhookId
        ): array {
            // 锁住同一个商品，预占与本地任务同时提交，避免重复生成及回调找不到任务。
            $product = MiniDramaLibrary::product($user, $productId, true);
            $prior = self::replay($user, $callKey, $productId, $referenceAssetId, $provider, $model, $size);
            if ($prior !== null) {
                return [$prior, null];
            }
            if (MiniDramaRoleImages::hasBlockingImageJob(self::jobs($user, $productId), $webhookId !== '')) {
                throw new InvalidArgumentException('请先等待此商品的生成任务结束或结算完成');
            }
            $parameters = [
                'product_id' => $productId, 'reference_asset_id' => $referenceAssetId,
                'prompt' => $prompt, 'provider' => $provider, 'size' => $size,
            ];
            [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, $key, [
                'capability' => 'image', 'model' => $model, 'estimated_units' => 1, 'parameters' => $parameters,
            ], [
                'minidrama_product_image' => true, 'image_status' => 'queued', 'reference_asset_id' => $referenceAssetId,
            ], static fn() => $quote);
            if (!$fresh) {
                return [self::jobs($user, $productId)->where('model_hub_call_id', (int)$call['id'])->findOrFail(), null];
            }
            // 固化素材 ID 和封面选择，签名链接仅在提交时传给网关。
            $job = MiniDramaJob::create([
                'user_id' => $user, 'action' => self::ACTION, 'product_id' => $productId,
                'request_key' => $call['call_key'], 'model_hub_call_id' => (int)$call['id'],
                'provider' => $provider, 'model' => $model, 'size' => $size,
                'input_json' => $parameters + ['cover_asset_id' => $product['cover_asset_id'] === null ? null : (int)$product['cover_asset_id']],
            ]);
            return [$job, $call];
        });
        return $call === null
            ? MiniDramaRoleImages::imageStatus($job)
            : MiniDramaRoleImages::dispatchImageJob($job, $call, $client, $prompt, $webhookId, $referenceUrl);
    }

    public static function status(int $user, int $productId, ?int $jobId = null): ?array
    {
        MiniDramaLibrary::product($user, $productId);
        $jobs = self::jobs($user, $productId);
        $job = $jobId === null ? $jobs->order('id', 'desc')->findOrEmpty() : $jobs->where('id', $jobId)->findOrEmpty();
        if ($job->isEmpty()) {
            if ($jobId !== null) {
                throw new InvalidArgumentException('商品生成任务不存在');
            }
            return null;
        }
        return MiniDramaRoleImages::imageStatus($job);
    }

    public static function latestSummary(int $user, int $productId): ?array
    {
        $job = self::jobs($user, $productId)->order('id', 'desc')->findOrEmpty();
        return $job->isEmpty() ? null : MiniDramaRoleImages::storedImageStatus($job, MiniDramaRoleImages::call($job));
    }

    public static function jobs(int $user, int $productId): Query
    {
        return MiniDramaJob::where(['user_id' => $user, 'action' => self::ACTION, 'product_id' => $productId]);
    }

    private static function replay(
        int $user,
        string $callKey,
        int $productId,
        int $referenceAssetId,
        string $provider,
        string $model,
        string $size
    ): ?MiniDramaJob {
        $job = MiniDramaJob::where(['user_id' => $user, 'action' => self::ACTION, 'request_key' => $callKey])->findOrEmpty();
        if ($job->isEmpty()) {
            return null;
        }
        if ((int)$job['product_id'] !== $productId
            || (int)($job['input_json']['reference_asset_id'] ?? 0) !== $referenceAssetId
            || $job['provider'] !== $provider || $job['model'] !== $model || $job['size'] !== $size) {
            throw new InvalidArgumentException('该请求号已用于其他商品生成参数');
        }
        return $job;
    }

    private static function requireSquare(string $size): void
    {
        if (!ModelHubImageClient::isSize($size)) {
            throw new InvalidArgumentException('请选择商品四视图的分辨率');
        }
        if (strcasecmp($size, 'auto') === 0
            || (preg_match('/\A([0-9]+)[x:]([0-9]+)\z/i', $size, $dimensions) === 1 && $dimensions[1] !== $dimensions[2])) {
            throw new InvalidArgumentException('商品四视图需要正方形分辨率');
        }
    }

    private static function prompt(MiniDramaProduct $product): string
    {
        $context = implode('；', array_filter([
            (string)$product['name'], (string)$product['brand'], (string)$product['specification'], (string)$product['description'],
        ], static fn(string $value): bool => $value !== ''));
        return MiniDramaProductImagePrompt::FOUR_VIEW
            . "\n\n商品名称及说明（仅供辅助识别，不得绘制到图片中，外观以参考图为准）：{$context}。"
            . "\n使用模型可用的最高画质。"
            . "\n最终画面不出现任何文字，包括中文、英文字母、数字、视角名称、标签、编号、标题、说明、水印、签名及商品或包装上的文字。不绘制伪文字或乱码。无文字要求优先于商品说明和参考图中的文字信息。";
    }
}
