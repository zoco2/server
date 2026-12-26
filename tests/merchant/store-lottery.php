<?php
declare(strict_types=1);

use app\api\controller\merchant\StoreLotteryController;
use app\api\logic\merchant\StoreDesignLogic;
use app\api\logic\merchant\StoreLotteryLogic;
use app\common\enum\AdminTerminalEnum;
use app\Request;
use think\App;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__, 2));
$app->setRuntimePath(sys_get_temp_dir() . '/store-lottery-' . bin2hex(random_bytes(5)) . '/');
$app->initialize();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string)$error . PHP_EOL);
    exit(1);
});
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
]]], 'database');
$app->config->set(['default' => 'test', 'stores' => ['test' => [
    'type' => 'File', 'path' => $app->getRuntimePath() . 'cache/',
]]], 'cache');

function checkLottery(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function callLottery(string $action, array $params = [], int $store = 42, int $tenant = 1, int $owner = 7): array
{
    global $app;
    $request = new Request();
    $request->withServer(['REQUEST_METHOD' => $action === 'detail' ? 'GET' : 'POST'])
        ->withGet(['store_id' => $store])->withPost($params);
    $request->source = AdminTerminalEnum::USER;
    $request->tenantId = $tenant;
    $request->userId = $owner;
    $request->userInfo = ['tenant_id' => $tenant, 'user_id' => $owner];
    $app->instance('request', $request);
    return (new StoreLotteryController($app))->$action()->getData();
}

Db::execute('CREATE TABLE la_tenant(id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
Db::execute("INSERT INTO la_tenant VALUES (1, 'one', 0, NULL), (2, 'two', 0, NULL)");
Db::execute('CREATE TABLE la_merchant_store(id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, logo_url TEXT, status INTEGER, delete_time INTEGER)');
Db::execute("INSERT INTO la_merchant_store VALUES (42,1,7,'A','',1,NULL), (43,1,7,'B','',1,NULL)");
Db::execute('CREATE TABLE la_merchant_store_design(tenant_id INTEGER, user_id INTEGER, store_id INTEGER,
    config TEXT, files TEXT, revision INTEGER)');
$config = [
    'features' => ['like_channels' => true, 'review_douyin' => false],
    'link' => [
        'review_meituan' => 'https://www.meituan.com/shop/1',
        'review_douyin' => 'https://www.douyin.com/shop/1',
        'like_channels' => 'https://weixin.qq.com/sph/example',
    ],
];
foreach ([42, 43] as $id) {
    Db::execute("INSERT INTO la_merchant_store_design VALUES (1,7,?,?,'[]',1)", [$id, json_encode($config)]);
}
Db::execute('CREATE TABLE la_merchant_store_lottery(tenant_id INTEGER, user_id INTEGER, store_id INTEGER,
    enabled INTEGER, prizes TEXT, revision INTEGER, update_time INTEGER, PRIMARY KEY(tenant_id,user_id,store_id))');
Db::execute('CREATE TABLE la_merchant_store_lottery_draw(tenant_id INTEGER, user_id INTEGER, store_id INTEGER,
    draw_day TEXT, visitor_hash TEXT, feature TEXT, revision INTEGER, prizes TEXT, prize_index INTEGER,
    create_time INTEGER, PRIMARY KEY(tenant_id,user_id,store_id,draw_day,visitor_hash))');

$empty = callLottery('detail');
checkLottery($empty['code'] === 1 && $empty['data'] === ['enabled' => false, 'prizes' => [], 'revision' => 0], '默认关闭');
checkLottery(!isset(StoreDesignLogic::storefront(42)['lottery_features']), '未启用时隐藏顾客入口');
checkLottery(callLottery('detail', [], 42, 2)['code'] === 0, '跨租户读取');
$prize = ['name' => '拿铁', 'probability_bp' => 10000];
$enable = ['enabled' => true, 'prizes' => [$prize], 'revision' => 0];
checkLottery(callLottery('save', $enable, 42, 1, 8)['code'] === 0, '其他商家写入');
foreach ([[], [$prize, $prize], [['name' => '茶', 'probability_bp' => 1], $prize],
    [['name' => '谢谢参与'] + $prize], [['name' => '  '] + $prize], [['probability_bp' => 0] + $prize],
    [['probability_bp' => 3.5] + $prize], [['probability_bp' => '500'] + $prize]] as $invalid) {
    checkLottery(callLottery('save', ['prizes' => $invalid] + $enable)['code'] === 0, '无效配置被保存');
}
$opened = callLottery('save', $enable);
checkLottery(($opened['data']['enabled'] ?? false) && $opened['data']['revision'] === 1, '开启抽奖');
checkLottery(callLottery('save', $enable)['code'] === 0, '旧页面覆盖新设置');
checkLottery(StoreDesignLogic::storefront(42)['lottery_features'] === ['review_meituan', 'like_channels'], '仅已配链接且开放的入口');
checkLottery(!isset(StoreDesignLogic::storefront(43)['lottery_features']), '同一商家其他门店默认关闭');

$visitor = ['visitor' => bin2hex(random_bytes(16))];
$entry = $visitor + ['feature' => 'review_meituan'];
foreach (['like_douyin', 'review_douyin', 'service_wifi', 'review_dianping'] as $feature) {
    checkLottery(callLottery('prepare', ['feature' => $feature] + $entry)['code'] === 0, '未开放、无链接或非参与入口');
}
$ready = callLottery('prepare', $entry, 42, 1, 0)['data'];
checkLottery(isset($ready['ticket']) && !isset($ready['user_id']), '匿名返回页签发抽奖凭据');
$draw = $visitor + ['ticket' => $ready['ticket'], 'confirmed' => true];
checkLottery(callLottery('draw', ['confirmed' => false] + $draw)['code'] === 0, '未确认完成');
checkLottery(callLottery('draw', ['visitor' => bin2hex(random_bytes(16))] + $draw)['code'] === 0, '换浏览器使用凭据');
checkLottery(callLottery('draw', $draw, 42, 2)['code'] === 0, '其他租户使用凭据');
$first = callLottery('draw', $draw, 42, 1, 0);
checkLottery(($first['data']['result']['index'] ?? null) === 0, '100% 中奖');
checkLottery(callLottery('draw', $draw)['data'] === $first['data'], '重试重复抽奖');
$forward = ['feature' => 'like_channels'] + $entry;
checkLottery(callLottery('prepare', $forward)['data'] === $first['data'], '换卡片应查回原结果');
$other = ['visitor' => bin2hex(random_bytes(16))] + $forward;
$another = callLottery('prepare', $other)['data'];
$pending = $other + ['ticket' => $another['ticket'], 'confirmed' => true];
$new = [['name' => '曲奇', 'probability_bp' => 1], ['name' => '茶', 'probability_bp' => 2999]];
checkLottery(callLottery('save', ['revision' => 1, 'prizes' => $new] + $enable)['code'] === 1, '修改奖品');
checkLottery(callLottery('draw', $pending)['code'] === 0, '变更前的凭据不能直接抽取新奖品');
checkLottery(callLottery('prepare', $entry)['data'] === $first['data'], '修改配置后历史中奖结果使用原快照');
$another = callLottery('prepare', $other)['data'];
$closed = callLottery('save', ['enabled' => false, 'revision' => 2, 'prizes' => []]);
checkLottery($closed['data']['prizes'] === $new && !$closed['data']['enabled'], '关闭时保留已保存配置');
checkLottery(callLottery('draw', ['ticket' => $another['ticket']] + $pending)['data'] === ['enabled' => false], '关闭后禁止抽奖');
checkLottery(Db::name('merchant_store_lottery_draw')->count() === 1, '同一访客同一门店每日只记一次');
$distribution = [];
for ($roll = 1; $roll <= 10000; ++$roll) {
    $index = StoreLotteryLogic::prizeIndex($new, $roll);
    $distribution[$index] = ($distribution[$index] ?? 0) + 1;
}
checkLottery($distribution === [0 => 1, 1 => 2999, -1 => 7000], '逐一核对万分比边界和未中奖余量');
echo "Store lottery checks passed.\n";
