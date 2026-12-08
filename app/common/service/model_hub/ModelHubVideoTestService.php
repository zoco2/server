<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;

final class ModelHubVideoTestService
{
    public static function client(): ModelHubVideoClient
    {
        return ModelHubVideoClient::configured();
    }

    public static function submit(int $userId, string $requestId, string $provider, string $model, string $prompt, string $size, int $seconds): ModelHubCall
    {
        [$webhookId] = ModelHubMediaWebhook::config();
        $client = self::client();
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($userId, 'video-test:' . $requestId, [
            'capability' => 'video',
            'model' => $model,
            'estimated_units' => 1,
            'parameters' => ['prompt' => $prompt, 'provider' => $provider, 'size' => $size, 'seconds' => $seconds],
        ], ['request_id' => $requestId, 'provider' => $provider, 'size' => $size, 'seconds' => $seconds, 'video_status' => 'queued'],
            static fn() => $client->quote($provider, ['capability' => 'video', 'model' => $model, 'size' => $size, 'seconds' => $seconds]));
        if (!$fresh) {
            return ModelHubMediaSettlement::reconcile($call, $client);
        }

        return ModelHubVideoService::dispatch($call, $provider, $model, $prompt, $size, $seconds, $webhookId);
    }

    public static function ownedCall(int $callId, int $userId): ModelHubCall
    {
        $call = ModelHubVideoService::ownedCall($callId, $userId);
        // 测试入口只查询测试业务，短剧的视频通过镜头归属校验。
        return (($call['result']['minidrama_shot_video'] ?? false) === true || ($call['result']['infinite_canvas_video'] ?? false) === true) ? new ModelHubCall() : $call;
    }

    public static function refresh(ModelHubCall $call): ModelHubCall
    {
        return ModelHubVideoService::refresh($call);
    }

    public static function notify(int $callId, int $userId, array $event): int
    {
        $call = self::ownedCall($callId, $userId);
        if ($call->isEmpty()) {
            return 404;
        }
        $call = ModelHubVideoService::applyNotification($call, $event);
        return ModelHubMediaSettlement::pending($call) ? 503 : 204;
    }

    public static function describe(ModelHubCall $call): array
    {
        $result = (array)$call['result'];
        return [
            'call_id' => (int)$call['id'],
            'request_id' => (string)($result['request_id'] ?? ''),
            'status' => $call['status'] === 'running' ? 'reserved' : (string)$call['status'],
            'video_status' => (string)($result['video_status'] ?? 'submission_unknown'),
            'provider' => (string)($result['provider'] ?? ''),
            'model' => (string)$call['model'],
            'gateway_video_id' => (string)($result['gateway_video_id'] ?? ''),
            'model_hub_request_id' => (string)($result['model_hub_request_id'] ?? ''),
            'reserved_points' => number_format((float)$call['reserved_points'], 2, '.', ''),
            'charged_points' => number_format((float)$call['charged_points'], 2, '.', ''),
            'reason' => (string)$call['reason'],
        ] + array_intersect_key($result, ['size' => true, 'seconds' => true]);
    }
}
