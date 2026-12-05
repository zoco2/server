<?php

declare(strict_types=1);

namespace app\common\service\publish_task;

use app\common\model\tenant\Tenant;
use app\common\service\kuaishou\KuaishouWebClient;
use app\common\service\kuaishou\KuaishouPublishUncertain;
use app\common\service\kuaishou\KuaishouStorefrontPublishService;
use app\common\service\share\PlatformShareConfigService;
use app\common\service\share\ShareServiceException;
use app\common\service\tenant\TenantUrlService;
use app\common\service\wechat\WechatCredentialService;
use InvalidArgumentException;
use think\facade\Cache;
use think\facade\Db;
use Throwable;

final class KuaishouTaskPublishService
{
    public const CALLBACK_PATH = '/kuaishou/oauth/callback';
    private const ASSIGNMENTS = 'publish_task_material_assignment';
    private const SESSION_TTL = 600;

    public static function authorize(array $input): array
    {
        $token = self::input($input, 'token', 160);
        $video = PublishTaskService::kuaishouVideo($token);
        self::assertPending($video);
        $tenant = Tenant::where('id', $video['tenant_id'])->findOrEmpty();
        $host = $tenant->isEmpty() ? '' : TenantUrlService::normalizeHost(
            TenantUrlService::links($tenant->getData())['subdomain']['pc']
        );
        if (!$host || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $host !== TenantUrlService::normalizeHost(request()->domain())) {
            throw new ShareServiceException('请使用通知中的租户域名打开任务后重试');
        }

        $config = PlatformShareConfigService::runtime('kuaishou');
        $returnUrl = 'https://' . $host . '/page/publish-task/' . rawurlencode($token);
        $callbackOrigin = self::callbackOrigin();
        $redirect = $callbackOrigin === '' ? $returnUrl : $callbackOrigin . self::CALLBACK_PATH;
        $state = self::store('state', hash('sha256', $token), $config['app_id'],
            $callbackOrigin === '' ? [] : ['return_url' => $returnUrl]);
        $client = new KuaishouWebClient($config['app_id'], $config['app_secret']);
        return ['authorize_url' => $client->authorizeUrl($redirect, $state)];
    }

