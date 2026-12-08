<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;

final class CanvasVideoService
{
    public static function options(array $input): array
    {
        $provider = $input['provider'] ?? null;
        $model = $input['model'] ?? null;
        $size = $input['size'] ?? null;
        $prompt = $input['prompt'] ?? null;
        $seconds = filter_var($input['seconds'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295],
        ]);
        if (!ModelHubVideoClient::isRoute($provider, $model) || !ModelHubVideoClient::isSize($size)
            || $seconds === false || !is_string($prompt) || trim($prompt) === '' || strlen($prompt) > 32000) {
            throw new InvalidArgumentException('视频生成参数无效');
        }
        return ['provider' => $provider, 'model' => $model, 'size' => $size, 'seconds' => $seconds, 'prompt' => trim($prompt)];
    }

    public static function quote(int $user, array $target, array $options): array
    {
        $quote = self::liveQuote($options);
        return [
            'reserved_points' => number_format(ModelHubBillingClient::points($quote['estimated_amount_nano'], true), 2, '.', ''),
            'quote_key' => self::quoteKey($user, $target, $options, $quote),
        ];
    }

    public static function submit(int $user, array $target, array $options, array $input): ModelHubCall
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
        $key = 'infinite-canvas-video:' . $requestId;
        [$webhookId] = ModelHubMediaWebhook::config();
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, $key, $request, $target + [
            'infinite_canvas_video' => true,
            'provider' => $options['provider'],
            'size' => $options['size'],
            'seconds' => $options['seconds'],
            'video_status' => 'queued',
            'request_id' => $requestId,
        ], static function () use ($user, $target, $options, $quoteKey): array {
            $quote = self::liveQuote($options);
            if (!hash_equals(self::quoteKey($user, $target, $options, $quote), $quoteKey)) {
                throw new InvalidArgumentException('视频参数或报价已更新，请重新报价');
            }
            return $quote;
        });
        if (!$fresh) {
            return ModelHubVideoService::refresh($call);
        }
        return ModelHubVideoService::dispatch($call, $options['provider'], $options['model'],
            $options['prompt'], $options['size'], $options['seconds'], $webhookId);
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

    private static function liveQuote(array $options): array
    {
        return ModelHubVideoClient::configured()->quote($options['provider'], [
            'capability' => 'video', 'model' => $options['model'], 'size' => $options['size'], 'seconds' => $options['seconds'],
        ]);
    }

    private static function quoteKey(int $user, array $target, array $options, array $quote): string
    {
        return hash('sha256', json_encode([
            (int)request()->tenantId, $user, $target, $options,
            $quote['sku_id'], $quote['price_version'], $quote['estimated_amount_nano'],
        ], JSON_THROW_ON_ERROR));
    }
}
