<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use WpOrg\Requests\Exception as RequestException;

final class ModelHubImageTestService
{
    use TracksImageTask;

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
                    $client->requireAvailableSize($provider, $model, $size);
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

    private static function owned(int $userId): \think\db\Query
    {
        if ($userId <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        // 测试页只恢复联调单，正式调用留在短剧业务入口。
        return ModelHubCall::where('user_id', $userId)->where('capability', 'image')
            ->whereRaw("JSON_EXTRACT(result, '$.store_menu') IS NULL AND JSON_EXTRACT(result, '$.minidrama_visual_image') IS NULL AND JSON_EXTRACT(result, '$.minidrama_role_image') IS NULL AND JSON_EXTRACT(result, '$.minidrama_product_image') IS NULL");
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
}
