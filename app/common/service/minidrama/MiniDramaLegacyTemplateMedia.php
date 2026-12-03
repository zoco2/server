<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use app\common\service\app\aigc_micro_video\MicroVideoMedia;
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

    public function url(?array $locator, int $type): string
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
        if (!$row) {
            return '';
        }
        try {
            if ($this->tenant === 0 && (string)$row['storage_engine'] !== 'local') {
                return MicroVideoMedia::cloudReadUrl((string)$row['uri'], $row, 0);
            }
            return FileService::getFileUrlByStorage((string)$row['uri'], (string)$row['storage_scope'],
                (string)$row['storage_engine'], (string)$row['storage_domain']);
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(), ['PRIVATE_MEDIA_URL_INVALID', 'PRIVATE_MEDIA_URL_UNAVAILABLE',
                '素材存储缺少访问域名，请联系管理员'], true)) {
                throw $error;
            }
            return '';
        }
    }

    public function managedSource(int $id, int $type): array
    {
        $row = $this->files($type)->where('id', $id)->lock(true)->find();
        if (!$row) {
            throw new InvalidArgumentException('源素材不在原租户素材库或已删除');
        }
        return $row;
    }

    public static function platformLocator(mixed $input, int $type): ?array
    {
        if ($input === null || $input === '') {
            return null;
        }
        $id = MiniDramaLibrary::id($input);
        if ($id === null || self::platformRecord($id, $type) === null) {
            throw new InvalidArgumentException('请选择有效的平台素材库文件');
        }
        return ['platform_file_id' => $id];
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
        $row = Db::name('file')->where(['id' => $id, 'type' => $type, 'source' => FileEnum::SOURCE_ADMIN,
            'storage_scope' => 'platform'])->whereRaw('(delete_time IS NULL OR delete_time=0)')->find();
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
