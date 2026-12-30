<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use think\facade\Db;
use Throwable;

final class ModelHubMediaSettlement
{
    public static function pending(ModelHubCall $call): bool
    {
        return isset($call['result']['billing_quote']) && $call['status'] === 'needs_review'
            && in_array($call['reason'], ['billing_pending', 'settlement_failed'], true);
    }

    /** 媒体终态先持久化，取到真实账单后只在同一笔调用单的行锁下结算一次。 */
    public static function reconcile(ModelHubCall $call, ModelHubBillingClient $client, ?callable $onSettled = null): ModelHubCall
    {
        if (!self::pending($call)) {
            return $call;
        }
        $result = (array)$call['result'];
        $id = $call['capability'] === 'video' ? ($result['gateway_video_id'] ?? '') : ($result['model_hub_request_id'] ?? '');
        $rejected = !empty($result['submission_rejected']);
        $bill = $rejected ? null : ($result['billing_charge'] ?? $client->finalCharge($id));
        if (!$rejected && $bill === null) {
            return $call;
        }

        $lock = static fn(): ModelHubCall => ModelHubCall::where('id', (int)$call['id'])
            ->where('user_id', (int)$call['user_id'])->lock(true)->findOrFail();
        try {
            return Db::transaction(static function () use ($lock, $bill, $onSettled): ModelHubCall {
                $current = $lock();
                if (!self::pending($current)) {
                    return $current;
                }
                $result = (array)$current['result'];
                if ($bill !== null) {
                    $result['billing_charge'] = $bill;
                    $result['model_hub_request_id'] = $bill['request_id'];
                    $current->result = $result;
                }
                $failed = !empty($result['submission_rejected'])
                    || ($current['capability'] === 'video_prompt' && ($bill['status'] ?? '') === 'released')
                    || ($result['video_status'] ?? $result['image_status'] ?? $result['audio_status'] ?? '') === 'failed';
                $points = ModelHubBillingClient::chargePoints($bill['charged_amount_nano'] ?? 0, $result['billing_quote']);
                // A manually reviewed LAS invoice may confirm the amount without confirming any token count.
                $units = $failed ? 0 : 1;
                if ($current['capability'] === 'video_prompt' && $bill !== null) {
                    $units = $bill['usage']['total_tokens'] ?? null;
                }
                ModelHubRuntimeService::finishReservedCall($current, $units, $failed && $points == 0,
                    $failed ? ($result['error_code'] ?? $current['capability'] . '_failed') : '', $points);
                if ($onSettled !== null) $onSettled($current);
                return $current;
            });
        } catch (Throwable) {
            // 例如补扣时余额不足。保留原预占和已确认账单，后续查询可在充值后重试。
            return Db::transaction(static function () use ($lock, $bill): ModelHubCall {
                $current = $lock();
                if (self::pending($current)) {
                    $result = (array)$current['result'];
                    if ($bill !== null) {
                        $result['billing_charge'] = $bill;
                    }
                    $current->save(['result' => $result, 'reason' => 'settlement_failed']);
                }
                return $current;
            });
        }
    }
}
