<?php

declare(strict_types=1);

namespace app\common\service\merchant;

use app\common\enum\AdminTerminalEnum;
use app\common\model\dept\TenantDept;
use app\common\model\tenant\Tenant;
use app\common\service\app\DefaultAppService;
use app\common\service\tenant\TenantUrlService;
use app\platformapi\logic\setting\pay\PayConfigLogic;
use app\platformapi\logic\setting\pay\PayWayLogic;
use app\platformapi\logic\tenant\TenantAdminLogic;
use app\platformapi\logic\tenant\TenantLogic;
use app\platformapi\logic\tenant\TenantSystemMenuLogic;
use app\tenantapi\logic\article\ArticleLogic;
use app\tenantapi\logic\decorate\DecorateDataLogic;
use app\tenantapi\logic\notice\NoticeLogic;
use DomainException;
use think\db\exception\PDOException;
use think\facade\Db;

final class InviteCodeService
{
    private const TABLE = 'tenant_invite_code';
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const MAX_BATCH_SIZE = 1000;

    public static function generate(int $adminId, array $input): array
    {
        $count = self::positiveId($input['quantity'] ?? null, '请输入 1 至 1000 的整数');
        if ($count > self::MAX_BATCH_SIZE) {
            throw new DomainException('请输入 1 至 1000 的整数');
        }
        $tenantId = isset($input['tenant_id'])
            ? self::positiveId($input['tenant_id'], '请选择有效租户')
            : null;
        $batchNo = 'INV' . date('YmdHis') . strtoupper(bin2hex(random_bytes(8)));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $codes = [];
            while (count($codes) < $count) {
                $code = '';
                for ($position = 0; $position < 16; $position++) {
                    $code .= self::ALPHABET[random_int(0, 31)];
                }
                $codes[$code] = $code;
            }
            sort($codes, SORT_STRING);

            try {
                Db::transaction(static function () use ($codes, $batchNo, $adminId, $tenantId): void {
                    if ($tenantId !== null) {
                        self::lockTenant($tenantId);
                    }
                    $now = time();
                    $assignment = self::assignment($tenantId, $adminId, $now);
                    $rows = array_map(static fn (string $code): array => $assignment + [
                        'code' => $code,
                        'batch_no' => $batchNo,
                        'created_admin_id' => $adminId,
                        'create_time' => $now,
                    ], $codes);
                    foreach (array_chunk($rows, 250) as $chunk) {
                        Db::name(self::TABLE)->insertAll($chunk);
                    }
                });
                return ['batch_no' => $batchNo, 'quantity' => $count];
            } catch (PDOException $error) {
                $driverCode = $error->getData()['PDO Error Info']['Driver Error Code'] ?? null;
                if (!in_array((int) $driverCode, [1062, 1213], true)) {
                    throw $error;
                }
            }
        }
        throw new DomainException('生成邀请码失败，请重试');
    }

    public static function assignTenant(int $adminId, array $input): array
    {
        $ids = $input['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_BATCH_SIZE) {
            throw new DomainException('请选择 1 至 1000 个邀请码');
        }
        $ids = array_values(array_unique(array_map(
            static fn ($id): int => self::positiveId($id, '邀请码 ID 无效'),
            $ids
        )));
        $tenantId = self::positiveId($input['tenant_id'] ?? null, '请选择租户');

        return Db::transaction(static function () use ($ids, $tenantId, $adminId): array {
            self::lockTenant($tenantId);
            $updated = Db::name(self::TABLE)->whereIn('id', $ids)->whereNull('tenant_id')
                ->update(self::assignment($tenantId, $adminId, time()));
            if ($updated !== count($ids)) {
                throw new DomainException('部分邀请码不存在或已分配，请刷新后重试');
            }
            return ['quantity' => $updated];
        });
    }

    public static function adminLists(array $input): array
    {
        $query = Db::name(self::TABLE);
        self::applyFilters($query, $input);
        $status = $input['status'] ?? '';
        if ($status === 'platform_stock') {
            $query->whereNull('tenant_id');
        } elseif ($status === 'assigned') {
            $query->whereNotNull('tenant_id')->whereNull('used_tenant_id');
        } elseif ($status === 'used') {
            $query->whereNotNull('used_tenant_id');
        }

        $result = self::paginate($query, $input);
        $result['lists'] = self::withUsageDetails($result['lists']);
        return $result;
    }

    private static function withUsageDetails(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ownerIds = array_filter(array_column($rows, 'tenant_id'));
        $childIds = array_filter(array_column($rows, 'used_tenant_id'));
        $tenantIds = array_unique(array_merge($ownerIds, $childIds));
        $tenants = $tenantIds === [] ? [] : Db::name('tenant')
            ->whereIn('id', $tenantIds)->column('id,name,sn,tactics', 'id');
        $childAccounts = $childIds === [] ? [] : Db::name('tenant_admin')
            ->whereIn('tenant_id', array_unique($childIds))->where('root', 1)
            ->whereNull('delete_time')->column('account', 'tenant_id');

        $operators = [];
        foreach ($rows as $row) {
            if ($row['used_admin_id'] !== null) {
                $operators[(int) $row['tenant_id']][] = (int) $row['used_admin_id'];
            }
        }
        foreach ($operators as $ownerId => $adminIds) {
            $owner = $tenants[$ownerId] ?? null;
            $table = 'tenant_admin';
            if ((int) ($owner['tactics'] ?? 0) === 1) {
                $sn = (string) $owner['sn'];
                if (!preg_match('/\A[A-Za-z0-9_]+\z/', $sn)) {
                    $operators[$ownerId] = [];
                    continue;
                }
                $table .= '_' . $sn;
            }
            $operators[$ownerId] = Db::name($table)->where('tenant_id', $ownerId)
                ->whereIn('id', array_unique($adminIds))->column('account', 'id');
        }

        foreach ($rows as &$row) {
            $ownerId = (int) $row['tenant_id'];
            $childId = (int) $row['used_tenant_id'];
            $row['status'] = $childId > 0 ? 'used' : ($ownerId > 0 ? 'assigned' : 'platform_stock');
            $row['tenant_name'] = $tenants[$ownerId]['name'] ?? null;
            $row['used_admin_account'] = $operators[$ownerId][(int) $row['used_admin_id']] ?? null;
            $row['used_tenant_name'] = $tenants[$childId]['name'] ?? null;
            $row['used_tenant_admin_account'] = $childAccounts[$childId] ?? null;
        }
        return $rows;
    }

    public static function tenantLists(int $tenantId, array $input): array
    {
        if ($tenantId <= 0) {
            throw new DomainException('租户上下文无效');
        }

        // Invite inventory is shared even for tenants with separate business tables.
        $query = Db::name(self::TABLE)->where('tenant_id', $tenantId)
            ->field('id,code,batch_no,tenant_assigned_at,used_at,used_tenant_id');
        self::applyFilters($query, $input);
        return self::paginate($query, $input);
    }

    public static function createTenant(int $ownerId, int $adminId, array $input): array
    {
        if ($ownerId <= 0 || $adminId <= 0) {
            throw new DomainException('租户上下文无效');
        }
        $inviteId = self::positiveId($input['invite_id'] ?? null, '请选择邀请码');
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $account = is_string($input['account'] ?? null) ? trim($input['account']) : '';
        $password = $input['password'] ?? null;
        if ($name === '' || mb_strlen($name) > 50) {
            throw new DomainException('请输入 1 至 50 个字符的租户名称');
        }
        if (!preg_match('/\A[A-Za-z0-9_]{4,30}\z/', $account)) {
            throw new DomainException('管理员账号须为 4 至 30 位字母、数字或下划线');
        }
        if (!is_string($password) || strlen($password) < 8 || strlen($password) > 64 || trim($password) === '') {
            throw new DomainException('管理员密码须为 8 至 64 字节');
        }

        return Db::transaction(static function () use ($ownerId, $adminId, $inviteId, $name, $account, $password): array {
            $invite = Db::name(self::TABLE)->where(['id' => $inviteId, 'tenant_id' => $ownerId])
                ->whereNull('used_tenant_id')->lock(true)->find();
            if (!$invite) {
                throw new DomainException('邀请码不可用或已使用，请刷新后重试');
            }

            $tenant = self::provisionTenant($ownerId, $name, $account, $password);
            $now = time();
            $updated = Db::name(self::TABLE)->where(['id' => $inviteId, 'tenant_id' => $ownerId])
                ->whereNull('used_tenant_id')->update([
                    'used_tenant_id' => $tenant['id'],
                    'used_admin_id' => $adminId,
                    'used_at' => $now,
                    'update_time' => $now,
                ]);
            if ($updated !== 1) {
                throw new DomainException('邀请码不可用或已使用，请刷新后重试');
            }
            return $tenant;
        });
    }

    private static function provisionTenant(int $ownerId, string $name, string $account, string $password): array
    {
        // Provision into shared tables with the same model context as platform tenant creation.
        $request = request();
        $source = $request->source;
        $tenantId = $request->tenantId;
        $request->source = AdminTerminalEnum::PLATFORM;
        $request->tenantId = null;
        try {
            $tenant = TenantLogic::add([
                'name' => $name,
                'avatar' => '',
                'tel' => '',
                'source_tenant_id' => $ownerId,
                'parent_tenant_id' => $ownerId,
                'tactics' => 0,
            ], requireAlias: false);
            $id = (int) $tenant['id'];
            $sn = (string) $tenant['sn'];

            ArticleLogic::initialization($id);
            $admin = TenantAdminLogic::initialization($id, $sn, ['account' => $account, 'password' => $password]);
            TenantDept::initialization($id, $admin['id']);
            TenantSystemMenuLogic::initialization($id);
            PayConfigLogic::initialization($id);
            PayWayLogic::initialization($id);
            Db::name('tenant_pay_config')->where('tenant_id', $id)->update(['config' => '{}']);
            Db::name('tenant_pay_way')->where('tenant_id', $id)->update(['status' => 0]);
            NoticeLogic::initialization($id);
            DecorateDataLogic::initialization($id);
            DefaultAppService::syncTenantDefaults($id, $sn);

            $links = TenantUrlService::links(['id' => $id, 'sn' => $sn, 'access_mode' => TenantUrlService::ACCESS_ID]);
            return ['id' => $id, 'admin_url' => $links['current']['admin']];
        } finally {
            $request->source = $source;
            $request->tenantId = $tenantId;
        }
    }

    private static function applyFilters(\think\db\Query $query, array $input): void
    {
        $code = $input['code'] ?? '';
        if ($code !== '') {
            $query->where('code', strtoupper(trim(is_string($code) ? $code : '')));
        }
        $batchNo = $input['batch_no'] ?? '';
        if (is_string($batchNo) && $batchNo !== '') {
            $query->where('batch_no', trim($batchNo));
        }
    }

    private static function paginate(\think\db\Query $query, array $input): array
    {
        $page = min(1000000, self::positiveId($input['page_no'] ?? 1, '页码无效'));
        $size = min(100, self::positiveId($input['page_size'] ?? 20, '每页数量无效'));
        $count = (clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $size)->select()->toArray();
        return ['count' => $count, 'lists' => $rows];
    }

    private static function lockTenant(int $tenantId): void
    {
        if (!Tenant::where(['id' => $tenantId, 'disable' => 0])->lock(true)->find()) {
            throw new DomainException('租户不存在或已停用');
        }
    }

    private static function assignment(?int $tenantId, int $adminId, int $now): array
    {
        return [
            'tenant_id' => $tenantId,
            'tenant_assigned_admin_id' => $tenantId === null ? null : $adminId,
            'tenant_assigned_at' => $tenantId === null ? null : $now,
            'update_time' => $now,
        ];
    }

    private static function positiveId(mixed $value, string $message): int
    {
        $number = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($number === false) {
            throw new DomainException($message);
        }
        return $number;
    }
}
