<?php

declare(strict_types=1);

namespace think\facade {
    final class Db
    {
        public static array $rows = [];

        public static function name(string $table): SessionQuery
        {
            if (!in_array($table, ['storefront_kuaishou_session', 'publish_task_material_assignment'], true)) {
                throw new \LogicException('Unexpected table ' . $table);
            }
            return new SessionQuery();
        }

        public static function transaction(callable $action): mixed
        {
            return $action();
        }
    }

    final class SessionQuery
    {
        private array $filters = [];

        public function master(): self { return $this; }
        public function limit(int $limit): self { return $this; }
        public function field(string $fields): self { return $this; }

        public function where(array|string $field, mixed ...$values): self
        {
            if (is_array($field)) {
                foreach ($field as $key => $value) {
                    $this->where($key, $value);
                }
                return $this;
            }
            $this->filters[] = static fn(array $row): bool => match (count($values) === 1 ? '=' : $values[0]) {
                '=' => $row[$field] === $values[0],
                '>' => $row[$field] > $values[1],
                '<' => $row[$field] < $values[1],
            };
            return $this;
        }

        public function whereIn(string $field, array $values): self
        {
            $this->filters[] = static fn(array $row): bool => in_array($row[$field], $values, true);
            return $this;
        }

        public function insert(array $data): int
        {
            Db::$rows[] = $data + [
                'id' => count(Db::$rows) + 1, 'status' => 'prepared', 'oauth_state_hash' => null,
                'return_url' => '', 'app_id' => '', 'credential' => '', 'ticket_hash' => '', 'photo_id' => '',
            ];
            return 1;
        }

        private function matching(): array
        {
            return array_filter(Db::$rows, function (array $row): bool {
                foreach ($this->filters as $filter) {
                    if (!$filter($row)) {
                        return false;
                    }
                }
                return true;
            });
        }

        public function find(): ?array { return array_values($this->matching())[0] ?? null; }
        public function value(string $field): mixed { return $this->find()[$field] ?? null; }
        public function delete(): int
        {
            $matching = $this->matching();
            Db::$rows = array_diff_key(Db::$rows, $matching);
            return count($matching);
        }

        public function update(array $data): int
        {
            $matching = $this->matching();
            foreach ($matching as $key => $row) {
                Db::$rows[$key] = $data + $row;
            }
            return count($matching);
        }
    }

    final class Cache
    {
        public static array $values = [];
        public static function get(string $key): mixed { return self::$values[$key] ?? null; }
        public static function set(string $key, array $record, int $seconds): bool
        {
            self::$values[$key] = $record;
            return true;
        }
    }

    final class Config
    {
        public static function get(string $key): string
        {
            return $key === 'project.http_host' ? 'example' : '';
        }
    }
}

namespace app\common\model\tenant {
    final class Tenant
    {
        public static function where(string $key, int $id): self { return new self(); }
        public function findOrEmpty(): self { return $this; }
        public function isEmpty(): bool { return false; }
        public function getData(): array
        {
            return ['id' => 1, 'sn' => 'tenant', 'access_mode' => 'alias', 'domain_alias_enable' => 0];
        }
    }
}

namespace app\common\service\merchant {
    final class NfcCodeService
    {
        public const PUBLIC_PAGE_PATH = '/platformapi/merchant.plate/page';

        public static function publicBinding(string $code): ?array
        {
            return match ($code) {
                'QXR32I' => ['tenant_id' => 1, 'store_id' => 42],
                'W88NE2' => ['tenant_id' => 1, 'store_id' => 25],
                'TEN2A1' => ['tenant_id' => 2, 'store_id' => 42],
                default => null,
            };
        }
    }
}

namespace app\common\service\tenant {
    final class TenantDomainAliasService
    {
        public static function getPrimaryAlias(array $tenant): string { return 'shop.example.net'; }
    }
}

