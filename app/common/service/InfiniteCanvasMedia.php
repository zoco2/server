<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\service\storage\StorageConfigService;
use app\common\service\storage\StorageOperationTimeout;
use InvalidArgumentException;
use OSS\OssClient;
use RuntimeException;
use think\facade\Db;

final class InfiniteCanvasMedia
{
    public const CHUNK_BYTES = 524288;

    private static function prefix(array $row): string
    {
        return "infinite-canvas/{$row['tenant_id']}/{$row['user_id']}/{$row['board_id']}/{$row['asset_id']}/";
    }

    private static function client(array $config, string $region): OssClient
    {
        if (!preg_match('/^oss-[a-z0-9-]+$/D', $region)) {
            throw new RuntimeException('Invalid OSS region');
        }
        $client = new OssClient($config['access_key'], $config['secret_key'], "https://$region.aliyuncs.com");
        StorageOperationTimeout::oss($client, $config + ['operation_timeout' => 45]);
        return $client;
    }

    private static function storedStorage(array $row): array
    {
        $config = StorageConfigService::getStoredFileConfig((int)$row['tenant_id'], $row['storage_scope'], 'aliyun');
        $storage = $config['engine']['aliyun'] ?? [];
        if ($config['scope'] !== $row['storage_scope'] || ($storage['bucket'] ?? '') !== $row['bucket']
            || $row['storage_engine'] !== 'aliyun'
            || !str_starts_with($row['uri'], self::prefix($row))
            || !preg_match('/^[a-zA-Z0-9_-]+$/D', substr($row['uri'], strlen(self::prefix($row))))) {
            throw new RuntimeException('Canvas storage mismatch');
        }
        return $storage;
    }

    private static function storedClient(array $row): OssClient
    {
        return self::client(self::storedStorage($row), $row['region']);
    }

