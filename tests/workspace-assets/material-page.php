<?php
declare(strict_types=1);

use app\api\controller\WorkspaceAssetController;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = new \think\App(dirname(__DIR__, 2));
$app->setRuntimePath(sys_get_temp_dir() . '/material-page-' . bin2hex(random_bytes(5)) . '/');
$app->initialize();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string)$error . PHP_EOL);
    exit(1);
});
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
]]], 'database');

Db::execute('CREATE TABLE la_tenant(id INTEGER PRIMARY KEY,sn TEXT,tactics INTEGER,delete_time INTEGER)');
Db::connect()->getPdo()->sqliteCreateFunction('CONCAT', static fn (...$args) => implode('', $args));
Db::execute("INSERT INTO la_tenant VALUES (1,'shared',0,NULL),(2,'separate',1,NULL)");
Db::execute("CREATE TABLE la_user_asset_state(tenant_id INTEGER,user_id INTEGER,asset_ref TEXT,
    favorite INTEGER DEFAULT 0,label TEXT DEFAULT '',trashed_at INTEGER DEFAULT 0,hidden_at INTEGER DEFAULT 0,
    UNIQUE(tenant_id,user_id,asset_ref))");
Db::execute('CREATE TABLE la_user_asset_labels(tenant_id INTEGER,user_id INTEGER,labels TEXT)');
Db::execute('CREATE TABLE la_material_usage(tenant_id INTEGER,user_id INTEGER,asset_ref TEXT)');
foreach (['', '_separate'] as $suffix) {
    Db::execute("CREATE TABLE la_tenant_file{$suffix}(id INTEGER PRIMARY KEY,tenant_id INTEGER DEFAULT 2,
        source INTEGER DEFAULT 1, source_id INTEGER DEFAULT 7, type INTEGER DEFAULT 20, cid INTEGER DEFAULT 0,
        name TEXT DEFAULT 'video',uri TEXT DEFAULT 'test.mp4',upload_origin TEXT DEFAULT 'local',
        storage_scope TEXT DEFAULT '',storage_engine TEXT DEFAULT 'local',storage_domain TEXT DEFAULT '',
        create_time INTEGER DEFAULT 100,delete_time INTEGER)");
    Db::execute("CREATE TABLE la_user_file_cate{$suffix}(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,
        pid INTEGER,delete_time INTEGER)");
}
Db::execute('INSERT INTO la_user_file_cate_separate VALUES (1,2,7,0,NULL),(2,2,7,1,NULL),(3,2,8,0,NULL)');
Db::execute('INSERT INTO la_tenant_file(id,tenant_id) VALUES(1000,1),(1001,3)');
for ($i = 1; $i <= 42; ++$i) {
    Db::name('tenant_file_separate')->insert(['id' => $i]);
}
Db::execute("UPDATE la_tenant_file_separate SET cid=2,name='A_100%店' WHERE id=1");
Db::execute("UPDATE la_tenant_file_separate SET cid=1,name='AX100店' WHERE id=2");
Db::execute("INSERT INTO la_tenant_file_separate(id,type,uri) VALUES (43,10,'i.jpg'),(44,40,'a.mp3'),
    (45,30,'a.webm'),(46,30,'a.pdf')");
Db::execute("INSERT INTO la_tenant_file_separate(id,upload_origin) VALUES (47,'finished'),(48,'')");
Db::execute('INSERT INTO la_tenant_file_separate(id,source_id) VALUES(49,8)');
Db::execute('INSERT INTO la_tenant_file_separate(id,delete_time) VALUES(50,100),(51,100),(52,NULL),(53,NULL)');
Db::execute("INSERT INTO la_user_asset_state(tenant_id,user_id,asset_ref,label,favorite,trashed_at,hidden_at) VALUES
    (2,7,'upload:result:1','todo',1,0,0),(2,7,'upload:result:51','',0,100,0),
    (2,7,'upload:result:52','',0,100,100),(2,7,'upload:result:53','',0,100,0),
    (1,7,'upload:result:42','',0,100,0),(2,8,'upload:result:42','',0,100,0)");
Db::execute("INSERT INTO la_material_usage VALUES(2,7,'upload:result:2'),(2,8,'upload:result:3')");
for ($i = 0; $i < 10; ++$i) Db::execute("INSERT INTO la_material_usage VALUES(2,7,'upload:result:1')");

function checkPage(bool $test, string $message): void
{
    if (!$test) throw new RuntimeException($message);
}

function uploads(array $params, int $tenant = 2): array
{
    global $app;
    $request = new \app\Request();
    $request->withServer(['REQUEST_METHOD' => 'GET'])->withGet($params);
    $request->tenantId = $tenant;
    $request->userId = 7;
    $request->userInfo = ['tenant_id' => $tenant, 'user_id' => 7];
    $app->instance('request', $request);
    return (new WorkspaceAssetController($app))->uploads()->getData();
}

function page(array $params = [], int $tenant = 2): array
{
    $response = uploads($params + ['type' => '20', 'page_no' => '1', 'page_size' => '20'], $tenant);
    checkPage($response['code'] === 1, 'List failed: ' . $response['msg']);
    return $response['data'];
}

$first = page();
checkPage($first['count'] === 42 && count($first['lists']) === 20 && $first['has_more'], 'First page');
checkPage($first['type_counts'] === [10=>1,20=>42,30=>1,40=>1] && $first['trash_count'] === 2, 'Global totals');
$second = page(['page_no' => 2]);
$last = page(['page_no' => 99]);
checkPage($last['page_no'] === 3 && !$last['has_more'], 'Out-of-range page after deletion');
checkPage(array_column(array_merge($first['lists'], $second['lists'], $last['lists']), 'ref') ===
    array_map(fn($id) => 'upload:result:' . $id, range(42, 1)), 'Stable page order without duplicates');
checkPage(page(['cid' => 0])['count'] === 40 && page(['cid' => 1])['count'] === 2, 'Nested and ungrouped');
$match = page(['cid' => 1, 'label' => 'todo', 'keyword' => '_100%']);
checkPage($match['count'] === 1 && $match['lists'][0]['label'] === 'todo' && $match['type_counts'][20] === 42, 'Filters before pagination');
checkPage(page(['keyword'=>'_100%'])['count'] === 1, 'Literal wildcard characters');
checkPage(page(['sort'=>'name'])['lists'][0]['ref'] === 'upload:result:2', 'Name order across pages');
checkPage(page(['view'=>'trash','page_size'=>1,'page_no'=>2])['lists'][0]['ref'] === 'upload:result:51', 'Trash page');
checkPage(page(['view'=>'picker'])['count'] === 43, 'Picker includes webm');
checkPage(page(['view'=>'picker','favorite'=>'1'])['count'] === 1, 'Favorite filter');
foreach (['unused'=>41,'used'=>2,'frequent'=>1] as $usage => $expected) {
    checkPage(page(['view'=>'picker','usage'=>$usage])['count'] === $expected, 'Usage '.$usage);
}
checkPage(page([], 1)['count'] === 1, 'Shared tenant scope');
checkPage(uploads(['type'=>20,'cid'=>3])['code'] !== 1, 'Reject foreign folder');
checkPage(uploads(['type'=>20,'page_size'=>101])['code'] !== 1, 'Page size limit');
checkPage(!isset(uploads([])['data']['type_counts']) && count(uploads([])['data']['lists']) > 20, 'Legacy uploads feed');
echo "PASS: material pagination, totals, search, folders, labels, picker, trash and tenant isolation\n";
