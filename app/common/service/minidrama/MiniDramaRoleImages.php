<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\ai\ModelHubCall;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaJob;
use app\common\service\model_hub\ModelHubBillingClient;
use app\common\service\model_hub\ModelHubCatalogService;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\model_hub\ModelHubMediaSettlement;
use app\common\service\model_hub\ModelHubMediaWebhook;
use app\common\service\model_hub\ModelHubRuntimeService;
use app\common\service\open_platform\OpenPolicy;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use think\db\Query;
use think\facade\Db;
use WpOrg\Requests\Exception as RequestException;

final class MiniDramaRoleImages
{
    private const REFERENCE_URL_TTL_SECONDS = 3600;

    public static function quote(int $user, int $roleId, string $provider, string $model, string $size, bool $threeView = false, ?int $referenceAssetId = null): array
    {
        $role = MiniDramaLibrary::role($user, $roleId);
        $referenceUrl = self::referenceUrl($user, $roleId, $threeView, $referenceAssetId);
        self::prompt((string)$role['description'], $threeView, $referenceUrl !== null);
        $quote = self::findQuote(ModelHubImageClient::configured(), $provider, $model, $size, $referenceUrl !== null, localEstimate: true);
        return [
            'reserved_points' => self::points(ModelHubBillingClient::points($quote['estimated_amount_nano'], true)),
            'three_view' => $threeView,
        ] + ($referenceAssetId === null ? [] : ['reference_asset_id' => $referenceAssetId]);
    }

    public static function submit(int $user, int $roleId, string $requestId, string $provider, string $model, string $size, bool $threeView = false, ?int $referenceAssetId = null): array
    {
        if (!preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            throw new InvalidArgumentException('请求号格式无效');
        }
        $role = MiniDramaLibrary::role($user, $roleId);
        $key = 'minidrama-role-image:' . $requestId;
        $callKey = hash('sha256', (int)request()->tenantId . ':' . $user . ':' . $key);
        $job = MiniDramaJob::where(['user_id' => $user, 'request_key' => $callKey])->findOrEmpty();
        if (!$job->isEmpty()) {
            $call = self::replayCall($job, $roleId, $provider, $model, $size, $threeView, $referenceAssetId);
            return self::refresh($job, $call);
        }

        $expectedImageId = $role['cover_asset_id'] === null ? null : (int)$role['cover_asset_id'];
        $referenceUrl = self::referenceUrl($user, $roleId, $threeView, $referenceAssetId);
        $prompt = self::prompt((string)$role['description'], $threeView, $referenceUrl !== null);
        [$webhookId] = ModelHubMediaWebhook::config();
        $client = ModelHubImageClient::configured();
        $quote = self::findQuote($client, $provider, $model, $size, $referenceUrl !== null);
        // 先完成同一笔事务里的本地任务和预占，回调到达时一定能找到业务任务。
        [$job, $call, $fresh] = Db::transaction(static function () use (
            $user, $key, $callKey, $roleId, $prompt, $provider, $model, $size, $threeView, $referenceAssetId, $quote,
            $webhookId, $expectedImageId
        ): array {
            $role = MiniDramaLibrary::role($user, $roleId, true);
            $prior = MiniDramaJob::where(['user_id' => $user, 'role_id' => $roleId, 'request_key' => $callKey])->findOrEmpty();
            if (!$prior->isEmpty()) {
                $call = self::replayCall($prior, $roleId, $provider, $model, $size, $threeView, $referenceAssetId);
                return [$prior, $call, false];
            }
            $lockedImageId = $role['cover_asset_id'] === null ? null : (int)$role['cover_asset_id'];
            if ($lockedImageId !== $expectedImageId) {
                throw new InvalidArgumentException('人物图片已有更新，请刷新后重新生成');
            }
            if (self::hasBlockingJob($user, $roleId, $webhookId !== '')) {
                throw new InvalidArgumentException('请先等待此人物的生成任务结束或结算完成');
            }
            // 只保存素材 ID。临时签名地址仅在提交网关时使用。
            $reference = $referenceAssetId === null ? [] : ['reference_asset_id' => $referenceAssetId];
            [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, $key, [
                'capability' => 'image', 'model' => $model, 'estimated_units' => 1,
                'parameters' => [
                    'role_id' => $roleId, 'prompt' => $prompt, 'provider' => $provider, 'size' => $size, 'three_view' => $threeView,
                ] + $reference,
            ], [
                'minidrama_role_image' => true, 'image_status' => 'queued', 'three_view' => $threeView,
                'role_image_before' => $expectedImageId,
            ] + $reference, static fn() => $quote);
            $job = $fresh ? MiniDramaJob::create([
                'user_id' => $user, 'role_id' => $roleId, 'request_key' => $call['call_key'],
                'model_hub_call_id' => (int)$call['id'], 'provider' => $provider, 'model' => $model, 'size' => $size,
            ]) : MiniDramaJob::where(['user_id' => $user, 'model_hub_call_id' => (int)$call['id']])->findOrFail();
            return [$job, $call, $fresh];
        });
        if (!$fresh) {
            return self::refresh($job, $call);
        }

        return self::dispatchImageJob($job, $call, $client, $prompt, $webhookId, $referenceUrl);
    }