namespace app\common\service\publish_task {
    final class PublishTaskMaterialService
    {
        public const VIDEO = ['ref' => 'upload:result:4', 'title' => '门店视频', 'url' => 'https://cdn.example/video.mp4'];
        public const IMAGE = ['ref' => 'upload:result:5', 'title' => '门店照片', 'url' => 'https://cdn.example/store.jpg'];
        public const COPY = ['ref' => 'merchant_copy:1', 'title' => '文案库标题', 'text' => '  门店投稿文案  '];
        public const TOPIC = ['ref' => 'merchant_topic:1', 'title' => '#门店标签', 'text' => '门店标签'];
        public static bool $available = true;

        public static function pickStorefrontMaterials(array $context, string $platform, mixed $pageClaim): array
        {
            if ([$context['tenant_id'], $context['user_id'], $platform] !== [1, 2, 'kuaishou']) {
                throw new \LogicException('Picker received an unbound storefront');
            }
            $groups = $context['groups'];
            if ($groups === ['finished_image' => 0]) {
                return ['finished_image' => self::IMAGE];
            }
            if ($groups !== ['video' => 7, 'copy' => 8, 'topic' => 9]) {
                throw new \LogicException('Picker received the wrong storefront groups');
            }
            return ['video' => self::VIDEO, 'copy' => self::COPY, 'topic' => self::TOPIC];
        }

        public static function resolveStorefrontVideo(int $tenant, int $owner, int $group, string $ref): ?array
        {
            if ([$tenant, $owner, $group] !== [1, 2, 7]) {
                throw new \LogicException('Video lookup received an unbound storefront group');
            }
            return self::$available && $ref === self::VIDEO['ref'] ? self::VIDEO : null;
        }
    }

    final class PublishTaskService
    {
        public static function kuaishouVideo(string $token): array
        {
            return ['tenant_id' => 1, 'user_id' => 2, 'run_id' => 4, 'staff_id' => 5];
        }
    }
}

namespace app\common\service\share {
    final class PlatformShareConfigService
    {
        public static function runtime(string $platform): array
        {
            return ['app_id' => 'fixture-app', 'app_secret' => 'fixture-secret'];
        }
    }
}

namespace app\common\service\wechat {
    final class WechatCredentialService
    {
        public static function encrypt(string $value): string { return 'encrypted:' . $value; }
        public static function decrypt(string $value): string { return substr($value, strlen('encrypted:')); }
    }
}

namespace app\common\service\kuaishou {
    final class KuaishouWebClient
    {
        public static int $accountCalls = 0;
        public static array $publishCalls = [];
        public static bool $uncertain = false;

        public function __construct(string $app, string $secret) {}

        public function authorizeUrl(string $redirect, string $state): string
        {
            return 'https://open.kuaishou.com/oauth?' . http_build_query(['redirect' => $redirect, 'state' => $state]);
        }

        public function account(string $code): array
        {
            self::$accountCalls++;
            return ['access_token' => 'fixture-token', 'account_name' => '验收快手账号'];
        }

        public function publish(string $token, string $url, string $caption): array
        {
            self::$publishCalls[] = [$token, $url, $caption];
            if (self::$uncertain) {
                throw new KuaishouPublishUncertain();
            }
            return ['photo_id' => 'fixture-photo'];
        }
    }
}

namespace {
    use app\common\service\kuaishou\KuaishouStorefrontPublishService as Storefront;
    use app\common\service\kuaishou\KuaishouWebClient as Client;
    use app\common\service\publish_task\KuaishouTaskPublishService as Task;
    use app\common\service\publish_task\PublishTaskMaterialService as Materials;
    use app\common\service\share\ShareServiceException;
    use think\facade\Cache;
    use think\facade\Db;

    foreach ([
        'share/ShareServiceException.php',
        'tenant/TenantUrlService.php',
        'kuaishou/KuaishouPublishUncertain.php',
        'publish_task/PublishTaskShareContent.php',
        'publish_task/KuaishouTaskPublishService.php',
        'kuaishou/KuaishouStorefrontPublishService.php',
    ] as $file) {
        require dirname(__DIR__, 2) . '/app/common/service/' . $file;
    }

    function request(): object
    {
        return new class {
            public function domain(): string { return $GLOBALS['requestDomain'] ?? 'https://tenant.example'; }
        };
    }

