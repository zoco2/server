<?php

namespace app\api\logic\merchant;

use app\common\model\merchant\MerchantStaff;
use app\common\model\wechat\WechatAuthorizer;
use app\common\service\brand\BrandCatalogService;
use app\common\service\ConfigService;
use app\common\service\SubmitLockService;
use app\common\service\wechat\OpenPlatformService;
use app\common\service\wechat\WeChatConfigService;
use think\cache\Driver;
use think\cache\driver\File;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use WpOrg\Requests\Requests;

/** Employee-to-official-account binding flow. */
class StaffWechatBindingLogic
{
    private const SCENE_PREFIX = 'merchant_staff_bind_';
    private const TOKEN_PREFIX = 'merchant.staff.bind.';
    private const ACCESS_TOKEN_PREFIX = 'merchant.staff.official_account.access_token.';
    private const QR_TTL = 600;

    private static function bindingCache(): Driver
    {
        $store = Cache::store();
        if (!$store instanceof File) {
            return $store;
        }

        $options = Cache::getStoreConfig(Cache::getDefaultDriver());
        if (!empty($options['path'])) {
            return $store;
        }
        // 默认文件缓存跟随应用的 runtime_path，发码 API 与公众号回调可能在不同目录。
        $options['path'] = root_path() . 'runtime/merchant-staff-bind/cache';
        return new File(app(), $options);
    }

    public static function createQrcode(int $staffId): array
    {
        $tenantId = (int)request()->tenantId;
        $staff = MerchantScope::query(MerchantStaff::class)->where('id', $staffId)->findOrEmpty();
        if ($staff->isEmpty()) {
            throw new \RuntimeException('员工不存在或无权限');
        }
        if (trim((string)$staff['openid']) !== '' || trim((string)$staff['appid']) !== '') {
            throw new \RuntimeException('该员工已绑定公众号');
        }
        $authorizerAppId = self::bindingOfficialAppId($tenantId);
        self::resolveBindTemplate($tenantId, false, $authorizerAppId);

        $token = bin2hex(random_bytes(16));
        $scene = self::SCENE_PREFIX . $token;
        $record = [
            'tenant_id' => $tenantId,
            'user_id' => (int)$staff['user_id'],
            'staff_id' => $staffId,
            'appid' => $authorizerAppId,
            'expires_at' => time() + self::QR_TTL,
        ];
        $qr = self::wechatRequest($tenantId, 'cgi-bin/qrcode/create', [
            'expire_seconds' => self::QR_TTL,
            'action_name' => 'QR_STR_SCENE',
            'action_info' => ['scene' => ['scene_str' => $scene]],
        ], 'merchant.staff.bind.qrcode', 'POST', $authorizerAppId);

        $ticket = trim((string)($qr['ticket'] ?? ''));
        if ($ticket === '') {
            throw new \RuntimeException('公众号未返回绑定二维码');
        }
        if (!self::bindingCache()->set(self::TOKEN_PREFIX . $token, $record, self::QR_TTL)) {
            throw new \RuntimeException('绑定二维码暂不可用，请重试');
        }
        Log::info('[merchant.staff.bind] issued ref=' . substr(hash('sha256', $token), 0, 12) . ' tenant_id=' . $tenantId);

        return [
            'qrcode_url' => 'https://mp.weixin.qq.com/cgi-bin/showqrcode?ticket=' . rawurlencode($ticket),
            'expire_seconds' => self::QR_TTL,
        ];
    }

    public static function platformTemplateStatus(): array
    {
        $config = WeChatConfigService::getOaConfig();
        $appId = (string)($config['app_id'] ?? '');
        return [
            'app_id' => $appId,
            'configured' => $appId !== '' && !empty($config['secret']),
            'template_id' => $appId === '' ? '' : self::platformTemplateId($appId),
        ];
    }

