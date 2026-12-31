<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\FileEnum;
use app\common\model\ai\ModelHubCall;
use app\common\model\file\TenantFile;
use app\common\service\FileService;
use InvalidArgumentException;

final class CanvasVideoService
{
    private const REFERENCE_FIELDS = [
        'reference_file_ids' => [FileEnum::IMAGE_TYPE, 50, '图片'],
        'reference_video_file_ids' => [FileEnum::VIDEO_TYPE, 10, '视频'],
        'reference_audio_file_ids' => [FileEnum::AUDIO_TYPE, 10, '音频'],
    ];
    public static function options(array $input): array
    {
        $provider = $input['provider'] ?? null;
        $model = $input['model'] ?? null;
        $size = $input['size'] ?? null;
        $prompt = $input['prompt'] ?? null;
        $taskType = $input['reference_task_type'] ?? null;
        if ($taskType !== null && $taskType !== 'edit') {
            throw new InvalidArgumentException('画布暂不支持此视频编辑模式');
        }
        $seconds = filter_var($input['seconds'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $taskType === 'edit' ? -1 : 1, 'max_range' => 4294967295],
        ]);
        if (!ModelHubVideoClient::isRoute($provider, $model) || !ModelHubVideoClient::isSize($size)
            || $seconds === false || !is_string($prompt) || trim($prompt) === '') {
            throw new InvalidArgumentException('视频生成参数无效');
        }
        if ($provider === 'bailian' && $model === 'happywan') {
            // HappyWan 按 Unicode 字符计数，包含换行。报价前拒绝超限输入，避免上游静默截断。
            if (preg_match('/\A.{1,25000}\z/us', $prompt) !== 1) {
                throw new InvalidArgumentException('HappyWan 视频提示词最多 25000 个字符，请精简后重试');
            }
        } elseif (strlen($prompt) > 32000) {
            throw new InvalidArgumentException('视频生成参数无效');
        }
        $options = ['provider' => $provider, 'model' => $model, 'size' => $size, 'seconds' => $seconds, 'prompt' => trim($prompt)];
        foreach (self::REFERENCE_FIELDS as $field => [, $limit, $label]) {
            $ids = self::referenceIds($input[$field] ?? [], $limit, $label);
            if ($ids !== []) {
                $options[$field] = $ids;
            }
        }
        if ($taskType === 'edit') {
            if (!ModelHubVideoClient::isEditSize($provider, $model, $size) || $seconds !== -1) {
                throw new InvalidArgumentException('HappyWan 片段重拍需要自适应分辨率和自动时长');
            }
            if (empty($options['reference_video_file_ids'])) {
                throw new InvalidArgumentException('HappyWan 片段重拍需要原视频');
            }
            $options['reference_task_type'] = $taskType;
        }
        return $options;
    }

    private static function referenceIds(mixed $input, int $limit, string $label): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > $limit) {
            throw new InvalidArgumentException('参考' . $label . '列表无效');
        }
        $ids = [];
        foreach ($input as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!(is_string($value) || is_int($value)) || $id === false || in_array($id, $ids, true)) {
                throw new InvalidArgumentException('参考' . $label . '编号无效');
            }
            $ids[] = $id;
        }
        return $ids;
    }

    public static function quote(int $user, array $target, array $options, mixed $referenceVideoSeconds = null): array
    {
        // 客户端时长只用于展示估算，不进入生成参数、报价凭证或钱包预占。
        if ($referenceVideoSeconds !== null) {
            if (empty($options['reference_video_file_ids']) || !is_numeric($referenceVideoSeconds)
                || !is_finite((float)$referenceVideoSeconds) || (float)$referenceVideoSeconds <= 0) {
                throw new InvalidArgumentException('参考视频时长无效，请重新导入视频');
            }
            $referenceVideoSeconds = (float)$referenceVideoSeconds;
        }
        $quote = self::liveQuote($options, self::referenceMedia($user, $options), $referenceVideoSeconds);
        $response = [
            'reserved_points' => number_format(ModelHubBillingClient::points($quote['estimated_amount_nano'], true), 2, '.', ''),
            'quote_key' => self::quoteKey($user, $target, $options, $quote),
        ];
        if (isset($quote['preview_amount_nano'])) {
            $response['estimated_points'] = number_format(ModelHubBillingClient::chargePoints($quote['preview_amount_nano'], $quote), 2, '.', '');
        }
        return $response;
    }

    private static function submission(array $target, array $options, array $input): array
    {
        $requestId = $input['request_id'] ?? null;
        $quoteKey = $input['quote_key'] ?? null;
        if (!is_string($requestId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)
            || !is_string($quoteKey) || !preg_match('/\A[a-f0-9]{64}\z/', $quoteKey)) {
            throw new InvalidArgumentException('请先获取报价并提供有效请求号');
        }
        $request = [
            'capability' => 'video',
            'model' => $options['model'],
            'estimated_units' => 1,
            'parameters' => $options + $target + ['quote_key' => $quoteKey],
        ];
        return ['infinite-canvas-video:' . $requestId, $request];
    }

    /** 网络中断后只查原调用，不预占、不重新派单。 */
    public static function findSubmitted(int $user, array $target, array $options, array $input): ?ModelHubCall
    {
        [$key, $request] = self::submission($target, $options, $input);
        return ModelHubRuntimeService::findCallForUser($user, $key, $request);
    }

    // 仅由服务端入口指定业务来源，不能从客户端的 board_id 或请求参数推断。
    public static function submit(int $user, array $target, array $options, array $input, bool $remixVideo = false): ModelHubCall
    {
        [$key, $request] = self::submission($target, $options, $input);
        $requestId = $input['request_id'];
        $quoteKey = $input['quote_key'];
        $existing = ModelHubRuntimeService::findCallForUser($user, $key, $request);
        if ($existing !== null) {
            return ModelHubVideoService::refresh($existing);
        }
        [$webhookId] = ModelHubMediaWebhook::config();
        $referenceMedia = self::referenceMedia($user, $options);
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, $key, $request, $target + [
            'infinite_canvas_video' => true,
            'provider' => $options['provider'],
            'size' => $options['size'],
            'seconds' => $options['seconds'],
            'video_status' => 'queued',
            'request_id' => $requestId,
        ], static function () use ($user, $target, $options, $quoteKey, $referenceMedia): array {
            $quote = self::liveQuote($options, $referenceMedia);
            if (!hash_equals(self::quoteKey($user, $target, $options, $quote), $quoteKey)) {
                throw new InvalidArgumentException('视频参数或报价已更新，请重新报价');
            }
            return $quote;
        });
        if (!$fresh) {
            return ModelHubVideoService::refresh($call);
        }
        return ModelHubVideoService::dispatch($call, $options['provider'], $options['model'],
            $options['prompt'], $options['size'], $options['seconds'], $webhookId, ...$referenceMedia,
            referenceTaskType: $options['reference_task_type'] ?? null, remixVideo: $remixVideo);
    }

    public static function ownedCall(int $id, int $user, array $target): ModelHubCall
    {
        $call = ModelHubVideoService::ownedCall($id, $user);
        $result = (array)$call['result'];
        if ($call->isEmpty() || ($result['infinite_canvas_video'] ?? false) !== true
            || ($result['board_id'] ?? null) !== $target['board_id']
            || ($result['node_id'] ?? null) !== $target['node_id']) {
            throw new InvalidArgumentException('画布视频任务不存在');
        }
        return $call;
    }

    public static function notify(int $id, int $user, array $event): int
    {
        $call = ModelHubVideoService::ownedCall($id, $user);
        if ($call->isEmpty() || ($call['result']['infinite_canvas_video'] ?? false) !== true) {
            return 404;
        }
        $call = ModelHubVideoService::applyNotification($call, $event);
        return ModelHubMediaSettlement::pending($call) ? 503 : 204;
    }

    public static function describe(ModelHubCall $call): array
    {
        $result = (array)$call['result'];
        return [
            'task_id' => (int)$call['id'],
            'status' => (string)$call['status'],
            'video_status' => (string)($result['video_status'] ?? 'submission_unknown'),
            'reserved_points' => number_format((float)$call['reserved_points'], 2, '.', ''),
            'charged_points' => number_format((float)$call['charged_points'], 2, '.', ''),
            'reason' => (string)$call['reason'],
            'content_available' => $call['status'] === 'settled'
                && ($result['video_status'] ?? null) === 'completed'
                && ModelHubVideoClient::isVideoId($result['gateway_video_id'] ?? null),
        ];
    }

    private static function referenceMedia(int $user, array $options): array
    {
        $media = [];
        foreach (self::REFERENCE_FIELDS as $field => [$type, , $label]) {
            $media[] = self::referenceUrls($user, $options[$field] ?? [], $type, $label);
        }
        return $media;
    }

    private static function referenceUrls(int $user, array $ids, int $type, string $label): array
    {
        if ($ids === []) {
            return [];
        }
        $files = TenantFile::where('source', FileEnum::SOURCE_USER)->where('source_id', $user)
            ->where('type', $type)->whereIn('id', $ids)->select();
        $urls = [];
        foreach ($files as $file) {
            $url = FileService::getFileUrlByStorage((string)$file['uri'], (string)$file['storage_scope'],
                (string)$file['storage_engine'], (string)$file['storage_domain'], 3600);
            $parts = parse_url($url);
            if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidArgumentException('画布参考' . $label . '暂时无法读取，请重新上传');
            }
            $urls[(int)$file['id']] = $url;
        }
        if (count($urls) !== count($ids)) {
            throw new InvalidArgumentException('画布参考' . $label . '不存在，请重新上传');
        }
        return array_map(static fn(int $id): string => $urls[$id], $ids);
    }

    private static function liveQuote(array $options, array $referenceMedia, ?float $referenceVideoSeconds = null): array
    {
        $spec = ['capability' => 'video'] + array_intersect_key(
            $options, array_flip(['model', 'size', 'seconds', 'reference_task_type'])
        );
        return ModelHubVideoClient::configured()->quoteVideo(
            $options['provider'], $spec, ...$referenceMedia, referenceVideoSeconds: $referenceVideoSeconds
        );
    }

    private static function quoteKey(int $user, array $target, array $options, array $quote): string
    {
        return hash('sha256', json_encode([
            (int)request()->tenantId, $user, $target, $options,
            $quote['sku_id'], $quote['price_version'], $quote['estimated_amount_nano'],
        ], JSON_THROW_ON_ERROR));
    }
}
