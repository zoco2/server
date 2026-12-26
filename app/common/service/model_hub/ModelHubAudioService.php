<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use WpOrg\Requests\Exception as RequestException;
use WpOrg\Requests\Requests;

final class ModelHubAudioService
{
    private const RECEIPT_WAIT_SECONDS = 190;

    private static function generationRequest(string $provider, string $model, string $prompt, array $options): array
    {
        return [
            'capability' => ModelHubAudioClient::CAPABILITY,
            'model' => $model,
            'estimated_units' => 1,
            'parameters' => ['provider' => $provider, 'prompt' => $prompt] + $options,
        ];
    }

    public static function findSubmitted(
        int $user, string $requestId, string $provider, string $model, string $prompt, array $options
    ): ?ModelHubCall {
        return ModelHubRuntimeService::findCallForUser($user, 'audio-generation:' . $requestId,
            self::generationRequest($provider, $model, $prompt, $options));
    }

    public static function submit(
        int $user, string $requestId, string $provider, string $model, string $prompt, array $options = [],
        ?float $expectedPoints = null
    ): ModelHubCall
    {
        $client = ModelHubAudioClient::configured();
        self::archiveRefundedKeyForRetry($user, 'audio-generation:' . $requestId);
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, 'audio-generation:' . $requestId,
            self::generationRequest($provider, $model, $prompt, $options), ['request_id' => $requestId, 'provider' => $provider],
            static function () use ($client, $provider, $model, $options, $expectedPoints): array {
                $quote = $client->generationQuote($provider, $model, isset($options['reference_image']));
                if ($expectedPoints !== null && ModelHubBillingClient::points($quote['estimated_amount_nano'], true) !== $expectedPoints) {
                    throw new InvalidArgumentException('声音生成费用已变化，请重新估价。');
                }
                return $quote;
            });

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

    /**
     * 已明确失败并退费完毕的试音单允许使用原幂等号重新发起（保留原账单审计记录）。
     */
    private static function archiveRefundedKeyForRetry(int $user, string $requestKey): void
    {
        $tenantId = \function_exists('request') ? (int)(\request()->tenantId ?? 0) : 0;
        if ($tenantId <= 0 || $user <= 0 || trim($requestKey) === '') {
            return;
        }
        $callKey = hash('sha256', $tenantId . ':' . $user . ':' . $requestKey);
        Db::transaction(static function () use ($user, $callKey): void {
            $existing = ModelHubCall::where('user_id', $user)
                ->where('capability', ModelHubAudioClient::CAPABILITY)
                ->where('call_key', $callKey)
                ->lock(true)
                ->find();
            if ($existing !== null && (string)$existing['status'] === 'refunded') {
                $existing->save([
                    'call_key' => hash('sha256', $callKey . ':refunded:' . (int)$existing['id']),
                ]);
            }
        });
    }

    /**
     * 服务端代取本人已结算的试音音频流，解决第三方对象存储无浏览器 CORS 响应头导致前端转存失败的问题。
     *
     * @return array{body: string, type: string}
     */
    public static function content(int $user, int $callId): array
    {
        $call = self::status($user, $callId);
        $described = self::describe($call);
        $url = trim((string)($described['audio_url'] ?? ''));
        if ($described['status'] !== 'settled' || $described['audio_status'] !== 'success' || $url === '') {
            throw new InvalidArgumentException('音频尚未生成完成');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('音频存储地址无效');
        }
        try {
            $res = Requests::get($url, ['Accept' => 'audio/*,*/*;q=0.8'], [
                'connect_timeout' => 8,
                'timeout' => 35,
                'follow_redirects' => false,
                'max_bytes' => 16 * 1024 * 1024,
            ]);
        } catch (RequestException) {
            throw new RuntimeException('音频文件暂时无法下载，请稍后重试');
        }
        if ((int)$res->status_code !== 200 || $res->body === '') {
            throw new RuntimeException('音频文件下载失败');
        }
        $type = strtolower(trim(explode(';', (string)($res->headers['content-type'] ?? ''))[0] ?? ''));
        if ($type === '' || !str_starts_with($type, 'audio/')) {
            $type = 'audio/wav';
        }
        return ['body' => $res->body, 'type' => $type];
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
