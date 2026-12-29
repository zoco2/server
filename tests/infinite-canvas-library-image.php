<?php
declare(strict_types=1);

// php tests/infinite-canvas-library-image.php (pdo_sqlite, mbstring). No network or production data.
namespace app\common\service\minidrama {
    final class MiniDramaRoleImages
    {
        public static string $url;
        public static function imageUrl($asset): string
        {
            return (int)$asset['id'] === 11 ? self::$url : str_replace('img_Test', 'img_Other', self::$url);
        }
    }
}

namespace app\common\service\storage {
    final class StorageConfigService
    {
        public static function currentTenantId(): int { return request()->tenantId; }
        public static function getEffectiveConfig(): array { return ['scope' => 'tenant', 'default' => 'local']; }
        public static function getEffectiveDomain(): string { return 'https://tenant.example'; }
    }
}

namespace WpOrg\Requests {
    final class Requests
    {
        public static array $calls = [];
        public static int $status = 200;
        public static string $bytes;
        public static int $length;
        public static function get($url, $headers, $options): object
        {
            self::$calls[] = [$url, $headers, $options];
            file_put_contents($options['filename'], self::$bytes);
            return (object)['status_code' => self::$status, 'headers' => [
                'content-type' => 'image/png', 'content-length' => (string)self::$length,
            ]];
        }
    }
}

namespace {
    use app\api\controller\InfiniteCanvasController;
    use app\common\enum\FileEnum;
    use app\common\service\minidrama\MiniDramaRoleImages;
    use app\Request;
    use think\App;
    use think\facade\Config;
    use think\facade\Db;
    use think\Model;
    use WpOrg\Requests\Requests;

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }

    function public_path(): string { return $GLOBALS['directory'] . DIRECTORY_SEPARATOR; }

    function copyImage(array $changes = [], string $method = 'POST'): array
    {
        global $app, $path;
        $params = $changes + ['owner_id' => '8', 'tenant_id' => '3', 'kind' => 'role', 'id' => 17, 'path' => $path];
        $request = (new Request())->withServer([
            'REQUEST_METHOD' => $method, 'HTTPS' => 'on', 'HTTP_HOST' => 'tenant.example',
        ])->withPost($params);
        $request->tenantId = 3;
        $request->userInfo = ['tenant_id' => 3, 'user_id' => 8];
        $app->instance('request', $request);
        return (new InfiniteCanvasController($app))->libraryImage()->getData();
    }

    $root = dirname(__DIR__);
    $loader = require $root . '/vendor/autoload.php';
    $loader->setPsr4('app\\', [$root . '/app']);
    require $root . '/vendor/topthink/framework/src/helper.php';
    $app = new App($root);
    $directory = sys_get_temp_dir() . '/canvas-test-' . bin2hex(random_bytes(8));
    Config::set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $directory]]], 'cache');
    Config::set(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'trigger_sql' => false,
    ]]], 'database');
    Config::set(['file_image' => ['jpg', 'png', 'webp']], 'project');
    Model::setDb($app->make('db'));
    Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, tactics INTEGER, delete_time INTEGER)');
    Db::execute('INSERT INTO la_tenant VALUES (3, 0, NULL)');
    Db::execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, cid INTEGER, type INTEGER,
        name TEXT, uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, source INTEGER,
        source_id INTEGER, upload_origin TEXT, create_time INTEGER, delete_time INTEGER)');
    foreach (['role', 'product'] as $kind) {
        Db::execute("CREATE TABLE la_minidrama_$kind (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
            name TEXT, description TEXT, cover_asset_id INTEGER, delete_time INTEGER)");
        Db::execute("INSERT INTO la_minidrama_$kind VALUES
            (17,3,8,'mine','',11,NULL), (18,3,9,'other','',11,NULL), (19,4,8,'other tenant','',11,NULL),
            (20,3,0,'shared','',11,NULL), (21,3,8,'deleted','',11,1)");
    }
    Db::execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        target_kind TEXT, target_id INTEGER, file_id INTEGER, delete_time INTEGER)');
    Db::execute("INSERT INTO la_minidrama_asset VALUES (11,3,8,'role',17,NULL,NULL),
        (12,3,8,'product',17,NULL,NULL), (13,3,8,'product',17,NULL,NULL)");

    $path = '/model-hub/' . str_repeat('a', 64) . '/images/img_Test.png';
    $origin = 'https://zoco2.oss-cn-beijing.aliyuncs.com';
    MiniDramaRoleImages::$url = $origin . $path . '?x-oss-signature=fresh';
    Requests::$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/5ZkAAAAASUVORK5CYII=');
    Requests::$length = strlen(Requests::$bytes);
    try {
        foreach ([['owner_id' => 9], ['tenant_id' => 4], ['kind' => 'store'], ['id' => 0], ['id' => 18],
            ['id' => 19], ['id' => 20], ['id' => 21], ['path' => $path . '?signature=old'],
            ['path' => $origin . $path], ['path' => str_replace('Test', 'Old', $path)]] as $bad) {
            check(copyImage($bad)['code'] === 0, 'Reject ' . json_encode($bad));
        }
        check(copyImage([], 'GET')['code'] === 0, 'POST only');
        MiniDramaRoleImages::$url = $origin . '.example' . $path . '?x-oss-signature=fake';
        check(copyImage()['code'] === 0 && !Requests::$calls, 'Invalid sources never reach storage');
        MiniDramaRoleImages::$url = $origin . $path . '?x-oss-signature=fresh';
        foreach (['role', 'product'] as $kind) {
            $chosen = $kind === 'role' ? $path : str_replace('Test', 'Other', $path);
            $result = copyImage(['kind' => $kind, 'path' => $chosen]);
            check($result['code'] === 1, json_encode($result, JSON_UNESCAPED_UNICODE));
            $file = Db::name('tenant_file')->where('id', $result['data']['fileId'])->find();
            check($file['tenant_id'] === 3 && $file['source_id'] === 8 && $file['source'] === FileEnum::SOURCE_USER
                && $file['type'] === FileEnum::IMAGE_TYPE, 'User-owned image receipt');
            check($result['data']['url'] === 'https://tenant.example/' . $file['uri'], 'Permanent URL ' . $result['data']['url']);
            check(file_get_contents(public_path() . $file['uri']) === Requests::$bytes, 'Original bytes');
            [$url, $headers, $opts] = end(Requests::$calls);
            check($url === $origin . $chosen . '?x-oss-signature=fresh' && !$headers
                && !$opts['follow_redirects'] && $opts['max_bytes'] === 33554433, 'Only the fresh signed object');
        }
        Requests::$status = 302;
        check(copyImage()['code'] === 0, 'Reject redirects');
        Requests::$status = 200;
        Requests::$length++;
        check(copyImage()['code'] === 0, 'Reject a truncated image');
        Requests::$bytes = 'not an image';
        Requests::$length = strlen(Requests::$bytes);
        check(copyImage()['code'] === 0 && Db::name('tenant_file')->count() === 2, 'Reject invalid image bytes');
        foreach (Requests::$calls as [, , $opts]) {
            check(!file_exists($opts['filename']) && !file_exists($opts['filename'] . '.png'), 'Clean temporary files');
        }
        echo "Canvas library image tests passed\n";
    } finally {
        foreach (glob($directory . '/uploads/images/*/*') as $file) unlink($file);
        foreach (glob($directory . '/uploads/images/*') as $date) rmdir($date);
        foreach (['/uploads/images', '/uploads', ''] as $suffix) {
            if (is_dir($directory . $suffix)) rmdir($directory . $suffix);
        }
    }
}
