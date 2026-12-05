<?php

declare(strict_types=1);

namespace app\common\service\publish_task;

use app\common\service\share\ShareServiceException;
use think\facade\Cache;
use think\facade\Db;

/** Keep the visitor's selected media and text when official share parameters expire. */
final class StorefrontShareMaterials
{
    private const SESSION_TTL = 1800;

    /** @return array{materials:array,share_session?:string} */
    public static function prepare(array $context, string $platform, mixed $session): array
    {
        $groups = $context['groups'];
        $mediaType = isset($groups['video']) ? 'video' : 'finished_image';
        if ($session !== null) {
            if ($platform === 'kuaishou' || !is_string($session) || !preg_match('/^[a-f0-9]{48}$/D', $session)) {
                throw new ShareServiceException('投稿素材会话无效，请重新领取素材');
            }
            $saved = Cache::get(self::cacheKey($session));
            if (!is_array($saved) || ($saved['context'] ?? null) !== $context || ($saved['platform'] ?? null) !== $platform) {
                throw new ShareServiceException('投稿素材会话已失效，请重新领取素材');
            }

            $materials = $saved['materials'];
            $fresh = Db::transaction(static fn() => PublishTaskMaterialService::resolveStorefrontMedia(
                $context['tenant_id'], $context['user_id'], $mediaType, $groups[$mediaType], $materials[$mediaType]['ref']
            ));
            if ($fresh === null) {
                throw new ShareServiceException('选中的素材已不可用，请重新领取素材');
            }
            $materials[$mediaType]['url'] = $fresh['url'];
            return ['materials' => $materials, 'share_session' => $session];
        }

        $materials = PublishTaskMaterialService::pickStorefrontMaterials(
            $context['tenant_id'], $context['user_id'], $platform, $groups
        );
        if ($materials === []) {
            throw new ShareServiceException($mediaType === 'video' ? '该入口的成片组暂无可投稿的视频' : '该入口的成片组暂无可投稿的图片');
        }
        if ($platform === 'kuaishou') {
            return ['materials' => $materials];
        }

        $session = bin2hex(random_bytes(24));
        $snapshot = $materials;
        unset($snapshot[$mediaType]['url']);
        if (!Cache::set(self::cacheKey($session), ['context' => $context, 'platform' => $platform, 'materials' => $snapshot], self::SESSION_TTL)) {
            throw new ShareServiceException('暂时无法保存投稿素材，请重试');
        }

        return ['materials' => $materials, 'share_session' => $session];
    }

    private static function cacheKey(string $session): string
    {
        return 'storefront_share_materials:' . hash('sha256', $session);
    }
}
