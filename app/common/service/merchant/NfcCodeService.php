<?php

declare(strict_types=1);

namespace app\common\service\merchant;

use app\common\enum\AdminTerminalEnum;
use app\common\model\merchant\NfcCode;
use app\common\model\merchant\MerchantStore;
use app\common\model\tenant\Tenant;
use app\common\model\user\User;
use app\common\service\tenant\TenantUrlService;
use DomainException;
use think\db\Query;
use think\db\Raw;
use think\db\exception\PDOException;

/**
 * 平台 NFC 库存服务，负责生成、查询和分配给指定租户。
 *
 * 编号生成沿用项目 SN 的“先查库判重”思路；批内集合去重减少无效写入，
 * 唯一索引处理查库后到写入前的并发竞争。所有库存操作通过 NfcCode 模型完成。
 */
final class NfcCodeService
{
    public const PUBLIC_PAGE_PATH = '/platformapi/merchant.plate/page';

    /** 统一使用大写，避免人工录入时大小写混淆；每个编号还必须同时含数字和字母。 */
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** 单次请求的业务上限，限制随机生成、查库和写入的工作量。 */
    private const MAX_BATCH_SIZE = 1000;

    /** 查询与插入每次最多处理 250 条，避免构造过大的 IN 条件或插入语句。 */
    private const QUERY_CHUNK_SIZE = 250;
    private const MAX_REMARK_LENGTH = 255;

    /** 平台库存与商家已绑定码牌共用公开地址，商家请求不能用租户域名兜底。 */
    public static function publicUrl(string $code): string
    {
        $origin = rtrim(trim((string)env('NFC_PUBLIC_ORIGIN', '')), '/');
        if ($origin === '') {
            $host = TenantUrlService::platformHosts()[0] ?? '';
            if ($host !== '') {
                $origin = 'https://' . $host;
            } elseif (AdminTerminalEnum::isPlatform()) {
                $origin = request()->domain();
            }
        }
        return $origin === '' ? '' : $origin . self::PUBLIC_PAGE_PATH . '?code=' . rawurlencode($code);
    }