    public static function publicUrls(array $rows): array
    {
        return StorageConfigService::withStoredFileConfigCache(static function () use ($rows) {
            $urls = [];
            foreach ($rows as $row) {
                try {
                    $storage = self::storedStorage($row);
                    // Historical indexes can still say private after the bucket ACL migration.
                    // Only try those objects when storage is explicitly configured for public reads.
                    $private = $storage['private_access'] ?? $storage['private'] ?? null;
                    if ($private || ($row['object_acl'] === 'private' && !in_array($private, [false, 0, '0'], true))
                        || !in_array($row['object_acl'], ['default', 'public-read', 'private'], true)) {
                        continue;
                    }
                    $domain = rtrim((string)($storage['domain'] ?? ''), '/');
                    if (filter_var($domain, FILTER_VALIDATE_URL)
                        && preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_./-]*)?$~D', $domain)) {
                        $urls[$row['asset_id']] = $domain . '/' . $row['uri'];
                    }
                } catch (\Throwable $e) {
                    // A stale storage binding must not prevent opening the rest of the board.
                    continue;
                }
            }
            return $urls;
        });
    }

    public static function currentAcl(array $row): string
    {
        $acl = self::storedClient($row)->getObjectAcl($row['bucket'], $row['uri']);
        if (!in_array($acl, ['default', 'private', 'public-read'], true)) {
            throw new RuntimeException('Unexpected canvas object ACL');
        }
        return $acl;
    }

    public static function read(array $row, int $part): ?array
    {
        $size = (int)$row['size_bytes'];
        $start = $part * self::CHUNK_BYTES;
        if ($start >= $size) {
            return null;
        }
        if (!in_array($row['object_acl'], ['default', 'private', 'public-read'], true)) {
            throw new RuntimeException('Unexpected canvas object ACL');
        }
        $end = min($start + self::CHUNK_BYTES, $size) - 1;
        $bytes = self::storedClient($row)->getObject($row['bucket'], $row['uri'], [
            OssClient::OSS_RANGE => "$start-$end",
        ]);
        if (!is_string($bytes) || strlen($bytes) !== $end - $start + 1) {
            throw new RuntimeException('Incomplete canvas range');
        }
        return ['parts' => (int)ceil($size / self::CHUNK_BYTES), 'mime' => $row['mime'], 'content' => base64_encode($bytes)];
    }

    public static function checkRetry(array $row, int $part, int $parts, string $mime, string $bytes): void
    {
        if ($row['mime'] !== $mime || (int)ceil($row['size_bytes'] / self::CHUNK_BYTES) !== $parts
            || (self::read($row, $part)['content'] ?? null) !== base64_encode($bytes)) {
            throw new InvalidArgumentException('画布素材编号冲突');
        }
    }

    // All instances must share a private directory with working flock semantics.
    public static function store(array $key, int $part, int $parts, string $mime, string $bytes): void
    {
        $dir = rtrim((string)env('canvas.spool', runtime_path('canvas-media')), '/\\');
        if ($dir === '' || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            throw new RuntimeException('Canvas spool unavailable');
        }
        $id = hash('sha256', self::prefix($key));
        $path = $dir . '/' . $id;
        // A bounded set of permanent locks avoids unlinking a lock under a waiting writer.
        $lock = fopen($dir . '/' . substr($id, 0, 2) . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Canvas spool busy');
        }
        try {
            $existing = Db::name('infinite_canvas_asset')->where($key)->find();
            if ($existing) {
                self::checkRetry($existing, $part, $parts, $mime, $bytes);
                return;
            }
            $meta = $path . '.json';
            $state = is_file($meta) ? json_decode(file_get_contents($meta), true, 512, JSON_THROW_ON_ERROR)
                : ['parts' => $parts, 'mime' => $mime, 'hashes' => []];
            if ($state['parts'] !== $parts || $state['mime'] !== $mime || ($part && !isset($state['hashes'][0]))) {
                throw new InvalidArgumentException('画布素材分片不匹配');
            }
            $digest = hash('sha256', $bytes);
            if (isset($state['hashes'][$part]) && $state['hashes'][$part] !== $digest) {
                throw new InvalidArgumentException('画布素材编号冲突');
            }
            $file = fopen($path, $state['hashes'] ? 'r+b' : 'w+b');
            if (!$file) {
                throw new RuntimeException('Canvas temporary file unavailable');
            }
            try {
                if (fseek($file, $part * self::CHUNK_BYTES) !== 0 || fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)) {
                    throw new RuntimeException('Canvas temporary write failed');
                }
                $state['hashes'][$part] = $digest;
                $json = json_encode($state, JSON_THROW_ON_ERROR);
                if (file_put_contents($meta . '.tmp', $json) !== strlen($json) || !rename($meta . '.tmp', $meta)) {
                    throw new RuntimeException('Canvas upload state unavailable');
                }
                if (count($state['hashes']) !== $parts) {
                    return;
                }
                rewind($file);
                for ($i = 0; $i < $parts; $i++) {
                    if (hash('sha256', fread($file, self::CHUNK_BYTES)) !== $state['hashes'][$i]) {
                        throw new RuntimeException('Canvas temporary file corrupted');
                    }
                }
            } finally {
                fclose($file);
            }
            clearstatcache(true, $path);
            self::publish($key, $path, $mime);
            unlink($meta);
            unlink($path);
        } finally {
            fclose($lock);
        }
    }

    private static function publish(array $key, string $path, string $mime): void
    {
        $config = StorageConfigService::getConfiguredStorageConfig((int)$key['tenant_id'], 'aliyun');
        $storage = $config['engine']['aliyun'];
        $bucket = $storage['bucket'];
        $region = $storage['region'] ?? (string)self::client($storage, 'oss-cn-hangzhou')->getBucketLocation($bucket);
        $client = self::client($storage, $region);
        $uri = self::prefix($key) . bin2hex(random_bytes(16));
        $private = (bool)($storage['private_access'] ?? $storage['private'] ?? false);
        $headers = ['x-oss-forbid-overwrite' => 'true'];
        if ($private) {
            $headers[OssClient::OSS_OBJECT_ACL] = 'private';
            $headers['Cache-Control'] = 'private, no-store';
        }
        $client->uploadFile($bucket, $uri, $path, [
            OssClient::OSS_CONTENT_TYPE => $mime,
            OssClient::OSS_CHECK_MD5 => true,
            OssClient::OSS_HEADERS => $headers,
        ]);
        $acl = $client->getObjectAcl($bucket, $uri);
        if ($acl !== ($private ? 'private' : 'default')) {
            throw new RuntimeException('Unexpected canvas upload ACL');
        }
        Db::name('infinite_canvas_asset')->insert($key + [
            'storage_scope' => $config['scope'], 'storage_engine' => 'aliyun',
            'storage_domain' => "https://$bucket.$region.aliyuncs.com",
            'bucket' => $bucket, 'region' => $region, 'uri' => $uri,
            'mime' => $mime, 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path),
            'source' => 'upload', 'category' => 'upload', 'object_acl' => $acl,
            'verified_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
