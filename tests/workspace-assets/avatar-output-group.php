<?php

declare(strict_types=1);

use app\common\service\AvatarOutputGroupService as Groups;
use app\api\controller\WorkGroupController;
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

Db::name('work_group')->insert(['id' => 15, 'tenant_id' => 2, 'user_id' => 7, 'type' => 'video']);
$request = new \app\Request();
$request->withServer(['REQUEST_METHOD' => 'POST'])->withPost([
    'ref' => 'digital_human:result:1', 'from_group_id' => 10, 'to_group_id' => 15,
]);
$request->tenantId = 2;
$request->userId = 7;
$request->userInfo = ['tenant_id' => 2, 'user_id' => 7];
$app->instance('request', $request);
verify((new WorkGroupController($app))->moveVideo()->getData()['code'] === 1, 'move an existing avatar video');
verify(Library::groupedAvatarVideos(2, 7, 10, 1, 2)['count'] === 0, 'avatar video leaves its old group');
verify(array_column(Library::groupedAvatarVideos(2, 7, 15, 1, 2)['lists'], 'ref') === ['digital_human:result:1'],
    'avatar video appears in its new group');

echo "PASS: avatar output groups, pagination and account isolation\n";
