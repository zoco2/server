<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\AdminTerminalEnum;
use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use think\facade\Db;
use Throwable;

final class ModelHubVideoTestService
{
    private const SUBMISSION_STALE_AFTER = 60;

    public static function client(): ModelHubVideoClient
    {
        $key = trim((string)env('model_hub.api_key', ''));
        if ($key === '') {
            throw new InvalidArgumentException('请在 Server 配置 Model Hub 的 API Key');
        }
        return new ModelHubVideoClient((string)env('model_hub.base_url', 'http://127.0.0.1:8080'), $key);
    }

    public static function submit(int $userId, string $requestId, string $provider, string $model, string $prompt, string $size, int $seconds): ModelHubCall
    {
        [$webhookId] = self::notifyConfig();
        $client = self::client();
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($userId, 'video-test:' . $requestId, [
            'capability' => 'video',
            'model' => $model,
            // 本测试按生成成功的任务数计费。
            'estimated_units' => 1,
            'parameters' => ['prompt' => $prompt, 'provider' => $provider, 'size' => $size, 'seconds' => $seconds],
        ], ['request_id' => $requestId, 'provider' => $provider, 'size' => $size, 'seconds' => $seconds, 'video_status' => 'queued']);
        if (!$fresh) {
            return $call;
        }

        try {
            $receipt = $client->submit((string)$call['call_key'], $provider, $model, $prompt, $size, $seconds, $webhookId);
        } catch (Throwable) {
            // 断连时可能已经受理。保留预占，同一请求号不会重复派单。
            $receipt = ['video_status' => 'submission_unknown'];
        }
        return self::applyReceipt((int)$call['id'], $userId, $receipt);
    }

    public static function ownedCall(int $callId, int $userId): ModelHubCall
    {
        if ($userId <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return self::query($callId, $userId)->findOrEmpty();
    }

    public static function refresh(ModelHubCall $call): ModelHubCall
    {
        $videoId = $call['result']['gateway_video_id'] ?? '';
        if (in_array($call['status'], ['settled', 'refunded'], true)) {
            return $call;
        }
        if (!ModelHubVideoClient::isVideoId($videoId)) {
            if ($call['status'] === 'running' && time() - (int)$call['create_time'] >= self::SUBMISSION_STALE_AFTER) {
                // PHP 进程可能在派单中退出。超时后显示待核对，不重新派单。
                return self::applyReceipt((int)$call['id'], (int)$call['user_id'], ['video_status' => 'submission_unknown'], unboundOnly: true);
            }
            return $call;
        }
        try {
            $receipt = self::client()->status($videoId);
        } catch (Throwable) {
            return $call;
        }
        if ($receipt['video_status'] === 'submission_unknown') {
            return $call;
        }
        return self::applyReceipt((int)$call['id'], (int)$call['user_id'], $receipt);
    }

    /** @return array{string,string} */
    private static function notifyConfig(): array
    {
        $webhookId = trim((string)env('model_hub.notify_webhook_id', ''));
        $secret = trim((string)env('model_hub.notify_secret', ''));
        if (($webhookId === '') !== ($secret === '')) {
            throw new InvalidArgumentException('请同时配置 Model Hub 的 NOTIFY_WEBHOOK_ID 和 NOTIFY_SECRET，或同时留空');
        }
        if ($webhookId !== '' && !preg_match('/\Awh_[a-zA-Z0-9_-]{1,61}\z/', $webhookId)) {
            throw new InvalidArgumentException('Model Hub 的 NOTIFY_WEBHOOK_ID 无效');
        }
        return [$webhookId, $secret];
    }

    /** 签名绑定原始正文和发出时间。所有查询和账务操作都在验证之后。 */
    public static function verifyNotification(string $webhookId, string $timestamp, string $signature, string $body): bool
    {
        try {
            [$registeredWebhookId, $secret] = self::notifyConfig();
        } catch (InvalidArgumentException) {
            return false;
        }
        return $registeredWebhookId !== '' && $registeredWebhookId === $webhookId && strlen($body) <= 16 * 1024
            && preg_match('/\A[0-9]{1,11}\z/', $timestamp) === 1 && abs(time() - (int)$timestamp) <= 300
            && preg_match('/\A[a-f0-9]{64}\z/', $signature) === 1
            && hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature);
    }