    public static function syncPlatformTemplate(string $expectedAppId): array
    {
        $lock = SubmitLockService::acquire('platform.official_account.staff_template');
        try {
            $config = WeChatConfigService::getOaConfig();
            $appId = (string)($config['app_id'] ?? '');
            if ($appId === '' || empty($config['secret'])) {
                throw new \RuntimeException('请先保存平台公众号 AppID 和 AppSecret');
            }
            if ($appId !== $expectedAppId) {
                throw new \RuntimeException('平台公众号已变更，请刷新后重试');
            }
            return self::resolveBindTemplate(0, true, $appId);
        } finally {
            SubmitLockService::release($lock);
        }
    }

    public static function testSend(int $staffId): array
    {
        $tenantId = (int)request()->tenantId;
        $staff = MerchantScope::query(MerchantStaff::class)->where('id', $staffId)->findOrEmpty();
        if ($staff->isEmpty()) {
            throw new \RuntimeException('员工不存在或无权限');
        }
        $appid = trim((string)$staff['appid']);
        $openid = trim((string)$staff['openid']);
        if ($appid === '' || $openid === '') {
            throw new \RuntimeException('请先绑定公众号');
        }
        self::sendBindNotice($tenantId, $appid, $openid, (string)$staff['name'], (int)$staff['store_id']);
        return ['sent' => true];
    }

    /**
     * Process only employee-binding subscribe/scan events. Null means the event is unrelated.
     */
    public static function handleCallback(?int $tenantId, string $appid, array $message): ?string
    {
        $event = strtolower(trim((string)($message['Event'] ?? '')));
        if (!in_array($event, ['subscribe', 'scan'], true)) {
            return null;
        }
        $eventKey = trim((string)($message['EventKey'] ?? ''));
        if ($event === 'subscribe' && str_starts_with($eventKey, 'qrscene_')) {
            $eventKey = substr($eventKey, 8);
        }
        if (!str_starts_with($eventKey, self::SCENE_PREFIX)) {
            return null;
        }

        $token = substr($eventKey, strlen(self::SCENE_PREFIX));
        $openid = trim((string)($message['FromUserName'] ?? ''));
        if ($openid === '' || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
            return '绑定二维码无效，请返回员工页面重新获取。';
        }

        $cacheKey = self::TOKEN_PREFIX . $token;
        $lock = null;
        try {
            $cache = self::bindingCache();
            if ($tenantId === null) {
                $binding = $cache->get($cacheKey);
                if (!is_array($binding)) {
                    return self::rejectBinding('cache_miss', $token);
                }
                $tenantId = (int)($binding['tenant_id'] ?? 0);
            }
            if ($tenantId <= 0) {
                return self::rejectBinding('tenant_mismatch', $token);
            }
            $lock = SubmitLockService::acquire('merchant.staff.bind', $tenantId, 0, true);
            // 等待锁期间二维码可能已经被消费。微信重复投递时只返回第一次的结果。
            $binding = $cache->get($cacheKey);
            if (!is_array($binding)) {
                return self::rejectBinding('cache_miss', $token);
            }
            if ((int)($binding['tenant_id'] ?? 0) !== $tenantId) {
                return self::rejectBinding('tenant_mismatch', $token);
            }
            if ($appid === '' || !hash_equals((string)($binding['appid'] ?? ''), $appid)) {
                return self::rejectBinding('appid_mismatch', $token);
            }
            if ((int)($binding['expires_at'] ?? 0) <= time()) {
                return self::rejectBinding('expired', $token);
            }
            $scanner = hash('sha256', $openid);
            if (isset($binding['scanner'])) {
                return hash_equals($binding['scanner'], $scanner)
                    ? $binding['reply'] : '该二维码已使用，请返回员工页面重新获取。';
            }

            [$reply, $staff] = self::bindEmployee($binding, $appid, $openid);
            self::rememberReply($cache, $cacheKey, $binding, $scanner, $reply);
            if ($staff === null) {
                return $reply;
            }
        } catch (\Throwable $e) {
            Log::error('[merchant.staff.bind] callback failed tenant_id=' . (int)$tenantId . ' type=' . get_class($e));
            return '绑定暂时未完成，请返回员工页面重试。';
        } finally {
            SubmitLockService::release($lock);
        }

        try {
            self::sendBindNotice($tenantId, $appid, $openid, (string)$staff['name'], (int)$staff['store_id']);
        } catch (\Throwable $e) {
            Log::error('[merchant.staff.bind] template notification failed tenant_id=' . $tenantId . ' staff_id=' . (int)$staff['id'] . ' type=' . get_class($e));
        }

        return '';
    }

