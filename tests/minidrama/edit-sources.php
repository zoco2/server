<?php

declare(strict_types=1);

// php tests/minidrama/edit-sources.php
use app\common\service\minidrama\MiniDramaEditSources;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\smart_edit\SmartEditSubtitleStyle;
use think\App;
use think\DbManager;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function reject(array $jobs, string $message, int $tenant = 7, int $user = 8, int $project = 532): void
{
    try {
        MiniDramaEditSources::resolveDetails($tenant, $user, $project, $jobs);
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('无效来源未被拒绝：' . $message);
}

$root = dirname(__DIR__, 2);
$loader = require $root . '/vendor/autoload.php';
$loader->setPsr4('app\\', $root . '/app');
require_once $root . '/vendor/topthink/framework/src/helper.php';
$app = new App($root);
$request = new \app\Request();
$request->tenantId = 7;
$request->userId = 8;
$app->instance('request', $request);
$db = new DbManager();
$app->instance(DbManager::class, $db);
$db->setConfig(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
]]]);
$owner = 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER';
$db->execute("CREATE TABLE la_minidrama_project ($owner, delete_time INTEGER)");
$db->execute("CREATE TABLE la_minidrama_shot ($owner, project_id INTEGER, dialogue TEXT, delete_time INTEGER, duration_ms INTEGER)");
$db->execute("CREATE TABLE la_minidrama_job ($owner, project_id INTEGER, shot_id INTEGER, action TEXT, status TEXT,
    model_hub_call_id INTEGER, input_json TEXT)");
$db->execute("CREATE TABLE la_model_hub_call ($owner, capability TEXT, status TEXT, result TEXT)");
$db->execute("CREATE TABLE la_minidrama_asset ($owner, target_kind TEXT, target_id INTEGER, job_id INTEGER,
    media_kind TEXT, output_no INTEGER, gateway_resource_id TEXT, delete_time INTEGER)");
$db->execute('INSERT INTO la_minidrama_project VALUES (532,7,8,NULL),(533,7,8,NULL)');
$db->execute("INSERT INTO la_minidrama_shot VALUES (755,7,8,532,'改过的新台词',NULL,12000),(756,7,8,532,'新台词',NULL,9500)");
foreach ([
    [486, 755, 'vid_old', 5, "画面：门头“咖啡店”\n台词：小林（惊喜）：“今天有优惠吗？”\n店员：“有！”"],
    [487, 756, 'vid_other', '6', '旁白：等你来。'],
    [488, 755, 'vid_new', 8, '台词：无台词'],
] as [$job, $shot, $video, $seconds, $prompt]) {
    $db->execute("INSERT INTO la_minidrama_job VALUES (?,7,8,532,?,'shot_video','completed',?,?)",
        [$job, $shot, $job + 100, json_encode(compact('seconds', 'prompt'), JSON_THROW_ON_ERROR)]);
    $db->execute("INSERT INTO la_model_hub_call VALUES (?,7,8,'video','settled',?)", [$job + 100,
        json_encode(['minidrama_shot_video' => true, 'gateway_video_id' => $video, 'video_status' => 'completed'])]);
    $db->execute("INSERT INTO la_minidrama_asset VALUES (?,7,8,'shot',?,?,'video',1,?,NULL)", [$job + 200, $shot, $job, $video]);
}

