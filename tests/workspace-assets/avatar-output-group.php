<?php

declare(strict_types=1);

use app\common\service\AvatarOutputGroupService as Groups;
use app\common\service\WorkspaceAssetService as Library;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = new \think\App(dirname(__DIR__, 2));
$app->setRuntimePath(sys_get_temp_dir() . '/avatar-output-group-' . bin2hex(random_bytes(5)) . '/');
$app->initialize();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string)$error . PHP_EOL);
    exit(1);
});
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
]]], 'database');
Db::execute('CREATE TABLE la_work_group(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,type TEXT,delete_time INTEGER)');
Db::connect()->getPdo()->sqliteCreateFunction('CONCAT', static fn (...$args) => implode('', $args));
Db::execute('CREATE TABLE la_work_item(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,type TEXT,
    group_id INTEGER,source_ref TEXT,title TEXT,create_time INTEGER,update_time INTEGER,delete_time INTEGER)');
Db::execute('CREATE TABLE la_user_asset_state(tenant_id INTEGER,user_id INTEGER,asset_ref TEXT,trashed_at INTEGER,hidden_at INTEGER)');
Db::execute("INSERT INTO la_work_group VALUES (10,2,7,'video',NULL),(11,1,7,'video',NULL),
    (12,2,8,'video',NULL),(13,2,7,'copy',NULL),(14,2,7,'video',1)");

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

verify(Groups::validate(2, 7, 0) === 0, 'default group is allowed');
verify(Groups::validate(2, 7, '10') === 10, 'owned video group is allowed');
foreach ([11, 12, 13, 14, -1, 'invalid'] as $invalid) {
    try {
        Groups::validate(2, 7, $invalid);
        throw new RuntimeException('Invalid group was accepted');
    } catch (InvalidArgumentException) {
        // Expected.
    }
}

$task = ['id' => 1, 'tenant_id' => 2, 'user_id' => 7, 'title' => 'Avatar film'];
foreach (['digital_human' => 'aigc_digital_human', 'image_human' => 'image_human', 'pic_lipsync' => 'aigc_pic_lipsync'] as $source => $table) {
    Db::execute("CREATE TABLE la_{$table}_task(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,title TEXT,delete_time INTEGER)");
    Db::execute("CREATE TABLE la_{$table}_result(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,task_id INTEGER,
        video_uri TEXT,storage_engine TEXT,storage_domain TEXT,delete_time INTEGER)");
    Db::name($table . '_task')->insert($task + ['delete_time' => 0]);
    Db::transaction(static function () use ($table, $source, $task): void {
        Db::name($table . '_result')->insert([
            'id' => 1, 'tenant_id' => 2, 'user_id' => 7, 'task_id' => 1, 'delete_time' => 0,
            'video_uri' => 'avatar.mp4', 'storage_engine' => 'local', 'storage_domain' => 'https://assets.example',
        ]);
        Groups::register(10, $source, $task, 1);
    });
}

$page = Library::groupedAvatarVideos(2, 7, 10, 1, 2);
verify($page['count'] === 3 && array_column($page['lists'], 'ref') === ['pic_lipsync:result:1', 'image_human:result:1'], 'first page contains ordered, playable works');
verify($page['lists'][0]['raw']['title'] === 'Avatar film' && str_ends_with($page['lists'][0]['raw']['video_url'], 'avatar.mp4'), 'task title and video are available');
verify(array_column(Library::groupedAvatarVideos(2, 7, 10, 2, 2)['lists'], 'ref') === ['digital_human:result:1'], 'second page returns remaining work');
verify(Library::groupedAvatarVideos(2, 8, 10, 1, 2)['count'] === 0, 'another account cannot read the group');

Db::execute("INSERT INTO la_user_asset_state VALUES (2,7,'pic_lipsync:result:1',0,1)");
Db::name('image_human_result')->where('id', 1)->update(['delete_time' => 1]);
verify(Library::groupedAvatarVideos(2, 7, 10, 1, 2)['count'] === 1, 'hidden and deleted results are excluded');
Groups::register(14, 'digital_human', $task, 2);
verify(Db::name('work_item')->count() === 3, 'no membership is created for a removed group');

Db::execute("INSERT INTO la_work_group VALUES (20,2,7,'finished_image',NULL),(21,2,7,'copy',NULL),(22,2,7,'topic',NULL)");
Db::execute('CREATE TABLE la_tenant(id INTEGER PRIMARY KEY,sn TEXT,tactics INTEGER,delete_time INTEGER)');
Db::execute("INSERT INTO la_tenant VALUES (2,'shared',0,NULL)");
foreach (['copy', 'topic'] as $type) {
    Db::execute("CREATE TABLE la_merchant_{$type}(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,name TEXT,delete_time INTEGER)");
    Db::execute("INSERT INTO la_merchant_{$type} VALUES (1,2,7,'Text',NULL)");
}
Db::execute('CREATE TABLE la_aigc_image_task(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,title TEXT,delete_time INTEGER)');
Db::execute('CREATE TABLE la_aigc_image_result(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,task_id INTEGER,
    image_uri TEXT,storage_engine TEXT,storage_domain TEXT,delete_time INTEGER)');
Db::execute("INSERT INTO la_aigc_image_task VALUES (1,2,7,'Image',0)");
Db::execute("INSERT INTO la_aigc_image_result VALUES (1,2,7,1,'image.webp','local','https://assets.example',0)");

function groupRequest(\think\App $app, string $action, string $method, array $params): array
{
    $request = new \app\Request();
    $request->withServer(['REQUEST_METHOD' => $method])->withPost($params)->withGet($params);
    $request->tenantId = 2;
    $request->userId = 7;
    $request->userInfo = ['tenant_id' => 2, 'user_id' => 7];
    $app->instance('request', $request);
    return (new \app\api\controller\WorkGroupController($app))->$action()->getData();
}

foreach (['finished_image' => ['image:result:1', 20], 'copy' => ['merchant_copy:1', 21], 'topic' => ['merchant_topic:1', 22]]
    as $type => [$ref, $group]) {
    $move = ['type' => $type, 'ref' => $ref, 'from_group_id' => 0, 'to_group_id' => $group];
    $response = groupRequest($app, 'move', 'POST', $move);
    verify($response['code'] === 1, "move {$type} into custom group: " . $response['msg']);
    $identity = ['tenant_id' => 2, 'user_id' => 7, 'type' => $type, 'source_ref' => $ref];
    verify((int)Db::name('work_item')->where($identity)->value('group_id') === $group, "persist {$type} group");
    if ($type === 'finished_image') {
        $list = groupRequest($app, 'groupedImages', 'GET', ['group_id' => $group]);
        verify(array_column($list['data']['lists'], 'ref') === [$ref], 'moved image appears in custom group');
    }
    verify(groupRequest($app, 'move', 'POST', ['from_group_id' => $group, 'to_group_id' => 0] + $move)['code'] === 1,
        "move {$type} back to default group");
    verify((int)Db::name('work_item')->where($identity)->value('group_id') === 0, "remove {$type} from custom group");
}

Db::name('work_group')->insert(['id' => 23, 'tenant_id' => 2, 'user_id' => 7, 'type' => 'video']);
verify(groupRequest($app, 'moveVideo', 'POST', [
    'ref' => 'digital_human:result:1', 'from_group_id' => 10, 'to_group_id' => 23,
])['code'] === 1, 'move an existing avatar video');
verify(Library::groupedAvatarVideos(2, 7, 10, 1, 2)['count'] === 0, 'avatar video leaves its old group');
verify(array_column(Library::groupedAvatarVideos(2, 7, 23, 1, 2)['lists'], 'ref') === ['digital_human:result:1'],
    'avatar video appears in its new group');

$generated = [
    'video' => 'aigc_video', 'action_transfer' => 'aigc_action_transfer',
    'person_replacement' => 'aigc_person_replacement', 'smart_clip' => 'smart_clip',
    'product_promo_video' => 'aigc_product_promo_video', 'watermark_removal' => 'aigc_watermark_removal',
];
$refs = [];
foreach ($generated as $source => $table) {
    Db::execute("CREATE TABLE la_{$table}_task AS SELECT * FROM la_aigc_digital_human_task");
    Db::execute("CREATE TABLE la_{$table}_result AS SELECT * FROM la_aigc_digital_human_result");
    $refs[] = $source . ':result:1';
}
foreach (['canvas' => 'canvas_video', 'short_drama' => 'final_video'] as $source => $type) {
    Db::execute("CREATE TABLE la_aigc_{$source}_asset(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,
        asset_type TEXT,uri TEXT,storage_engine TEXT,storage_domain TEXT,delete_time INTEGER)");
    Db::execute("INSERT INTO la_aigc_{$source}_asset VALUES (1,2,7,'{$type}','movie.mp4','local','https://assets.example',0),
        (2,2,7,'shot_image','photo.png','local','https://assets.example',0)");
    $refs[] = $source . ':result:1';
}
Db::execute("CREATE TABLE la_aigc_canvas_run(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,
    project_id INTEGER,create_time INTEGER,status TEXT,run_type TEXT,result_json TEXT,delete_time INTEGER)");
Db::name('aigc_canvas_run')->insert(['id'=>1, 'tenant_id'=>2, 'user_id'=>7, 'project_id'=>3, 'create_time'=>1,
    'status'=>'success', 'run_type'=>'video', 'result_json'=>json_encode(['videos'=>[['url'=>'https://assets.example/a.mp4'],['url'=>'https://assets.example/b.mp4']]]), 'delete_time'=>0]);
$refs[] = 'canvas:task:1:2';
$moveVideo = static fn(string $ref, int $from, int $to) => groupRequest($app, 'moveVideo', 'POST', [
    'ref' => $ref, 'from_group_id' => $from, 'to_group_id' => $to,
])['code'];
foreach ($refs as $ref) {
    verify($moveVideo($ref, 0, 10) === 1, "move {$ref}");
    verify($moveVideo($ref, 0, 23) !== 1, "reject stale group for {$ref}");
}
foreach (['canvas:result:2', 'short_drama:result:2', 'canvas:task:1:3', 'image:result:1', 'video:task:1'] as $invalid) {
    verify($moveVideo($invalid, 0, 10) !== 1, "reject {$invalid}");
}
$grouped = Library::groupedAvatarVideos(2, 7, 10, 1, 50);
verify($grouped['count'] === count($refs), 'all video sources counted');
verify(array_column($grouped['lists'], 'ref') === array_reverse($refs), 'all moved videos appear in order');
foreach ($grouped['lists'] as $item) {
    verify(!empty($item['raw']['video_url']), 'video has playable url');
    verify($moveVideo($item['ref'], 10, 0) === 1, 'move back to default');
}
verify(Library::groupedAvatarVideos(2, 7, 10, 1, 50)['count'] === 0, 'source group empty after return');
echo "PASS: avatar output groups, pagination, account isolation and work item moves\n";