    /** Relay the provider callback to the task's verified tenant origin. */
    public static function callbackTarget(array $input, string $host): string
    {
        $origin = self::callbackOrigin();
        if ($origin === '' || $host !== parse_url($origin, PHP_URL_HOST)) {
            throw new InvalidArgumentException('快手回调域名无效');
        }

        $state = self::input($input, 'state', 64);
        $record = self::cached('state', $state);
        $returnUrl = $record['return_url'] ?? KuaishouStorefrontPublishService::callbackReturnUrl($state);
        if (!$returnUrl) {
            throw new InvalidArgumentException('快手授权已失效');
        }
        $code = $input['code'] ?? null;
        $params = ['state' => $state];
        if (is_string($code) && $code !== '' && strlen($code) <= 512) {
            $params['code'] = $code;
        } else {
            $params['error'] = 'authorization_failed';
        }
        return $returnUrl . (str_contains($returnUrl, '?') ? '&' : '?')
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public static function account(array $input): array
    {
        $token = self::input($input, 'token', 160);
        $state = self::input($input, 'state', 64);
        $code = self::input($input, 'code', 512);
        $video = PublishTaskService::kuaishouVideo($token);
        self::assertPending($video);
        $config = PlatformShareConfigService::runtime('kuaishou');
        $binding = hash('sha256', $token);
        self::read('state', $state, $binding, $config['app_id']);
        $client = new KuaishouWebClient($config['app_id'], $config['app_secret']);
        // The provider only permits redeeming an authorization code once.
        $account = $client->account($code);
        Cache::delete(self::cacheKey('state', $state));
        $encrypted = WechatCredentialService::encrypt($account['access_token']);
        if ($encrypted === '') {
            throw new ShareServiceException('无法保存快手授权，请稍后重试');
        }
        $ticket = self::store('ticket', $binding, $config['app_id'], ['credential' => $encrypted]);
        return [
            'account_name' => $account['account_name'],
            'caption' => $video['caption'],
            'materials' => $video['materials'],
            'publish_ticket' => $ticket,
        ];
    }

    public static function publish(array $input): array
    {
        if (($input['confirm'] ?? null) !== true) {
            throw new InvalidArgumentException('请先确认向已授权的快手账号发布视频');
        }
        $token = self::input($input, 'token', 160);
        $ticket = self::input($input, 'publish_ticket', 64);
        $video = PublishTaskService::kuaishouVideo($token);
        $config = PlatformShareConfigService::runtime('kuaishou');
        $saved = self::read('ticket', $ticket, hash('sha256', $token), $config['app_id']);
        $accessToken = WechatCredentialService::decrypt($saved['credential'] ?? null);
        if ($accessToken === '') {
            throw new ShareServiceException('快手授权已失效，请重新授权');
        }

        $scope = self::assignmentScope($video);
        $started = Db::name(self::ASSIGNMENTS)->where($scope)->where('kuaishou_publish_status', '')
            ->update(['kuaishou_publish_status' => 'submitting']);
        if (!$started) {
            self::assertPending($video);
            throw new ShareServiceException('快手任务发布状态已变化，请刷新后重试');
        }

        try {
            $client = new KuaishouWebClient($config['app_id'], $config['app_secret']);
            $result = $client->publish($accessToken, $video['materials']['video']['url'], $video['caption']);
        } catch (KuaishouPublishUncertain) {
            throw new ShareServiceException('快手未返回明确结果，请到快手作品列表核实，避免重复发布');
        } catch (Throwable $e) {
            Db::name(self::ASSIGNMENTS)->where($scope)->where('kuaishou_publish_status', 'submitting')
                ->update(['kuaishou_publish_status' => '']);
            throw $e;
        }

        Db::name(self::ASSIGNMENTS)->where($scope)->update([
            'kuaishou_publish_status' => 'accepted', 'kuaishou_photo_id' => $result['photo_id'],
        ]);
        Cache::delete(self::cacheKey('ticket', $ticket));
        return $result;
    }

    private static function assertPending(array $video): void
    {
        $assignment = Db::name(self::ASSIGNMENTS)->master()->where(self::assignmentScope($video))
            ->field('kuaishou_publish_status,kuaishou_photo_id')->find();
        if (!$assignment) {
            throw new InvalidArgumentException('请先领取快手素材');
        }
        if ($assignment['kuaishou_publish_status'] === 'accepted') {
            throw new ShareServiceException('本次任务已提交快手，请在快手作品列表查看审核状态');
        }
        if ($assignment['kuaishou_publish_status'] === 'submitting') {
            throw new ShareServiceException('本次任务正在提交或等待结果，请先检查快手作品列表');
        }
    }

    /** This table is accessed directly and must include the verified tenant and owner. */
    private static function assignmentScope(array $video): array
    {
        return array_intersect_key($video, array_flip(['tenant_id', 'user_id', 'run_id', 'staff_id']))
            + ['platform' => 'kuaishou'];
    }

    public static function callbackOrigin(): string
    {
        $origin = strtolower(rtrim(trim((string)env('kuaishou.oauth_callback_origin', '')), '/'));
        if ($origin !== '' && (!preg_match('#^https://[a-z0-9.-]+$#D', $origin)
            || !filter_var(substr($origin, 8), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new ShareServiceException('快手授权回调仅支持 HTTPS 域名');
        }
        return $origin;
    }

    private static function store(string $kind, string $binding, string $appId, array $data): string
    {
        $key = bin2hex(random_bytes(24));
        $record = ['binding' => $binding, 'app_id' => $appId] + $data;
        if (!Cache::set(self::cacheKey($kind, $key), $record, self::SESSION_TTL)) {
            throw new ShareServiceException('无法保存快手授权，请稍后重试');
        }
        return $key;
    }

    private static function read(string $kind, string $key, string $binding, string $appId): array
    {
        $record = self::cached($kind, $key);
        if ($record === [] || !hash_equals($record['binding'], $binding) || $record['app_id'] !== $appId) {
            throw new ShareServiceException('快手授权已失效，请重新授权');
        }
        return $record;
    }

    private static function cached(string $kind, string $key): array
    {
        $value = preg_match('/^[a-f0-9]{48}$/D', $key) ? Cache::get(self::cacheKey($kind, $key)) : null;
        return is_array($value) ? $value : [];
    }

    private static function cacheKey(string $kind, string $key): string
    {
        return 'publish_task:kuaishou:' . $kind . ':' . $key;
    }

    private static function input(array $input, string $key, int $maxLength): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || $value === '' || strlen($value) > $maxLength) {
            throw new InvalidArgumentException('快手发布参数无效，请重新打开任务');
        }
        return $value;
    }
}