    /** 本地任务和预占提交后，向网关提交一张图。 */
    public static function dispatchImageJob(
        MiniDramaJob $job,
        ModelHubCall $call,
        ModelHubImageClient $client,
        string $prompt,
        string $webhookId,
        ?string $referenceUrl
    ): array {
        try {
            $receipt = $client->submit((string)$call['call_key'], (string)$job['provider'], (string)$job['model'],
                $prompt, (string)$job['size'], $webhookId, $referenceUrl);
        } catch (RequestException) {
            $receipt = ['image_status' => 'submission_unknown'];
        }
        return self::finish($job, self::applyReceipt($call, $receipt, $client));
    }

    /** 失败结果已确认且仍有回调可结算旧账单时，下一次确认可以单独提交。 */
    private static function hasBlockingJob(int $user, int $roleId, bool $hasWebhook): bool
    {
        return self::hasBlockingImageJob(MiniDramaJob::where(['user_id' => $user, 'role_id' => $roleId]), $hasWebhook);
    }

    /** 接收当前用户在同一人物或商品下的生图任务查询。 */
    public static function hasBlockingImageJob(Query $jobs, bool $hasWebhook): bool
    {
        foreach ($jobs->whereIn('status', ['queued', 'in_progress', 'needs_review'])->select() as $pending) {
            if (!$hasWebhook || $pending['status'] !== 'needs_review'
                || (self::call($pending)['result']['image_status'] ?? '') !== 'failed') {
                return true;
            }
        }
        return false;
    }

    private static function retryAllowed(MiniDramaJob $job): bool
    {
        try {
            [$webhookId] = ModelHubMediaWebhook::config();
        } catch (InvalidArgumentException) {
            return false;
        }
        if ($job['action'] === MiniDramaProductImages::ACTION) {
            return !self::hasBlockingImageJob(
                MiniDramaProductImages::jobs((int)$job['user_id'], (int)$job['product_id']),
                $webhookId !== ''
            );
        }
        return !self::hasBlockingJob((int)$job['user_id'], (int)$job['role_id'], $webhookId !== '');
    }

    public static function status(int $user, int $roleId, ?int $jobId): ?array
    {
        MiniDramaLibrary::role($user, $roleId);
        $query = MiniDramaJob::where(['user_id' => $user, 'role_id' => $roleId]);
        $job = $jobId === null ? $query->order('id', 'desc')->findOrEmpty() : $query->where('id', $jobId)->findOrEmpty();
        if ($job->isEmpty()) {
            if ($jobId !== null) {
                throw new InvalidArgumentException('人物任务不存在');
            }
            return null;
        }
        return self::imageStatus($job);
    }

    /** 从原幂等键或网关任务查询，不会重新提交。 */
    public static function imageStatus(MiniDramaJob $job): array
    {
        $call = self::call($job);
        $dto = self::refresh($job, $call);
        $stored = (array)$call['result'];
        $taskId = $stored['gateway_image_task_id'] ?? '';
        if ($dto['generation_status'] !== 'failed' || isset($dto['error_message'])
            || !ModelHubImageClient::isTaskId($taskId)) {
            return $dto;
        }
        // 旧调用单可能只记录了错误码。查询时从原任务补齐经客户端脱敏的错误说明。
        try {
            $receipt = ModelHubImageClient::configured()->status($taskId);
            if (($receipt['image_status'] ?? '') === 'failed'
                && ($receipt['model_hub_request_id'] ?? '') === ($stored['model_hub_request_id'] ?? null)
                && !empty($receipt['error_message'])) {
                $dto['error_message'] = $receipt['error_message'];
            }
        } catch (InvalidArgumentException | RequestException) {
            // 查询错误详情失败时仍返回已确认的生成与结算状态。
        }
        return $dto;
    }

