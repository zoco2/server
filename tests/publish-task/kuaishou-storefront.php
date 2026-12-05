<?php

declare(strict_types=1);

namespace think\facade {
    final class Db
    {
        public static array $rows = [];

        public static function name(string $table): SessionQuery
        {
            if ($table !== 'storefront_kuaishou_session') {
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
        public static function get(string $key): mixed { return null; }
    }
}

namespace app\common\model\tenant {
    final class Tenant
    {
        public static function where(string $key, int $id): self { return new self(); }
        public function findOrEmpty(): self { return $this; }
        public function isEmpty(): bool { return false; }
        public function getData(): array { return ['host' => 'tenant.example']; }
    }
}

namespace app\common\service\tenant {
    final class TenantUrlService
    {
        public static function links(array $data): array { return ['subdomain' => ['pc' => $data['host']]]; }
        public static function normalizeHost(string $value): string { return parse_url($value, PHP_URL_HOST) ?: $value; }
    }
}

namespace app\common\service\publish_task {
    final class PublishTaskMaterialService
    {
        public const VIDEO = ['ref' => 'upload:result:4', 'title' => '门店视频', 'url' => 'https://cdn.example/video.mp4'];
        public static bool $available = true;

        public static function pickStorefrontVideo(int $tenant, int $owner, int $group): array
        {
            if ([$tenant, $owner, $group] !== [1, 2, 7]) {
                throw new \LogicException('Picker received an unbound video group');
            }
            return self::VIDEO;
        }

        public static function resolveStorefrontVideo(int $tenant, int $owner, int $group, string $ref): ?array
        {
            return self::$available && $ref === self::VIDEO['ref'] ? self::pickStorefrontVideo($tenant, $owner, $group) : null;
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
    use think\facade\Db;

    foreach ([
        'share/ShareServiceException.php',
        'kuaishou/KuaishouPublishUncertain.php',
        'publish_task/KuaishouTaskPublishService.php',
        'kuaishou/KuaishouStorefrontPublishService.php',
    ] as $file) {
        require dirname(__DIR__, 2) . '/app/common/service/' . $file;
    }

    function request(): object
    {
        return new class {
            public function domain(): string { return 'https://tenant.example'; }
        };
    }

    function env(string $key, mixed $default = null): mixed
    {
        return $key === 'kuaishou.oauth_callback_origin' ? 'https://callback.example' : $default;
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

    function start(array $context): array
    {
        $prepared = Storefront::prepare($context);
        same(Materials::VIDEO, $prepared['video'], 'prepared video comes from the configured group');
        $session = ['publish_session' => $prepared['publish_session']];
        $authorization = Storefront::authorize($context, $session);
        parse_str(parse_url($authorization['authorize_url'], PHP_URL_QUERY), $query);
        same('https://callback.example/kuaishou/oauth/callback', $query['redirect'], 'shared registered callback');
        return $session + ['state' => $query['state'], 'code' => 'fixture-code'];
    }

    $context = ['tenant_id' => 1, 'store_id' => 42, 'user_id' => 2, 'group_id' => 7];
    $callback = start($context);
    $boundStore = ['store_id' => 99] + $context;
    fails(static fn() => Storefront::authorize($boundStore, $callback), '发布会话已失效');
    same(
        'https://tenant.example/pc/storefront/42?tenant_id=1&state=' . $callback['state'] . '&code=fixture-code',
        Task::callbackTarget($callback, 'callback.example'),
        'OAuth returns to the original store and preserves tenant query'
    );
    fails(static fn() => Storefront::account($context, ['state' => str_repeat('f', 48)] + $callback), '快手授权已失效');
    same(0, Client::$accountCalls, 'bad state must not redeem the code');

    $account = Storefront::account($context, $callback);
    same('验收快手账号', $account['account_name'], 'authorized account is shown before publishing');
    fails(static fn() => Storefront::account($context, $callback), '快手授权已失效');
    same(1, Client::$accountCalls, 'authorization code redeemed only once');

    $publish = ['publish_session' => $callback['publish_session'], 'publish_ticket' => $account['publish_ticket']];
    fails(static fn() => Storefront::publish($context, $publish), '请先确认');
    $publish['confirm'] = true;
    Materials::$available = false;
    fails(static fn() => Storefront::publish($context, $publish), '视频已移出成片组');
    same([], Client::$publishCalls, 'unavailable video never publishes');
    Materials::$available = true;
    same(['photo_id' => 'fixture-photo'], Storefront::publish($context, $publish), 'confirmed publish result');
    same(['photo_id' => 'fixture-photo'], Storefront::publish($context, $publish), 'accepted retry is idempotent');
    same([['fixture-token', Materials::VIDEO['url'], Materials::VIDEO['title']]], Client::$publishCalls, 'provider sees the authorized account and server-selected video once');
    same('', Db::$rows[0]['credential'], 'accepted publication erases the credential');

    $callback = start($context);
    $account = Storefront::account($context, $callback);
    $publish = ['publish_session' => $callback['publish_session'], 'publish_ticket' => $account['publish_ticket'], 'confirm' => true];
    Client::$uncertain = true;
    fails(static fn() => Storefront::publish($context, $publish), '未返回明确结果');
    fails(static fn() => Storefront::publish($context, $publish), '结果待确认');
    same(2, count(Client::$publishCalls), 'uncertain provider result blocks retry');

    echo "PASS storefront Kuaishou account authorization, material binding and confirmed publish\n";
}
