<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use think\facade\Db;
use WpOrg\Requests\Exception as RequestException;

final class ModelHubImageTestService
{
    public static function submit(int $userId, string $requestId, string $provider, string $model, string $prompt, ?string $size): ModelHubCall
    {
        [$webhookId] = ModelHubMediaWebhook::config();
        $client = ModelHubImageClient::configured();
        // 旧测试页省略规格，沿用原请求摘要。显式选择的供应商与尺寸参与幂等校验。
        $selection = $size === null ? [] : ['provider' => $provider, 'size' => $size];
        [$call, $fresh] = ModelHubRuntimeService::reserveCall($userId, 'image-test:' . $requestId, [
            'capability' => 'image', 'model' => $model, 'estimated_units' => 1, 'parameters' => ['prompt' => $prompt] + $selection,
        ], ['request_id' => $requestId, 'image_status' => 'queued', 'provider' => $provider] + $selection,
            static function () use ($client, $provider, $model, $size): array {
                $spec = ['capability' => 'image', 'model' => $model, 'n' => 1];
                // 已受理的同一请求会先恢复原任务，因此规格下架也不影响已有记录。
                if ($size !== null) {
                    self::requireAvailableSize($client, $provider, $model, $size);
                    $spec['size'] = $size;
                }
                return $client->quote($provider, $spec);
            });
        if (!$fresh) {
            return self::refresh($call);
        }

        try {
            $receipt = $client->submit((string)$call['call_key'], $provider, $model, $prompt, $size, $webhookId);
        } catch (RequestException) {
            $receipt = ['image_status' => 'submission_unknown'];
        }
        return self::applyReceipt($call, $client, $receipt);
    }

    private static function requireAvailableSize(ModelHubImageClient $client, string $provider, string $model, string $size): void
    {
        foreach ($client->textImageModels() as $offer) {
            if ($offer['provider'] === $provider && $offer['model'] === $model && in_array($size, $offer['sizes'], true)) {
                return;
            }
        }
        throw new InvalidArgumentException('所选供应商、模型或生图分辨率当前不可用');
    }

    private static function owned(int $userId): \think\db\Query
    {
        if ($userId <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return ModelHubCall::where('user_id', $userId)->where('capability', 'image');
    }

    public static function status(?int $callId, int $userId): ModelHubCall
    {
        $query = self::owned($userId);
        $call = $callId === null ? $query->order('id', 'desc')->findOrEmpty() : $query->where('id', $callId)->findOrEmpty();
        if ($call->isEmpty()) {
            return $call;
        }
        // 已交付或正在对账的图片可能已保存较久，重新打开时取当前有效的签名链接。
        $refreshUrl = $call['status'] === 'settled' || ModelHubMediaSettlement::pending($call);
        $call = self::refresh($call);
        return $refreshUrl && $call['status'] === 'settled' ? self::refreshImageUrl($call) : $call;
    }

    private static function refreshImageUrl(ModelHubCall $call): ModelHubCall
    {
        $result = (array)$call['result'];
        $id = $result['gateway_image_task_id'] ?? '';
        if (($result['image_status'] ?? '') !== 'completed' || !ModelHubImageClient::isTaskId($id)) {
            return $call;
        }
        try {
            $receipt = ModelHubImageClient::configured()->status($id);
        } catch (RequestException | InvalidArgumentException) {
            return $call;
        }
        if (($receipt['image_status'] ?? '') === 'completed' && $receipt['model_hub_request_id'] === $result['model_hub_request_id']
            && $receipt['images'] !== ($result['images'] ?? [])) {
            $result['images'] = $receipt['images'];
            $call->save(['result' => $result]);
        }
        return $call;
    }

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
        if ($receipt === null && $id === '' && $call['status'] === 'running' && time() - (int)$call['create_time'] >= 60) {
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
