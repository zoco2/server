<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\file\File;
use app\common\model\file\TenantFile;
use app\common\model\tenant\Tenant;
use app\common\service\app\aigc_micro_video\MicroVideoMedia;
use app\common\service\FileService;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\smart_edit\SmartEditImsConfigService;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use Throwable;

final class MiniDramaTemplatePublishedMedia
{
    private const TYPES = [
        FileEnum::IMAGE_TYPE => [
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            'image/gif' => 'gif', 'image/avif' => 'avif', 'image/bmp' => 'bmp',
        ],
        FileEnum::VIDEO_TYPE => [
            'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm',
        ],
        FileEnum::AUDIO_TYPE => [
            'audio/mpeg' => 'mp3', 'audio/x-wav' => 'wav', 'audio/wav' => 'wav',
            'audio/ogg' => 'ogg', 'application/ogg' => 'ogg', 'audio/mp4' => 'm4a',
            'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/flac' => 'flac',
            'audio/x-flac' => 'flac', 'audio/webm' => 'webm',
        ],
    ];

    /** Review resolves only files that belonged to the applicant and source tenant. */
    public static function source(int $tenant, int $user, int $fileId, int $type): array
    {
        if ($tenant <= 0 || $user <= 0 || $fileId <= 0 || !isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('模板素材归属或类型无效');
        }
        if ((int)(request()->tenantId ?? 0) === $tenant) {
            $query = TenantFile::query();
        } else {
            // Platform reviewers have no tenant scope. Resolve the applicant's file shard explicitly.
            $owner = Tenant::withoutGlobalScope(['tenantId'])->where('id', $tenant)->field('id,sn,tactics')->findOrEmpty();
            if ($owner->isEmpty()) {
                throw new InvalidArgumentException('申请所属租户不存在');
            }
            $query = TenantFile::withoutGlobalScope(['tenantId']);
            if ((int)$owner['tactics'] === 1) {
                $sn = (string)$owner['sn'];
                if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $sn)) {
                    throw new InvalidArgumentException('申请所属租户文件表不可用');
                }
                $query->table($query->getTable() . '_' . $sn);
            }
        }
        $file = $query->where(['tenant_id' => $tenant, 'id' => $fileId, 'type' => $type,
            'source_id' => $user, 'source' => FileEnum::SOURCE_USER])->findOrEmpty();
        if ($file->isEmpty()) {
            throw new InvalidArgumentException('申请中的素材已删除或不属于申请人，请重新提交');
        }
        return self::describeFile($file, $tenant, $type);
    }

    /** A catalog administrator may only use files from their own admin library. */
    public static function catalogSource(int $tenant, int $fileId, int $type): array
    {
        $criteria = ['id' => $fileId, 'type' => $type, 'source' => FileEnum::SOURCE_ADMIN];
        if ($tenant === 0) {
            $query = File::where($criteria + ['storage_scope' => 'platform']);
        } else {
            if ((int)(request()->tenantId ?? 0) !== $tenant) {
                throw new InvalidArgumentException('模板素材不属于当前共享范围');
            }
            $query = TenantFile::where($criteria);
        }
        $file = $query->findOrEmpty();
        if ($file->isEmpty()) {
            throw new InvalidArgumentException('模板素材不存在、类型不符或不属于当前共享范围');
        }
        return self::describeFile($file, $tenant, $type);
    }

    private static function describeFile(File|TenantFile $file, int $tenant, int $type): array
    {
        $source = ['tenant_id' => $tenant, 'type' => $type, 'name' => (string)$file['name'],
            'uri' => ltrim((string)$file['uri'], '/'), 'storage_scope' => (string)$file['storage_scope'],
            'storage_engine' => (string)$file['storage_engine'], 'storage_domain' => (string)$file['storage_domain']];
        self::objectKey($source);
        return $source;
    }

    public static function url(array $source, bool $smartEdit = false): string
    {
        $key = self::objectKey($source);
        try {
            if ($smartEdit) {
                $config = SmartEditImsConfigService::requirePlatform();
                if (rtrim((string)$source['storage_domain'], '/') !== rtrim((string)$config['domain'], '/')) {
                    throw new InvalidArgumentException('合并成片的存储地址已变更，请重新选择示例视频');
                }
                return SmartEditImsConfigService::objectUrl($config, $key);
            }
            if ($source['storage_engine'] === 'local') {
                self::localPath($key);
                return FileService::format(request()->domain(), $key);
            }
            return MicroVideoMedia::cloudReadUrl($key, $source, (int)$source['tenant_id']);
        } catch (InvalidArgumentException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidArgumentException('模板素材存储暂不可读，请检查素材后重试', previous: $error);
        }
    }

    public static function copyToScope(array $source, int $targetTenant, bool $smartEdit = false): array
    {
        if ($targetTenant < 0) {
            throw new InvalidArgumentException('模板共享范围无效');
        }
        return self::archive($source, $targetTenant, 'uploads/minidrama/published/' . $targetTenant, $smartEdit);
    }

    /** The caller resolves the URL from an authorized completed image job. */
    public static function copyGatewayImageToScope(string $url, int $targetTenant, string $name): array
    {
        if ($targetTenant < 0 || !preg_match('#^https?://#i', $url)) {
            throw new InvalidArgumentException('生成图片暂不可读取，请重新选择模板素材');
        }
        return self::archive(['type' => FileEnum::IMAGE_TYPE, 'name' => $name], $targetTenant,
            'uploads/minidrama/published/' . $targetTenant, downloadUrl: $url);
    }

    public static function copyToUser(array $source, int $targetTenant, int $user): int
    {
        if ($user <= 0 || $targetTenant <= 0 || (int)(request()->tenantId ?? 0) !== $targetTenant) {
            throw new InvalidArgumentException('请在当前租户使用模板');
        }
        // An approved snapshot has a content-addressed path that remains stable across uses.
        $fileName = basename(self::objectKey($source));
        if (!preg_match('/\A[a-f0-9]{64}\.[a-z0-9]+\z/', $fileName)) {
            throw new InvalidArgumentException('模板素材快照无效，请联系管理员');
        }
        $dir = 'uploads/minidrama/prepared/' . $targetTenant . '/' . $user;
        $owner = ['tenant_id' => $targetTenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user,
            'type' => (int)$source['type'], 'uri' => $dir . '/' . $fileName];
        $lock = fopen(runtime_path() . 'minidrama_template_file_' . hash('sha256', $owner['uri']) . '.lock', 'c');
        if ($lock === false) {
            throw new InvalidArgumentException('模板素材复制繁忙，请重试');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new InvalidArgumentException('模板素材复制繁忙，请重试');
            }
            $existing = TenantFile::where($owner)->findOrEmpty();
            if (!$existing->isEmpty()) {
                return (int)$existing['id'];
            }
            $copy = self::copyApprovedOssObject($source, $targetTenant, $owner['uri'], $fileName)
                ?? self::archive($source, $targetTenant, $dir, expectedName: $fileName);
            return (int)TenantFile::create($owner + array_intersect_key($copy, array_flip([
                'name', 'storage_scope', 'storage_engine', 'storage_domain',
            ])))['id'];
        } finally {
            fclose($lock);
        }
    }

    private static function copyApprovedOssObject(array $source, int $tenant, string $destination, string $fileName): ?array
    {
        $snapshot = $source['oss_snapshot'] ?? null;
        $sourceKey = (string)$source['uri'];
        if (!is_array($snapshot) || ($source['storage_engine'] ?? '') !== 'aliyun'
            || $sourceKey !== 'uploads/minidrama/published/' . (int)($source['tenant_id'] ?? -1) . '/' . $fileName
            || ($snapshot['sha256'] ?? null) !== pathinfo($fileName, PATHINFO_FILENAME)
            || !self::validOssEtag($snapshot['etag'] ?? null)) {
            return null;
        }

        $config = StorageConfigService::getEffectiveConfig($tenant);
        $location = self::ossLocation($config);
        if ($location === null || ($snapshot['location'] ?? null) !== $location
            || rtrim((string)($source['storage_domain'] ?? ''), '/') !== rtrim(StorageConfigService::getStorageDomain($config), '/')) {
            return null;
        }
        $versionId = $snapshot['version_id'] ?? null;
        // Tenant-managed storage can overwrite published objects. Require the exact archived version there.
        if ($versionId === null && ($source['storage_scope'] ?? '') !== 'platform') {
            return null;
        }
        if ($versionId !== null && !self::validOssVersionId($versionId)) {
            return null;
        }

        $driver = new Driver($config);
        if (!$driver->copyWithinBucket($sourceKey, $destination, $snapshot['etag'], $versionId)) {
            return null;
        }
        return self::storedMedia($source, $tenant, $destination, $config);
    }

    private static function ossLocation(array $config): ?string
    {
        if (($config['default'] ?? '') !== 'aliyun') {
            return null;
        }
        $bucket = trim((string)($config['engine']['aliyun']['bucket'] ?? ''));
        $domain = rtrim(trim((string)($config['engine']['aliyun']['domain'] ?? '')), '/');
        return $bucket !== '' && $domain !== '' ? hash('sha256', $bucket . "\n" . $domain) : null;
    }

    private static function validOssEtag(mixed $etag): bool
    {
        return is_string($etag) && preg_match('/\A"[a-fA-F0-9]{32}(?:-[0-9]+)?"\z/', $etag) === 1;
    }

    private static function validOssVersionId(mixed $versionId): bool
    {
        return is_string($versionId) && $versionId !== 'null'
            && preg_match('#\A[A-Za-z0-9._~+=/-]{1,256}\z#', $versionId) === 1;
    }

    private static function storedMedia(array $source, int $tenant, string $key, array $config): array
    {
        return ['tenant_id' => $tenant, 'type' => (int)$source['type'], 'name' => (string)$source['name'],
            'uri' => $key, 'storage_scope' => (string)$config['scope'],
            'storage_engine' => (string)$config['default'], 'storage_domain' => StorageConfigService::getStorageDomain($config)];
    }

    private static function archive(array $source, int $targetTenant, string $dir, bool $smartEdit = false,
        ?string $expectedName = null, ?string $downloadUrl = null): array
    {
        $type = (int)($source['type'] ?? 0);
        if (!isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('模板素材类型无效');
        }
        $limit = match ($type) {
            FileEnum::IMAGE_TYPE => 20 * 1024 * 1024,
            FileEnum::VIDEO_TYPE => 500 * 1024 * 1024,
            default => 100 * 1024 * 1024,
        };
        $scratch = tempnam(sys_get_temp_dir(), 'minidrama_share_');
        if ($scratch === false) {
            throw new InvalidArgumentException('无法创建模板素材临时文件，请重试');
        }
        $upload = $scratch;
        try {
            if ($downloadUrl === null && !$smartEdit && $source['storage_engine'] === 'local') {
                $path = self::localPath(self::objectKey($source));
                if (filesize($path) > $limit || !copy($path, $scratch)) {
                    throw new InvalidArgumentException('模板素材复制失败或超过大小限制');
                }
            } else {
                OpenSafeHttp::download($downloadUrl ?? self::url($source, $smartEdit), $scratch, $limit, 90);
            }
            clearstatcache(true, $scratch);
            $size = filesize($scratch);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($scratch);
            $ext = self::TYPES[$type][$mime] ?? null;
            if (!$size || $size > $limit || $ext === null) {
                throw new InvalidArgumentException('模板素材为空、超过大小限制或媒体格式无效');
            }
            $checksum = hash_file('sha256', $scratch);
            if ($checksum === false) {
                throw new InvalidArgumentException('模板素材读取失败，请重新提交');
            }
            $fileName = $checksum . '.' . $ext;
            if ($expectedName !== null && $expectedName !== $fileName) {
                throw new InvalidArgumentException('共享模板素材发生变化，请联系管理员');
            }
            $upload = $scratch . '.' . $ext;
            if (!rename($scratch, $upload)) {
                throw new InvalidArgumentException('模板素材临时保存失败，请重试');
            }
            $config = StorageConfigService::getEffectiveConfig($targetTenant);
            $driver = new Driver($config);
            $driver->setUploadFileByReal($upload, $fileName);
            if (!$driver->upload($dir)) {
                throw new InvalidArgumentException('模板素材存储失败，请检查目标存储配置');
            }
            $stored = self::storedMedia($source, $targetTenant, $dir . '/' . $fileName, $config);
            $location = self::ossLocation($config);
            if ($expectedName === null && $location !== null) {
                // Bind the verified SHA-256 to the OSS identity returned by this upload, not a later HEAD.
                $headers = $driver->getUploadResponseHeaders();
                $rawEtag = $headers['etag'] ?? null;
                $etag = is_string($rawEtag) ? '"' . trim(trim($rawEtag), '"') . '"' : null;
                if (self::validOssEtag($etag) && !isset($headers['x-oss-server-side-encryption'])) {
                    $versionId = $headers['x-oss-version-id'] ?? null;
                    $stored['oss_snapshot'] = ['location' => $location, 'sha256' => $checksum, 'etag' => $etag,
                        'version_id' => self::validOssVersionId($versionId) ? $versionId : null];
                }
            }
            return $stored;
        } catch (InvalidArgumentException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidArgumentException('无法归档模板素材，请检查素材及存储可用性后重试', previous: $error);
        } finally {
            if (is_file($scratch)) {
                unlink($scratch);
            }
            if ($upload !== $scratch && is_file($upload)) {
                unlink($upload);
            }
        }
    }

    private static function objectKey(array $source): string
    {
        $key = (string)($source['uri'] ?? '');
        if ($key === '' || preg_match('#[\\\\\x00-\x1F]|^/|:|(?:^|/)\.\.(?:/|$)#', $key)) {
            throw new InvalidArgumentException('模板素材存储路径无效');
        }
        return $key;
    }

    private static function localPath(string $key): string
    {
        $root = realpath(public_path());
        $path = realpath(public_path() . $key);
        if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new InvalidArgumentException('模板素材文件不存在，请重新提交');
        }
        return $path;
    }
}
