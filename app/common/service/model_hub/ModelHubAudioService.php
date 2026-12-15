<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use app\common\service\open_platform\OpenSafeHttp;
use InvalidArgumentException;
use RuntimeException;

final class ModelHubAudioService
{
    private const RECEIPT_WAIT_SECONDS = 190;

    public static function isRequestId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $value) === 1;
    }

    public static function submit(int $user, string $requestId, string $provider, string $model, string $prompt, ?string $expectedPoints = null): ModelHubCall
    {
        $client = ModelHubAudioClient::configured();
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, self::requestKey($requestId), [
            'capability' => ModelHubAudioClient::CAPABILITY,
            'model' => $model,
            'estimated_units' => 1,
            'parameters' => ['provider' => $provider, 'prompt' => $prompt],
        ], ['request_id' => $requestId, 'provider' => $provider],
            static function () use ($client, $provider, $model, $expectedPoints): array {
                $quote = $client->generationQuote($provider, $model);
                $points = ModelHubBillingClient::points($quote['estimated_amount_nano'], true);
                if ($expectedPoints !== null && number_format($points, 2, '.', '') !== $expectedPoints) {
                    throw new InvalidArgumentException('音频报价已更新，请重新确认。');
                }
                return $quote;
            });

        if (!$fresh) {
            return ModelHubMediaSettlement::reconcile($call, $client);
        }

        $receipt = $client->submit($provider, $model, $prompt);
        $canReconcile = !empty($receipt['submission_rejected']) || !empty($receipt['model_hub_request_id']);
        $call->save([
            'result' => (array)$call['result'] + $receipt,
            'status' => 'needs_review',
            'reason' => $canReconcile ? 'billing_pending' : 'submission_unknown',
        ]);

        return ModelHubMediaSettlement::reconcile($call, $client);
    }

    public static function status(int $user, int|string $selector): ModelHubCall
    {
        if ($user <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        if (is_string($selector)) {
            $call = ModelHubRuntimeService::findCallByRequestKey(
                $user, self::requestKey($selector), ModelHubAudioClient::CAPABILITY,
            );
            if ($call->isEmpty()) {
                throw new InvalidArgumentException('尚未查到此音频请求');
            }
        } else {
            $call = ModelHubCall::where('user_id', $user)->where('id', $selector)
                ->where('capability', ModelHubAudioClient::CAPABILITY)->findOrEmpty();
            if ($call->isEmpty()) {
                throw new InvalidArgumentException('音频调用单不存在');
            }
        }
        return ModelHubMediaSettlement::pending($call)
            ? ModelHubMediaSettlement::reconcile($call, ModelHubAudioClient::configured())
            : $call;
    }

    public static function content(ModelHubCall $call): string
    {
        // 地址来自已结算的调用单。下载请求仅接收调用单编号。
        $url = $call['result']['audio_url'] ?? '';
        if ($call['status'] !== 'settled' || ($call['result']['audio_status'] ?? '') !== 'success'
            || !is_string($url) || $url === '') {
            throw new InvalidArgumentException('音频尚未完成');
        }
        $media = OpenSafeHttp::get($url, 64 * 1024 * 1024, 60);
        $bytes = $media['body'];
        if (!str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WAVE') {
            throw new RuntimeException('音频服务没有返回有效的 WAV 文件');
        }
        return $bytes;
    }

    private static function requestKey(string $requestId): string
    {
        return 'audio-generation:' . $requestId;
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
