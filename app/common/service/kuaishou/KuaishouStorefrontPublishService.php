<?php

declare(strict_types=1);

namespace app\common\service\kuaishou;

use app\common\model\tenant\Tenant;
use app\common\service\publish_task\KuaishouTaskPublishService;
use app\common\service\publish_task\PublishTaskMaterialService;
use app\common\service\publish_task\PublishTaskShareContent;
use app\common\service\share\PlatformShareConfigService;
use app\common\service\share\ShareServiceException;
use app\common\service\tenant\TenantUrlService;
use app\common\service\wechat\WechatCredentialService;
use InvalidArgumentException;
use think\facade\Db;
use Throwable;

/** Anonymous storefront visits use a short-lived session, separate from employee task assignments. */
final class KuaishouStorefrontPublishService
{
    private const TABLE = 'storefront_kuaishou_session';
    private const SESSION_TTL = 1800;

    public static function prepare(array $context): array
    {
        $groups = $context['groups'];
        $materials = PublishTaskMaterialService::pickStorefrontMaterials(
            $context['tenant_id'], $context['user_id'], 'kuaishou', $groups
        );
        if ($materials === []) {
            throw new ShareServiceException(isset($groups['video']) ? '该入口的成片组暂无可投稿的视频' : '该入口的成片组暂无可投稿的图片');
        }
        if (!isset($materials['video'])) {
            return ['materials' => $materials];
        }
        $video = $materials['video'];
        $caption = PublishTaskShareContent::kuaishouCaption($materials, '门店视频');
        $now = time();
        $session = bin2hex(random_bytes(24));
        Db::name(self::TABLE)->where('tenant_id', $context['tenant_id'])->where('expires_at', '<', $now)->limit(50)->delete();
        Db::name(self::TABLE)->insert(self::scope($context) + [
            'session_hash' => hash('sha256', $session),
            'video_ref' => $video['ref'],
            'caption' => $caption,
            'expires_at' => $now + self::SESSION_TTL,
        ]);

        return ['video' => $video, 'publish_session' => $session, 'materials' => $materials, 'caption' => $caption];
    }

    public static function authorize(array $context, array $input): array
    {
        $row = self::session($context, $input);
        $tenant = Tenant::where('id', $context['tenant_id'])->findOrEmpty();
        $host = $tenant->isEmpty() ? '' : TenantUrlService::normalizeHost(
            TenantUrlService::links($tenant->getData())['subdomain']['pc']
        );
        if (!$host || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $host !== TenantUrlService::normalizeHost(request()->domain())) {
            throw new ShareServiceException('请使用门店所属的租户域名打开后重试');
        }

        [$config, $client] = self::client();
        $returnUrl = 'https://' . $host . '/pc/storefront/' . $context['store_id'] . '?tenant_id=' . $context['tenant_id'];
        $callback = KuaishouTaskPublishService::callbackOrigin();
        $redirect = $callback === '' ? $returnUrl : $callback . KuaishouTaskPublishService::CALLBACK_PATH;
        $state = bin2hex(random_bytes(24));
        $updated = self::query($context, $row)->whereIn('status', ['prepared', 'awaiting', 'authorized'])
            ->update([
                'status' => 'awaiting',
                'oauth_state_hash' => hash('sha256', $state),
                'return_url' => $returnUrl,
                'app_id' => $config['app_id'],
                'ticket_hash' => '',
                'credential' => '',
                'expires_at' => time() + self::SESSION_TTL,
            ]);
        if (!$updated) {
            throw new ShareServiceException('快手发布会话状态已变化，请重新打开投稿');
        }

        return ['authorize_url' => $client->authorizeUrl($redirect, $state)];
    }