    /** 已验签后仍向网关核实终态，再结算并登记生成图片。 */
    public static function notify(int $callId, int $user, array $event): int
    {
        $job = MiniDramaJob::where(['user_id' => $user, 'model_hub_call_id' => $callId])->findOrEmpty();
        if ($job->isEmpty()) {
            return 404;
        }
        $call = self::call($job);
        $result = (array)$call['result'];
        $eventTaskId = $event['image_task_id'];
        if (isset($result['gateway_image_task_id']) && $result['gateway_image_task_id'] !== $eventTaskId) {
            return 409;
        }
        if (self::callFinal($call)) {
            if (($result['gateway_image_task_id'] ?? '') !== $eventTaskId || ($result['image_status'] ?? '') !== $event['status']) {
                return 409;
            }
            self::finish($job, $call);
            return 204;
        }
        $client = ModelHubImageClient::configured();
        try {
            $receipt = $client->status($eventTaskId);
        } catch (RequestException) {
            return 503;
        }
        if (($receipt['image_status'] ?? '') !== $event['status']) {
            return 503;
        }
        $call = self::applyReceipt($call, $receipt, $client);
        self::finish($job, $call);
        return self::callFinal($call) ? 204 : 503;
    }

    private static function refresh(MiniDramaJob $job, ?ModelHubCall $call = null): array
    {
        $call ??= self::call($job);
        if (self::callFinal($call)) {
            $dto = self::finish($job, $call);
            if (isset($dto['asset'])) {
                $dto['asset']['url'] = self::imageUrl(self::generatedAsset($job)->findOrFail());
            }
            return $dto;
        }
        $client = ModelHubImageClient::configured();
        if (ModelHubMediaSettlement::pending($call)) {
            return self::finish($job, ModelHubMediaSettlement::reconcile($call, $client));
        }

        $taskId = $call['result']['gateway_image_task_id'] ?? '';
        try {
            // 受理回执丢失时用原幂等键找回已存在的任务。GET 不会重复派单。
            $receipt = $taskId === '' ? $client->lookupByKey((string)$call['call_key']) : $client->status($taskId);
        } catch (RequestException) {
            $receipt = null;
        }
        if ($receipt === null && $taskId === '' && time() - (int)$job->getData('create_time') >= 60) {
            $receipt = ['image_status' => 'submission_unknown'];
        }
        return self::finish($job, $receipt === null ? $call : self::applyReceipt($call, $receipt, $client));
    }

    private static function applyReceipt(ModelHubCall $call, array $receipt, ModelHubImageClient $client): ModelHubCall
    {
        $current = Db::transaction(static function () use ($call, $receipt): ModelHubCall {
            $row = ModelHubCall::where(['id' => (int)$call['id'], 'user_id' => (int)$call['user_id']])->lock(true)->findOrFail();
            if (self::callFinal($row) || ModelHubMediaSettlement::pending($row)) {
                return $row;
            }
            $result = (array)$row['result'];
            $id = $result['gateway_image_task_id'] ?? null;
            if ($id !== null && !isset($receipt['gateway_image_task_id'])) {
                return $row;
            }
            if ($id !== null && ($receipt['gateway_image_task_id'] !== $id
                || $receipt['model_hub_request_id'] !== $result['model_hub_request_id'])) {
                throw new InvalidArgumentException('网关图片任务或账单编号不一致');
            }
            $state = $receipt['image_status'];
            if (($result['image_status'] ?? '') === 'in_progress' && $state === 'queued') {
                return $row;
            }
            $reason = match ($state) {
                'completed', 'failed' => 'billing_pending',
                'submission_unknown' => 'upstream_unknown',
                default => '',
            };
            $row->save(['result' => array_replace($result, $receipt), 'reason' => $reason,
                'status' => $reason === '' ? 'running' : 'needs_review']);
            return $row;
        });
        return ModelHubMediaSettlement::reconcile($current, $client);
    }

