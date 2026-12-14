<?php
declare(strict_types=1);

use app\api\controller\WorkspaceAssetController;
use app\common\service\membership\MembershipService;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = new think\App(dirname(__DIR__, 2));
$app->setRuntimePath(sys_get_temp_dir() . '/workspace-pages-' . bin2hex(random_bytes(5)) . '/');
$app->initialize();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string)$error . PHP_EOL);
    exit(1);
});
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
]]], 'database');

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function callLibrary(string $action, array $params, int $tenant = 2): array
{
    global $app;
    $request = new app\Request();
    $request->withServer(['REQUEST_METHOD' => 'GET'])->withGet($params);
    $request->tenantId = $tenant;
    $request->userId = 7;
    $request->userInfo = ['tenant_id' => 2, 'user_id' => 7];
    $app->instance('request', $request);
    return (new WorkspaceAssetController($app))->$action()->getData();
}

Db::execute('CREATE TABLE la_tenant(id INTEGER PRIMARY KEY,sn TEXT,tactics INTEGER,delete_time INTEGER)');
Db::execute("INSERT INTO la_tenant VALUES (2,'shared',0,NULL)");
$configReads = 0;
Db::connect()->getPdo()->sqliteCreateFunction('read_config', static function () use (&$configReads) {
    ++$configReads;
    return '{"domain":"https://cdn.example.test"}';
});
Db::execute("CREATE VIEW la_config AS SELECT 'storage' AS type, 'aliyun' AS name, read_config() AS value");
Db::execute('CREATE TABLE la_app(code TEXT,status TEXT)');
Db::execute("INSERT INTO la_app VALUES ('aigc_image','installed'),('aigc_video','installed'),
    ('aigc_product_image','installed'),('aigc_digital_human','installed')");
Db::execute('CREATE TABLE la_tenant_app(tenant_id INTEGER,app_code TEXT,buy_status TEXT,enable_status TEXT,shelf_status TEXT)');
Db::execute('CREATE TABLE la_tenant_app_order(tenant_id INTEGER,app_code TEXT,pay_status INTEGER,after_expire_time INTEGER)');
Db::execute('CREATE TABLE la_membership_plan_app(tenant_id INTEGER,app_code TEXT,plan_id INTEGER)');
Db::execute('CREATE TABLE la_membership_plan(id INTEGER,tenant_id INTEGER,status INTEGER,delete_time INTEGER)');
Db::execute('CREATE TABLE la_user_membership(id INTEGER,tenant_id INTEGER,user_id INTEGER,plan_id INTEGER,
    plan_name TEXT,app_codes TEXT,status INTEGER,expire_time INTEGER)');
Db::execute('CREATE TABLE la_membership_order(id INTEGER,tenant_id INTEGER,user_id INTEGER,plan_id INTEGER,
    pay_status INTEGER,cycle TEXT,duration_months INTEGER)');
Db::execute("INSERT INTO la_membership_plan_app VALUES (2,'aigc_digital_human',1),(2,'aigc_video',2),
    (2,'aigc_image',3),(3,'aigc_image',4)");
Db::execute('INSERT INTO la_membership_plan VALUES (1,2,1,NULL),(2,2,0,NULL),(3,2,1,123),(4,3,1,NULL)');
Db::execute("INSERT INTO la_user_membership VALUES (1,2,7,1,'test','[]',1,2147483647)");
Db::execute('CREATE TABLE la_user_asset_state(tenant_id INTEGER,user_id INTEGER,asset_ref TEXT,
    favorite INTEGER,label TEXT,trashed_at INTEGER,hidden_at INTEGER)');
Db::execute("INSERT INTO la_user_asset_state VALUES (2,7,'image:result:11',1,'',123,0),(2,8,'image:result:12',1,'',0,0)");
foreach (['image', 'video', 'product_image', 'digital_human'] as $source) {
    Db::execute("CREATE TABLE la_aigc_{$source}_task(id INTEGER PRIMARY KEY,tenant_id INTEGER DEFAULT 2,
        user_id INTEGER DEFAULT 7,delete_time INTEGER DEFAULT 0,status TEXT DEFAULT 'success',
        prompt TEXT DEFAULT 'test',create_time INTEGER DEFAULT 1,provider_params_json TEXT,
        reference_assets TEXT,provider_task_id TEXT DEFAULT 'private')");
    Db::execute("CREATE TABLE la_aigc_{$source}_result(id INTEGER PRIMARY KEY,tenant_id INTEGER DEFAULT 2,
        user_id INTEGER DEFAULT 7,delete_time INTEGER DEFAULT 0,task_id INTEGER,image_uri TEXT,video_uri TEXT,
        status TEXT,storage_engine TEXT DEFAULT 'aliyun',storage_scope TEXT DEFAULT 'platform',result_json TEXT DEFAULT 'private')");
}
for ($id = 1; $id <= 101; ++$id) {
    Db::name('aigc_image_task')->insert(['id' => $id, 'provider_params_json' => '{"ratio":"4:3","token":"private"}',
        'reference_assets' => '[{"url":"/ref.png","token":"private"}]']);
    Db::name('aigc_image_result')->insert(['id' => $id, 'task_id' => $id, 'image_uri' => "uploads/$id.png"]);
}
Db::execute('INSERT INTO la_aigc_image_task(id,tenant_id,user_id,delete_time) VALUES (102,2,8,0),(103,3,7,0),(104,2,7,123)');
Db::execute("INSERT INTO la_aigc_image_result(id,task_id,tenant_id,user_id,delete_time,image_uri) VALUES
    (102,101,2,7,0,'uploads/101.png'),(103,101,2,7,0,'uploads/extra.png'),
    (104,101,2,8,0,'private'),(105,101,3,7,0,'private'),(106,101,2,7,10,'private')");
Db::execute("INSERT INTO la_aigc_video_task(id,status) VALUES (1,'success'),(2,'failed'),(3,'running')");
Db::execute("INSERT INTO la_aigc_video_result(id,task_id,video_uri) VALUES (7,1,'uploads/video.mp4')");
Db::execute("INSERT INTO la_aigc_product_image_task(id,status) VALUES (3,'failed')");
Db::execute("INSERT INTO la_aigc_digital_human_task(id,status) VALUES (4,'failed')");

$flags = callLibrary('state', ['flags_only' => '1']);
check($flags['code'] === 1 && count($flags['data']['states']) === 1 && !isset($flags['data']['supplemental']), 'lightweight state');
check(!Db::name('aigc_image_result')->where('id', 11)->value('delete_time'), 'state flags should not run deletion repair');
$params = ['sources' => 'image,video,product_image,digital_human'];
$response = callLibrary('taskPages', $params);
check($response['code'] === 1, 'task pages failed: ' . $response['msg']);
$pages = $response['data']['pages'];
check($pages['product_image'] === ['lists' => [], 'has_more' => false]
    && $pages['digital_human'] === ['lists' => [], 'has_more' => false], 'tenant shelf and membership gates');
check(MembershipService::appRequiresMembership(2, 'aigc_digital_human')
    && !MembershipService::appRequiresMembership(2, 'aigc_image'), 'single membership checks match bulk access');
check($configReads === 1, 'each storage config should be loaded once per request: ' . $configReads);
check($pages['image']['has_more'] && count($pages['image']['lists']) === 101, 'pagination counts tasks and groups results');
$rows = $pages['image']['lists'];
check($rows[0]['ref'] === 'image:result:101' && $rows[1]['ref'] === 'image:result:103', 'image order and duplicate URIs');
check($rows[0]['raw']['status'] === 'success' && !isset($rows[0]['raw']['tenant_id']), 'task status and private metadata');
check($rows[0]['raw']['provider_params_json']['ratio'] === '4:3' && !str_contains(json_encode($pages), 'private'), 'display fields only');
check(!$pages['video']['has_more'] && array_column($pages['video']['lists'], 'ref') === ['video:task:2', 'video:result:7'], 'failed and running tasks');
check(str_ends_with($pages['video']['lists'][1]['raw']['video_url'], '/uploads/video.mp4'), 'playable URL');
$last = callLibrary('taskPages', ['sources' => 'image', 'page_no' => 2])['data']['pages']['image'];
check($configReads === 2, 'no reuse of credentials across requests');
check(!$last['has_more'] && array_column($last['lists'], 'ref') === ['image:result:1'], 'last task page');
Db::execute("UPDATE la_user_membership SET app_codes = '[\"aigc_digital_human\"]' WHERE id = 1");
$entitled = callLibrary('taskPages', ['sources' => 'digital_human'])['data']['pages']['digital_human'];
check(array_column($entitled['lists'], 'ref') === ['digital_human:task:4'], 'active membership unlocks the requested tool');
check(callLibrary('taskPages', ['sources' => 'unknown'])['code'] !== 1, 'source allowlist');
check(callLibrary('taskPages', $params, 3)['code'] !== 1, 'mismatched request tenant');
echo "PASS: scoped workspace task pages, flags, membership, multiple results, pagination and display fields\n";
