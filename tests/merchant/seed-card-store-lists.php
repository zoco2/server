<?php
declare(strict_types=1);

use app\api\controller\merchant\StaffController;
use app\api\controller\merchant\StoreController;
use app\common\enum\AdminTerminalEnum;
use app\Request;
use think\App;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__, 2));
$app->setRuntimePath(sys_get_temp_dir() . '/seed-card-stores-' . bin2hex(random_bytes(5)) . '/');
$app->initialize();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string)$error . PHP_EOL);
    exit(1);
});
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
]]], 'database');
Db::execute('CREATE TABLE la_tenant(id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
if (method_exists(Db::connect()->getPdo(), 'sqliteCreateFunction')) {
    Db::connect()->getPdo()->sqliteCreateFunction('CONCAT_WS', static fn ($separator, ...$values) =>
        implode($separator, array_filter($values, static fn ($value) => $value !== null)));
}
Db::execute('CREATE TABLE la_merchant_store_lottery(tenant_id INTEGER,user_id INTEGER,store_id INTEGER,enabled INTEGER)');
Db::execute('INSERT INTO la_merchant_store_lottery VALUES (2,7,4,1),(1,7,3,1),(2,8,3,1),(2,7,2,0)');
Db::execute("INSERT INTO la_tenant VALUES (1, 'shared', 0, NULL), (2, 'separate', 1, NULL)");
foreach (['', '_separate'] as $suffix) {
    Db::execute("CREATE TABLE la_merchant_store{$suffix} (
        id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, brand_id INTEGER,
        name TEXT, phone TEXT, province TEXT, city TEXT, district TEXT, address TEXT,
        status INTEGER, create_time INTEGER, delete_time INTEGER
    )");
    Db::execute("CREATE TABLE la_merchant_staff{$suffix} (
        id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, store_id INTEGER, delete_time INTEGER
    )");
}
Db::execute('INSERT INTO la_merchant_store (id, tenant_id, user_id) VALUES (99, 2, 7)');
$firstDay = strtotime('2026-12-14 00:00:00');
$nextDay = strtotime('2026-12-15 00:00:00');
$stores = [
    [1, 2, 7, 'Case!_100%', 1, $firstDay, null],
    [2, 2, 7, 'CaseX100', 0, $nextDay - 1, null],
    [3, 2, 7, 'Case', 1, $nextDay, null],
    [4, 2, 7, 'No date', 0, 0, null],
    [5, 2, 7, 'Deleted', 1, $firstDay, $firstDay],
    [6, 2, 8, 'Another user', 1, $firstDay, null],
    [7, 1, 7, 'Another tenant', 1, $firstDay, null],
];
foreach ($stores as $store) {
    Db::execute(
        "INSERT INTO la_merchant_store_separate VALUES (?, ?, ?, 12, ?, '13800001111',
        '广东省', '深圳市', '南山区', '科技路', ?, ?, ?)",
        $store
    );
}
Db::execute('INSERT INTO la_merchant_staff_separate VALUES
    (1, 2, 7, 1, NULL), (2, 2, 7, 1, NULL), (3, 2, 7, 1, 1),
    (4, 2, 7, 2, NULL), (5, 2, 8, 2, NULL), (6, 1, 7, 2, NULL),
    (7, 2, 7, 3, NULL), (8, 2, 7, 3, NULL)');

function checkStores(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fetchStores(App $app, array $params, string $controller = StoreController::class): array
{
    $request = new Request();
    $request->withServer(['REQUEST_METHOD' => 'GET'])->withGet($params);
    $request->source = AdminTerminalEnum::USER;
    $request->tenantId = 2;
    $request->userId = 7;
    $request->userInfo = ['tenant_id' => 2, 'user_id' => 7];
    $app->instance('request', $request);
    $response = (new $controller($app))->lists()->getData();
    checkStores($response['code'] === 1, 'Merchant list request must succeed');
    return $response['data'];
}

$scene = ['scene' => 'seed_card', 'page_size' => '2'];
$page1 = fetchStores($app, $scene);
$page2 = fetchStores($app, $scene + ['page_no' => '2']);
checkStores($page1['count'] === 4 && $page2['count'] === 4, 'Total excludes deleted, other tenant, other user');
checkStores(array_column($page1['lists'], 'id') === [4, 3], 'First page is ordered and limited');
checkStores(array_column($page2['lists'], 'id') === [2, 1], 'Second page uses offset');
checkStores(array_column($page1['lists'], 'staff_count') === [0, 2], 'Zero count and grouped count');
checkStores(array_column($page2['lists'], 'staff_count') === [1, 2], 'Staff count uses tenant, owner and soft-delete scope');

checkStores(array_column($page1['lists'], 'lottery_enabled') === [true, false], 'Only enable the current merchant and tenant store');
checkStores(array_column($page2['lists'], 'lottery_enabled') === [false, false], 'Disabled and unconfigured stores stay off');
$day = ['start_date' => '2026-12-14', 'end_date' => '2026-12-14'];
$sameDay = fetchStores($app, $day + $scene);
checkStores($sameDay['count'] === 2 && array_column($sameDay['lists'], 'id') === [2, 1], 'Date range includes both ends and excludes the following day');
$combined = fetchStores($app, $day + ['brand_id' => '12', 'keyword' => '南山区科技路',
    'employee_min' => '2', 'status' => 'open', 'page_size' => '1'] + $scene);
checkStores($combined['count'] === 1 && array_column($combined['lists'], 'id') === [1], 'All filters apply before pagination');
$closed = fetchStores($app, $scene + ['status' => 'closed', 'keyword' => '1380000']);
checkStores($closed['count'] === 2 && array_column($closed['lists'], 'id') === [4, 2], 'Phone search uses the same filtered total');
$literal = fetchStores($app, $scene + ['keyword' => 'case!_100%']);
checkStores($literal['count'] === 1 && array_column($literal['lists'], 'id') === [1], 'Keyword LIKE metacharacters are literal');
checkStores(fetchStores($app, $scene + ['status' => 'renovating'])['count'] === 0, 'No recorded renovating stores');

$legacy = fetchStores($app, ['keyword' => 'Case', 'status' => '0', 'employee_min' => '100']);
checkStores($legacy['count'] === 1 && array_column($legacy['lists'], 'id') === [2], 'Existing list retains name and numeric status behavior');
checkStores(!isset($legacy['lists'][0]['staff_count']), 'Staff counts are opt-in');
checkStores($legacy['extend'] === [] && $page1['extend'] === [], 'Store workspace summary is opt-in');

$workspace = ['scene' => 'store_workspace', 'page_size' => '1', 'page_no' => '2'];
$workspaceStores = fetchStores($app, ['employee_min' => '2', 'status' => 'open'] + $workspace);
checkStores($workspaceStores['count'] === 2 && array_column($workspaceStores['lists'], 'id') === [1], 'Workspace filters apply before pagination');
checkStores(array_column($workspaceStores['lists'], 'staff_count') === [2], 'Workspace returns per-store staff counts');
checkStores($workspaceStores['extend'] === ['store_count' => 4, 'open_store_count' => 2], 'Workspace store totals are independent of the page and filters');

checkStores(!isset($workspaceStores['lists'][0]['lottery_enabled']), 'Lottery is specific to seed cards');
$workspaceStaff = fetchStores($app, ['store_id' => '1'] + $workspace, StaffController::class);
checkStores($workspaceStaff['count'] === 2 && array_column($workspaceStaff['lists'], 'id') === [1], 'Workspace staff results retain store filter and pagination');
checkStores($workspaceStaff['extend'] === [
    'staff_count' => 5,
    'staff_count_by_store' => [
        ['store_id' => 1, 'staff_count' => 2],
        ['store_id' => 2, 'staff_count' => 1],
        ['store_id' => 3, 'staff_count' => 2],
    ],
], 'Workspace staff summary includes all of the tenant and owner’s staff independent of filter');
$legacyStaff = fetchStores($app, ['store_id' => '1'], StaffController::class);
checkStores($legacyStaff['count'] === 2 && $legacyStaff['extend'] === [], 'Staff workspace summary is opt-in');
echo "Merchant workspace pagination passed.\n";