    private static function finish(MiniDramaJob $job, ModelHubCall $call): array
    {
        // 读当前调用单，避免异步查询较早的响应把已完成的任务改回排队状态。
        [$current, $bill, $asset, $imageUrl, $currentImage] = Db::transaction(static function () use ($job, $call): array {
            $bill = ModelHubCall::where(['id' => (int)$call['id'], 'user_id' => (int)$job['user_id']])->lock(true)->findOrFail();
            $current = MiniDramaJob::where(['id' => (int)$job['id'], 'user_id' => (int)$job['user_id']])->lock(true)->findOrFail();
            $result = (array)$bill['result'];
            $image = $result['images'][0] ?? null;
            $state = (string)($result['image_status'] ?? 'queued');
            if (!self::callFinal($bill) && $bill['status'] === 'needs_review') {
                $state = 'needs_review';
            }
            $data = ['status' => $state, 'reason' => (string)$bill['reason'], 'gateway_task_id' => $result['gateway_image_task_id'] ?? null];
            $asset = null;
            $currentImage = false;
            if ($state === 'completed' && self::callFinal($bill) && is_array($image)) {
                [$kind, $targetId] = self::imageTarget($current);
                $asset = self::generatedAsset($current)->findOrEmpty();
                if ($asset->isEmpty()) {
                    // 同一任务只登记一张生成图。
                    $resource = $image['id'] ?? '';
                    $asset = MiniDramaAsset::create(['user_id' => (int)$current['user_id'], 'target_kind' => $kind,
                        'target_id' => $targetId, 'job_id' => (int)$current['id'],
                        'gateway_resource_id' => preg_match('/\Aimg_[a-zA-Z0-9_-]{1,76}\z/', $resource) ? $resource : null]);
                    if ($kind === 'product') {
                        MiniDramaLibrary::setGeneratedProductCover($asset, $current['input_json']['cover_asset_id'] ?? null);
                    } else {
                        $expectedImageId = array_key_exists('role_image_before', $result)
                            ? MiniDramaLibrary::id($result['role_image_before'])
                            : MiniDramaLibrary::id($result['reference_asset_id'] ?? null);
                        MiniDramaLibrary::replaceRoleImage($asset, $expectedImageId);
                    }
                } elseif ($kind === 'role' && !array_key_exists('role_image_before', $result) && isset($result['reference_asset_id'])) {
                    // 老版本已入库的图片，仅在原参考图仍是当前图且这是最新产物时补设封面。
                    $latestId = MiniDramaLibrary::assets('role', (int)$current['user_id'], $targetId)
                        ->order('id', 'desc')->value('id');
                    if ((int)$latestId === (int)$asset['id']) {
                        MiniDramaLibrary::replaceRoleImage($asset, (int)$result['reference_asset_id']);
                    }
                }
                $currentImage = $kind === 'product'
                    ? MiniDramaLibrary::isProductCover($asset) : MiniDramaLibrary::isCurrentRoleImage($asset);
            }
            $current->save($data);
            return [$current, $bill, $asset, (string)($image['url'] ?? ''), $currentImage];
        });

        $result = self::storedImageStatus($current, $bill) + ['current_image' => $currentImage];
        if ($asset !== null) {
            $freshUrl = self::previewIsFresh($imageUrl, (int)$bill->getData('update_time')) ? $imageUrl : null;
            $result['asset'] = MiniDramaLibrary::assetDto($asset, $freshUrl);
            if (($result['three_view'] ?? false) === true) {
                $result['asset']['three_view'] = true;
            }
            if ($current['action'] === MiniDramaProductImages::ACTION) {
                $result['asset']['four_view'] = true;
            }
        }
        return $result;
    }

    /** 资料列表可以展示本地记录，避免为每条记录请求网关。 */
    public static function storedImageStatus(MiniDramaJob $current, ModelHubCall $bill): array
    {
        $receipt = (array)$bill['result'];
        [$kind, $targetId] = self::imageTarget($current);
        $generationStatus = $receipt['image_status'] ?? 'queued';
        $result = [
            'job_id' => (int)$current['id'], $kind . '_id' => $targetId, 'status' => $current['status'],
            'generation_status' => in_array($generationStatus, ['queued', 'in_progress', 'completed', 'failed'], true)
                ? $generationStatus : 'unknown',
            'retry_allowed' => $generationStatus === 'failed' && self::retryAllowed($current),
            'billing_status' => match ($bill['status']) {
                'settled' => ($receipt['billing_charge']['status'] ?? '') === 'released' ? 'released' : 'settled',
                'refunded' => 'released',
                'needs_review' => 'needs_review',
                default => 'reserved',
            },
            'provider' => $current['provider'], 'model' => $current['model'], 'size' => $current['size'],
            'reserved_points' => self::points((float)$bill['reserved_points']),
            'charged_points' => self::points((float)$bill['charged_points']), 'reason' => $current['reason'],
        ] + ($kind === 'product' ? ['four_view' => true] : ['three_view' => ($receipt['three_view'] ?? false) === true]);
        if ($generationStatus === 'failed' && !empty($receipt['error_message'])) {
            $result['error_message'] = $receipt['error_message'];
        }
        if (isset($bill['result']['reference_asset_id'])) {
            $result['reference_asset_id'] = (int)$bill['result']['reference_asset_id'];
        }
        return $result;
    }