    function env(string $key, mixed $default = null): mixed
    {
        return match ($key) {
            'kuaishou.oauth_callback_origin' => 'https://callback.example',
            'NFC_PUBLIC_ORIGIN' => $GLOBALS['plateOrigin'] ?? $default,
            default => $default,
        };
    }

    function same(mixed $expected, mixed $actual, string $case): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($case . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    function fails(callable $action, string $message): void
    {
        try {
            $action();
        } catch (InvalidArgumentException | ShareServiceException $e) {
            same(true, str_contains($e->getMessage(), $message), 'failure reason');
            return;
        }
        throw new RuntimeException('Expected failure: ' . $message);
    }

    function start(array $context, string $host = 'tenant.example'): array
    {
        $prepared = Storefront::prepare($context);
        same(Materials::VIDEO, $prepared['video'], 'prepared video comes from the configured group');
        same(['video' => Materials::VIDEO, 'copy' => Materials::COPY, 'topic' => Materials::TOPIC],
            $prepared['materials'], 'configured copy and topic are shown with the prepared video');
        same('门店投稿文案 #门店标签', $prepared['caption'], 'video caption combines the server-selected copy and topic');
        $session = ['publish_session' => $prepared['publish_session']];
        $authorization = Storefront::authorize($context, $session);
        parse_str(parse_url($authorization['authorize_url'], PHP_URL_QUERY), $query);
        same('https://' . $host . '/pc/storefront/42?tenant_id=1', $query['redirect'], 'authorization returns directly to the originating tenant');
        return $session + ['state' => $query['state'], 'code' => 'fixture-code'];
    }

    $context = ['tenant_id' => 1, 'store_id' => 42, 'user_id' => 2, 'groups' => ['video' => 7, 'copy' => 8, 'topic' => 9]];
    $callback = start($context);
    same(7, Db::$rows[0]['group_id'], 'the OAuth session is bound to the current video group');
    same(false, array_key_exists('groups', Db::$rows[0]), 'group configuration is not written as a session column');
    $photoContext = ['groups' => ['finished_image' => 0]] + $context;
    same(['materials' => ['finished_image' => Materials::IMAGE]], Storefront::prepare($photoContext),
        'an image can be prepared without obtaining a video publishing session');
    same(1, count(Db::$rows), 'preparing an image does not create a server-side session');
    fails(static fn() => Storefront::authorize($photoContext, $callback), '当前配置为图片投稿');
    fails(static fn() => Storefront::account($photoContext, $callback), '当前配置为图片投稿');
    $boundStore = ['store_id' => 99] + $context;
    fails(static fn() => Storefront::authorize($boundStore, $callback), '发布会话已失效');
    $GLOBALS['requestDomain'] = 'https://unrelated.example';
    fails(static fn() => Storefront::authorize($context, $callback), '请使用门店所属的租户域名');
    unset($GLOBALS['requestDomain']);
    same('', Db::$rows[0]['return_url'], 'new storefront state has no relay target');
    fails(static fn() => Task::callbackTarget($callback, 'callback.example'), '快手授权已失效');
    Db::$rows[0]['return_url'] = 'https://tenant.example/pc/storefront/42?tenant_id=1';
    same(
        'https://tenant.example/pc/storefront/42?tenant_id=1&state=' . $callback['state'] . '&code=fixture-code',
        Task::callbackTarget($callback, 'callback.example'),
        'a legacy in-flight callback preserves the original storefront and tenant query'
    );
    Db::$rows[0]['return_url'] = '';
    fails(static fn() => Storefront::account($context, ['state' => str_repeat('f', 48)] + $callback), '快手授权已失效');
    same(0, Client::$accountCalls, 'bad state must not redeem the code');

    $account = Storefront::account($context, $callback);
    same('验收快手账号', $account['account_name'], 'authorized account is shown before publishing');
    same('门店投稿文案 #门店标签', $account['caption'], 'authorization restores the prepared caption');
    fails(static fn() => Storefront::account($context, $callback), '快手授权已失效');
    same(1, Client::$accountCalls, 'authorization code redeemed only once');

    $publish = ['publish_session' => $callback['publish_session'], 'publish_ticket' => $account['publish_ticket']];
    fails(static fn() => Storefront::publish($context, $publish), '请先确认');
    $publish['confirm'] = true;
    fails(static fn() => Storefront::publish($photoContext, $publish), '当前配置为图片投稿');
    Materials::$available = false;
    fails(static fn() => Storefront::publish($context, $publish), '视频已移出成片组');
    same([], Client::$publishCalls, 'unavailable video never publishes');
    Materials::$available = true;
    same(['photo_id' => 'fixture-photo'], Storefront::publish($context, $publish), 'confirmed publish result');
    same(['photo_id' => 'fixture-photo'], Storefront::publish($context, $publish), 'accepted retry is idempotent');
    same([['fixture-token', Materials::VIDEO['url'], '门店投稿文案 #门店标签']], Client::$publishCalls,
        'provider receives the authorized account, server-selected video and matching caption once');
    same('', Db::$rows[0]['credential'], 'accepted publication erases the credential');

    $GLOBALS['requestDomain'] = 'https://shop.example.net';
    $callback = start($context, 'shop.example.net');
    $account = Storefront::account($context, $callback);
    $publish = ['publish_session' => $callback['publish_session'], 'publish_ticket' => $account['publish_ticket'], 'confirm' => true];
    Client::$uncertain = true;
    fails(static fn() => Storefront::publish($context, $publish), '未返回明确结果');
    fails(static fn() => Storefront::publish($context, $publish), '结果待确认');
    same(2, count(Client::$publishCalls), 'uncertain provider result blocks retry');

    $GLOBALS['requestDomain'] = 'https://tenant.example';
    $session = ['publish_session' => Storefront::prepare($context)['publish_session']];
    foreach (['W88NE2', 'TEN2A1', 'MISS01'] as $otherPlate) {
        fails(static fn() => Storefront::authorize($context, $session + ['plate_code' => $otherPlate]), '码牌绑定信息无效');
    }
    $authorization = Storefront::authorize($context, $session + ['plate_code' => 'QXR32I']);
    parse_str(parse_url($authorization['authorize_url'], PHP_URL_QUERY), $params);
    same(
        'https://example/platformapi/merchant.plate/page?plate_code=QXR32I',
        $params['redirect'],
        'plate authorization defaults to the configured platform host'
    );
    $GLOBALS['plateOrigin'] = 'https://platform.example/';
    $authorization = Storefront::authorize($context, $session + ['plate_code' => 'QXR32I']);
    parse_str(parse_url($authorization['authorize_url'], PHP_URL_QUERY), $params);
    same(
        'https://platform.example/platformapi/merchant.plate/page?plate_code=QXR32I',
        $params['redirect'],
        'plate authorization returns directly to the platform public page, with a separate plate parameter'
    );
    $plateCallback = $session + ['state' => $params['state'], 'code' => 'fixture-code'];
    fails(static fn() => Task::callbackTarget($plateCallback, 'callback.example'), '快手授权已失效');
    same('验收快手账号', Storefront::account($context, $plateCallback)['account_name'], 'plate authorization uses the original tenant session');
    unset($GLOBALS['plateOrigin']);
    $GLOBALS['requestDomain'] = 'https://shop.example.net';

    Db::$rows = [['tenant_id' => 1, 'user_id' => 2, 'run_id' => 4, 'staff_id' => 5, 'platform' => 'kuaishou',
        'kuaishou_publish_status' => '', 'kuaishou_photo_id' => '']];
    $authorization = Task::authorize(['token' => 'task+token']);
    parse_str(parse_url($authorization['authorize_url'], PHP_URL_QUERY), $params);
    same('https://shop.example.net/page/publish-task/task%2Btoken', $params['redirect'], 'task authorization also uses the bound tenant alias');
    $stateRecord = Cache::$values['publish_task:kuaishou:state:' . $params['state']];
    same(false, array_key_exists('return_url', $stateRecord), 'new task state has no relay target');

    echo "PASS storefront Kuaishou account authorization, material binding and confirmed publish\n";
}
