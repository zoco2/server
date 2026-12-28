<?php

declare(strict_types=1);

use app\api\controller\v1\MinidramaController;
use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\service\minidrama\MiniDramaLibrary as Library;
use app\common\service\minidrama\MiniDramaProjectTemplates;
use app\common\service\minidrama\MiniDramaScripts as Scripts;
use app\common\service\minidrama\MiniDramaShots as Shots;
use app\common\service\minidrama\MiniDramaSubtitleSettings as Subtitles;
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

function reject(callable $action, string $label): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($label);
}

function editInput(array $snapshot): array
{
    $project = $snapshot['project'];
    return [
        'id' => $project['id'], 'revision' => $snapshot['revision'], 'name' => $project['name'],
        'script_text' => $project['script_text'], 'role_ids' => $project['role_ids'],
        'product_id' => $project['product_id'], 'shots' => $snapshot['items'],
        'reference_file_ids' => array_column($project['reference_materials'], 'id'),
    ];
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
foreach ([
    ['id' => 101], ['id' => 102], ['id' => 103], ['id' => 104, 'type' => FileEnum::AUDIO_TYPE],
    ['id' => 105, 'tenant_id' => 8], ['id' => 106, 'source_id' => 18], ['id' => 107, 'delete_time' => 1],
    ['id' => 108, 'type' => FileEnum::VIDEO_TYPE], ['id' => 109, 'source' => FileEnum::SOURCE_ADMIN],
] as $file) {
    $db->name('tenant_file')->insert($file + [
        'tenant_id' => 7, 'source' => FileEnum::SOURCE_USER, 'source_id' => 17, 'storage_engine' => 'local',
        'storage_scope' => 'platform', 'storage_domain' => '', 'type' => FileEnum::IMAGE_TYPE,
        'name' => '素材' . $file['id'], 'uri' => 'uploads/images/' . $file['id'] . '.png',
    ]);
}

$product = Library::save('product', 17, ['name' => '茶叶', 'file_ids' => [101]]);
$role = Library::save('role', 17, ['name' => '茶师', 'description' => '角色库原描述', 'file_ids' => [101]]);
$actor = [
    'kind' => 'role', 'name' => '茶师', 'prompt' => '青色长衫，低束发', 'shot_indexes' => [0, 1],
    'reference_id' => $role['id'], 'asset_id' => $role['images'][0]['id'], 'generated' => true,
];
$scene = [
    'kind' => 'scene', 'name' => '茶室', 'prompt' => "临窗茶桌\n午后光线", 'shot_indexes' => [1],
    'reference_id' => 102, 'generated' => true,
];
$plan = [
    'version' => 1, 'applied' => true, 'style' => '纪实摄影', 'ratio' => '9:16',
    'rows' => [$actor, $scene], 'scenes' => [['file_id' => 102, 'note' => '茶桌靠窗']],
];
$shot = ['role_ids' => [$role['id']], 'duration_ms' => 5000, 'use_product' => true];
$input = [
    'name' => '茶局', 'script_text' => '两盏茶', 'role_ids' => [$role['id']], 'product_id' => $product['id'],
    'reference_file_ids' => [102, 104], 'shots' => [
        ['name' => '入场', 'prompt_template' => '茶师捧茶', 'reference_file_ids' => []] + $shot,
        ['name' => '落座', 'prompt_template' => '放下茶盏', 'reference_file_ids' => [102, 104]] + $shot,
    ],
];

// 走一次 V1，让请求保留布尔值、零起始索引，并验证保存和读取使用同一份字段白名单。
$extra = ['url' => 'private-image', 'image' => 'private-image', 'task_id' => 'private-task',
    'price' => 9988, 'reserved_points' => 9988, 'error' => 'private-error'];
$posted = $plan + $extra;
$posted['rows'][0] += $extra;
$posted['scenes'][0] += $extra;
$request->setMethod('POST')->withPost(['visual_plan' => $posted] + $input);
$response = $api->saveScript()->getData();
check($response['code'] === 1, 'V1 保存失败 ' . ($response['msg'] ?? ''));
$saved = $response['data'];
$id = $saved['id'];
check(isset($saved['visual_plan']), 'V1 保存应返回生图设定');
$request->setMethod('GET')->withGet(['project_id' => $id]);
$snapshot = $api->shots()->getData()['data'];
$result = $snapshot['project']['visual_plan'];
check($saved['visual_plan'] === $result && $result['version'] === 1 && $result['applied'] === true
    && $result['style'] === $plan['style'] && $result['ratio'] === $plan['ratio'], '保存和重开保留版本、状态、风格与画幅');
foreach ($plan['rows'] as $i => $expected) {
    foreach ($expected as $key => $value) {
        check(($result['rows'][$i][$key] ?? null) === $value, "重开保留第 $i 行 $key");
    }
}
check($result['scenes'] === $plan['scenes'] && empty($result['source']), '场景备注和已关联状态正确');
$values = static fn(): array => json_decode($db->name('minidrama_project')->where('id', $id)
    ->value('form_values_json'), true, flags: JSON_THROW_ON_ERROR);
check(($values()['visual_plan'] ?? null) === $result, '数据库只保存回显的设定');
foreach ([$result, ...$result['rows'], ...$result['scenes']] as $part) {
    check(!array_intersect_key($extra, $part), '临时地址、任务状态和费用不得进入项目');
}
check(!array_key_exists('visual_plan', Scripts::list(17)[0]), '剧本列表不携带提示词');
check(!array_key_exists('visual_plan', MiniDramaProjectTemplates::bindings($snapshot))
    && !str_contains(json_encode(MiniDramaProjectTemplates::shots($snapshot), JSON_UNESCAPED_UNICODE), $actor['prompt']),
    '创建模板时不复制项目的私有提示词');
check($snapshot['items'][1]['reference_file_ids'] === [102, 104] && $snapshot['items'][1]['use_product'],
    '原商品及图像和声音绑定不变');

// 将更新时间还原，确保冲突来自提示词本身，而非刚好跨秒。
$changed = $plan;
$changed['rows'][0]['prompt'] = '蓝色长衫，低束发';
$originalEdit = editInput($snapshot);
Scripts::save(17, ['visual_plan' => $changed] + $originalEdit);
$db->name('minidrama_project')->where('id', $id)->update(['update_time' => $snapshot['project']['update_time']]);
$updated = Shots::list(17, $id);
check($updated['items'] === $snapshot['items'] && $updated['revision'] !== $snapshot['revision'],
    '只改角色提示词也更新版本');
reject(fn() => Scripts::save(17, ['visual_plan' => $plan] + $originalEdit), '拒绝过期版本覆盖提示词');
check(Library::list('role', 17)[0]['description'] === '角色库原描述', '项目私有提示词不会覆盖角色库');
reject(fn() => Shots::list(18, $id), '其他用户不能读取提示词');
reject(fn() => Scripts::save(18, ['visual_plan' => null] + editInput($updated)), '其他用户不能清空设定');
$request->tenantId = 8;
reject(fn() => Shots::list(17, $id), '相同用户在其他租户不能读取提示词');
reject(fn() => Scripts::save(17, ['visual_plan' => null] + editInput($updated)), '其他租户不能清空设定');
$request->tenantId = 7;

$edit = editInput($updated);
$noRevision = $edit;
unset($noRevision['revision'], $noRevision['shots']);
reject(fn() => Scripts::save(17, ['visual_plan' => null] + $noRevision), '只写设定也不能绕过版本检查');
$invalid = [
    '错误版本' => ['version' => 2],
    '错误确认状态' => ['applied' => 'false'],
    '错误行结构' => ['rows' => ['role' => $actor]],
    '没有关联的已确认行' => ['rows' => [['kind' => 'role', 'name' => '未关联', 'shot_indexes' => [0]]]],
    '非图片场景' => ['rows' => [['reference_id' => 104] + $scene]],
    '未绑定图片' => ['rows' => [['reference_id' => 103] + $scene]],
    '来源不明的场景说明' => ['scenes' => [['file_id' => 103, 'note' => '未关联']]],
    '声音文件的场景说明' => ['scenes' => [['file_id' => 104, 'note' => '声音']]],
    '重复场景说明' => ['scenes' => [$plan['scenes'][0], $plan['scenes'][0]]],
    '场景说明超长' => ['scenes' => [['file_id' => 102, 'note' => str_repeat('字', 301)]]],
];
foreach ([
    '错误类型' => ['kind' => 'product'], '未关联角色' => ['reference_id' => 999],
    '非当前封面' => ['asset_id' => $product['images'][0]['id']],
    '提示词过长' => ['prompt' => str_repeat('字', 2001)], '错误提示词' => ['prompt' => ['图']],
    '负分镜' => ['shot_indexes' => [-1]], '分镜越界' => ['shot_indexes' => [2]],
    '布尔分镜' => ['shot_indexes' => [true]], '错误生成状态' => ['generated' => 1],
    '已有绑定又传临时图片' => ['file_id' => 103],
] as $reason => $patch) {
    $invalid[$reason] = ['rows' => [$patch + $actor]];
}
foreach ($invalid as $reason => $patch) {
    reject(fn() => Scripts::save(17, ['name' => '不应写入', 'visual_plan' => $patch + $plan] + $edit),
        '拒绝' . $reason);
}
check(Shots::list(17, $id) === $updated, '校验失败不改动项目及关联');

// 没有 visual_plan 的入口仍可更新剧本。只清理被移除的关联，不破坏其他模块的项目数据。
$metadata = ['canvas_options' => ['position' => 18]] + $values();
$db->name('minidrama_project')->where('id', $id)->update([
    'form_values_json' => json_encode($metadata, JSON_THROW_ON_ERROR),
]);
$legacy = Scripts::save(17, ['name' => '老版本编辑'] + $edit);
check($legacy['visual_plan'] === $updated['project']['visual_plan'], '旧客户端保存保留角色与场景提示词');
$legacy = Scripts::save(17, ['reference_file_ids' => [104]] + $noRevision);
check($legacy['visual_plan']['rows'] === [$updated['project']['visual_plan']['rows'][0]]
    && $legacy['visual_plan']['scenes'] === [], '解绑图片只移除对应设定和备注');
check(Shots::list(17, $id)['items'][1]['reference_file_ids'] === [104], '分镜解绑图片后保留声音');
$legacy = Scripts::save(17, ['role_ids' => [], 'reference_file_ids' => [104]] + $noRevision);
check(!array_key_exists('visual_plan', $legacy) && !isset($values()['visual_plan']), '解绑最后一个角色清除空设定');
check($values()['canvas_options'] === $metadata['canvas_options'], '保留其他模块的项目数据');

// 已生成但尚未确认的图片只保留文件 ID。重开时通过当前租户及所有者重新解析访问地址。
$candidate = Library::save('role', 17, ['name' => '来客', 'file_ids' => [101]]);
$guest = [
    'kind' => 'role', 'name' => '来客', 'prompt' => '灰色风衣', 'shot_indexes' => [1],
    'reference_id' => $candidate['id'],
];
$confirmedGuest = ['rows' => [$guest]] + $plan;
reject(fn() => Scripts::save(17, ['visual_plan' => $confirmedGuest] + $input),
    '已确认设定不能引用尚未加入剧本的角色');
$draftRow = [
    'kind' => 'scene', 'name' => '茶园', 'prompt' => str_repeat('雾', 2000), 'shot_indexes' => [1],
    'generated' => true, 'file_id' => 103, 'review' => true,
];
$pending = [
    'applied' => false, 'rows' => [$draftRow + $extra, $guest, $actor], 'source' => [$scene + $extra],
    'scenes' => [['file_id' => 102, 'note' => str_repeat('茶', 300)]],
] + $plan;
foreach ([104, 105, 106, 107, 108, 109, 999] as $fileId) {
    $bad = ['rows' => [['file_id' => $fileId] + $draftRow]] + $pending;
    reject(fn() => Scripts::save(17, ['visual_plan' => $bad] + $input),
        '拒绝非图片、跨租户、跨用户、已删除或不存在的待关联文件 ' . $fileId);
}
foreach ([[7, 18], [8, 17]] as [$tenant, $owner]) {
    $other = $db->name('minidrama_role')->insertGetId([
        'tenant_id' => $tenant, 'user_id' => $owner, 'name' => '无权访问的角色',
    ]);
    $bad = ['rows' => [['reference_id' => $other] + $guest]] + $pending;
    reject(fn() => Scripts::save(17, ['visual_plan' => $bad] + $input), '待确认角色仍需校验用户及租户权限');
}
check(count(Scripts::list(17)) === 1, '无权限的待关联文件不会留下空项目');
$draft = Scripts::save(17, ['visual_plan' => $pending] + $input);
$draftId = $draft['id'];
$loaded = Shots::list(17, $draftId);
$restored = $loaded['project']['visual_plan'];
check($loaded['supports_visual_plan'] === true && $restored['applied'] === false
    && $restored['rows'][0]['file_id'] === 103 && $restored['rows'][0]['prompt'] === $draftRow['prompt']
    && $restored['rows'][0]['review'] === true && $restored['scenes'] === $pending['scenes'],
    '待关联状态、核对标记、2000 字提示词及 300 字备注完整保留');
check($restored['source'][0]['reference_id'] === 102 && $restored['source'][0]['shot_indexes'] === [1]
    && !array_intersect_key($extra, $restored['source'][0]), '保留原始绑定，过滤临时字段');
check($restored['rows'][1]['reference_id'] === $candidate['id']
    && $loaded['project']['role_ids'] === [$role['id']], '允许从角色库选择待关联人物，确认前不加入剧本');
check(array_column($loaded['visual_files'], 'id') === [103]
    && str_ends_with($loaded['visual_files'][0]['url'], '/uploads/images/103.png')
    && array_column($loaded['project']['reference_materials'], 'id') === [102, 104],
    '重开返回可预览图片，确认前不会自动加入项目正式素材');

// 旧客户端只知道正式选角。候选来客没有加入剧本，不能将其视为刚刚被移除的人物。
$legacyDraft = ['name' => '旧客户端改名'] + editInput($loaded);
unset($legacyDraft['revision'], $legacyDraft['shots']);
Scripts::save(17, $legacyDraft);
$renamed = Shots::list(17, $draftId);
check($renamed['project']['name'] === $legacyDraft['name'] && $renamed['project']['visual_plan'] === $restored
    && $renamed['project']['role_ids'] === [$role['id']], '旧客户端改名保留待关联角色，不提前加入剧本');
Scripts::save(17, ['role_ids' => []] + $legacyDraft);
$loaded = Shots::list(17, $draftId);
check($loaded['project']['role_ids'] === []
    && $loaded['project']['visual_plan']['rows'] === [$restored['rows'][0], $restored['rows'][1]],
    '旧客户端解绑正式角色只移除该角色，保留待选来客和未关联图片');

$arranged = Shots::save(17, [
    'project_id' => $draftId, 'revision' => $loaded['revision'], 'items' => array_reverse($loaded['items']),
]);
$moved = $arranged['project']['visual_plan'];
check($moved['rows'][0]['shot_indexes'] === [0] && $moved['rows'][1]['shot_indexes'] === [0]
    && $moved['source'][0]['shot_indexes'] === [0], '单独调整分镜顺序后，待关联设定和旧绑定跟随分镜 ID');
$reordered = editInput($arranged);
$reordered['shots'] = array_reverse($reordered['shots']);
$back = Scripts::save(17, $reordered);
check($back['visual_plan'] === $loaded['project']['visual_plan'], '旧版剧本编辑器也按镜头 ID 恢复引用');
$loaded = Shots::list(17, $draftId);
$newShot = ['id' => null, 'name' => '替换镜头'] + $loaded['items'][0];
$loaded = Shots::save(17, ['project_id' => $draftId, 'revision' => $loaded['revision'],
    'items' => [$loaded['items'][0], $newShot]]);
check($loaded['project']['visual_plan']['rows'][0]['shot_indexes'] === []
    && $loaded['project']['visual_plan']['source'][0]['shot_indexes'] === []
    && $loaded['project']['visual_plan']['rows'][0]['prompt'] === $draftRow['prompt'],
    '删除镜头后提示词仍保存，原序号的新镜头不继承关联');

$db->name('tenant_file')->where('id', 103)->update(['delete_time' => 1]);
$withoutFile = Shots::list(17, $draftId);
check($withoutFile['visual_files'] === [] && $withoutFile['revision'] === $loaded['revision'],
    '被删除的图片不再提供地址，临时访问地址不参与版本计算');
$request->setMethod('POST')->withPost(['visual_plan' => null] + editInput($withoutFile));
$response = $api->saveScript()->getData();
check($response['code'] === 1, 'V1 接受显式 null 清空设定');
$cleared = $response['data'];
$reopened = Shots::list(17, $draftId);
check(!array_key_exists('visual_plan', $cleared) && !array_key_exists('visual_plan', $reopened['project'])
    && $reopened['visual_files'] === [] && $reopened['items'] === $loaded['items'],
    '显式 null 永久清空设定，保留原分镜');
echo "MiniDrama visual plan persistence, revisions, permissions, pending files and legacy edits passed.\n";

// 同一个项目从不同设备编辑，字幕偏好独立写入，不应使正在编辑的分镜过期或丢失生图设定。
$config = [
    'version' => 1, 'prompt' => "  @角色「1·茶师」准备茶具\n客人到来。", 'seconds' => '31',
    'provider' => 'studio', 'model' => 'video:1.0', 'topics' => ['悬疑反转', '门店体验', '最后一杯茶'],
    'style' => '电影感｜窗边暖光', 'ratio' => '9:16', 'size' => '1080x1920',
];
$submitted = $config + ['start' => true, 'reserved_points' => '10', 'task_id' => 999, 'secret' => 'do-not-copy'];
$request->setMethod('POST')->withPost(['draft_config' => $submitted, 'visual_plan' => $plan] + $input);
$response = $api->saveScript()->getData();
check($response['code'] === 1 && $response['data']['draft_config'] === $config, 'V1 只保存起草输入');
$configId = $response['data']['id'];
$request->setMethod('GET')->withGet(['project_id' => $configId]);
$board = $api->shots()->getData()['data'];
check($board['supports_draft_config'] && $board['project']['draft_config'] === $config, '重新打开恢复起草设定');
check(!array_key_exists('draft_config', Scripts::list(17)[0])
    && !array_key_exists('draft_config', MiniDramaProjectTemplates::bindings($board)), '项目列表与模板不携带起草输入');
$style = ['font_size' => 52, 'enabled' => true];
Subtitles::save(17, ['project_id' => $configId, 'settings' => $style]);
check(Shots::list(17, $configId) === $board, '字幕设置不影响正在编辑的分镜');
$configEdit = editInput($board);
$custom = array_replace($config, ['seconds' => '', 'provider' => '', 'model' => '', 'ratio' => 'auto']);
unset($custom['size']);
Scripts::save(17, ['draft_config' => $custom] + $configEdit);
$db->name('minidrama_project')->where('id', $configId)->update(['update_time' => $board['project']['update_time']]);
$newBoard = Shots::list(17, $configId);
check($newBoard['revision'] !== $board['revision'] && $newBoard['project']['draft_config'] === $custom
    && $newBoard['project']['visual_plan'] === $board['project']['visual_plan'], '未选模型时也可保存，配置独立参与版本检查');
reject(fn() => Scripts::save(17, ['draft_config' => $config] + $configEdit), '旧设备不能覆盖新起草配置');
$configEdit = editInput($newBoard);
reject(fn() => Scripts::save(18, ['draft_config' => null] + $configEdit), '他人不能清空起草配置');
$withoutRevision = $configEdit;
unset($withoutRevision['shots'], $withoutRevision['revision']);
reject(fn() => Scripts::save(17, ['draft_config' => null] + $withoutRevision), '只修改配置也需要当前版本');
foreach ([['version' => 2], ['topics' => [null]], ['prompt' => str_repeat('字', 6001)],
    ['size' => '9:16'], ['size' => ['720p']], ['model' => '', 'provider' => '', 'size' => '720p'],
    ['style' => false], ['seconds' => '-1'], ['ratio' => '9:0'], ['model' => ''], ['provider' => 'url:secret']] as $patch) {
    reject(fn() => Scripts::save(17, ['draft_config' => $patch + $config] + $configEdit), '拒绝错误起草配置');
}
check(Shots::list(17, $configId) === $newBoard, '配置校验失败不会覆盖原项目');
check(Scripts::save(17, $configEdit)['draft_config'] === $custom, '未传起草配置的入口保留已有值');
$request->setMethod('POST')->withPost(['draft_config' => null] + editInput(Shots::list(17, $configId)));
check($api->saveScript()->getData()['code'] === 1 && !isset(Shots::list(17, $configId)['project']['draft_config']),
    '清空后不再回显旧的输入');
check((array)Subtitles::read(17, $configId)['settings'] === $style, '保存剧本后仍保留字幕设置');
echo "MiniDrama draft configuration and subtitle coexistence passed.\n";
