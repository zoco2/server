<?php

use app\api\controller\LoginController;
use app\common\cache\UserTokenCache;
use app\common\enum\LoginEnum;
use app\common\enum\user\UserTerminalEnum;
use PHPUnit\Framework\TestCase;
use think\exception\HttpResponseException;
use think\facade\Config;
use think\facade\Db;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PcAccountLoginTest extends TestCase
{
    private string $cachePath;
    private LoginController $controller;

    protected function setUp(): void
    {
        $app = new \think\App();
        $app->initialize();
        Config::set([
            'default' => 'login_test',
            'connections' => ['login_test' => [
                'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
                'fields_strict' => true, 'fields_cache' => false,
            ]],
        ], 'database');
        $this->cachePath = sys_get_temp_dir() . '/pc-account-' . bin2hex(random_bytes(8)) . '/';
        Config::set(['default' => 'file', 'stores' => ['file' => [
            'type' => 'File', 'path' => $this->cachePath, 'prefix' => '',
        ]]], 'cache');
        request()->tenantId = 2;
        request()->setMethod('POST');
        $this->controller = new LoginController($app);
        Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER DEFAULT 0, delete_time INTEGER)');
        Db::execute('CREATE TABLE la_tenant_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT)');
        Db::execute('CREATE TABLE la_user (id INTEGER PRIMARY KEY, tenant_id INTEGER, sn TEXT, account TEXT, mobile TEXT, password TEXT, nickname TEXT, avatar TEXT, is_disable INTEGER DEFAULT 0, login_time INTEGER, login_ip TEXT, update_time INTEGER, delete_time INTEGER)');
        Db::execute('CREATE TABLE la_user_session (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, terminal INTEGER, token TEXT UNIQUE, expire_time INTEGER, create_time INTEGER, update_time INTEGER)');
        Db::name('tenant_config')->insert(['tenant_id' => 2, 'type' => 'login', 'name' => 'login_way', 'value' => '[1]']);
        foreach ([1, 2] as $tenant) {
            Db::name('tenant')->insert(['id' => $tenant, 'sn' => "t$tenant"]);
            Db::name('user')->insert([
                'id' => 10 * $tenant, 'tenant_id' => $tenant, 'sn' => "u$tenant",
                'account' => 'fixture', 'mobile' => '13800000001', 'nickname' => "test$tenant",
                'avatar' => 'https://example.test/avatar.jpg',
                'password' => create_password("test-pass-$tenant", Config::get('project.unique_identification')),
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->cachePath) && is_dir($this->cachePath)) {
            $files = new RecursiveDirectoryIterator($this->cachePath, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->cachePath);
        }
    }

    private function login(string $account, string $password): array
    {
        request()->withPost([
            'terminal' => UserTerminalEnum::PC, 'scene' => LoginEnum::ACCOUNT_PASSWORD,
            'account' => $account, 'password' => $password,
        ]);
        try {
            return $this->controller->account()->getData();
        } catch (HttpResponseException $error) {
            return $error->getResponse()->getData();
        }
    }

    public function testLoginReturnsVerifiedTenantIdentityAndReusesSession(): void
    {
        self::assertSame('密码错误', $this->login('fixture', 'test-pass-1')['msg']);
        self::assertSame(0, Db::name('user_session')->count());
        $result = $this->login('fixture', 'test-pass-2');
        self::assertSame(1, $result['code'], $result['msg']);
        $data = $result['data'];
        self::assertSame(20, (int)$data['id']);
        self::assertSame('test2', $data['nickname']);
        self::assertArrayNotHasKey('password', $data);
        self::assertSame(20, (int)(new UserTokenCache())->getUserInfo($data['token'])['user_id']);
        self::assertNotEmpty(Db::name('user')->where('id', 20)->value('login_time'));
        self::assertNull(Db::name('user')->where('id', 10)->value('login_time'));
        self::assertSame($data['token'], $this->login('13800000001', 'test-pass-2')['data']['token']);
        self::assertSame(1, Db::name('user_session')->count());
    }

    public function testUnboundPcAccountReceivesItsTenantBindingRequirement(): void
    {
        Db::name('tenant_config')->insert(['tenant_id' => 2, 'type' => 'login', 'name' => 'coerce_mobile', 'value' => '1']);
        Db::name('user')->where('id', 20)->update(['mobile' => '']);
        $result = $this->login('fixture', 'test-pass-2');
        self::assertSame(1, $result['code'], $result['msg']);
        self::assertSame(1, $result['data']['coerce_mobile']);
    }
}
