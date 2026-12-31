<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use think\facade\Db;
use Throwable;

final class ModelHubVideoService
{
    private const SUBMISSION_STALE_AFTER = 60;

    /** 预占和业务任务提交后才调用网关。断连时保留原调用号和预占。 */
    public static function dispatch(ModelHubCall $call, string $provider, string $model, string $prompt, string $size, int $seconds,
        string $webhookId, array $referenceImages = [], array $referenceVideos = [], array $referenceAudios = [],
        ?string $referenceTaskType = null, ?string $firstFrameImage = null, bool $remixVideo = false): ModelHubCall
    {
        try {
            $receipt = ModelHubVideoClient::configured()->submit((string)$call['call_key'], $provider, $model, $prompt, $size,
                $seconds, $webhookId, $referenceImages, $referenceVideos, $referenceAudios, $referenceTaskType, $firstFrameImage, $remixVideo);
        } catch (Throwable) {
            $receipt = ['video_status' => 'submission_unknown'];
        }
        return self::applyReceipt((int)$call['id'], (int)$call['user_id'], $receipt);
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
        if (ModelHubMediaSettlement::pending($call)) {
            return ModelHubMediaSettlement::reconcile($call, ModelHubVideoClient::configured());
        }
        if (!ModelHubVideoClient::isVideoId($videoId)) {
            // 等待前段的视频尚未发往网关。提交超时只从实际派单时计算。
            $sentAt = $call['result']['video_dispatch_at'] ?? $call['create_time'];
            if ($call['status'] === 'running' && empty($call['result']['waiting_for_shot'])
                && time() - (int)$sentAt >= self::SUBMISSION_STALE_AFTER) {
                // PHP 进程可能在派单中退出。超时后显示待核对，不重新派单。
                return self::applyReceipt((int)$call['id'], (int)$call['user_id'], ['video_status' => 'submission_unknown'], unboundOnly: true);
            }
            return $call;
        }
        try {
            $receipt = ModelHubVideoClient::configured()->status($videoId);
        } catch (Throwable) {
            return $call;
        }
        if ($receipt['video_status'] === 'submission_unknown') {
            return $call;
        }
        return self::applyReceipt((int)$call['id'], (int)$call['user_id'], $receipt);
    }

    public static function applyNotification(ModelHubCall $call, array $event): ModelHubCall
    {
        return self::applyReceipt((int)$call['id'], (int)$call['user_id'], [
            'video_id' => $event['video_id'],
            'video_status' => $event['status'],
            'error_code' => ModelHubVideoClient::errorCode($event['error'] ?? null),
            'event_id' => $event['event_id'],
        ]);
    }

    private static function query(int $callId, int $userId): \think\db\Query
    {
        return ModelHubCall::where('id', $callId)->where('user_id', $userId)->where('capability', 'video');
    }

    /** 轮询和 Webhook 锁定同一笔调用，钱包、媒体状态和结算终态在同一事务内提交。 */
    private static function applyReceipt(int $callId, int $userId, array $receipt, bool $unboundOnly = false): ModelHubCall
    {
        $call = Db::transaction(static function () use ($callId, $userId, $receipt, $unboundOnly): ModelHubCall {
            $call = self::query($callId, $userId)->lock(true)->findOrEmpty();
            if ($call->isEmpty()) {
                throw new InvalidArgumentException('视频任务不存在');
            }
            $result = (array)$call['result'];
            if ($unboundOnly && ($call['status'] !== 'running' || isset($result['gateway_video_id']))) {
                return $call;
            }
            $videoId = $receipt['video_id'] ?? '';
            if ($videoId !== '' && isset($result['gateway_video_id']) && $result['gateway_video_id'] !== $videoId) {
                throw new InvalidArgumentException('视频任务号不匹配');
            }
            if (in_array($call['status'], ['settled', 'refunded'], true) || ModelHubMediaSettlement::pending($call)) {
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
            if ($error !== '') {
                $result['error_code'] = $error;
            }
            if (!empty($receipt['rejected_submission'])) {
                $result['submission_rejected'] = true;
            }
            $call->result = $result;
            if (in_array($state, ['completed', 'failed'], true)) {
                $failed = $state === 'failed';
                if (!isset($result['billing_quote'])) {
                    // 上线前的调用单沿用其建单时保存的单价。
                    ModelHubRuntimeService::finishReservedCall($call, $failed ? 0 : 1, $failed, $failed ? ($error ?: 'video_failed') : '');
                } else {
                    $call->save(['status' => 'needs_review', 'reason' => 'billing_pending']);
                }
            } else {
                $unknown = $state === 'submission_unknown';
                $call->save([
                    'status' => $unknown ? 'needs_review' : 'running',
                    'reason' => $unknown ? ($error ?: 'submission_unknown') : '',
                ]);
            }
            return $call;
        });
        return ModelHubMediaSettlement::pending($call) ? ModelHubMediaSettlement::reconcile($call, ModelHubVideoClient::configured()) : $call;
    }
}