    public static function hasArchivedImageSource(MiniDramaAsset $asset): bool
    {
        return self::assetImageJob($asset)?->getData('status') === 'completed';
    }

    public static function imageUrl(MiniDramaAsset $asset, ?int $minimumValiditySeconds = null): string
    {
        $job = self::assetImageJob($asset);
        if ($job === null) {
            return '';
        }
        $call = self::call($job);
        $result = (array)$call['result'];
        $cachedUrl = (string)($result['images'][0]['url'] ?? '');
        if (self::previewIsFresh($cachedUrl, (int)$call->getData('update_time'), $minimumValiditySeconds ?? 30)) {
            return $cachedUrl;
        }
        try {
            $receipt = ModelHubImageClient::configured()->status($job['gateway_task_id']);
        } catch (InvalidArgumentException | RequestException) {
            $receipt = null;
        }
        $image = $receipt['images'][0] ?? [];
        if (($receipt['image_status'] ?? '') === 'completed'
            && $receipt['model_hub_request_id'] === ($result['model_hub_request_id'] ?? null)
            && ($asset['gateway_resource_id'] === null || $asset['gateway_resource_id'] === ($image['id'] ?? null))) {
            $url = (string)($image['url'] ?? '');
            if ($url !== '' && $url !== $cachedUrl) {
                // 保存网关新签出的预览以减少重复读取，资产归属和文件标识始终来自数据库。
                $result['images'][0] = $image;
                $call->save(['result' => $result]);
            }
            return $minimumValiditySeconds === null || (self::previewExpiresAt($url) ?? PHP_INT_MAX) > time() + $minimumValiditySeconds
                ? $url : '';
        }
        // 网关暂不可达时保留尚有效的预览。已过期的签名不能占住图库的三视图位置。
        return (self::previewExpiresAt($cachedUrl) ?? PHP_INT_MAX) > time() + ($minimumValiditySeconds ?? 0) ? $cachedUrl : '';
    }

    private static function assetImageJob(MiniDramaAsset $asset): ?MiniDramaJob
    {
        $asset = MiniDramaRoleManagement::originalAsset($asset);
        $kind = (string)$asset['target_kind'];
        if (!in_array($kind, ['role', 'product'], true)) {
            return null;
        }
        $job = MiniDramaJob::where(['id' => (int)$asset['job_id'], 'user_id' => (int)$asset['user_id'],
            'action' => $kind === 'product' ? MiniDramaProductImages::ACTION : 'role_image',
            $kind . '_id' => (int)$asset['target_id']])->findOrEmpty();
        return !$job->isEmpty() && ModelHubImageClient::isTaskId($job['gateway_task_id']) ? $job : null;
    }

    private static function previewIsFresh(string $url, int $updatedAt, int $minimumValiditySeconds = 30): bool
    {
        if ($url === '') {
            return false;
        }
        $expiresAt = self::previewExpiresAt($url);
        return $expiresAt === null ? $updatedAt >= time() - 300 : $expiresAt > time() + $minimumValiditySeconds;
    }