    private static function rejectBinding(string $reason, string $token): string
    {
        Log::warning('[merchant.staff.bind] rejected reason=' . $reason . ' ref=' . substr(hash('sha256', $token), 0, 12));
        return '绑定二维码已失效，请返回员工页面重新获取。';
    }

    private static function rememberReply(Driver $cache, string $key, array $binding, string $scanner, string $reply): void
    {
        // 仅保留原有效期内的回执，不保留可再次绑定的员工信息。
        $receipt = [
            'tenant_id' => $binding['tenant_id'],
            'appid' => $binding['appid'],
            'expires_at' => $binding['expires_at'],
            'scanner' => $scanner,
            'reply' => $reply,
        ];
        try {
            if ($cache->set($key, $receipt, max(1, $binding['expires_at'] - time()))) {
                return;
            }
        } catch (\Throwable $e) {
            // 数据库事务已提交，缓存异常不能把绑定误报成失败。
        }
        Log::error('[merchant.staff.bind] result write failed tenant_id=' . $binding['tenant_id']);
        try {
            $cache->delete($key);
        } catch (\Throwable $e) {
            Log::error('[merchant.staff.bind] cleanup failed type=' . get_class($e));
        }
    }

    /** @return array{string, ?array} 只有本次新绑定的员工需要发送通知。 */
    private static function bindEmployee(array $binding, string $appid, string $openid): array
    {
        // 公众号回调没有商家登录上下文，按发码租户选择与员工列表相同的表。
        $tenantId = (int)$binding['tenant_id'];
        $table = BrandCatalogService::tenantTable('merchant_staff', $tenantId);
        return Db::transaction(static function () use ($table, $tenantId, $binding, $appid, $openid): array {
            $employees = Db::name($table)->where('tenant_id', $tenantId)->whereNull('delete_time');
            $target = (clone $employees)->where('id', (int)$binding['staff_id']);
            // 兼容切换版本前已发到共享缓存、尚未到期的二维码。
            if (isset($binding['user_id'])) {
                $target->where('user_id', (int)$binding['user_id']);
            }
            $staff = (clone $target)->lock(true)->find();
            if (!$staff) {
                return ['员工信息已变更，请返回员工页面重新获取。', null];
            }
            if (trim((string)$staff['appid']) !== '' || trim((string)$staff['openid']) !== '') {
                return ['该员工已绑定公众号，请勿重复绑定。', null];
            }
            if ($employees->where(['appid' => $appid, 'openid' => $openid])->lock(true)->find()) {
                return ['该微信已绑定员工，请勿重复绑定。', null];
            }
            if ($target->update(['appid' => $appid, 'openid' => $openid, 'update_time' => time()]) !== 1) {
                throw new \RuntimeException('员工绑定未写入');
            }
            return ['', $staff];
        });
    }

