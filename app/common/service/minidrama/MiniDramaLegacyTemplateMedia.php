<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use app\common\service\app\aigc_micro_video\MicroVideoMedia;
use app\common\service\storage\StorageSignedUrlService;
use InvalidArgumentException;
use RuntimeException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaLegacyTemplateMedia
{
    public function __construct(private int $tenant, private int $sourceOwner)
    {
    }

    /** Persist the managed file identity or a bundled static asset, never a signed URL. */
    public function locator(string $value, int $type): ?array
    {
        if ($value === '') {
            return null;
        }
        $path = ltrim((string)parse_url($value, PHP_URL_PATH), '/');
        if (ltrim($value, '/') === $path && self::staticPath($path)) {
            return ['static_path' => $path];
        }
        if (!str_starts_with($path, 'uploads/') || preg_match('#(^|/)\.{1,2}(/|$)|[\\\\%\x00-\x20]#', $path)) {
            throw new InvalidArgumentException('旧模板素材路径无效');
        }
        $id = $this->files($type)->where('uri', $path)->order('id', 'desc')->value('id');
        if (!$id) {
            throw new InvalidArgumentException('旧模板素材不在原租户素材库或已删除');
        }
        return ['file_id' => (int)$id];
    }

    public function url(?array $locator, int $type, ?int $signedUrlTtlSeconds = null): string
    {
        if ($locator === null) {
            return '';
        }
        if (isset($locator['static_path']) && self::staticPath($locator['static_path'])) {
            return '/' . $locator['static_path'];
        }
        $row = $this->tenant === 0
            ? self::platformRecord((int)($locator['platform_file_id'] ?? 0), $type)
            : $this->files($type)->where('id', (int)($locator['file_id'] ?? 0))->find();
        return $this->fileUrl($row, $signedUrlTtlSeconds);
    }

    /** 同一批模板按原租户、原文件所有者和类型分组，沿用单条预览的文件权限及路径校验。 */
    public static function galleryUrls(array $templates): array
    {
        $groups = [];
        foreach ($templates as $template) {
            $metadata = $template->legacyTemplate();
            if (!$metadata) {
                continue;
            }
            $tenant = (int)$template['tenant_id'];
            $owner = $tenant === 0 ? 0 : (int)($metadata['source_owner'] ?? 0);
            $overrides = $template->catalogMedia();
            foreach (['cover' => FileEnum::IMAGE_TYPE, 'example_video' => FileEnum::VIDEO_TYPE] as $key => $type) {
                $locator = $metadata[$key] ?? null;
                $id = (int)($locator[$tenant === 0 ? 'platform_file_id' : 'file_id'] ?? 0);
                if ($id > 0 && !isset($locator['static_path']) && !array_key_exists($key, $overrides)) {
                    $group = "$tenant:$owner:$type";
                    $groups[$group] ??= ['media' => new self($tenant, $owner), 'type' => $type, 'field' => $key . '_url'];
                    $groups[$group]['targets'][$id][] = (int)$template['id'];
                }
            }
        }
        $urls = [];
        foreach ($groups as ['media' => $media, 'type' => $type, 'field' => $field, 'targets' => $targets]) {
            $platform = $media->tenant === 0;
            $query = $platform ? self::platformFiles($type) : $media->files($type);
            $files = array_column($query->whereIn('id', array_keys($targets))->select()->all(), null, 'id');
            foreach ($targets as $id => $templateIds) {
                $row = $files[$id] ?? null;
                $url = $media->fileUrl($platform ? self::validPlatformFile($row) : $row);
                foreach ($templateIds as $templateId) {
                    $urls[$templateId][$field] = $url;
                }
            }
        }
        return $urls;
    }

    private function fileUrl(?array $row, ?int $signedUrlTtlSeconds = null): string
    {
        if (!$row) {
            return '';
        }
        try {
            if ($this->tenant === 0 && (string)$row['storage_engine'] !== 'local') {
                $signed = $signedUrlTtlSeconds === null ? null : StorageSignedUrlService::resolve(
                    (string)$row['uri'], (string)$row['storage_scope'], (string)$row['storage_engine'],
                    (string)$row['storage_domain'], 0, $signedUrlTtlSeconds
                );
                return $signed ?? MicroVideoMedia::cloudReadUrl((string)$row['uri'], $row, 0);
            }
            return FileService::getFileUrlByStorage((string)$row['uri'], (string)$row['storage_scope'],
                (string)$row['storage_engine'], (string)$row['storage_domain'], $signedUrlTtlSeconds);
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(), ['PRIVATE_MEDIA_URL_INVALID', 'PRIVATE_MEDIA_URL_UNAVAILABLE',
                '素材存储缺少访问域名，请联系管理员'], true)) {
                throw $error;
            }
            return '';
        }
    }

    /** 平台预设共用素材库权限，整页只读取一次文件记录。 */
    public static function platformImageUrls(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $media = new self(0, 0);
        $urls = [];
        $rows = self::platformFiles(FileEnum::IMAGE_TYPE)->whereIn('id', array_unique($ids))->select();
        foreach ($rows as $row) {
            $urls[(int)$row['id']] = $media->fileUrl(self::validPlatformFile($row));
        }
        return $urls;
    }

    public static function platformImageSource(array $locator): array
    {
        if (isset($locator['static_path']) && self::staticPath($locator['static_path'])) {
            return ['uri' => $locator['static_path'], 'storage_scope' => 'platform', 'storage_engine' => 'local'];
        }
        $row = self::platformRecord((int)($locator['platform_file_id'] ?? 0), FileEnum::IMAGE_TYPE);
        if ($row === null) {
            throw new InvalidArgumentException('模板关联的平台参考图不存在或已删除');
        }
        return $row;
    }

    private static function platformRecord(int $id, int $type): ?array
    {
        if ($id <= 0) {
            return null;
        }
        return self::validPlatformFile(self::platformFiles($type)->where('id', $id)->find());
    }

    private static function platformFiles(int $type): Query
    {
        return Db::name('file')->where(['type' => $type, 'source' => FileEnum::SOURCE_ADMIN,
            'storage_scope' => 'platform'])->whereRaw('(delete_time IS NULL OR delete_time=0)');
    }

    private static function validPlatformFile(?array $row): ?array
    {
        $uri = (string)($row['uri'] ?? '');
        if (!str_starts_with($uri, 'uploads/') || preg_match('#(^|/)\.{1,2}(/|$)|[\\\\%\x00-\x20]#', $uri)
            || !in_array((string)($row['storage_engine'] ?? ''), ['local', 'aliyun', 'qcloud', 'qiniu'], true)) {
            return null;
        }
        return $row;
    }

    private function files(int $type): Query
    {
        $query = Db::name('tenant_file')->where(['tenant_id' => $this->tenant, 'type' => $type,
            'source' => $this->sourceOwner > 0 ? FileEnum::SOURCE_USER : FileEnum::SOURCE_ADMIN])
            ->whereRaw('(delete_time IS NULL OR delete_time=0)');
        if ($this->sourceOwner > 0) {
            $query->where('source_id', $this->sourceOwner);
        }
        return $query;
    }

    private static function staticPath(string $path): bool
    {
        return !str_contains($path, '..') && preg_match('#\Aresource/[a-zA-Z0-9_./-]+\z#', $path) === 1;
    }
}