    private static function previewExpiresAt(string $url): ?int
    {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
        if (!isset($params['x-oss-date'], $params['x-oss-expires'])) {
            return null;
        }
        $date = $params['x-oss-date'];
        $ttl = $params['x-oss-expires'];
        if (!is_string($date) || !is_string($ttl) || !ctype_digit($ttl)) {
            return 0;
        }
        $signedAt = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $date, new DateTimeZone('UTC'));
        return $signedAt === false ? 0 : $signedAt->getTimestamp() + (int)$ttl;
    }

    private static function generatedAsset(MiniDramaJob $job): \think\db\Query
    {
        [$kind, $targetId] = self::imageTarget($job);
        return MiniDramaLibrary::assets($kind, (int)$job['user_id'], $targetId)->where('job_id', (int)$job['id']);
    }

    private static function imageTarget(MiniDramaJob $job): array
    {
        return $job['action'] === MiniDramaProductImages::ACTION
            ? ['product', (int)$job['product_id']]
            : ['role', (int)$job['role_id']];
    }

    public static function call(MiniDramaJob $job): ModelHubCall
    {
        return ModelHubCall::where(['id' => (int)$job['model_hub_call_id'], 'user_id' => (int)$job['user_id'],
            'capability' => 'image'])->findOrFail();
    }

    private static function callFinal(ModelHubCall $call): bool
    {
        return in_array($call['status'], ['settled', 'refunded'], true);
    }

    private static function referenceUrl(int $user, int $roleId, bool $threeView, ?int $referenceAssetId): ?string
    {
        if ($referenceAssetId === null) {
            return null;
        }
        if (!$threeView) {
            throw new InvalidArgumentException('使用参考照片时请选择生成三视图');
        }
        return self::uploadedReferenceUrl('role', $user, $roleId, $referenceAssetId);
    }

    /** 只签出当前资料下已上传的照片，便于供应商异步取图。 */
    public static function uploadedReferenceUrl(string $kind, int $user, int $targetId, int $referenceAssetId): string
    {
        $asset = MiniDramaLibrary::assets($kind, $user, $targetId)->where('id', $referenceAssetId)->findOrEmpty();
        if ($asset->isEmpty() || (int)$asset['file_id'] <= 0) {
            throw new InvalidArgumentException($kind === 'product' ? '请选择当前商品已上传的照片' : '请选择当前人物已上传的照片');
        }

        // 异步网关可能排队，参考图签名需要覆盖排队和供应商读取时间。
        $url = MiniDramaLibrary::assetDto($asset, signedUrlTtlSeconds: self::REFERENCE_URL_TTL_SECONDS)['url'];
        $parts = filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
        $host = strtolower(trim((string)($parts['host'] ?? ''), '[].'));
        $publicHost = filter_var($host, FILTER_VALIDATE_IP) !== false ? OpenPolicy::isPublicIp($host)
            : preg_match('/\.[a-z][a-z0-9-]*\z/', $host) === 1
                && !str_ends_with($host, '.local') && !str_ends_with($host, '.localhost');
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || !$publicHost
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('参考照片需要供应商可访问的 HTTPS 图片地址');
        }
        return $url;
    }

    private static function prompt(string $description, bool $threeView, bool $withReference): string
    {
        $description = trim($description);
        if (!$withReference && $description === '') {
            throw new InvalidArgumentException('请先填写人物描述');
        }
        $prompt = $description;
        if ($withReference) {
            $prompt = '以参考照片为准，保持同一人物的面容、发型、服装和配饰。与照片冲突时以照片为准。';
            if ($description !== '') {
                $prompt .= "\n人物描述补充：" . $description;
            }
        }
        if ($threeView) {
            // 沿用角色库展示图布局，五个视角排在同一张图内。
            $prompt .= "\n生成一张角色展示图。左侧上下排列人物侧脸和正脸特写，右侧从左至右排列同一人物的正面、侧面、背面全身图。"
                . '三个全身视图等大，自然站立，面容、发型、服装与配饰保持一致。白色背景，画面不加文字。';
        }
        return $prompt;
    }

    public static function findQuote(ModelHubImageClient $client, string $provider, string $model, string $size, bool $withReference,
        bool $localEstimate = false): array
    {
        $client->requireAvailableSize($provider, $model, $size, $withReference);
        $spec = ['capability' => 'image', 'model' => $model, 'size' => $size, 'n' => 1];
        $estimate = ModelHubCatalogService::quote($provider, $spec, $client);
        if ($localEstimate) {
            return $estimate;
        }
        $quote = $client->quote($provider, $spec);
        if ($quote['estimated_amount_nano'] !== $estimate['estimated_amount_nano']
            || $quote['sku_id'] !== $estimate['sku_id'] || $quote['price_version'] !== $estimate['price_version']) {
            throw new InvalidArgumentException('Model Hub 报价已更新，请在平台同步模型与 SKU 后重新报价');
        }
        return $quote;
    }

    private static function replayCall(MiniDramaJob $job, int $roleId, string $provider, string $model, string $size, bool $threeView, ?int $referenceAssetId): ModelHubCall
    {
        $call = self::call($job);
        $wasThreeView = ($call['result']['three_view'] ?? false) === true;
        if ((int)$job['role_id'] !== $roleId || $job['provider'] !== $provider || $job['model'] !== $model
            || $job['size'] !== $size || $wasThreeView !== $threeView || ($call['result']['reference_asset_id'] ?? null) !== $referenceAssetId) {
            throw new InvalidArgumentException('该请求号已用于其他人物生成参数');
        }
        return $call;
    }

    private static function points(float $points): string
    {
        return number_format($points, 2, '.', '');
    }
}