    /** The shared callback can return only to the verified tenant host stored during authorization. */
    public static function callbackReturnUrl(string $state): ?string
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $state)) {
            return null;
        }
        $url = Db::name(self::TABLE)->master()->where('oauth_state_hash', hash('sha256', $state))
            ->where('status', 'awaiting')->where('expires_at', '>', time())->value('return_url');

        return is_string($url) && $url !== '' ? $url : null;
    }

    public static function account(array $context, array $input): array
    {
        $row = self::session($context, $input);
        $stateHash = self::secretHash($input['state'] ?? null);
        $code = $input['code'] ?? null;
        if (!is_string($code) || $code === '' || strlen($code) > 512) {
            throw new InvalidArgumentException('快手授权码无效，请重新授权');
        }
        [$config, $client] = self::client();
        $video = self::video($context, $row['video_ref']);
        $claimed = self::query($context, $row)
            ->where(['status' => 'awaiting', 'oauth_state_hash' => $stateHash, 'app_id' => $config['app_id']])
            ->update([
                'status' => 'authenticating',
                'oauth_state_hash' => null,
                'return_url' => '',
                'expires_at' => time() + self::SESSION_TTL,
            ]);
        if (!$claimed) {
            throw new ShareServiceException('快手授权已失效，请重新授权');
        }
        try {
            $account = $client->account($code);
            $credential = WechatCredentialService::encrypt($account['access_token']);
            if ($credential === '') {
                throw new ShareServiceException('无法保存快手授权，请重新授权');
            }
            $ticket = bin2hex(random_bytes(24));
            $authorized = self::query($context, $row)->where('status', 'authenticating')->update([
                'status' => 'authorized',
                'ticket_hash' => hash('sha256', $ticket),
                'credential' => $credential,
                'expires_at' => time() + self::SESSION_TTL,
            ]);
            if (!$authorized) {
                throw new ShareServiceException('快手发布会话已失效，请重新授权');
            }
        } catch (Throwable $e) {
            self::query($context, $row)->where('status', 'authenticating')->update(['status' => 'prepared']);
            throw $e;
        }

        return [
            'account_name' => $account['account_name'],
            'caption' => $row['caption'],
            'video' => $video,
            'publish_ticket' => $ticket,
        ];
    }

    public static function publish(array $context, array $input): array
    {
        if (($input['confirm'] ?? null) !== true) {
            throw new InvalidArgumentException('请先确认向已授权的快手账号发布视频');
        }
        $row = self::session($context, $input);
        $ticketHash = self::secretHash($input['publish_ticket'] ?? null);
        if (!hash_equals($row['ticket_hash'], $ticketHash)) {
            throw new ShareServiceException('快手授权已失效，请重新授权');
        }
        if ($row['status'] === 'accepted') {
            return ['photo_id' => $row['photo_id']];
        }
        if ($row['status'] === 'submitting') {
            throw new ShareServiceException('视频正在提交或结果待确认，请先检查快手作品列表');
        }

        [$config, $client] = self::client();
        $token = WechatCredentialService::decrypt($row['credential']);
        if ($row['status'] !== 'authorized' || $row['app_id'] !== $config['app_id'] || $token === '') {
            throw new ShareServiceException('快手授权已失效，请重新授权');
        }
        $video = self::video($context, $row['video_ref']);
        $claimed = self::query($context, $row)->where(['status' => 'authorized', 'ticket_hash' => $ticketHash])
            ->update(['status' => 'submitting', 'expires_at' => time() + self::SESSION_TTL]);
        if (!$claimed) {
            throw new ShareServiceException('快手发布状态已变化，请先检查快手作品列表');
        }
        try {
            $result = $client->publish($token, $video['url'], $row['caption']);
        } catch (KuaishouPublishUncertain) {
            self::query($context, $row)->where('status', 'submitting')->update(['credential' => '']);
            throw new ShareServiceException('快手未返回明确结果，请到快手作品列表核实，避免重复发布');
        } catch (Throwable $e) {
            self::query($context, $row)->where('status', 'submitting')->update(['status' => 'authorized']);
            throw $e;
        }
        self::query($context, $row)->where('status', 'submitting')->update([
            'status' => 'accepted',
            'photo_id' => $result['photo_id'],
            'credential' => '',
        ]);

        return $result;
    }

    private static function client(): array
    {
        $config = PlatformShareConfigService::runtime('kuaishou');
        return [$config, new KuaishouWebClient($config['app_id'], $config['app_secret'])];
    }

    private static function video(array $context, string $ref): array
    {
        $video = Db::transaction(static fn() => PublishTaskMaterialService::resolveStorefrontVideo(
            $context['tenant_id'], $context['user_id'], $context['groups']['video'], $ref
        ));
        if ($video === null) {
            throw new ShareServiceException('该视频已移出成片组或不可用，请重新选择');
        }
        return $video;
    }

    private static function session(array $context, array $input): array
    {
        $row = Db::name(self::TABLE)->master()->where(self::scope($context) + [
            'session_hash' => self::secretHash($input['publish_session'] ?? null),
        ])->where('expires_at', '>', time())->find();
        if (!$row) {
            throw new ShareServiceException('快手发布会话已失效，请重新打开投稿');
        }
        return $row;
    }

    private static function query(array $context, array $row)
    {
        return Db::name(self::TABLE)->where(self::scope($context) + ['id' => $row['id']])->where('expires_at', '>', time());
    }

    private static function scope(array $context): array
    {
        if (!isset($context['groups']['video'])) {
            throw new ShareServiceException('该门店入口当前配置为图片投稿，请重新打开投稿');
        }
        return [
            'tenant_id' => $context['tenant_id'], 'store_id' => $context['store_id'],
            'user_id' => $context['user_id'], 'group_id' => $context['groups']['video'],
        ];
    }

    private static function secretHash(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{48}$/D', $value)) {
            throw new InvalidArgumentException('快手发布参数无效，请重新打开投稿');
        }
        return hash('sha256', $value);
    }
}