    private static function sendBindNotice(int $tenantId, string $appid, string $openid, string $staffName, int $storeId): void
    {
        $template = self::resolveBindTemplate($tenantId, false, $appid);
        $templateId = $template['template_id'];
        $fieldMap = $template['field_map'];
        $hasContentField = $template['has_content_field'];

        $storeName = (string)Db::name(BrandCatalogService::tenantTable('merchant_store', $tenantId))
            ->where('tenant_id', $tenantId)
            ->whereNull('delete_time')
            ->where('id', $storeId)
            ->value('name');
        if ($hasContentField) {
            $field = trim((string)$fieldMap['content']);
            $data = [$field => ['value' => '您已成功绑定公众号通知。']];
        } else {
            $data = [];
            foreach ([
                'first' => '员工公众号绑定成功',
                'task_name' => '公众号通知绑定',
                'audit_result' => '绑定成功',
                'audit_time' => date('Y-m-d H:i:s'),
                'staff_name' => $staffName,
                'store_name' => $storeName,
                'bind_time' => date('Y-m-d H:i:s'),
                'remark' => '您已成功绑定公众号通知。',
            ] as $source => $value) {
                $field = trim((string)($fieldMap[$source] ?? ''));
                if ($field !== '') {
                    $data[$field] = ['value' => mb_substr((string)$value, 0, 20)];
                }
            }
        }

        try {
            self::wechatRequest($tenantId, 'cgi-bin/message/template/send', [
                'touser' => $openid,
                'template_id' => $templateId,
                'data' => $data,
            ], 'merchant.staff.bind.template.send', 'POST', $appid);
        } catch (\Throwable $e) {
            if (!self::isTemplateInvalidMessage($e->getMessage())) {
                throw $e;
            }
            if (self::manualOfficialConfigForAppid($appid) !== []) {
                throw new \RuntimeException('平台公众号通知模板已失效，请联系平台管理员重新同步', 0, $e);
            }
            Log::warning('[merchant.staff.bind] invalid template_id tenant_id=' . $tenantId . ' template_id=' . $templateId . ' error=' . $e->getMessage());
            $template = self::resolveBindTemplate($tenantId, true, $appid);
            self::wechatRequest($tenantId, 'cgi-bin/message/template/send', [
                'touser' => $openid,
                'template_id' => $template['template_id'],
                'data' => $data,
            ], 'merchant.staff.bind.template.send.retry', 'POST', $appid);
        }
    }

    /** 使用员工「测试发送」的模板发送任务内容。 */
    public static function sendTaskNotice(int $tenantId, string $openid, ?string $appid, string $content, ?string $url): void
    {
        if ($appid === null) {
            $appid = self::authorizedOfficialAppId($tenantId) ?: self::bindingOfficialAppId($tenantId);
        }
        $template = self::resolveBindTemplate($tenantId, false, $appid, true);
        $values = $template['has_content_field'] ? ['content' => $content] : [
            'first' => '任务发布提醒',
            'task_name' => $content,
            'audit_result' => '待执行',
            'audit_time' => date('Y-m-d H:i:s'),
            'remark' => $content,
        ];
        $data = [];
        foreach ($values as $source => $value) {
            $field = trim((string)($template['field_map'][$source] ?? ''));
            if ($field !== '') {
                $data[$field] = ['value' => $source === 'content' ? $value : mb_substr($value, 0, 20)];
            }
        }
        $payload = [
            'touser' => $openid,
            'template_id' => $template['template_id'],
            'data' => $data,
        ];
        if ($url !== null) {
            $payload['url'] = $url;
        }
        $result = self::wechatRequest($tenantId, 'cgi-bin/message/template/send', $payload, 'merchant.publish_task.template.send', 'POST', $appid);
        if (!isset($result['errcode'])) {
            throw new \RuntimeException('微信未返回模板通知发送结果');
        }
    }

