<?php

namespace app\common\service\file;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\file\UserFileCate;
use app\common\service\contentlibrary\MaterialLibraryService;
use think\facade\Db;

final class MaterialUsageService
{
    private const TABLE = 'material_usage';
    private const FILE_REF_PREFIX = 'upload:result:';

    public static function files(int $tenantId, int $userId)
    {
        return TenantFile::where([
            'tenant_id' => $tenantId,
            'source' => FileEnum::SOURCE_USER,
            'source_id' => $userId,
        ]);
    }

    private static function limits(int $tenantId, int $userId, array $files): array
    {
        if ($files === []) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_column($files, 'cid'))));
        $folderLimits = $ids === [] ? [] : UserFileCate::where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->whereIn('id', $ids)->column('max_uses', 'id');
        $limits = [];
        foreach ($files as $file) {
            $limits[$file['id']] = (int)($folderLimits[$file['cid']] ?? 0);
        }
        if (method_exists(MaterialLibraryService::class, 'usageLimits')) {
            $limits = MaterialLibraryService::usageLimits($tenantId, $userId, $limits);
        }
        return $limits;
    }

    public static function capacity(int $tenantId, int $userId, array $fileIds): array
    {
        if ($fileIds === []) {
            return [];
        }
        $files = self::files($tenantId, $userId)->whereIn('id', $fileIds)
            ->field('id,cid')->select()->toArray();
        $limits = self::limits($tenantId, $userId, $files);
        $counts = self::counts($tenantId, $userId, array_keys(array_filter($limits)));
        $capacity = [];
        foreach ($files as $file) {
            $id = (int)$file['id'];
            $limit = $limits[$id];
            $capacity[$id] = $limit === 0 ? null : max(0, $limit - ($counts[$id] ?? 0));
        }
        return $capacity;
    }

    /** Call after success while holding the originating business document's lock. */
    public static function record(int $tenantId, int $userId, string $workRef, array $fileIds): void
    {
        if ($fileIds === []) {
            return;
        }
        $key = ['tenant_id' => $tenantId, 'user_id' => $userId, 'work_ref' => $workRef];
        $refs = array_map(static fn($id) => self::FILE_REF_PREFIX . $id, $fileIds);
        $existing = Db::name(self::TABLE)->where($key)->whereIn('asset_ref', $refs)->column('asset_ref');
        $rows = [];
        foreach (array_diff(array_unique($refs), $existing) as $ref) {
            $rows[] = $key + ['asset_ref' => $ref, 'create_time' => time()];
        }
        if ($rows !== []) {
            Db::name(self::TABLE)->insertAll($rows);
        }
    }

    private static function counts(int $tenantId, int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $refs = [];
        foreach ($ids as $id) {
            $refs[self::FILE_REF_PREFIX . $id] = $id;
        }
        $rows = Db::name(self::TABLE)->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->whereIn('asset_ref', array_keys($refs))->field('asset_ref,COUNT(*) AS total')->group('asset_ref')->select();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$refs[$row['asset_ref']]] = (int)$row['total'];
        }
        return $counts;
    }

    public static function summary(int $tenantId, int $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $files = self::files($tenantId, $userId)->whereIn('id', $ids)->field('id,cid')->select()->toArray();
        if ($files === []) {
            return [];
        }
        $limits = self::limits($tenantId, $userId, $files);
        $counts = self::counts($tenantId, $userId, array_keys($limits));
        $result = [];
        foreach ($files as $file) {
            $id = (int)$file['id'];
            $result[$id] = ['count' => (int)($counts[$id] ?? 0), 'limit' => $limits[$id]];
        }
        return $result;
    }
}