    /**
     * 为一次平台操作生成一批码牌，任一写入分块失败都会回滚整批。
     *
     * @param int $adminId 当前登录的平台管理员 ID，由控制器提供
     * @param mixed $quantity 生成数量，允许整数或表单中的整数字符串，范围 1 至 1000
     * @param mixed $tenantId 可选目标租户，未传、NULL 或空字符串时保留为平台库存
     * @param mixed $remark 可选整批备注
     * @return array{batch_no: string, quantity: int, tenant_id: int|null} 批次、数量及实际租户归属
     * @throws DomainException 参数无效，或有限次数内仍无法生成成功
     * @throws PDOException 非唯一键冲突、非死锁的数据库异常，交由上层统一处理
     */
    public static function generate(int $adminId, mixed $quantity, mixed $tenantId = null, mixed $remark = ''): array
    {
        // 写库前完成参数校验，避免非法请求创建空批次或留下部分库存。
        self::positiveId($adminId, '缺少平台管理员');
        $count = self::positiveId($quantity, '请输入 1 至 1000 的整数');
        if ($count > self::MAX_BATCH_SIZE) {
            throw new DomainException('请输入 1 至 1000 的整数');
        }
        // 只把未填写视为不分配，零、负数及其他非法类型仍返回参数错误。
        $tenantId = $tenantId === null || $tenantId === '' ? null : self::positiveId($tenantId, '请选择有效租户');
        $remark = self::normalizeRemark($remark);

        // 批次号由 NFC + 当前日期时间 + 16 位随机十六进制字符组成，总长 33 位。
        // 同一次调用的重试继续使用此批次号，前端成功后可据此查询本次生成结果。
        $batchNo = 'NFC' . date('YmdHis') . strtoupper(bin2hex(random_bytes(8)));
        // 事务必须使用模型实际连接，保证后续模型写入参与同一个事务。
        $connection = NfcCode::query()->getConnection();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            // 重试时重新查库和补码，避开其他请求刚刚占用的编号。
            $codes = self::availableCodes($count);
            // 多个请求按相同编号顺序写入，有助于降低交叉获取唯一索引锁时的死锁概率。
            sort($codes, SORT_STRING);
            // 同批记录共享管理员和时间信息，方便追溯生成来源。
            $now = time();
            // 归属与生成记录一起写入，避免先生成、后分配失败留下半成品。
            $assignment = $tenantId === null ? [] : [
                'tenant_id' => $tenantId,
                'tenant_assigned_admin_id' => $adminId,
                'tenant_assigned_at' => $now,
            ];
            $rows = array_map(static fn (string $code): array => [
                'code' => $code,
                'batch_no' => $batchNo,
                'remark' => $remark,
                'created_admin_id' => $adminId,
                'create_time' => $now,
                'update_time' => $now,
            ] + $assignment, $codes);

            try {
                $connection->transaction(static function () use ($rows, $tenantId): void {
                    if ($tenantId !== null) {
                        self::lockAssignableTenant($tenantId);
                    }
                    foreach (array_chunk($rows, self::QUERY_CHUNK_SIZE) as $chunk) {
                        // 分块降低单条 SQL 的体积；strict 防止表结构不匹配时静默忽略字段。
                        // 所有分块都在外层事务内，只有全部插入完成才算生成成功。
                        NfcCode::query()->strict(true)->insertAll($chunk);
                    }
                });
                return ['batch_no' => $batchNo, 'quantity' => $count, 'tenant_id' => $tenantId, 'codes' => $codes];
            } catch (PDOException $error) {
                // 查库与插入之间存在并发窗口：1062 表示唯一键冲突，1213 表示死锁。
                // 事务已回滚，仅对这两类可重试异常重新生成，最多尝试五次。
                $driverCode = $error->getData()['PDO Error Info']['Driver Error Code'] ?? null;
                if (!in_array((int)$driverCode, [1062, 1213], true)) {
                    throw $error;
                }
            }
        }
        throw new DomainException('生成码牌失败，请重试');
    }

    public static function updateRemark(mixed $id, mixed $remark): array
    {
        if (!AdminTerminalEnum::isPlatform()) {
            self::requireTenantAdmin();
        }
        $id = self::positiveId($id, '码牌 ID 无效');
        $remark = self::normalizeRemark($remark);

        return NfcCode::query()->getConnection()->transaction(static function () use ($id, $remark): array {
            $card = NfcCode::where('id', $id)->field('remark')->lock(true)->find();
            if ($card === null) {
                throw new DomainException('码牌不存在或无权修改');
            }
            if ($card['remark'] !== $remark) {
                // 绑定时刻使用 update_time，编辑备注不改动绑定时间。
                NfcCode::where('id', $id)->update(['remark' => $remark]);
            }
            return ['id' => $id, 'remark' => $remark];
        });
    }

    /**
     * 收集数量足够且查库时未被占用的候选码，不在此方法中写入数据库。
     *
     * @param int $count 已由 generate 校验的目标数量
     * @return list<string> 批内唯一、符合格式且查库时不存在的编号
     * @throws DomainException 二十轮补码后仍未达到目标数量，防止极端情况下无限循环
     */
    private static function availableCodes(int $count): array
    {
        // 使用编号作为数组键，保存前面轮次中已通过数据库判重的结果。
        $codes = [];
        for ($round = 0; $round < 20 && count($codes) < $count; $round++) {
            $candidates = [];
            $needed = $count - count($codes);
            // 本轮最多尝试缺口数量的三倍，允许丢弃格式不符或重复的随机结果。
            for ($i = 0; $i < $needed * 3 && count($candidates) < $needed; $i++) {
                $code = '';
                for ($position = 0; $position < 6; $position++) {
                    $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
                }
                // 同时排除纯数字、纯字母和前面轮次的编号；候选集合键也会合并本轮重复值。
                if (self::validCode($code) && !isset($codes[$code])) {
                    $candidates[$code] = true;
                }
            }
            foreach (array_chunk(array_keys($candidates), self::QUERY_CHUNK_SIZE) as $chunk) {
                // 按批查询已存在的 code，取差集加入结果，下一轮只补剩余缺口。
                // 此处只是提前过滤，最终唯一性仍由数据库唯一索引保证。
                $existing = NfcCode::whereIn('code', $chunk)->column('code');
                foreach (array_diff($chunk, $existing) as $code) {
                    $codes[$code] = true;
                }
            }
        }
        if (count($codes) !== $count) {
            throw new DomainException('生成码牌失败，请减少数量后重试');
        }
        return array_keys($codes);
    }

    /**
     * 平台库存分页，支持编号、批次和租户分配状态筛选。
     *
     * @param array $input 请求查询参数：code、batch_no、tenant_id、user_id、remark、status、page_no、page_size
     * @return array{count: int, lists: array, page_no: int, page_size: int}
     * @throws DomainException 编号格式、页码或每页数量无效
     */
    public static function adminLists(array $input): array
    {
        $query = NfcCode::query();
        $code = $input['code'] ?? '';
        if ($code !== '') {
            $query->where('code', self::normalizeCode($code));
        }
        $batch = is_string($input['batch_no'] ?? null) ? trim($input['batch_no']) : '';
        if ($batch !== '') {
            $query->where('batch_no', $batch);
        }
        $tenantId = self::optionalFilterId($input['tenant_id'] ?? null, '租户 ID 无效');
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }
        $filterUserId = self::optionalFilterId($input['user_id'] ?? null, '用户 ID 无效');
        if ($filterUserId !== null) {
            self::filterPlatformOwner($query, $filterUserId, $tenantId);
        }
        self::filterRemark($query, $input['remark'] ?? null);
        // 状态由 tenant_id 是否为空推导，避免另存状态字段后与实际归属不一致。
        $status = $input['status'] ?? '';
        if ($status === 'unassigned') {
            $query->whereNull('tenant_id');
        } elseif ($status === 'assigned') {
            $query->whereNotNull('tenant_id');
        } elseif ($status !== '') {
            throw new DomainException('分配状态无效');
        }
        // 限制分页边界，单页最多 100 条，默认从第一页读取 20 条。
        $page = min(1000000, self::positiveId($input['page_no'] ?? 1, '页码无效'));
        $size = min(100, self::positiveId($input['page_size'] ?? 20, '每页数量无效'));
        $result = [
            // 克隆查询分别执行总数和分页，保证统计不带分页限制并复用同一组筛选条件。
            'count' => (clone $query)->count(),
            // 主键倒序展示最新记录，分配时间和归属供平台核对分配结果。
            'lists' => $query->field('id,code,batch_no,remark,created_admin_id,create_time,tenant_id,tenant_assigned_at,store_id,update_time')
                ->order('id', 'desc')->page($page, $size)->select()->toArray(),
            'page_no' => $page,
            'page_size' => $size,
        ];
        // 一次查询本页关联的租户名称，避免每行单独访问租户表。
        // 已删除租户不再提供名称，但保留库存上的租户 ID，防止历史归属丢失。
        $tenantIds = array_values(array_unique(array_filter(array_column($result['lists'], 'tenant_id'))));
        $names = $tenantIds === [] ? [] : Tenant::whereIn('id', $tenantIds)->column('name', 'id');
        $storeIds = array_unique(array_filter(array_column($result['lists'], 'store_id')));
        $stores = $storeIds === [] ? [] : MerchantStore::withoutGlobalScope(['tenantId'])
            ->withTrashed()->whereIn('tenant_id', $tenantIds)->whereIn('id', $storeIds)
            ->column('tenant_id,name,user_id', 'id');
        $userIds = array_unique(array_filter(array_column($stores, 'user_id')));
        $users = $userIds === [] ? [] : User::withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', $tenantIds)->whereIn('id', $userIds)
            ->column('tenant_id,nickname,account', 'id');

        foreach ($result['lists'] as &$row) {
            $row['tenant_name'] = $names[$row['tenant_id']] ?? '';
            $store = $stores[$row['store_id']] ?? null;
            if ($store !== null && ((int)$store['tenant_id'] !== (int)$row['tenant_id']
                || ($filterUserId !== null && (int)$store['user_id'] !== $filterUserId))) {
                $store = null;
            }
            $userId = $store['user_id'] ?? $filterUserId;
            $user = $users[$userId] ?? null;
            if ($user !== null && (int)$user['tenant_id'] !== (int)$row['tenant_id']) {
                $user = null;
            }
            $row['is_bound'] = (int)$row['store_id'] > 0;
            $row['store_name'] = $store['name'] ?? null;
            $row['bound_user_id'] = $userId;
            $row['bound_user_name'] = ($user['nickname'] ?? '') ?: ($user['account'] ?? null);
            $row['activated_at'] = $row['is_bound'] ? (int)$row['update_time'] : null;
            unset($row['update_time']);
        }
        unset($row);
        return $result;
    }

    /**
     * 批量把未分配码牌交给指定租户，整批操作成功或整批回滚。
     *
     * @param int $adminId 当前平台管理员，来自登录态
     * @param array $input ids 为 1 至 1000 个码牌主键，tenant_id 为目标租户
     * @return array{quantity: int} 本次实际分配的码牌数量，重复 ID 合并计算
     * @throws DomainException 参数无效、租户不可用，或任一码牌已被分配/不存在
     */
    public static function assignTenant(int $adminId, array $input): array
    {
        self::positiveId($adminId, '缺少平台管理员');
        $ids = self::selectedIds($input['ids'] ?? null);
        $tenantId = self::positiveId($input['tenant_id'] ?? null, '请选择租户');
        $connection = NfcCode::query()->getConnection();

        return $connection->transaction(static function () use ($adminId, $ids, $tenantId): array {
            self::lockAssignableTenant($tenantId);

            $now = time();
            // 条件更新同时检查“未分配”，并发请求不能覆盖先前成功写入的租户归属。
            // 若请求包含无效/已分配 ID，可能只更新部分行，下方数量检查会回滚全部修改。
            $updated = NfcCode::whereIn('id', $ids)->whereNull('tenant_id')->update([
                'tenant_id' => $tenantId,
                'tenant_assigned_admin_id' => $adminId,
                'tenant_assigned_at' => $now,
                'update_time' => $now,
            ]);
            if ($updated !== count($ids)) {
                throw new DomainException('部分码牌不存在或已分配，请刷新后重试');
            }
            return ['quantity' => $updated];
        });
    }

    /**
     * 在调用方事务中锁定有效目标租户，两种分配入口使用同一校验。
     * 沿用 Tenant 模型的软删除过滤，行锁防止校验后租户被同时停用或删除。
     *
     * @param int $tenantId 已校验为正整数的目标租户 ID
     * @throws DomainException 租户不存在、停用或已软删除，调用方事务会回滚
     */
    private static function lockAssignableTenant(int $tenantId): void
    {
        $tenant = Tenant::where(['id' => $tenantId, 'disable' => 0])->lock(true)->findOrEmpty();
        if ($tenant->isEmpty()) {
            throw new DomainException('租户不存在、已停用或已删除');
        }
    }

    /**
     * 查询分配弹窗中的有效租户选项，仅返回 ID 和名称。
     *
     * @param string $keyword 租户名称；纯正整数还会按租户 ID 匹配
     * @return array 最多 30 个选项，更多租户可通过输入名称或 ID 搜索
     */
    public static function tenantChoices(string $keyword = '', bool $forFilter = false): array
    {
        $keyword = trim($keyword);
        $query = Tenant::query();
        if ($forFilter) {
            $cards = NfcCode::whereNotNull('tenant_id')->field('tenant_id');
            $query->whereIn('id', new Raw($cards->buildSql(false)));
        } else {
            $query->where('disable', 0);
        }
        if ($keyword !== '') {
            $query->where(static function ($search) use ($keyword): void {
                $search->whereLike('name', '%' . $keyword . '%');
                // 只把有效整数加入 ID 分支，不对任意字符串执行隐式数值转换。
                $id = filter_var($keyword, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $search->whereOr('id', $id);
                }
            });
        }
        return $query->field('id,name')->order('id', 'desc')->limit(30)->select()->toArray();
    }

    /** 查询当前租户的码牌，按页查找绑定门店及其当前所属用户。 */
    public static function tenantLists(array $input): array
    {
        self::requireTenantAdmin();

        $code = $input['code'] ?? '';
        $code = $code === '' ? '' : self::normalizeCode($code);
        $batch = is_string($input['batch_no'] ?? null) ? trim($input['batch_no']) : '';
        $status = $input['status'] ?? '';
        if (!in_array($status, ['', 'bound', 'unbound'], true)) {
            throw new DomainException('绑定状态无效');
        }
        $page = min(1000000, self::positiveId($input['page_no'] ?? 1, '页码无效'));
        $size = min(100, self::positiveId($input['page_size'] ?? 20, '每页数量无效'));
        $userId = self::optionalFilterId($input['user_id'] ?? null, '用户 ID 无效');
        $stores = $userId === null ? null : MerchantStore::withTrashed()->where('user_id', $userId)->field('id')->buildSql(false);
        $remark = $input['remark'] ?? null;

        $filteredQuery = static function () use ($code, $batch, $status, $stores, $remark) {
            $query = NfcCode::query();
            if ($code !== '') {
                $query->where('code', $code);
            }
            if ($batch !== '') {
                $query->where('batch_no', $batch);
            }
            if ($stores !== null) {
                $query->whereIn('store_id', new Raw($stores));
            }
            self::filterRemark($query, $remark);
            if ($status === 'bound') {
                $query->whereNotNull('store_id');
            } elseif ($status === 'unbound') {
                $query->whereNull('store_id');
            }
            return $query;
        };

        $count = $filteredQuery()->count();
        $rows = $filteredQuery()->field('id,code,batch_no,remark,store_id,create_time,update_time')
            ->order('id', 'desc')->page($page, $size)->select()->toArray();

        $storeIds = array_unique(array_filter(array_column($rows, 'store_id')));
        $stores = $storeIds === [] ? [] : MerchantStore::withTrashed()->whereIn('id', $storeIds)
            ->column('name,user_id', 'id');

        $userIds = array_unique(array_filter(array_column($stores, 'user_id')));
        $users = $userIds === [] ? [] : User::whereIn('id', $userIds)->column('nickname,account', 'id');

        foreach ($rows as &$row) {
            $storeId = $row['store_id'];
            $store = $stores[$storeId] ?? [];
            $userId = $store['user_id'] ?? null;
            $user = $users[$userId] ?? [];

            $row['is_bound'] = $storeId !== null;
            $row['store_name'] = $store['name'] ?? null;
            $row['bound_user_id'] = $userId;
            $row['bound_user_name'] = ($user['nickname'] ?? '') ?: ($user['account'] ?? null);
            $row['public_url'] = self::publicUrl((string)$row['code']);
            $row['create_time'] = (int)$row['create_time'];
            $row['activated_at'] = $row['is_bound'] ? (int)$row['update_time'] : null;
            unset($row['update_time']);
        }
        unset($row);

        return ['count' => $count, 'lists' => $rows, 'page_no' => $page, 'page_size' => $size];
    }

    public static function userChoices(string $keyword): array
    {
        self::requireTenantAdmin();
        $cards = NfcCode::whereNotNull('store_id')->field('store_id')->buildSql(false);
        $stores = MerchantStore::withTrashed()->whereIn('id', new Raw($cards))->field('user_id')->buildSql(false);
        $query = User::whereIn('id', new Raw($stores));
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $query->where(static function ($match) use ($keyword): void {
                $match->whereLike('nickname|account|mobile', '%' . $keyword . '%');
                $id = filter_var($keyword, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $match->whereOr('id', $id);
                }
            });
        }
        return $query->field('id,nickname,account')->order('id', 'desc')->limit(30)->select()->toArray();
    }

    private static function requireTenantAdmin(): void
    {
        if (!AdminTerminalEnum::isTenant() || (int)(request()->tenantId ?? 0) <= 0) {
            throw new DomainException('缺少有效的租户');
        }
    }

    private static function filterPlatformOwner(Query $cards, int $userId, ?int $tenantId): void
    {
        $stores = MerchantStore::withoutGlobalScope(['tenantId']);
        $sharedTable = $stores->getTable();
        $splitTenants = Tenant::withTrashed()->where('tactics', 1);
        if ($tenantId !== null) {
            $splitTenants->where('id', $tenantId);
        } else {
            $boundTenants = NfcCode::whereNotNull('store_id')->field('tenant_id')->buildSql(false);
            $splitTenants->whereIn('id', new Raw($boundTenants));
        }
        $tables = [];
        $suffixes = $splitTenants->column('sn', 'id');
        $existingTables = $suffixes === [] ? [] : array_fill_keys($stores->getConnection()->getTables(), true);
        foreach ($suffixes as $id => $sn) {
            if (is_string($sn) && preg_match('/\A[A-Za-z0-9_]+\z/', $sn)) {
                $table = $sharedTable . '_' . $sn;
                if (isset($existingTables[$table])) {
                    $tables[$id] = $table;
                }
            }
        }
        $cardsTable = $cards->getTable();
        $cards->where(static function ($match) use ($cardsTable, $sharedTable, $tables, $userId): void {
            $match->whereExists(static function ($query) use ($cardsTable, $sharedTable, $tables, $userId): void {
                $query->table($sharedTable)->field('id')->where('user_id', $userId)
                    ->whereColumn('id', '=', $cardsTable . '.store_id')
                    ->whereColumn('tenant_id', '=', $cardsTable . '.tenant_id');
                if ($tables !== []) {
                    $query->whereNotIn('tenant_id', array_keys($tables));
                }
            });
            foreach ($tables as $id => $table) {
                $match->whereExists(static function ($query) use ($cardsTable, $table, $id, $userId): void {
                    $query->table($table)->field('id')->where('user_id', $userId)->where('tenant_id', $id)
                        ->whereColumn('id', '=', $cardsTable . '.store_id')
                        ->whereColumn('tenant_id', '=', $cardsTable . '.tenant_id');
                }, 'OR');
            }
        });
    }

    private static function filterRemark(Query $query, mixed $input): void
    {
        $remark = is_string($input) ? trim($input) : '';
        if ($remark !== '') {
            $pattern = '%' . strtr($remark, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->whereRaw("remark LIKE :nfc_remark ESCAPE '!'", ['nfc_remark' => $pattern]);
        }
    }

    private static function normalizeRemark(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new DomainException('请输入有效的备注文本');
        }
        $remark = trim($value);
        if (mb_strlen($remark, 'UTF-8') > self::MAX_REMARK_LENGTH) {
            throw new DomainException('备注不能超过 255 个字符');
        }
        return $remark;
    }

    private static function optionalFilterId(mixed $value, string $message): ?int
    {
        return $value === null || $value === '' ? null : self::positiveId($value, $message);
    }

    /**
     * 用户将当前租户的码牌或未分配、未绑定的库存码牌绑定到自己名下的门店。
     *
     * @param int $userId 当前登录用户，来自认证上下文，不从请求体读取
     * @param array $input store_id 为本人门店，code 为六位码牌编号
     * @return array{id: int, code: string, store_id: int, activated_at: int, public_url: string}
     * @throws DomainException 未登录、无门店权限、码牌不可用或已绑定其他门店
     */
    public static function activate(int $userId, array $input): array
    {
        self::requireStoreOwner($userId);
        $tenantId = (int)request()->tenantId;
        $storeId = self::positiveId($input['store_id'] ?? null, '请选择门店');
        $code = self::normalizeCode($input['code'] ?? null);

        return NfcCode::query()->getConnection()->transaction(static function () use ($tenantId, $userId, $storeId, $code): array {
            // 租户由中间件建立上下文并经模型自动过滤，这里只校验门店和当前用户。
            if (self::ownedStore($userId, $storeId)->lock(true)->findOrEmpty()->isEmpty()) {
                throw new DomainException('门店不存在或无权限');
            }

            // 激活可认领空库存，因此显式限定为当前租户或租户、门店均为空的码牌。
            $record = NfcCode::withoutGlobalScope(['tenantId'])->where('code', $code)
                ->where(static function ($available) use ($tenantId): void {
                    $available->where('tenant_id', $tenantId)->whereOr(static function ($stock): void {
                        $stock->whereNull('tenant_id')->whereNull('store_id');
                    });
                })
                ->field('id,code,tenant_id,store_id,update_time')->lock(true)->findOrEmpty();
            if ($record->isEmpty()) {
                throw new DomainException('码牌不存在或当前租户无法使用');
            }
            $row = $record->getData();
            if ($row['store_id'] !== null) {
                if ((int)$row['store_id'] !== $storeId) {
                    throw new DomainException('该码牌已绑定其他门店');
                }
                // 同一门店重复提交返回原绑定结果，不重复写入，也不修改绑定时间。
                return self::presentStoreCode($row);
            }

            $now = time();
            $binding = ['store_id' => $storeId, 'update_time' => $now];
            $card = NfcCode::withoutGlobalScope(['tenantId'])->where('id', $row['id'])->whereNull('store_id');
            if ($row['tenant_id'] === null) {
                $card->whereNull('tenant_id');
                $binding['tenant_id'] = $tenantId;
                $binding['tenant_assigned_at'] = $now;
            } else {
                $card->where('tenant_id', $tenantId);
            }
            $updated = $card->update($binding);
            if ($updated !== 1) {
                throw new DomainException('码牌已被绑定，请刷新后重试');
            }
            return self::presentStoreCode(array_replace($row, $binding));
        });
    }

    /**
     * 查询本人门店已经绑定的码牌，门店可关联任意多条记录，通过分页逐页返回。
     *
     * @param int $userId 当前登录用户
     * @param array $input store_id、page_no（默认 1）、page_size（默认 10，最多 100）
     * @return array{count: int, lists: array, page_no: int, page_size: int}
     * @throws DomainException 租户/用户缺失、分页参数无效或门店不属于当前用户
     */
    public static function storeLists(int $userId, array $input): array
    {
        self::requireStoreOwner($userId);
        $storeId = self::positiveId($input['store_id'] ?? null, '请选择门店');
        if (self::ownedStore($userId, $storeId)->findOrEmpty()->isEmpty()) {
            throw new DomainException('门店不存在或无权限');
        }
        $page = min(1000000, self::positiveId($input['page_no'] ?? 1, '页码无效'));
        $size = min(100, self::positiveId($input['page_size'] ?? 10, '每页数量无效'));
        // 和绑定入口一致，租户条件统一交给模型全局作用域，不在业务层重复拼接。
        // 计数和列表分别创建模型查询，避免克隆查询时作用域仍引用原查询而漏过滤计数。
        $count = NfcCode::where('store_id', $storeId)->count();
        $query = NfcCode::where('store_id', $storeId);
        return [
            'count' => $count,
            'lists' => array_map(self::presentStoreCode(...), $query->field('id,code,store_id,update_time')
                ->order('id', 'desc')->page($page, $size)->select()->toArray()),
            'page_no' => $page,
            'page_size' => $size,
        ];
    }

    /** 只校验认证上下文是否完整，不传递或拼接租户查询条件。 */
    private static function requireStoreOwner(int $userId): void
    {
        if ($userId <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new DomainException('缺少有效的租户或登录用户');
        }
    }

    /** 门店租户及分表、软删除均由原模型处理，业务层仅限制当前用户及门店。 */
    private static function ownedStore(int $userId, int $storeId): \think\db\Query
    {
        return MerchantStore::where(['user_id' => $userId, 'id' => $storeId])->field('id');
    }

    /**
     * 仅返回门店码牌信息，不暴露平台分配管理员、生成批次等库存管理字段。
     * 复用已有 update_time 记录首次绑定时刻，以 activated_at 兼容前端接口；不新增表字段。
     */
    private static function presentStoreCode(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'code' => (string)$row['code'],
            'store_id' => (int)$row['store_id'],
            'activated_at' => (int)$row['update_time'],
            'public_url' => self::publicUrl((string)$row['code']),
        ];
    }

    /**
     * 校验分配操作中的码牌列表，拒绝非列表输入和无效 ID，合并重复选择。
     * 排序后执行批量更新，减少并发操作以不同顺序竞争库存记录的情况。
     *
     * @param mixed $values 客户端提交的库存主键列表，不接收任意查询条件
     * @return list<int> 不重复且升序的库存主键
     * @throws DomainException 未选择、超过上限或包含非法 ID
     */
    private static function selectedIds(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > self::MAX_BATCH_SIZE) {
            throw new DomainException('请选择 1 至 1000 块码牌');
        }
        $ids = array_values(array_unique(array_map(
            static fn (mixed $value): int => self::positiveId($value, '码牌 ID 无效'),
            $values
        )));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * 去掉输入两端空白并转为大写，使手工输入的编号与库存采用相同格式。
     *
     * @param mixed $value 请求中的编号，必须是字符串
     * @return string 格式有效的六位编号
     * @throws DomainException 空值、非字符串或不满足数字字母混合规则
     */
    private static function normalizeCode(mixed $value): string
    {
        $code = is_string($value) ? strtoupper(trim($value)) : '';
        if (!self::validCode($code)) {
            throw new DomainException('请输入 6 位数字和字母组合的码牌编号');
        }
        return $code;
    }

    /**
     * 两个前瞻分别要求至少一位数字和一位字母，主体限定六位大写字母或数字。
     * \A 和 \z 要求匹配完整字符串，避免尾部换行等额外字符被接受。
     *
     * @param string $code 待检测的编号，不在此方法中改写输入
     * @return bool 是否为完整的六位数字字母混合编号
     */
    public static function publicBinding(string $code): ?array
    {
        if (!self::validCode($code)) {
            return null;
        }
        $card = NfcCode::withoutGlobalScope(['tenantId'])->where('code', $code)
            ->field('tenant_id,store_id')->find();
        return $card?->toArray();
    }

    private static function validCode(string $code): bool
    {
        return preg_match('/\A(?=[A-Z0-9]*[0-9])(?=[A-Z0-9]*[A-Z])[A-Z0-9]{6}\z/', $code) === 1;
    }

    /**
     * 校验正整数，供管理员 ID、生成数量和分页参数复用。
     *
     * 允许表单传来的整数字符串，拒绝浮点数、布尔值、数组及小于 1 的数值，
     * 避免直接强制转 int 时把非法输入截断成看似有效的数量。
     *
     * @param mixed $value 待校验的原始输入
     * @param string $message 校验失败时面向调用方的提示
     * @return int 校验后的正整数
     * @throws DomainException 输入不是有效正整数
     */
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