    private static function resolveBindTemplate(int $tenantId, bool $forceSync = false, string $appid = '', bool $readOnly = false): array
    {
        $definition = (array)config('merchant.staff_bind_notice', []);
        $shortId = trim((string)($definition['template_short_id'] ?? ''));
        $keywords = array_values(array_filter(array_map('trim', (array)($definition['keyword_name_list'] ?? []))));
        $title = trim((string)($definition['title'] ?? ''));
        $fieldMap = (array)($definition['field_map'] ?? []);
        $hasContentField = !empty($fieldMap['content']);
        if ($title === '' || !self::hasNoticeFieldMap($fieldMap)) {
            throw new \RuntimeException('员工绑定模板尚未配置标题和字段映射');
        }

        $appid = trim($appid) !== '' ? trim($appid) : self::bindingOfficialAppId($tenantId);
        $usesPlatformAccount = self::manualOfficialConfigForAppid($appid) !== [];
        $syncingPlatformTemplate = $tenantId === 0 && $forceSync && $usesPlatformAccount;
        if ($usesPlatformAccount && !$syncingPlatformTemplate) {
            $templateId = self::platformTemplateId($appid);
            if ($templateId === '') {
                throw new \RuntimeException('请联系平台管理员同步公众号通知模板');
            }
            return [
                'template_id' => $templateId,
                'title' => $title,
                'field_map' => $fieldMap,
                'has_content_field' => $hasContentField,
            ];
        }

        $existing = self::wechatRequest(
            $tenantId,
            'cgi-bin/template/get_all_private_template',
            [],
            'merchant.staff.bind.template.list',
            'GET',
            $appid
        );
        $templates = (array)($existing['template_list'] ?? []);
        $savedTemplateIds = $forceSync ? [] : self::savedBindTemplateIds($tenantId, $appid);

        if (!$forceSync) {
            foreach ($savedTemplateIds as $savedTemplateId) {
                if ($savedTemplateId === '') {
                    continue;
                }
                foreach ($templates as $template) {
                    $templateTitle = trim((string)($template['title'] ?? ''));
                    if (hash_equals($savedTemplateId, trim((string)($template['template_id'] ?? ''))) && $templateTitle === $title) {
                        if (!$readOnly) {
                            self::saveBindTemplateId($tenantId, $appid, $savedTemplateId);
                        }
                        return [
                            'template_id' => $savedTemplateId,
                            'title' => $templateTitle,
                            'field_map' => $fieldMap,
                            'has_content_field' => $hasContentField,
                        ];
                    }
                }
                Log::warning('[merchant.staff.bind] saved template_id not found tenant_id=' . $tenantId . ' appid=' . $appid . ' template_id=' . $savedTemplateId);
            }
        }

        $templateId = '';
        foreach ($templates as $template) {
            if (trim((string)($template['title'] ?? '')) === $title) {
                $templateId = trim((string)($template['template_id'] ?? ''));
                break;
            }
        }

        if ($templateId === '') {
            if ($readOnly || $shortId === '' || $keywords === []) {
                throw new \RuntimeException('当前公众号未找到「' . $title . '」模板，请先在公众号后台添加后再同步通知模板');
            }
            $created = self::wechatRequest($tenantId, 'cgi-bin/template/api_add_template', [
                'template_id_short' => $shortId,
                'keyword_name_list' => $keywords,
            ], 'merchant.staff.bind.template.add', 'POST', $appid);
            $templateId = trim((string)($created['template_id'] ?? ''));
        }
        if ($templateId === '') {
            throw new \RuntimeException('微信未返回员工绑定模板 ID');
        }

        if ($syncingPlatformTemplate) {
            ConfigService::set('oa_setting', self::bindTemplateConfigName($appid), $templateId);
        } elseif (!$readOnly) {
            self::saveBindTemplateId($tenantId, $appid, $templateId);
        }
        return [
            'template_id' => $templateId,
            'title' => $title,
            'field_map' => $fieldMap,
            'has_content_field' => $hasContentField,
        ];
    }

    private static function hasNoticeFieldMap(array $fieldMap): bool
    {
        foreach ($fieldMap as $field) {
            if (trim((string)$field) !== '') {
                return true;
            }
        }
        return false;
    }

    private static function platformTemplateId(string $appId): string
    {
        return trim((string)ConfigService::get('oa_setting', self::bindTemplateConfigName($appId), ''));
    }

