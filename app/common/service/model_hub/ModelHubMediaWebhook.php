<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\AdminTerminalEnum;
use app\common\service\minidrama\MiniDramaRoleImages;
use app\common\service\minidrama\MiniDramaShotVideos;
use InvalidArgumentException;
use think\facade\Db;

final class ModelHubMediaWebhook
{
    /** @return array{string,string} */
    public static function config(): array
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
            [$registeredWebhookId, $secret] = self::config();
        } catch (InvalidArgumentException) {
            return false;
        }
        return $registeredWebhookId !== '' && $registeredWebhookId === $webhookId && strlen($body) <= 16 * 1024
            && preg_match('/\A[0-9]{1,11}\z/', $timestamp) === 1 && abs(time() - (int)$timestamp) <= 300
            && preg_match('/\A[a-f0-9]{64}\z/', $signature) === 1
            && hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature);
    }

    /** 验签后用调用键反查所属租户和用户。 */
    public static function dispatch(array $event): int
    {
        $state = $event['status'] ?? null;
        $eventId = $event['event_id'] ?? null;
        $key = $event['request_key'] ?? null;
        if (!is_string($eventId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,96}\z/', $eventId)
            || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/', $key)
            || !in_array($state, ['completed', 'failed'], true)) {
            return 400;
        }

        $type = $event['type'] ?? null;
        if ($type === 'image.' . $state && ModelHubImageClient::isTaskId($event['image_task_id'] ?? null)) {
            $capability = 'image';
        } elseif ($type === 'video.' . $state && ModelHubVideoClient::isVideoId($event['video_id'] ?? null)) {
            $capability = 'video';
        } else {
            return 400;
        }
        $owner = Db::name('model_hub_call')->where('call_key', $key)->where('capability', $capability)
            ->field('id,tenant_id,user_id,result')->find();
        if (!$owner) {
            return 404;
        }
        $request = request();
        $tenantId = $request->tenantId ?? null;
        $source = $request->source ?? null;
        $request->tenantId = (int)$owner['tenant_id'];
        $request->source = AdminTerminalEnum::USER;
        try {
            $result = json_decode((string)$owner['result'], true);
            if ($capability === 'image' && isset($result['store_menu']['store_id'])) {
                return ModelHubStoreMenu::notify((int)$owner['id'], (int)$owner['user_id'], $event);
            }
            if ($capability === 'image' && ($result['minidrama_visual_image'] ?? false) === true) {
                return \app\common\service\minidrama\MiniDramaVisualImages::notify((int)$owner['id'], (int)$owner['user_id'], $event);
            }
            if ($capability === 'image' && (($result['minidrama_role_image'] ?? false) === true
                || ($result['minidrama_product_image'] ?? false) === true)) {
                return MiniDramaRoleImages::notify((int)$owner['id'], (int)$owner['user_id'], $event);
            }
            if ($capability === 'video' && ($result['minidrama_shot_video'] ?? false) === true) {
                return MiniDramaShotVideos::notify((int)$owner['id'], (int)$owner['user_id'], $event);
            }
            if ($capability === 'video' && ($result['infinite_canvas_video'] ?? false) === true) {
                return CanvasVideoService::notify((int)$owner['id'], (int)$owner['user_id'], $event);
            }
            return $capability === 'image'
                ? ModelHubImageTestService::notify((int)$owner['id'], (int)$owner['user_id'], $event)
                : ModelHubVideoTestService::notify((int)$owner['id'], (int)$owner['user_id'], $event);
        } catch (InvalidArgumentException) {
            return 409;
        } finally {
            $request->tenantId = $tenantId;
            $request->source = $source;
        }
    }
}
