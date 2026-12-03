<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\service\app\aigc_micro_video\MicroVideoWorkbenchAssets;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use app\common\service\storage\UploadExtension;
use InvalidArgumentException;
use think\facade\Db;

final class MiniDramaLegacyTemplateAssetPublisher
{
    private const DIRECTORY = 'uploads/minidrama_templates';
    private const MAX_IMAGE_BYTES = 10485760;
    private const MAX_VIDEO_BYTES = 268435456;

    /** The importer holds the source file row lock inside the import transaction. */
    public static function publish(array $source, int $tenant, int $type): array
    {
        return ['platform_file_id' => self::publishManaged($source, $tenant, 0, $type)];
    }

    public static function publishTenantImage(array $source, int $tenant): int
    {
        if ($tenant <= 0) {
            throw new InvalidArgumentException('缺少素材所属租户');
        }
        return self::publishManaged($source, $tenant, $tenant, FileEnum::IMAGE_TYPE);
    }

    public static function publishBundledImage(string $uri, int $tenant): int
    {
        $root = realpath(public_path() . 'resource');
        $path = realpath(public_path() . $uri);
        if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)
            || !is_file($path) || filesize($path) > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('内置模板图片不可用');
        }
        return self::store($tenant, FileEnum::IMAGE_TYPE, basename($path), 'bundle:' . $uri,
            static function (string $temporary) use ($path): void {
                if (!copy($path, $temporary)) {
                    throw new InvalidArgumentException('内置模板图片不可读');
                }
            });
    }

    private static function publishManaged(array $source, int $tenant, int $destination, int $type): int
    {
        return self::store($destination, $type, (string)(($source['name'] ?? '') ?: basename($source['uri'])),
            $tenant . ':' . (int)$source['id'], static function (string $temporary) use ($tenant, $source, $type): void {
                MicroVideoWorkbenchAssets::copyManagedTemplateAsset($tenant, $source, $temporary,
                    $type === FileEnum::VIDEO_TYPE ? self::MAX_VIDEO_BYTES : self::MAX_IMAGE_BYTES);
            });
    }

    private static function store(int $tenant, int $type, string $title, string $identity, callable $copy): int
    {
        $video = $type === FileEnum::VIDEO_TYPE;
        $temporary = tempnam(sys_get_temp_dir(), 'minidrama_template_');
        if ($temporary === false) {
            throw new InvalidArgumentException('无法创建模板素材暂存文件');
        }
        try {
            $copy($temporary);
            $extension = UploadExtension::fromContent($temporary);
            $valid = $video ? in_array($extension, ['mp4', 'mov', 'webm', 'mkv', 'avi', 'wmv', 'mpg', '3gp', 'flv'], true)
                : in_array($extension, ['jpg', 'png', 'webp', 'gif'], true) && @getimagesize($temporary) !== false;
            if (!$valid) {
                throw new InvalidArgumentException($video ? '原示例视频格式无效' : '原图片格式无效');
            }
            $contentHash = hash_file('sha256', $temporary);
            if ($contentHash === false) {
                throw new InvalidArgumentException('无法读取原模板素材');
            }
            $hash = hash('sha256', $identity . ':' . $contentHash);
            $name = $hash . '.' . $extension;
            $directory = $tenant === 0 ? self::DIRECTORY : self::DIRECTORY . '/tenant-' . $tenant;
            $uri = $directory . '/' . $name;
            $config = StorageConfigService::getEffectiveConfig($tenant);
            $engine = (string)$config['default'];
            $storage = [
                'uri' => $uri, 'type' => $type, 'source' => FileEnum::SOURCE_ADMIN,
                'storage_scope' => $config['scope'], 'storage_engine' => $engine,
                'storage_domain' => $engine === 'local' ? '' : StorageConfigService::getStorageDomain($config),
            ];
            $table = $tenant === 0 ? 'file' : 'tenant_file';
            if ($tenant !== 0) {
                $storage += ['tenant_id' => $tenant, 'source_id' => 0];
            }
            $existing = Db::name($table)->where($storage)->whereRaw('(delete_time IS NULL OR delete_time=0)')
                ->order('id', 'asc')->lock(true)->find();
            if ($existing) {
                return (int)$existing['id'];
            }

            $typedPath = $temporary . '.' . $extension;
            if (!rename($temporary, $typedPath)) {
                throw new InvalidArgumentException('无法准备模板素材上传');
            }
            $temporary = $typedPath;
            $driver = new Driver($config);
            $driver->setUploadFileByReal($temporary, $name);
            if (!$driver->upload($directory)) {
                throw new InvalidArgumentException('写入共享素材存储失败');
            }
            return (int)Db::name($table)->insertGetId($storage + [
                'cid' => 0, 'source_id' => 0, 'name' => mb_substr($title, 0, 255),
                'create_time' => time(), 'update_time' => time(),
            ]);
        } finally {
            @unlink($temporary);
        }
    }
}
