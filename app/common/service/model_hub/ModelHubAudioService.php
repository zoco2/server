<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;

final class ModelHubAudioService
{
    private const RECEIPT_WAIT_SECONDS = 190;

    public static function submit(
        int $user, string $requestId, string $provider, string $model, string $prompt, array $options = []
    ): ModelHubCall
    {
        $client = ModelHubAudioClient::configured();
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, 'audio-generation:' . $requestId, [
            'capability' => ModelHubAudioClient::CAPABILITY,
            'model' => $model,
            'estimated_units' => 1,
            'parameters' => ['provider' => $provider, 'prompt' => $prompt] + $options,
        ], ['request_id' => $requestId, 'provider' => $provider],
            static fn(): array => $client->generationQuote($provider, $model));

        if (!$fresh) {
            return ModelHubMediaSettlement::reconcile($call, $client);
        }

        $receipt = $client->submit($provider, $model, $prompt, $options);
        $canReconcile = !empty($receipt['submission_rejected']) || !empty($receipt['model_hub_request_id']);
        $call->save([
            'result' => (array)$call['result'] + $receipt,
            'status' => 'needs_review',
            'reason' => $canReconcile ? 'billing_pending' : 'submission_unknown',
        ]);

        return ModelHubMediaSettlement::reconcile($call, $client);
    }

    public static function status(int $user, int $callId): ModelHubCall
    {
        if ($user <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $call = ModelHubCall::where('user_id', $user)->where('id', $callId)
            ->where('capability', ModelHubAudioClient::CAPABILITY)->findOrEmpty();
        if ($call->isEmpty()) {
            throw new InvalidArgumentException('音频调用单不存在');
        }
        return ModelHubMediaSettlement::pending($call)
            ? ModelHubMediaSettlement::reconcile($call, ModelHubAudioClient::configured())
            : $call;
    }

    public static function describe(ModelHubCall $call): array
    {
        $result = (array)$call['result'];
        $status = (string)$call['status'];
        $reason = (string)($call['reason'] ?: ($result['error_code'] ?? ''));
        if ($status === 'running' && time() - (int)$call['create_time'] >= self::RECEIPT_WAIT_SECONDS) {
            $status = 'needs_review';
            $reason = 'submission_unknown';
        }
        $audioStatus = $result['audio_status'] ?? ($status === 'needs_review' ? 'submission_unknown' : 'running');
        return [
            'call_id' => (int)$call['id'],
            'request_id' => (string)($result['request_id'] ?? ''),
            'status' => $status === 'running' ? 'reserved' : $status,
            'audio_status' => $audioStatus,
            'provider' => (string)($result['provider'] ?? ''),
            'model' => (string)$call['model'],
            'audio_url' => $status === 'settled' && $audioStatus === 'success' ? (string)$result['audio_url'] : '',
            'output_format' => (string)($result['output_format'] ?? ''),
            'model_hub_request_id' => (string)($result['model_hub_request_id'] ?? ''),
            'reserved_points' => number_format((float)$call['reserved_points'], 2, '.', ''),
            'charged_points' => number_format((float)$call['charged_points'], 2, '.', ''),
            'reason' => $reason,
        ];
    }
}
