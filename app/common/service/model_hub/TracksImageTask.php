<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use think\facade\Db;
use WpOrg\Requests\Exception as RequestException;

/** 联调页与正式业务各自提供严格的 owned() 查询，复用原任务回查、回调和结算。 */
trait TracksImageTask
{
    private static function refresh(ModelHubCall $call): ModelHubCall
    {
        if (in_array($call['status'], ['settled', 'refunded'], true)) {
            return $call;
        }
        if (ModelHubMediaSettlement::pending($call)) {
            // 包括升级前已取得图片、只剩原始请求账单待查的调用。
            return ModelHubMediaSettlement::reconcile($call, ModelHubImageClient::configured());
        }
        $id = $call['result']['gateway_image_task_id'] ?? '';
        if (!isset($call['result']['image_status'])) {
            return $call;
        }
        $client = ModelHubImageClient::configured();
        try {
            $receipt = $id === '' ? $client->lookupByKey((string)$call['call_key']) : $client->status($id);
        } catch (RequestException) {
            $receipt = null;
        }
        if ($receipt === null && $id === '' && $call['status'] === 'running' && time() - (int)$call->getData('create_time') >= 60) {
            $receipt = ['image_status' => 'submission_unknown'];
        }
        return $receipt === null ? $call : self::applyReceipt($call, $client, $receipt);
    }

    /** 事件唤醒查询；确认结果、图片链接和原始计费请求号始终取网关任务。 */
    public static function notify(int $callId, int $userId, array $event): int
    {
        $call = self::owned($userId)->where('id', $callId)->findOrEmpty();
        $id = $event['image_task_id'];
        $result = (array)$call['result'];
        if ($call->isEmpty() || !isset($result['image_status'])
            || (isset($result['gateway_image_task_id']) && $result['gateway_image_task_id'] !== $id)) {
            return 409;
        }
        if (in_array($call['status'], ['settled', 'refunded'], true)) {
            return ($result['gateway_image_task_id'] ?? '') === $id && $result['image_status'] === $event['status'] ? 204 : 409;
        }
        $client = ModelHubImageClient::configured();
        try {
            $receipt = $client->status($id);
        } catch (RequestException) {
            return 503;
        }
        if ($receipt === null || $receipt['image_status'] !== $event['status']) {
            return 503;
        }
        $updated = self::applyReceipt($call, $client, $receipt);
        return in_array($updated['status'], ['settled', 'refunded'], true) ? 204 : 503;
    }

    private static function applyReceipt(ModelHubCall $call, ModelHubImageClient $client, array $receipt): ModelHubCall
    {
        $current = Db::transaction(static function () use ($call, $receipt): ModelHubCall {
            $current = self::owned((int)$call['user_id'])->where('id', (int)$call['id'])->lock(true)->findOrFail();
            $result = (array)$current['result'];
            $id = $result['gateway_image_task_id'] ?? '';
            if ($id !== '' && isset($receipt['gateway_image_task_id']) &&
                ($receipt['gateway_image_task_id'] !== $id || $receipt['model_hub_request_id'] !== $result['model_hub_request_id'])) {
                throw new InvalidArgumentException('网关图片任务号或计费请求号不匹配');
            }
            if (in_array($current['status'], ['settled', 'refunded'], true) || ModelHubMediaSettlement::pending($current)) {
                return $current;
            }
            // 查询和通知可能早于派单 HTTP 响应。迟到的响应不能冲掉已确认的任务 ID 或进度。
            $state = $receipt['image_status'];
            if (($id !== '' && !isset($receipt['gateway_image_task_id'])) ||
                (($result['image_status'] ?? '') === 'in_progress' && $state === 'queued')) {
                return $current;
            }
            $terminal = in_array($state, ['failed', 'completed'], true);
            $unknown = $state === 'submission_unknown';
            $current->save(['result' => array_replace($result, $receipt), 'status' => $terminal || $unknown ? 'needs_review' : 'running',
                'reason' => $terminal ? 'billing_pending' : ($unknown ? 'upstream_unknown' : '')]);
            return $current;
        });
        return ModelHubMediaSettlement::reconcile($current, $client);
    }
}
