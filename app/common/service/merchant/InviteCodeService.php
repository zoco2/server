<?php

declare(strict_types=1);

namespace app\common\service\merchant;

use app\common\model\tenant\Tenant;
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
            $query->whereNotNull('tenant_id');
        }

        ['count' => $count, 'lists' => $rows] = self::paginate($query, $input);
        foreach ($rows as &$row) {
            $row['status'] = $row['tenant_id'] === null ? 'platform_stock' : 'assigned';
        }
        return ['count' => $count, 'lists' => $rows];
    }

    public static function tenantLists(int $tenantId, array $input): array
    {
        if ($tenantId <= 0) {
            throw new DomainException('租户上下文无效');
        }

        // Invite inventory is shared even for tenants with separate business tables.
        $query = Db::name(self::TABLE)->where('tenant_id', $tenantId)
            ->field('id,code,batch_no,tenant_assigned_at');
        self::applyFilters($query, $input);
        return self::paginate($query, $input);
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
