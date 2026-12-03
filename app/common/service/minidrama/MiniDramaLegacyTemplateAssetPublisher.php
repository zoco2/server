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
        $video = $type === FileEnum::VIDEO_TYPE;
        $temporary = tempnam(sys_get_temp_dir(), 'minidrama_template_');
        if ($temporary === false) {
            throw new InvalidArgumentException('无法创建模板素材暂存文件');
        }
        try {
            MicroVideoWorkbenchAssets::copyManagedTemplateAsset($tenant, $source, $temporary,
                $video ? self::MAX_VIDEO_BYTES : self::MAX_IMAGE_BYTES);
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
            $hash = hash('sha256', $tenant . ':' . (int)$source['id'] . ':' . $contentHash);
            $name = $hash . '.' . $extension;
            $uri = self::DIRECTORY . '/' . $name;
            $config = StorageConfigService::getEffectiveConfig(0);
            $engine = (string)$config['default'];
            $storage = [
                'uri' => $uri, 'type' => $type, 'source' => FileEnum::SOURCE_ADMIN,
                'storage_scope' => 'platform', 'storage_engine' => $engine,
                'storage_domain' => $engine === 'local' ? '' : StorageConfigService::getStorageDomain($config),
            ];
            $existing = Db::name('file')->where($storage)->whereRaw('(delete_time IS NULL OR delete_time=0)')
                ->order('id', 'asc')->lock(true)->find();
            if ($existing) {
                return ['platform_file_id' => (int)$existing['id']];
            }

            $typedPath = $temporary . '.' . $extension;
            if (!rename($temporary, $typedPath)) {
                throw new InvalidArgumentException('无法准备模板素材上传');
            }
            $temporary = $typedPath;
            $driver = new Driver($config);
            $driver->setUploadFileByReal($temporary, $name);
            if (!$driver->upload(self::DIRECTORY)) {
                throw new InvalidArgumentException('写入平台素材存储失败');
            }
            $id = Db::name('file')->insertGetId($storage + [
                'cid' => 0, 'source_id' => 0, 'name' => mb_substr((string)(($source['name'] ?? '') ?: basename($source['uri'])), 0, 255),
                'create_time' => time(), 'update_time' => time(),
            ]);
            return ['platform_file_id' => (int)$id];
        } finally {
            @unlink($temporary);
        }
    }
}
