<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\service\app\AppAccessService;
use app\common\service\app\smart_clip\XhadminSmartClipProvider;
use app\common\service\geo\GeoDiagConfigService;
use app\common\service\membership\MembershipService;
use app\common\service\model_hub\ModelHubBillingClient;
use InvalidArgumentException;

/** 仅供客户端选择入口。每个业务接口仍独立校验租户、会员和资源归属。 */
final class WorkspaceCapabilities
{
    private const OPTIONAL_APPS = [
        'aigc_digital_human', 'aigc_image', 'aigc_micro_video',
        'aigc_pic_lipsync', 'image_human', 'smart_clip',
    ];

    public static function allowed(int $tenant, int $user, array $apps): array
    {
        if ($tenant < 1 || $user < 1) {
            throw new InvalidArgumentException('请先登录');
        }
        $enabled = array_intersect($apps, AppAccessService::enabledTenantAppCodes($tenant));
        $restricted = MembershipService::appsRequiringMembership($tenant, array_values($enabled));
        if (!$restricted) {
            return $enabled;
        }
        $subscribed = MembershipService::status($tenant, $user)['member_apps'] ?? [];
        return array_diff($enabled, array_diff($restricted, $subscribed));
    }

    public static function read(int $tenant, int $user): array
    {
        $allowed = self::allowed($tenant, $user, self::OPTIONAL_APPS);
        $apps = [];
        foreach (self::OPTIONAL_APPS as $code) {
            $apps[$code] = in_array($code, $allowed, true);
        }
        $hub = true;
        try {
            ModelHubBillingClient::configured();
        } catch (InvalidArgumentException) {
            $hub = false;
        }
        return [
            'apps' => $apps,
            'geo_diagnosis' => trim(GeoDiagConfigService::getPlatform()['api_key']) !== '',
            'smart_clip_templates' => $apps['smart_clip'] && (new XhadminSmartClipProvider())->templatesConfigured(),
            'video_catalog' => $hub,
            'library_mode' => 'workspace',
        ];
    }
}