    private static function savedBindTemplateIds(int $tenantId, string $appid): array
    {
        $names = [self::bindTemplateConfigName($appid), 'staff_bind_template_id'];
        $values = [];
        foreach ($names as $name) {
            $values[] = trim((string)\app\common\model\TenantConfig::withoutGlobalScope()
                ->where(['tenant_id' => $tenantId, 'type' => 'merchant', 'name' => $name])
                ->value('value'));
        }
        return array_values(array_unique($values));
    }

    private static function saveBindTemplateId(int $tenantId, string $appid, string $templateId): void
    {
        foreach ([self::bindTemplateConfigName($appid), 'staff_bind_template_id'] as $name) {
            $query = ['tenant_id' => $tenantId, 'type' => 'merchant', 'name' => $name];
            $row = \app\common\model\TenantConfig::withoutGlobalScope()->where($query)->findOrEmpty();
            if ($row->isEmpty()) {
                \app\common\model\TenantConfig::create($query + ['value' => $templateId]);
                continue;
            }
            $row->save(['value' => $templateId]);
        }
    }

    private static function bindTemplateConfigName(string $appid): string
    {
        return 'staff_bind_tpl_' . substr(sha1($appid), 0, 16);
    }

    private static function isTemplateInvalidMessage(string $message): bool
    {
        $message = strtolower($message);
        return str_contains($message, 'invalid template_id')
            || (str_contains($message, 'template_id') && str_contains($message, 'invalid'))
            || (str_contains($message, '模板') && (str_contains($message, '无效') || str_contains($message, '不存在')));
    }

    private static function bindingOfficialAppId(int $tenantId): string
    {
        $config = WeChatConfigService::getOaConfig();
        if (!empty($config['app_id']) && !empty($config['secret'])) {
            return (string)$config['app_id'];
        }
        $authorizerAppId = self::authorizedOfficialAppId($tenantId);
        if ($authorizerAppId !== '') {
            return $authorizerAppId;
        }
        throw new \RuntimeException('请先在公众号配置中填写 AppID 和 AppSecret');
    }

    private static function authorizedOfficialAppId(int $tenantId): string
    {
        return (string)WechatAuthorizer::withoutGlobalScope()
            ->where(['tenant_id' => $tenantId, 'authorizer_type' => 'official', 'authorization_status' => 1])
            ->order('id desc')
            ->value('authorizer_appid');
    }

    private static function manualOfficialConfigForAppid(string $appid): array
    {
        $config = WeChatConfigService::getOaConfig();
        if (!empty($config['app_id']) && !empty($config['secret']) && hash_equals((string)$config['app_id'], $appid)) {
            return $config;
        }
        return [];
    }

    private static function wechatRequest(int $tenantId, string $path, array $payload, string $apiName, string $method = 'POST', string $appid = ''): array
    {
        $appid = trim($appid);
        if ($appid !== '') {
            $manualConfig = self::manualOfficialConfigForAppid($appid);
            if ($manualConfig !== []) {
                return self::manualWechatRequest($tenantId, $manualConfig, $path, $payload, $method, $apiName);
            }
            return OpenPlatformService::authorizerRequest($tenantId, 'official', $path, $payload, $apiName, $method, $appid);
        }

        $config = WeChatConfigService::getOaConfig();
        if (!empty($config['app_id']) && !empty($config['secret'])) {
            return self::manualWechatRequest($tenantId, $config, $path, $payload, $method, $apiName);
        }
        if (OpenPlatformService::hasAuthorizedOfficialAccount($tenantId)) {
            return OpenPlatformService::authorizerRequest($tenantId, 'official', $path, $payload, $apiName, $method);
        }
        throw new \RuntimeException('请先在公众号配置中填写 AppID 和 AppSecret');
    }

