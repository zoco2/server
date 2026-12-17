<?php

declare(strict_types=1);

namespace OSS {
    use OSS\Core\OssException;

    final class OssClient
    {
        public const OSS_CONTENT_TYPE = 'Content-Type';
        public const OSS_HEADERS = 'headers';
        public const OSS_VERSION_ID = 'versionId';

        public static array $uploads = [];
        public static array $copies = [];
        public static bool $failCopy = false;
        public static array $uploadHeaders = [
            'etag' => '0123456789abcdef0123456789abcdef',
            'x-oss-version-id' => 'fixture+version/1=',
        ];

        public function __construct(string $accessKey, string $secretKey, string $domain, bool $isCname) {}

        public function setTimeout(int $seconds): void {}
        public function setConnectTimeout(int $seconds): void {}
        public function setMaxTries(int $retries): void {}

        public function uploadFile(string $bucket, string $key, string $file, array $options): array
        {
            self::$uploads[] = [$bucket, $key, file_get_contents($file), $options];
            return self::$uploadHeaders;
        }

        public function copyObject(string $sourceBucket, string $sourceKey, string $targetBucket, string $targetKey, array $options = []): null
        {
            self::$copies[] = [$sourceBucket, $sourceKey, $targetBucket, $targetKey, $options];
            if (self::$failCopy) {
                throw new OssException('fixture copy denied');
            }
            return null;
        }
    }
}

namespace app\common\service\storage {
    final class StorageConfigService
    {
        public const DOMAIN = 'https://oss-fixture.test';
        public const SOURCE_BUCKET = 'fixture-published';
        public static string $targetBucket = self::SOURCE_BUCKET;
        public static string $targetScope = 'platform';

        public static function getEffectiveConfig(?int $tenantId = null): array
        {
            return self::config(self::$targetScope, 'aliyun', self::$targetBucket, self::DOMAIN);
        }

        public static function getStoredFileConfig(?int $tenantId, ?string $scope, ?string $engine): array
        {
            return self::config($scope, $engine, self::SOURCE_BUCKET, self::DOMAIN);
        }

        public static function getStorageDomain(array $config): string
        {
            return $config['engine'][$config['default']]['domain'];
        }

        private static function config(string $scope, string $engine, string $bucket, string $domain): array
        {
            return ['scope' => $scope, 'default' => $engine, 'engine' => [$engine => [
                'domain' => $domain, 'bucket' => $bucket, 'access_key' => 'fixture-access', 'secret_key' => 'fixture-secret',
            ]]];
        }
    }
}

namespace app\common\service\open_platform {
    final class OpenSafeHttp
    {
        public static string $bytes;
        public static array $downloads = [];

