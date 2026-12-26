<?php

declare(strict_types=1);

use app\api\controller\v1\MinidramaController;
use app\common\enum\AdminTerminalEnum;
use app\common\service\minidrama\MiniDramaShots;
use app\Request;
use think\App;
use think\DbManager;

$root = dirname(__DIR__, 2);
$vendor = $argv[1] ?? $root . '/vendor';
$loader = require $vendor . '/autoload.php';
$loader->setPsr4('app\\', $root . '/app');
require_once $vendor . '/topthink/framework/src/helper.php';

function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

$app = new App($root);
$db = new DbManager();
$app->instance(DbManager::class, $db);
$db->setConfig(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
]]]);
$request = new Request();
$app->instance('request', $request);
$request->source = AdminTerminalEnum::USER;
$request->tenantId = 7;
$request->userId = 17;
$api = new MinidramaController($app);

$db->execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, script_text TEXT, template_id INTEGER, form_values_json TEXT, form_schema_json TEXT,
    create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_shot (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    project_id INTEGER, sort_no INTEGER, name TEXT, prompt_template TEXT, dialogue TEXT, duration_ms INTEGER,
    bindings_json TEXT, model_options_json TEXT, model TEXT, provider TEXT, selected_video_asset_id INTEGER,
    create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
$db->name('tenant')->insert(['id' => 7, 'sn' => 'test', 'tactics' => 0]);
$original = '{"role_ids":[],"other":{"untouched":{}},"edit_history":[1],"reference_file_ids":[]}';
foreach ([
    ['id' => 1], ['id' => 2, 'tenant_id' => 8], ['id' => 3, 'user_id' => 18],
    ['id' => 4, 'delete_time' => 1], ['id' => 5, 'form_values_json' => 'broken'],
    ['id' => 6, 'form_values_json' => '[]'],
] as $item) {
    $db->name('minidrama_project')->insert($item + [
        'name' => '茶铺', 'tenant_id' => 7, 'user_id' => 17, 'form_values_json' => $original,
        'script_text' => '', 'update_time' => 100,
    ]);
}

$read = static function (int $id = 1) use ($request, $api): array {
    $request->setMethod('GET')->withGet(['project_id' => $id]);
    return $api->subtitleSettings()->getData();
};
$save = static function (array $patch, int $id = 1, bool $migrate = false) use ($request, $api): array {
    $request->setMethod('POST')->withPost(['project_id' => $id, 'settings' => $patch, 'migrate' => $migrate]);
    return $api->saveSubtitleSettings()->getData();
};
$get = static fn(int $id = 1): array => $db->name('minidrama_project')->where('id', $id)->find();
$revision = MiniDramaShots::list(17, 1)['revision'];
check($read()['data'] === ['project_id' => 1, 'settings' => null], '未设置时允许迁移');
check($save(['font' => 'KaiTi'], 1, true)['code'] === 1, '首次迁移');
$full = [
    'enabled' => false, 'auto_enabled' => true, 'font' => 'Source Han Sans CN',
    'font_size' => 120, 'y_percent' => 8, 'mode' => 'AI_FONT_TEMPLATE', 'template_id' => 'ai-caption',
];
check($save($full)['code'] === 1, '保存字幕类型、模板与样式');
check((array)$read()['data']['settings'] == $full, '跨设备读取配置');
check((array)$save(['font' => 'SimSun'], 1, true)['data']['settings'] == $full, '迟到的本地迁移不能覆盖服务端');
check($save(['auto_enabled' => false])['code'] === 1, '仅更新自动剪辑开关');
$full['auto_enabled'] = false;
check((array)$read()['data']['settings'] == $full, '更新时保留其他页面的字段');
check((int)$get()['update_time'] === 100, '字幕变更不调整项目排序');
check(MiniDramaShots::list(17, 1)['revision'] === $revision, '字幕变更不影响分镜版本');
$values = json_decode($get()['form_values_json']);
unset($values->subtitle_settings);
check(json_encode($values) === $original, '保留其它项目设置和嵌套对象');

foreach ([0, 2, 3, 4, 5, 99] as $id) {
    check($read($id)['code'] !== 1 && $save(['enabled' => false], $id)['code'] !== 1, "禁止读写无效或无权访问的项目 $id");
}
check($get(5)['form_values_json'] === 'broken', '损坏的配置不会被覆盖');
check($save(['enabled' => true, 'font_size' => 12, 'y_percent' => 92], 6)['code'] === 1, '兼容空数组项目');
$options = ['align_dialogue' => true, 'highlight' => true, 'highlight_color' => '#ffda39',
    'font_color' => '#ffffff', 'bold' => true, 'outline' => 3, 'background' => true, 'background_opacity' => 60];
check($save(['font' => 'library:douyin-meihao', 'options' => $options], 6)['code'] === 1, '字库与字幕样式可保存');
check($save(['options' => ['highlight' => false]], 6)['code'] === 1, '局部修改样式');
$saved = (array)$read(6)['data']['settings'];
check($saved['font'] === 'library:douyin-meihao' && (array)$saved['options'] === array_replace($options, ['highlight' => false]),
    '更新高亮开关保留原有样式');
foreach ([
    [], ['enabled' => 'false'], ['auto_enabled' => 1], ['font' => 'Unknown'], ['font_size' => 11],
    ['font' => 'library:fake'], ['options' => ['align_dialogue' => 1]], ['options' => ['FontUrl' => 'not allowed']],
    ['options' => ['AlignmentText' => 'unexpected']], ['options' => ['highlight_color' => 'red']],
    ['options' => ['outline' => 21]], ['options' => ['opacity' => 0]], ['options' => ['alignment' => 'free']],
    ['font_size' => 121], ['font_size' => 48.1], ['y_percent' => 7], ['y_percent' => 93],
    ['mode' => 'bad'], ['template_id' => str_repeat('a', 129)], ['role_ids' => [1]],
] as $patch) {
    check($save($patch)['code'] !== 1, '拒绝无效字段 ' . json_encode($patch));
}
check((array)$read()['data']['settings'] == $full, '无效写入不可覆盖已保存的值');
$request->userInfo = ['tenant_id' => 8];
check($read()['code'] !== 1 && $save($full)['code'] !== 1, '登录租户与请求租户不一致时禁止读写');
$request->userInfo = ['tenant_id' => 7];
$request->userId = 0;
check($read()['code'] !== 1 && $save($full)['code'] !== 1, '无登录状态拒绝读写');
echo "MiniDrama subtitle settings, isolation, migration and revision checks passed.\n";
