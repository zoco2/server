<?php

declare(strict_types=1);

use app\api\controller\v1\MinidramaController;
use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaShot;
use app\common\service\minidrama\MiniDramaLibrary as Library;
use app\common\service\minidrama\MiniDramaReferenceMaterials;
use app\common\service\minidrama\MiniDramaScripts;
use app\common\service\minidrama\MiniDramaVideoReferences;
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

function reject(callable $save, string $label): void
{
    try {
        $save();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($label);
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

$base = 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT, description TEXT,
    cover_asset_id INTEGER, create_time INTEGER, update_time INTEGER, delete_time INTEGER';
$db->execute("CREATE TABLE la_minidrama_role ($base)");
$db->execute("CREATE TABLE la_minidrama_product ($base, brand TEXT, specification TEXT, selling_points TEXT, demo_action TEXT)");
$db->execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, script_text TEXT, template_id INTEGER, form_values_json TEXT, form_schema_json TEXT, create_time INTEGER,
    update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_shot (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    project_id INTEGER, sort_no INTEGER, name TEXT, prompt_template TEXT, dialogue TEXT, duration_ms INTEGER,
    bindings_json TEXT, model_options_json TEXT, model TEXT, provider TEXT, selected_video_asset_id INTEGER,
    create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_job (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    action TEXT, product_id INTEGER)');
$db->execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    target_kind TEXT, target_id INTEGER, file_id INTEGER, job_id INTEGER, create_time INTEGER,
    update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
$db->name('tenant')->insertAll([['id' => 7, 'sn' => 'test', 'tactics' => 0], ['id' => 8, 'sn' => 'other', 'tactics' => 0]]);
$db->execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source_id INTEGER, source INTEGER,
    type INTEGER, uri TEXT, name TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
$file = ['tenant_id' => 7, 'source' => FileEnum::SOURCE_USER, 'source_id' => 17, 'storage_engine' => 'local',
    'storage_scope' => 'platform', 'storage_domain' => '', 'type' => FileEnum::AUDIO_TYPE, 'name' => '声音.wav',
    'uri' => 'uploads/audio/user.wav', 'delete_time' => null];
foreach ([
    ['id' => 1], ['id' => 2, 'uri' => 'uploads/audio/second.mp3', 'name' => '换音.mp3'],
    ['id' => 3, 'source_id' => 18], ['id' => 4, 'tenant_id' => 8],
    ['id' => 5, 'source' => FileEnum::SOURCE_ADMIN], ['id' => 6, 'delete_time' => 1],
    ['id' => 7, 'type' => FileEnum::VIDEO_TYPE], ['id' => 8, 'uri' => 'uploads/invalid.exe'],
    ['id' => 9, 'type' => FileEnum::IMAGE_TYPE, 'uri' => 'uploads/images/role.png'],
] as $row) {
    $db->name('tenant_file')->insert($row + $file);
}
$voice = ['voice_file_id' => 1, 'voice_duration' => 3.141, 'voice_source' => 'generated',
    'voice_direction' => ' 温和 ', 'voice_text' => '你好', 'voice_url' => 'https://invalid.test/ignored'];

check(!Library::supportsRoleVoice(), '未升级时关闭角色声音');
$original = Library::save('role', 17, ['name' => '未升级的角色', 'file_ids' => [9]]);
check(!array_key_exists('voice', $original) && count(Library::list('role', 17)) === 1, '未升级时旧版创建和列表仍可用');
reject(fn() => Library::save('role', 17, ['name' => '未升级写入'] + $voice), '尚无声音表时应拒绝声音写入');
check($db->name('minidrama_role')->count() === 1, '未升级写入不能留下残缺角色');

// 直接重放迁移脚本，剥离 SQLite 不支持的 MySQL 注释、附加索引及表选项。
$migration = '20261221_minidrama_role_voice.sql';
$sql = file_get_contents($root . '/upgrade/' . $migration);
check($sql === file_get_contents($root . '/public/upgrade/' . $migration), '两个升级目录的脚本应一致');
check(str_contains(file_get_contents($root . '/public/install/db/like.sql'), trim($sql)), '新装包含声音表');
$db->execute('CREATE TABLE la_minidrama_role_voice (tenant_id INTEGER, user_id INTEGER, role_id INTEGER)');
$db->connect()->getSchemaInfo('la_minidrama_role_voice', true);
check(!Library::supportsRoleVoice() && count(Library::list('role', 17)) === 1, '缺列时角色列表继续可用');
$db->execute('DROP TABLE la_minidrama_role_voice');
$sql = preg_replace(["/ COMMENT '[^']*'/", '/,\n  KEY [^\n]*/', '/ ENGINE=.*/'], '', $sql);
$db->execute($sql);
$db->execute($sql);
$db->connect()->getSchemaInfo('la_minidrama_role_voice', true);
check(Library::supportsRoleVoice(), '迁移可重复执行并正确开启声音功能');
check(Library::list('role', 17)[0]['voice'] === null, '未配置声音的旧角色仍可使用');
$request->setMethod('GET')->withGet(['kind' => 'role']);
check($api->library()->getData()['data']['supports_role_voice'] === true, 'V1 角色列表报告声音能力');
$request->setMethod('POST')->withPost(['kind' => 'role', 'name' => '店长', 'file_ids' => [9]] + $voice);
$role = $api->save()->getData()['data'];
$edit = ['id' => $role['id'], 'name' => '新名称'];
check($role['images'][0]['uri'] === 'uploads/images/role.png', '上传的个人角色形象保留素材相对路径');
check($role['voice']['id'] === 1 && $role['voice']['kind'] === 'audio'
    && $role['voice']['name'] === '声音.wav' && str_ends_with($role['voice']['url'], '/uploads/audio/user.wav')
    && $role['voice']['duration'] === 3.141 && $role['voice']['source'] === 'generated'
    && $role['voice']['description'] === '温和' && $role['voice']['text'] === '你好', '声音元数据回显，地址来自受权文件');
check(Library::save('role', 17, $edit)['voice'] === $role['voice'], '旧客户端改名不覆盖声音');
check(Library::list('role', 17)[0]['voice'] === $role['voice'], '再次进入列表保留声音');
check(!str_contains(json_encode(Library::scriptReferenceDetails(17, [$role['id']], null)), 'voice'),
    '试音文案和声音文件不会混入剧本起草资料');

foreach ([true, false, 0, -1, 'no', 3, 4, 5, 6, 7, 8, 9, 999] as $badId) {
    reject(fn() => Library::save('role', 17, ['voice_file_id' => $badId, 'name' => '非法修改'] + $edit + $voice),
        '拒绝跨租户、跨用户、非音频、已删除或无效文件 ' . var_export($badId, true));
}
foreach ([
    ['voice_duration' => -1], ['voice_duration' => 15.01], ['voice_duration' => 'NaN'],
    ['voice_duration' => []], ['voice_duration' => true], ['voice_source' => 'other'],
    ['voice_direction' => str_repeat('字', 301)], ['voice_text' => str_repeat('字', 81)],
] as $invalid) {
    reject(fn() => Library::save('role', 17, $invalid + $edit + $voice), '拒绝无效的声音时长、来源及文本');
}
check(Library::list('role', 17)[0]['name'] === '新名称' && Library::list('role', 17)[0]['voice']['id'] === 1,
    '校验失败完整回滚，原名称和声音保留');
reject(fn() => Library::save('role', 18, $edit + ['voice_file_id' => null]), '其他用户不能解除绑定');
check(Library::list('role', 18) === [], '其他用户不可见');
$request->tenantId = 8;
check(Library::list('role', 17) === [], '其他租户不可见');
reject(fn() => Library::save('role', 17, $edit + ['voice_file_id' => null]), '其他租户不能解除绑定');
$request->tenantId = 7;

foreach ([0, 7] as $tenant) {
    $public = $db->name('minidrama_role')->insertGetId(['tenant_id' => $tenant, 'user_id' => 0, 'name' => '共享']);
    reject(fn() => Library::save('role', 17, ['id' => $public, 'name' => '越权'] + $voice), '不能向共享角色写入声音');
}
$list = Library::list('role', 17);
check(count($list) === 4 && !array_key_exists('voice', $list[0]) && !array_key_exists('voice', $list[1]),
    '平台和租户共享角色均不附带个人声音');
$product = Library::save('product', 17, ['name' => '茶叶', 'file_ids' => [9]] + $voice);
check(!isset($product['images'][0]['uri']) && !array_key_exists('voice', $product), '商品接口保持不变');
// 由 V1 保存项目及分镜，验证视频生成使用的音频引用来自项目快照，不自动污染无对白片段。
$shot = ['role_ids' => [$role['id']], 'duration_ms' => 5000, 'use_product' => false];
$cue = '声线：@角色「' . $role['id'] . '·新名称」仅参考@音频「1·声音.wav」的音色。';
$projectInput = ['name' => '多段视频', 'role_ids' => [$role['id']], 'reference_file_ids' => [$role['voice']['id']],
    'shots' => [
        ['name' => '欢迎', 'reference_file_ids' => [1], 'prompt_template' => $cue, 'dialogue' => '欢迎光临'] + $shot,
        ['name' => '递茶', 'reference_file_ids' => []] + $shot,
        ['name' => '告别', 'reference_file_ids' => [1], 'prompt_template' => $cue, 'dialogue' => '下次见'] + $shot,
    ]];
$request->withPost($projectInput);
$projectId = $api->saveScript()->getData()['data']['id'];
$project = MiniDramaScripts::project(17, $projectId);
$shots = MiniDramaShot::where('project_id', $projectId)->order('sort_no')->select();
$references = static fn(int $index): array => MiniDramaVideoReferences::sources(17, $project, $shots[$index]);
check(isset($references(0)['audio:1']) && !isset($references(1)['audio:1']), '分镜音频按实际绑定提交');
foreach ([0, 2] as $index) {
    $sources = $references($index);
    $prompt = MiniDramaVideoReferences::prompt((string)$shots[$index]['prompt_template'], $sources);
    check(str_contains($prompt, '声线：图片1仅参考音频1的音色。')
        && MiniDramaVideoReferences::counts($sources)['audio'] === 1
        && (int)$sources['audio:1']['asset']['id'] === 1, '多段对白在视频模型提示词中映射到同一音色且只提交一次');
}
reject(fn() => MiniDramaScripts::save(17, ['reference_file_ids' => [3]] + $projectInput),
    '项目不可导入其他用户的声音');
$changed = Library::save('role', 17, $edit + ['voice_file_id' => 2, 'voice_duration' => 15]);
check($changed['voice']['id'] === 2 && $changed['voice']['source'] === 'upload'
    && $changed['voice']['text'] === '' && $db->name('minidrama_role_voice')->count() === 1, '替换声音不残留旧绑定和旧试音词');
$request->withPost($edit + ['kind' => 'role', 'voice_file_id' => false]);
check($api->save()->getData()['code'] === 0, '布尔值不能误解绑或修改声音');
$request->withPost($edit + ['kind' => 'role', 'voice_file_id' => null]);
$removed = $api->save()->getData();
check($removed['code'] === 1 && $removed['data']['voice'] === null, '显式 null 清除声音');
check(isset($references(0)['audio:1']), '重新生成已有项目仍使用保存时的声音');
check($db->name('minidrama_role_voice')->count() === 0
    && count(MiniDramaReferenceMaterials::describe(17, [1, 2])) === 2, '解除绑定不删除历史分镜文件');
Library::save('role', 17, $edit + ['voice_file_id' => 1, 'voice_duration' => 1]);
$db->name('tenant_file')->where('id', 1)->update(['delete_time' => 1]);
check(array_column(Library::list('role', 17), null, 'id')[$role['id']]['voice'] === null,
    '声音被删除时角色列表不受影响');
echo "MiniDrama role voice storage, migration, access boundaries, product and legacy clients passed.\n";