    /** 返回回调 HTTP 状态，投递方据此决定是否重试。 */
    public static function notify(array $event): int
    {
        $eventId = $event['event_id'] ?? '';
        $videoId = $event['video_id'] ?? '';
        $key = $event['request_key'] ?? '';
        $state = $event['status'] ?? '';
        if (!is_string($eventId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,96}\z/', $eventId)
            || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/', $key)
            || !ModelHubVideoClient::isVideoId($videoId)
            || !in_array($state, ['completed', 'failed'], true)
            || ($event['type'] ?? '') !== 'video.' . $state
        ) {
            return 400;
        }

        // Webhook 来自中心站点，租户只能由签过名的唯一调用键反查。
        $owner = Db::name('model_hub_call')->where('call_key', $key)->where('capability', 'video')
            ->field('id,tenant_id,user_id')->find();
        if (!$owner) {
            return 404;
        }
        $request = request();
        $tenantId = $request->tenantId ?? null;
        $source = $request->source ?? null;
        $request->tenantId = (int)$owner['tenant_id'];
        $request->source = AdminTerminalEnum::USER;
        try {
            self::applyReceipt((int)$owner['id'], (int)$owner['user_id'], [
                'video_id' => $videoId,
                'video_status' => $state,
                'error_code' => ModelHubVideoClient::errorCode($event['error'] ?? null),
                'event_id' => $eventId,
            ]);
        } catch (InvalidArgumentException) {
            return 409;
        } finally {
            $request->tenantId = $tenantId;
            $request->source = $source;
        }
        return 204;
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

    private static function query(int $callId, int $userId): \think\db\Query
    {
        return ModelHubCall::where('id', $callId)->where('user_id', $userId)->where('capability', 'video');
    }

    /** 轮询和 Webhook 锁定同一笔调用，钱包、媒体状态和结算终态在同一事务内提交。 */
    private static function applyReceipt(int $callId, int $userId, array $receipt, bool $unboundOnly = false): ModelHubCall
    {
        return Db::transaction(static function () use ($callId, $userId, $receipt, $unboundOnly): ModelHubCall {
            $call = self::query($callId, $userId)->lock(true)->findOrEmpty();
            if ($call->isEmpty()) {
                throw new InvalidArgumentException('视频测试任务不存在');
            }
            $result = (array)$call['result'];
            if ($unboundOnly && ($call['status'] !== 'running' || isset($result['gateway_video_id']))) {
                return $call;
            }
            $videoId = $receipt['video_id'] ?? '';
            if ($videoId !== '' && isset($result['gateway_video_id']) && $result['gateway_video_id'] !== $videoId) {
                throw new InvalidArgumentException('视频任务号不匹配');
            }
            if (in_array($call['status'], ['settled', 'refunded'], true)) {
                // 回调可能先于提交响应。补记首个网关请求号，不更改终态或账单。
                if (empty($result['model_hub_request_id']) && !empty($receipt['model_hub_request_id'])) {
                    $result['model_hub_request_id'] = $receipt['model_hub_request_id'];
                    $call->save(['result' => $result]);
                }
                return $call;
            }

            $state = $receipt['video_status'];
            $previousState = $result['video_status'] ?? '';
            // 迟到的提交响应或轮询结果不能覆盖已推进的状态。
            if ($previousState === 'in_progress' && in_array($state, ['queued', 'submission_unknown'], true)) {
                return $call;
            }
            if ($previousState === 'submission_unknown' && $state === 'queued' && empty($receipt['accepted_submission'])) {
                // 网关可能只保存了幂等任务，排队响应本身不足以证明上游已受理。
                return $call;
            }
            if ($videoId !== '') {
                $result['gateway_video_id'] = $videoId;
            }
            if (empty($result['model_hub_request_id']) && !empty($receipt['model_hub_request_id'])) {
                $result['model_hub_request_id'] = $receipt['model_hub_request_id'];
            }
            if (isset($receipt['event_id'])) {
                $result['event_id'] = $receipt['event_id'];
            }
            $error = $receipt['error_code'] ?? '';
            if (in_array($error, ['video_unknown', 'video_deleted'], true)) {
                // 任务丢失或上游状态未知时，继续保留预占供核对。
                $state = 'submission_unknown';
            }
            $result['video_status'] = $state;
            $call->result = $result;
            if (in_array($state, ['completed', 'failed'], true)) {
                $failed = $state === 'failed';
                ModelHubRuntimeService::finishReservedCall($call, $failed ? 0 : 1, $failed, $failed ? ($error ?: 'video_failed') : '');
            } else {
                $unknown = $state === 'submission_unknown';
                $call->save([
                    'status' => $unknown ? 'needs_review' : 'running',
                    'reason' => $unknown ? ($error ?: 'submission_unknown') : '',
                ]);
            }
            return $call;
        });
    }
}