$queries = [];
$db->listen(static function (string $sql) use (&$queries): void {
    if (!str_starts_with($sql, 'PRAGMA table_info')) {
        $queries[] = $sql;
    }
});
$resolve = static fn(array $jobs): array => MiniDramaEditSources::resolveDetails(7, 8, 532, $jobs);
$rows = $resolve([488, '486', 487, 486]);
check(count($queries) === 1 && str_starts_with($queries[0], 'SELECT '), '批量来源应仅执行一次读取');
$old = ['video_id' => 'vid_old', 'seconds' => 5, 'dialogue' => '今天有优惠吗？有！'];
check($rows === [
    ['video_id' => 'vid_new', 'seconds' => 8, 'dialogue' => ''], $old,
    ['video_id' => 'vid_other', 'seconds' => 6, 'dialogue' => '等你来。'], $old,
], '历史版本、顺序、重复引用或生成时的台词和时长不正确');
$style = SmartEditSubtitleStyle::withDialogue(['options' => ['align_dialogue' => true]], $rows);
check($style['alignment_texts'] === ['', '今天有优惠吗？有！', '等你来。', '今天有优惠吗？有！'], '自动字幕与分镜顺序不符');
check($resolve(array_fill(0, SmartEditService::MAX_CLIPS, 486)) === array_fill(0, SmartEditService::MAX_CLIPS, $old),
    '片段数上限应可用');

foreach ([[], [1 => 486], [null], [true], [486.0], ['+486'], ['0486'], ['486a'], [' 486'], [0], [-1], [999],
    ['9223372036854775808'], ['vid_old'], ['https://example.invalid/clip.mp4'], [['job_id' => 486]],
    [487, 999], array_fill(0, SmartEditService::MAX_CLIPS + 1, 486)] as $invalid) {
    reject($invalid, json_encode($invalid));
}
reject([486], '其他项目', project: 533);
reject([486], '其他租户', tenant: 9);
reject([486], '其他用户', user: 9);
$request->tenantId = 9;
reject([486], '当前租户不符');
$request->tenantId = 7;
$request->userId = 9;
reject([486], '当前用户不符');
$request->userId = 8;

// 每次只改一处，保证其余表的有效关联不能绕过对应的所有者、项目或产物校验。
foreach ([
    'minidrama_project' => [532, ['delete_time' => 1]],
    'minidrama_shot' => [755, ['delete_time' => 1, 'project_id' => 533]],
    'minidrama_job' => [486, ['project_id' => 533, 'shot_id' => 999, 'action' => 'role_image', 'status' => 'in_progress',
        'model_hub_call_id' => null]],
    'model_hub_call' => [586, ['capability' => 'image', 'status' => 'running']],
    'minidrama_asset' => [686, ['target_kind' => 'role', 'target_id' => 756, 'job_id' => 999, 'media_kind' => 'image',
        'output_no' => 2, 'gateway_resource_id' => 'vid_wrong', 'delete_time' => 1]],
] as $table => [$id, $changes]) {
    foreach (['tenant_id' => 9, 'user_id' => 9] + $changes as $column => $value) {
        $db->startTrans();
        try {
            $db->name($table)->where('id', $id)->update([$column => $value]);
            reject([487, 486], "$table.$column");
        } finally {
            $db->rollback();
        }
    }
}
foreach (['{', 'null', '{}', '{"minidrama_shot_video":1}', '{"minidrama_shot_video":true,"video_status":"failed"}',
    '{"minidrama_shot_video":true,"gateway_video_id":null}'] as $bill) {
    $db->name('model_hub_call')->where('id', 586)->update(['result' => $bill]);
    reject([486], '调用单校验 ' . $bill);
}
$db->name('model_hub_call')->where('id', 586)->update(['result' => '{"minidrama_shot_video":true}']);
$db->name('minidrama_job')->where('id', 486)->update(['input_json' => null]);
check($resolve([486]) === [['video_id' => 'vid_old', 'seconds' => 12, 'dialogue' => '']],
    '缺少生成快照时可沿用分镜时长，不能从新剧本补取台词');
$db->name('minidrama_shot')->where('id', 755)->update(['duration_ms' => null]);
check($resolve([486])[0]['seconds'] === 0, '缺少分镜时长时保留未知值');
$db->name('minidrama_asset')->where('id', 686)->update(['gateway_resource_id' => 'https://example.invalid/clip.mp4']);
reject([486], '产物不能使用外部 URL');

echo "minidrama edit sources passed\n";