        public static function download(string $url, string $path, int $maxBytes, int $timeout = 25): void
        {
            self::$downloads[] = [$url, $maxBytes];
            file_put_contents($path, self::$bytes);
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\enum\FileEnum;
    use app\common\service\minidrama\MiniDramaTemplatePublishedMedia as Media;
    use app\common\service\open_platform\OpenSafeHttp;
    use app\common\service\storage\StorageConfigService as Storage;
    use OSS\OssClient;
    use think\App;
    use think\DbManager;
    use think\Request;

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function traffic(): array
    {
        return [count(OssClient::$copies), count(OpenSafeHttp::$downloads), count(OssClient::$uploads)];
    }

    function preparedKey(int $user, string $hash): string
    {
        return "uploads/minidrama/prepared/7/$user/$hash.png";
    }

    $tree = dirname(__DIR__);
    $vendor = $argv[1] ?? $tree . '/vendor';
    $loader = require $vendor . '/autoload.php';
    $loader->setPsr4('app\\', $tree . '/app');
    require_once $vendor . '/topthink/framework/src/helper.php';

    $fixture = sys_get_temp_dir() . '/minidrama-oss-copy-' . bin2hex(random_bytes(8));
    mkdir($fixture . '/public', 0700, true);
    mkdir($fixture . '/runtime', 0700);
    $input = $fixture . '/public/input.png';
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII=', true);
    file_put_contents($input, $bytes);
    OpenSafeHttp::$bytes = $bytes;

    try {
        $app = new App($fixture);
        $db = new DbManager();
        $app->instance(DbManager::class, $db);
        $db->setConfig(['default' => 'test', 'connections' => ['test' => [
            'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
        ]]]);
        $db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
        $db->name('tenant')->insert(['id' => 7, 'sn' => 'fixture', 'tactics' => 0]);
        $db->execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, type INTEGER, source INTEGER,
            source_id INTEGER, uri TEXT, name TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT,
            create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
        $request = new Request();
        $request->source = AdminTerminalEnum::USER;
        $request->tenantId = 7;
        $app->instance('request', $request);

        $hash = hash('sha256', $bytes);
        $key = 'uploads/minidrama/published/0/' . $hash . '.png';
        $original = [
            'tenant_id' => 7, 'type' => FileEnum::IMAGE_TYPE, 'name' => 'fixture.png', 'uri' => 'input.png',
            'storage_scope' => 'tenant', 'storage_engine' => 'local', 'storage_domain' => '',
        ];
        $source = Media::copyToScope($original, 0);
        check($source['uri'] === $key, 'Publishing uses the SHA-256 of the validated bytes as the filename');
        check(traffic() === [0, 0, 1], 'Publishing validates and uploads the original file once');
        [$publishedBucket, $publishedKey, $publishedBytes, $uploadOptions] = OssClient::$uploads[0];
        check([$publishedBucket, $publishedKey, $publishedBytes] === [Storage::SOURCE_BUCKET, $key, $bytes]
            && ($uploadOptions[OssClient::OSS_CONTENT_TYPE] ?? null) === 'image/png',
            'Publication uploads the exact validated image');
        $receipt = $source['oss_snapshot'] ?? [];
        $etag = '"' . OssClient::$uploadHeaders['etag'] . '"';
        check(preg_match('/\A[a-f0-9]{64}\z/', $receipt['location'] ?? '') === 1, 'OSS location uses a hashed identity');
        check(($receipt['sha256'] ?? null) === $hash && ($receipt['etag'] ?? null) === $etag
            && ($receipt['version_id'] ?? null) === OssClient::$uploadHeaders['x-oss-version-id'],
            'The upload receipt binds hash, ETag and version');

        $source = json_decode(json_encode($source, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $item = Media::copyToUser($source, 7, 17);
        check(traffic() === [1, 0, 1], 'Eligible same-bucket copy does not download or upload through PHP');
        [$fromBucket, $fromKey, $toBucket, $toKey, $options] = OssClient::$copies[0];
        check([$fromBucket, $fromKey, $toBucket, $toKey] === [Storage::SOURCE_BUCKET, $key, Storage::SOURCE_BUCKET, preparedKey(17, $hash)],
            'OSS copies the published object into the user-owned path');
        check(($options['headers']['x-oss-copy-source-if-match'] ?? null) === $etag
            && ($options['versionId'] ?? null) === 'fixture%2Bversion%2F1%3D',
            'Conditional copy uses the archived ETag and URL-encoded version');
        $saved = $db->name('tenant_file')->where('id', $item)->find();
        check($saved['uri'] === preparedKey(17, $hash) && $saved['source_id'] === 17 && $saved['tenant_id'] === 7
            && $saved['source'] === FileEnum::SOURCE_USER && $saved['name'] === 'fixture.png'
            && $saved['storage_scope'] === 'platform' && $saved['storage_engine'] === 'aliyun'
            && $saved['storage_domain'] === Storage::DOMAIN, 'Copy creates the same user-owned file record as archive fallback');
        check(Media::copyToUser($source, 7, 17) === $item && traffic() === [1, 0, 1], 'Reusing the prepared record performs no storage work');

        $legacy = $source;
        unset($legacy['oss_snapshot']);
        Media::copyToUser($legacy, 7, 18);
        check(traffic() === [1, 1, 2] && OssClient::$uploads[1][2] === $bytes, 'Legacy snapshots use verified download and upload');

        Storage::$targetBucket = 'fixture-separate-bucket';
        Media::copyToUser($source, 7, 19);
        check(traffic() === [1, 2, 3] && OssClient::$uploads[2][0] === Storage::$targetBucket,
            'Different buckets use verified fallback into the destination bucket');
        Storage::$targetBucket = Storage::SOURCE_BUCKET;

        $otherProvider = array_replace($source, ['storage_engine' => 'qiniu', 'storage_domain' => 'https://qiniu-fixture.test']);
        Media::copyToUser($otherProvider, 7, 20);
        check(traffic() === [1, 3, 4], 'A different source provider uses verified fallback');

        $historical = array_replace($source, ['storage_domain' => 'https://historical-fixture.test']);
        Media::copyToUser($historical, 7, 21);
        check(traffic() === [1, 4, 5] && OpenSafeHttp::$downloads[3][0] === 'https://historical-fixture.test/' . $key,
            'A changed source domain uses the recorded address for verified fallback');

        $unpublished = array_replace($source, ['uri' => 'uploads/other/' . $hash . '.png']);
        Media::copyToUser($unpublished, 7, 22);
        check(traffic() === [1, 5, 6], 'A SHA-shaped filename outside published paths does not qualify for direct copy');

        OssClient::$failCopy = true;
        Media::copyToUser($source, 7, 23);
        check(traffic() === [2, 6, 7] && OssClient::$uploads[6][2] === $bytes, 'A rejected OSS copy falls back to verified bytes');

        OpenSafeHttp::$bytes = $bytes . 'changed';
        try {
            Media::copyToUser($source, 7, 24);
            throw new RuntimeException('Expected the changed image bytes to be rejected');
        } catch (InvalidArgumentException $error) {
            check($error->getMessage() === '共享模板素材发生变化，请联系管理员', 'Fallback rejects a SHA-256 mismatch');
        }
        check(traffic() === [3, 7, 7] && !$db->name('tenant_file')->where('source_id', 24)->find(),
            'A failed copy with changed bytes does not upload or create a prepared file');

        OssClient::$failCopy = false;
        unset(OssClient::$uploadHeaders['x-oss-version-id']);
        $unversioned = Media::copyToScope($original, 0);
        check(array_key_exists('version_id', $unversioned['oss_snapshot']) && $unversioned['oss_snapshot']['version_id'] === null,
            'The publication receipt permits an unversioned OSS object');
        Media::copyToUser($unversioned, 7, 25);
        $options = OssClient::$copies[3][4];
        check(traffic() === [4, 7, 8] && ($options['headers']['x-oss-copy-source-if-match'] ?? null) === $etag
            && !array_key_exists('versionId', $options), 'Unversioned OSS copies still require the matching ETag');

        OpenSafeHttp::$bytes = $bytes;
        Storage::$targetScope = 'tenant';
        $tenantSnapshot = Media::copyToScope($original, 7);
        Media::copyToUser($tenantSnapshot, 7, 26);
        check(traffic() === [4, 8, 10], 'Unversioned tenant-managed snapshots use verified fallback');

        OssClient::$uploadHeaders['x-oss-version-id'] = 'fixture-tenant-version';
        $tenantSnapshot = Media::copyToScope($original, 7);
        Media::copyToUser($tenantSnapshot, 7, 27);
        check(traffic() === [5, 8, 11] && OssClient::$copies[4][4]['versionId'] === 'fixture-tenant-version',
            'Versioned tenant-managed snapshots can copy the exact version');

        echo "PASS: published template OSS copy, verified fallback and file reuse\n";
    } finally {
        foreach (glob($fixture . '/runtime/minidrama_template_file_*.lock') ?: [] as $lock) {
            unlink($lock);
        }
        unlink($input);
        rmdir($fixture . '/runtime');
        rmdir($fixture . '/public');
        rmdir($fixture);
    }
}
