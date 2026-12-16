<?php
declare(strict_types=1);

// Exercise the real QR creation, callback, cache and database code without contacting WeChat.
namespace WpOrg\Requests {
    final class Requests
    {
        public static string $scene = '';
        public static int $notices = 0;

        public static function post(string $url, array $headers, string $body): object
        {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $result = match (parse_url($url, PHP_URL_PATH)) {
                '/cgi-bin/stable_token' => ['access_token' => 'fixture', 'expires_in' => 7200],
                '/cgi-bin/qrcode/create' => [
                    'ticket' => 'fixture',
                    'scene' => self::$scene = $payload['action_info']['scene']['scene_str'],
                ],
                '/cgi-bin/message/template/send' => ['errcode' => 0, 'msgid' => ++self::$notices],
                default => throw new \RuntimeException('Unexpected WeChat request'),
            };
            return (object)['status_code' => 200, 'body' => json_encode($result, JSON_THROW_ON_ERROR)];
        }
    }
}

namespace app\common\service {
    final class ConfigService
    {
        public static function get(string $type, string $name, $default = null)
        {
            if (str_starts_with($name, 'staff_bind_tpl_')) return 'fixture-template';
            return ['app_id' => 'test-account', 'app_secret' => 'fixture'][$name] ?? $default;
        }
    }
}

namespace {
    use app\api\logic\merchant\StaffWechatBindingLogic;
    use app\common\enum\AdminTerminalEnum;
    use think\facade\Cache;
    use think\facade\Db;
    use WpOrg\Requests\Requests;

    $root = dirname(__DIR__, 2);
    require $root . '/vendor/autoload.php';
    require_once $root . '/vendor/topthink/framework/src/helper.php';

    function checkBinding(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }

    function issue(int $tenant, int $staff): string
    {
        app()->setRuntimePath(root_path() . 'runtime/api/');
        Cache::forgetDriver('file');
        request()->tenantId = $tenant;
        request()->userId = 22;
        request()->source = AdminTerminalEnum::USER;
        $qr = StaffWechatBindingLogic::createQrcode($staff);
        checkBinding($qr['expire_seconds'] === 600, 'QR lifetime changed');
        return Requests::$scene;
    }

    function scan(string $scene, string $user, string $event = 'SCAN', ?int $tenant = null, string $appId = 'test-account'): ?string
    {
        app()->setRuntimePath(root_path() . 'runtime/');
        // An independent callback request does not reuse the API file driver or merchant identity.
        Cache::forgetDriver('file');
        request()->tenantId = null;
        request()->userId = null;
        request()->source = null;
        return StaffWechatBindingLogic::handleCallback($tenant, $appId, [
            'Event' => $event,
            'EventKey' => ($event === 'subscribe' ? 'qrscene_' : '') . $scene,
            'FromUserName' => $user,
        ]);
    }

    $fixture = sys_get_temp_dir() . '/staff-qr-' . bin2hex(random_bytes(8));
    mkdir($fixture, 0700);
    try {
        $app = new \think\App($fixture);
        $cache = ['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => '', 'prefix' => 'la']]];
        $app->config->set($cache, 'cache');
        $app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File']]], 'log');
        $app->config->set(require $root . '/config/merchant.php', 'merchant');
        $app->config->set(['default' => 'test', 'connections' => ['test' => [
            'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
        ]]], 'database');
        \think\Model::setDb($app->db);
        Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
        Db::execute("INSERT INTO la_tenant VALUES (1, 'common', 0, NULL), (2, 'shop', 1, NULL)");
        foreach (['', '_shop'] as $suffix) {
            Db::execute("CREATE TABLE la_merchant_staff$suffix (id INTEGER PRIMARY KEY, tenant_id INTEGER,
                user_id INTEGER, store_id INTEGER, name TEXT, appid TEXT, openid TEXT, delete_time INTEGER, update_time INTEGER)");
            Db::execute("CREATE TABLE la_merchant_store$suffix (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, delete_time INTEGER)");
        }
        $employee = ['id' => 8, 'user_id' => 22, 'store_id' => 11, 'name' => 'Test'];
        Db::name('merchant_staff')->insert($employee + ['tenant_id' => 1]);
        Db::name('merchant_staff_shop')->insert($employee + ['tenant_id' => 2]);
        Db::name('merchant_staff_shop')->insert(['id' => 9, 'tenant_id' => 2] + $employee);
        $bound = static fn (string $table, int $id) => Db::name($table)->where('id', $id)->value('openid');

        $first = issue(1, 8);
        checkBinding(str_contains(scan($first, 'one', 'SCAN', 2), '失效'), 'Wrong tenant accepted');
        checkBinding(str_contains(scan($first, 'one', 'SCAN', null, 'wrong-account'), '失效'), 'Wrong app accepted');
        checkBinding($bound('merchant_staff', 8) === null && Requests::$notices === 0, 'Invalid callback mutated staff');
        checkBinding(scan($first, 'one') === '', 'New QR lost across API and callback cache directories');
        checkBinding($bound('merchant_staff', 8) === 'one', 'Shared-table employee was not bound');
        checkBinding(scan($first, 'one') === '' && Requests::$notices === 1, 'Duplicate callback sent a second notice');
        checkBinding(str_contains(scan($first, 'other'), '已使用'), 'Another scanner reused the QR');

        $second = issue(2, 8);
        checkBinding(scan($second, 'two', 'subscribe') === '', 'First subscription did not bind');
        checkBinding($bound('merchant_staff_shop', 8) === 'two', 'Tenant partition was not updated');
        checkBinding($bound('merchant_staff', 8) === 'one', 'Same ID in common table was changed');
        $conflict = issue(2, 9);
        checkBinding(str_contains(scan($conflict, 'two', 'SCAN', 2), '该微信已绑定'), 'Existing binding missed in partition');
        checkBinding($bound('merchant_staff_shop', 9) === null, 'Existing WeChat account reassigned');

        $cache['stores']['file']['path'] = $fixture . '/explicit-cache';
        $app->config->set($cache, 'cache');
        $expired = issue(2, 9);
        $key = 'merchant.staff.bind.' . substr($expired, strlen('merchant_staff_bind_'));
        $record = Cache::get($key);
        checkBinding(is_array($record), 'Explicit shared cache config ignored');
        $record['expires_at'] = time() - 1;
        Cache::set($key, $record, 600);
        checkBinding(str_contains(scan($expired, 'three'), '失效'), 'Expired QR accepted');
        checkBinding(str_contains(scan('merchant_staff_bind_' . str_repeat('0', 32), 'three'), '失效'), 'Missing QR accepted');
        $moved = issue(2, 9);
        Db::name('merchant_staff_shop')->where('id', 9)->update(['user_id' => 23]);
        checkBinding(str_contains(scan($moved, 'three'), '已变更'), 'QR survived owner change');
        checkBinding($bound('merchant_staff_shop', 9) === null && Requests::$notices === 2, 'Invalid QR wrote a binding or notified');
        checkBinding(scan('unrelated', 'someone') === null, 'Unrelated official account event consumed');
        echo "Staff QR binding checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($fixture);
    }
}
