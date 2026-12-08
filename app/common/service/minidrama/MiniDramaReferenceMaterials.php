<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\service\FileService;
use InvalidArgumentException;
use RuntimeException;

final class MiniDramaReferenceMaterials
{
    public const FILE_KINDS = [
        FileEnum::IMAGE_TYPE => 'image',
        FileEnum::VIDEO_TYPE => 'video',
        FileEnum::AUDIO_TYPE => 'audio',
    ];

    /** @return list<int> */
    public static function normalizeIds(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw new InvalidArgumentException('参考素材列表无效');
        }
        $ids = array_values(array_unique(array_map(static fn($id): int =>
            MiniDramaLibrary::id($id) ?? throw new InvalidArgumentException('参考素材 ID 无效'), $input)));
        if (count($ids) > 30) {
            throw new InvalidArgumentException('最多可引用 30 个参考素材');
        }
        return $ids;
    }

    public static function requireOwned(int $user, array $ids): void
    {
        if (count(self::files($user, $ids)) !== count($ids)) {
            throw new InvalidArgumentException('参考素材不存在、无权使用或不是图片、视频及音频');
        }
    }

    /** @return list<TenantFile> */
    public static function generationFiles(int $user, array $ids): array
    {
        $files = self::files($user, $ids);
        $ordered = [];
        foreach ($ids as $id) {
            if (!isset($files[$id])) {
                throw new InvalidArgumentException('分镜参考素材不存在或无权使用');
            }
            if (trim((string)$files[$id]['uri']) === '') {
                throw new InvalidArgumentException('分镜参考素材不可用，请重新选择素材');
            }
            $ordered[] = $files[$id];
        }
        return $ordered;
    }

    /** @return list<array{id:int,name:string,kind:string,url:string}> */
    public static function describe(int $user, array $ids): array
    {
        $files = self::files($user, $ids);
        $items = [];
        foreach ($ids as $id) {
            $file = $files[$id] ?? null;
            if ($file === null) {
                continue;
            }
            try {
                $url = FileService::getFileUrlByStorage((string)$file['uri'], (string)$file['storage_scope'],
                    (string)$file['storage_engine'], (string)$file['storage_domain']);
            } catch (RuntimeException $error) {
                if (!in_array($error->getMessage(), ['PRIVATE_MEDIA_URL_INVALID', 'PRIVATE_MEDIA_URL_UNAVAILABLE'], true)) {
                    throw $error;
                }
                // 签名失败仅影响预览。保留素材 ID 和分镜绑定，仍禁止返回未签名的地址。
                $url = '';
            }
            $items[] = [
                'id' => $id,
                'name' => (string)$file['name'],
                'kind' => self::FILE_KINDS[(int)$file['type']],
                'url' => $url,
            ];
        }
        return $items;
    }

    /** @return list<array{id:int,name:string,kind:string}> */
    public static function mentionDetails(int $user, array $ids): array
    {
        return array_values(array_map(static fn(TenantFile $file): array => [
            'id' => (int)$file['id'], 'name' => (string)$file['name'],
            'kind' => self::FILE_KINDS[(int)$file['type']],
        ], self::files($user, $ids)));
    }

    /** @return array<int, TenantFile> */
    private static function files(int $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $files = [];
        // TenantFile 自带当前租户及软删除范围，素材还必须由当前用户上传。
        foreach (TenantFile::where(['source' => FileEnum::SOURCE_USER, 'source_id' => $user])
            ->whereIn('type', array_keys(self::FILE_KINDS))->whereIn('id', $ids)->select() as $file) {
            $files[(int)$file['id']] = $file;
        }
        return $files;
    }
}
