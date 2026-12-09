<?php

namespace app\common\service\smart_edit;

use app\common\enum\FileEnum;
use app\common\model\smart_edit\SmartEditTask;
use app\common\service\file\MaterialUsageService;
use RuntimeException;

final class SmartEditMaterialUsage
{
    public static function capacity(int $tenantId, int $userId, array $clips): array
    {
        $uris = self::uris($clips);
        if ($uris === []) {
            return [];
        }
        $files = MaterialUsageService::files($tenantId, $userId)->where('type', FileEnum::VIDEO_TYPE)
            ->whereIn('uri', $uris)->field('id,uri')->order('id')->select();
        $byUri = [];
        foreach ($files as $file) {
            $byUri[$file['uri']] ??= (int)$file['id'];
        }
        $remaining = MaterialUsageService::capacity($tenantId, $userId, array_values($byUri));
        $capacity = [];
        foreach ($byUri as $uri => $id) {
            if (array_key_exists($id, $remaining)) {
                $capacity[$uri] = ['id' => $id, 'remaining' => $remaining[$id]];
            }
        }
        return $capacity;
    }

    /** Consume capacity only if the entire combination fits. Null means skip this combination. */
    public static function take(array &$capacity, array $clips): ?array
    {
        $uris = array_intersect(self::uris($clips), array_keys($capacity));
        foreach ($uris as $uri) {
            if ($capacity[$uri]['remaining'] === 0) {
                return null;
            }
        }
        $ids = [];
        foreach ($uris as $uri) {
            if ($capacity[$uri]['remaining'] !== null) {
                $capacity[$uri]['remaining']--;
            }
            $ids[] = $capacity[$uri]['id'];
        }
        return $ids;
    }

    public static function eligibleFiles(int $tenantId, int $userId, array $clips): array
    {
        $capacity = self::capacity($tenantId, $userId, $clips);
        $ids = self::take($capacity, $clips);
        if ($ids === null) {
            throw new RuntimeException('有视频素材已达到使用次数上限，请更换素材');
        }
        return $ids;
    }

    public static function recordSuccess(SmartEditTask $task): void
    {
        MaterialUsageService::record((int)$task['tenant_id'], (int)$task['user_id'],
            SmartEditService::WORK_REF_PREFIX . (int)$task['id'],
            (array)($task['params_json']['material_file_ids'] ?? []));
    }

    private static function uris(array $clips): array
    {
        return array_values(array_unique(array_filter(array_map(static function (array $clip): string {
            $uri = trim((string)($clip['uri'] ?? ''));
            return ltrim(preg_match('#^https?://#i', $uri) ? (string)parse_url($uri, PHP_URL_PATH) : $uri, '/');
        }, $clips), static fn(string $uri): bool => $uri !== '')));
    }
}