    private static function manualWechatRequest(int $tenantId, array $config, string $path, array $payload, string $method, string $apiName, bool $retried = false): array
    {
        $token = self::manualAccessToken($tenantId, $config);
        $query = ['access_token' => $token];
        $url = 'https://api.weixin.qq.com/' . ltrim($path, '/');
        try {
            if (strtoupper($method) === 'GET') {
                $response = Requests::get($url . '?' . http_build_query($query + $payload), [], ['timeout' => 15, 'connect_timeout' => 5]);
            } else {
                $response = Requests::post(
                    $url . '?' . http_build_query($query),
                    ['Content-Type' => 'application/json'],
                    json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    ['timeout' => 15, 'connect_timeout' => 5]
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[merchant.staff.bind] manual official account request failed api=' . $apiName . ' tenant_id=' . $tenantId . ' type=' . get_class($e));
            throw new \RuntimeException('微信接口请求失败，请稍后重试');
        }

        $result = json_decode((string)$response->body, true);
        if ($response->status_code !== 200 || !is_array($result)) {
            throw new \RuntimeException('微信接口响应异常，请稍后重试');
        }
        if (self::isAccessTokenInvalid($result) && !$retried) {
            Cache::delete(self::manualAccessTokenCacheKey($tenantId, $config));
            self::manualAccessToken($tenantId, $config, true);
            return self::manualWechatRequest($tenantId, $config, $path, $payload, $method, $apiName, true);
        }
        if ((int)($result['errcode'] ?? 0) !== 0) {
            throw new \RuntimeException('微信接口调用失败：' . (string)($result['errmsg'] ?? $result['errcode']), (int)$result['errcode']);
        }
        return $result;
    }

    private static function manualAccessToken(int $tenantId, array $config, bool $forceRefresh = false): string
    {
        $cacheKey = self::manualAccessTokenCacheKey($tenantId, $config);
        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        try {
            $response = Requests::post(
                'https://api.weixin.qq.com/cgi-bin/stable_token',
                ['Content-Type' => 'application/json'],
                json_encode([
                    'grant_type' => 'client_credential',
                    'appid' => (string)$config['app_id'],
                    'secret' => (string)$config['secret'],
                    'force_refresh' => $forceRefresh,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ['timeout' => 15, 'connect_timeout' => 5]
            );
        } catch (\Throwable $e) {
            Log::warning('[merchant.staff.bind] stable token request failed tenant_id=' . $tenantId . ' error=' . $e->getMessage());
            throw new \RuntimeException('公众号 access_token 获取失败，请稍后重试');
        }

        $result = json_decode((string)$response->body, true);
        if ($response->status_code !== 200 || !is_array($result)) {
            throw new \RuntimeException('公众号 access_token 响应异常，请稍后重试');
        }
        if ((int)($result['errcode'] ?? 0) !== 0) {
            throw new \RuntimeException('公众号 access_token 获取失败：' . (string)($result['errmsg'] ?? $result['errcode']));
        }
        $token = trim((string)($result['access_token'] ?? ''));
        if ($token === '') {
            throw new \RuntimeException('公众号 access_token 为空，请稍后重试');
        }
        Cache::set($cacheKey, $token, max(60, (int)($result['expires_in'] ?? 7200) - 300));
        return $token;
    }

    private static function manualAccessTokenCacheKey(int $tenantId, array $config): string
    {
        return self::ACCESS_TOKEN_PREFIX . $tenantId . '.' . sha1((string)($config['app_id'] ?? ''));
    }

    private static function isAccessTokenInvalid(array $result): bool
    {
        $code = (int)($result['errcode'] ?? 0);
        if (in_array($code, [40001, 40014, 42001], true)) {
            return true;
        }
        $message = strtolower((string)($result['errmsg'] ?? ''));
        if ($message === '' || !str_contains($message, 'access_token')) {
            return false;
        }
        return str_contains($message, 'invalid')
            || str_contains($message, 'not latest')
            || str_contains($message, 'expired')
            || str_contains($message, '不合法')
            || str_contains($message, '失效')
            || str_contains($message, '过期')
            || str_contains($message, '不是最新');
    }
}
