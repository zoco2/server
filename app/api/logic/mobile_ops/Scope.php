<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\facade\Db;
use think\db\Query;

/** 身份只能由验证过的会话恢复。0 表示当前商家本人，绝不由客户端指定。 */
final class Scope
{
    public readonly int $memberId;
    public readonly int $storeId;
    public readonly int $staffId;
    public readonly string $role;
    public readonly array $owner;
    public readonly array $bound;
    public readonly bool $ai;
    private static array $suffixes = [];

    public function __construct(
        public readonly int $tenant,
        public readonly int $user,
        public readonly int $brand,
        public readonly string $brandName,
        public readonly string $name,
        public readonly array $member,
    ) {
        $this->memberId = (int) ($member['id'] ?? 0);
        $this->storeId = (int) ($member['store_id'] ?? 0);
        $this->staffId = (int) ($member['staff_id'] ?? 0);
        $this->role = $member['role'] ?? 'brand';
        $this->ai = !$member || (bool) $member['ai'];
        $this->owner = ['tenant_id' => $tenant, 'user_id' => $user];
        $this->bound = $this->owner + ['brand_id' => $brand];
    }

    /** 与 MerchantProfileModel 的分表策略一致，分表不存在时不能退回公共表。 */
    public static function resetTenantCache(): void
    {
        self::$suffixes = [];
    }

    public static function table(int $tenant, string $table): string
    {
        if (!isset(self::$suffixes[$tenant])) {
            $t = Db::name('tenant')->where('id', $tenant)->whereNull('delete_time')->find();
            Problem::allow($t && !$t['disable'], '当前站点不可用');
            Problem::allow(preg_match('/^[A-Za-z0-9_-]+$/D', (string) $t['sn']));
            self::$suffixes[$tenant] = (int) $t['tactics'] === 1 ? '_' . $t['sn'] : '';
        }
        return $table . self::$suffixes[$tenant];
    }

    public static function tenantRows(int $tenant, string $table): Query
    {
        return Db::name(self::table($tenant, $table))->where('tenant_id', $tenant)->whereNull('delete_time');
    }

    public function merchant(string $table): Query
    {
        return self::tenantRows($this->tenant, 'merchant_' . $table)->where('user_id', $this->user);
    }

    public function rows(string $name): Query
    {
        return Db::name('mobile_' . $name)->where($this->bound);
    }

    public function stores(): Query
    {
        $q = $this->merchant('store')->where('brand_id', $this->brand);
        return $this->storeId ? $q->where('id', $this->storeId) : $q;
    }

    public function store(int $id, bool $lock = false): array
    {
        $s = $this->stores()->where('id', $id)->lock($lock)->find();
        Problem::allow($s, '门店不存在或无权限');
        return $s;
    }

    public function staff(): Query
    {
        $ids = $this->stores()->column('id');
        $q = $this->merchant('staff');
        if (!$ids) {
            return $q->whereRaw('1=0');
        }
        $q->whereIn('store_id', $ids);
        return $this->role === 'employee' ? $q->where('id', $this->staffId) : $q;
    }

    public function managers(): void
    {
        Problem::allow(in_array($this->role, ['brand', 'manager'], true), '仅总部和店长可以操作');
    }

    /** 与实际写入共用一个事务。并发重试在唯一索引上排队。 */
    public function once(string $action, string $key, array $body, callable $save): array
    {
        return Db::transaction(function () use ($action, $key, $body, $save) {
            $args = $this->bound + ['actor' => $this->memberId, 'action' => $action, 'request_key' => $key];
            $digest = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
            $table = Db::name('mobile_submission')->getTable();
            Db::execute(
                "INSERT INTO $table (tenant_id,user_id,brand_id,actor,action,request_key,digest,created_at)
                VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE request_key=request_key",
                [...array_values($args), $digest, time()],
            );
            $row = Db::name('mobile_submission')->where($args)->lock(true)->find();
            Problem::need($row && hash_equals($row['digest'], $digest), '提交内容已变化，请刷新后查看原操作结果');
            if ($row['result_id']) {
                return ['id' => (int) $row['result_id'], 'replay' => true];
            }
            $result = $save();
            Problem::need(!empty($result['id']), '保存结果无效');
            Db::name('mobile_submission')
                ->where($args)
                ->update(['result_id' => $result['id']]);
            return $result;
        });
    }

    public function audit(string $action, int $target = 0): void
    {
        Db::name('mobile_audit')->insert(
            $this->bound + [
                'actor' => $this->memberId,
                'action' => $action,
                'target' => $target,
                'created_at' => time(),
            ],
        );
    }

    public static function mask(string $phone): string
    {
        return preg_match('/^1\d{10}$/D', $phone) ? substr($phone, 0, 3) . ' **** ' . substr($phone, -4) : '未填写';
    }
}
