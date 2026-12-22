<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaCanvasTemplates;
use app\common\service\minidrama\MiniDramaScripts;
use app\common\service\minidrama\MiniDramaShots;
use app\common\service\minidrama\MiniDramaTemplateApprovals;
use app\common\service\minidrama\MiniDramaTemplateReview;
use app\common\service\minidrama\MiniDramaTemplates;

// 仅使用内存 SQLite、当次进程的用户、图片及音频夹具，不请求外部存储。
require __DIR__ . '/role-voice.php';
$db->execute('CREATE TABLE la_minidrama_template_category (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, sort INTEGER DEFAULT 0, create_time INTEGER, update_time INTEGER, UNIQUE(tenant_id,user_id,name))');
$db->execute('CREATE TABLE la_minidrama_template (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    category_id INTEGER, name TEXT, description TEXT, script_template TEXT, form_schema_json TEXT, shots_json TEXT,
    enabled INTEGER DEFAULT 1, create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_template_approval (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    template_id INTEGER, target_scope TEXT, target_tenant_id INTEGER, status TEXT, reason TEXT DEFAULT "",
    review_admin_id INTEGER, create_time INTEGER, update_time INTEGER, review_time INTEGER, source_revision TEXT,
    source_snapshot_json TEXT)');
check(!MiniDramaCanvasTemplates::available(), '未升级的服务不开启画布结构');
$request->setMethod('GET')->withGet([]);
check(!$api->templates()->getData()['data']['supports_canvas_multishot'], '旧表不公开多分镜能力');
$legacy = MiniDramaTemplates::save(17, ['name' => '手工模板', 'script_template' => '手工剧本', 'ratio' => '4:3']);
check($legacy['ratio'] === '4:3' && !isset($legacy['canvas_graph']), '旧版普通模板可用，画幅正确');
$db->execute('ALTER TABLE la_minidrama_template ADD COLUMN canvas_layout_json TEXT');
$db->connect()->getSchemaInfo('la_minidrama_template', true);
$db->name('tenant_file')->where('id', 1)->update(['delete_time' => null, 'name' => '声音.wav']);
$db->name('tenant_file')->where('id', 7)->update(['uri' => 'uploads/video/ref.mp4', 'name' => '片段.mp4']);
$request->setMethod('GET')->withGet([]);
$features = $api->templates()->getData()['data'];
check($features['supports_canvas_templates'] && $features['supports_canvas_multishot'], '读到原有表字段后开放多分镜画布结构');

$actor = $role['id'];
$sku = $product['id'];
$cue = '声线：@角色「' . $actor . '·新名称」仅参考@音频「1·声音.wav」的音色。';
$script = [
    'name' => '茶室', 'script_text' => "店长泡茶\n客人品茶", 'role_ids' => [$actor], 'product_id' => $sku,
    'reference_file_ids' => [1, 9, 7], 'shots' => [
        ['name' => '欢迎', 'duration_ms' => 4000, 'dialogue' => '来喝杯茶。',
            'prompt_template' => "摇镜\n" . $cue, 'use_product' => true, 'role_ids' => [$actor],
            'reference_file_ids' => [1, 9], 'model' => 'model1', 'model_options' => ['provider' => 'demo', 'size' => '1280x720']],
        ['name' => '空镜', 'duration_ms' => 6000, 'dialogue' => '', 'prompt_template' => '茶叶特写',
            'use_product' => true, 'role_ids' => [], 'reference_file_ids' => [7],
            'model' => 'model2', 'model_options' => ['provider' => 'demo', 'size' => '720x1280']],
    ],
];
$project = MiniDramaScripts::save(17, $script);
$source = MiniDramaShots::list(17, $project['id']);
$node = static fn(string $id, string $kind, int $x): array => [
    'id' => $id, 'kind' => $kind, 'title' => $id, 'x' => $x, 'y' => -50.25, 'text' => '',
];
$graph = [
    'name' => '茶室画布', 'viewport' => ['x' => 10, 'y' => 20, 'zoom' => 1.25],
    'nodes' => [
        ['text' => '剧本节点'] + $node('brief', 'text', -200),
        $node('actor', 'image', -100) + ['sourceMeta' => ['id' => 999, 'kind' => 'role']],
        $node('product', 'image', -90),
        $node('portrait', 'image', -70),
        $node('voice', 'audio', -60) + ['remoteUrl' => 'https://invalid.test/private', 'assetId' => 'local-file'],
        $node('clip', 'video', -40),
        $node('shot-1', 'video', 100) + ['generationDraft' => ['ratio' => '16:9', 'referenceIds' => ['actor', 'voice'],
            'prompt' => '@素材1「新名称」使用 @素材2「声音」'], 'projectShot' => ['id' => 3]],
        $node('shot-2', 'video', 200) + ['generationDraft' => ['ratio' => '9:16', 'referenceIds' => ['clip'], 'prompt' => '茶叶特写']],
        $node('edit', 'video', 400) + ['studio' => ['type' => 'video-edit', 'sourceOrder' => ['shot-1', 'shot-2'],
            'autoSubtitles' => true, 'taskId' => 22]],
    ],
    'edges' => [['id' => 'edge-1', 'source' => 'voice', 'target' => 'shot-1']],
    'groups' => [['id' => 'g', 'name' => '分镜', 'nodeIds' => ['shot-1', 'shot-2']]],
];
$input = [
    'name' => '两段茶室故事', 'source_type' => 'canvas', 'schema_version' => 1,
    'source_project_id' => $project['id'], 'source_revision' => $source['revision'],
    'canvas_graph' => $graph, 'canvas_slots' => [['key' => 'actor', 'kind' => 'role_image', 'label' => '选择人物',
        'binding' => ['target' => 'node_media', 'node_id' => 'actor'], 'default_value' => ['uri' => '/invalid']]],
    'canvas_meta' => [
        'mode' => 'multi_shot', 'output_node_ids' => ['shot-1', 'shot-2'], 'brief_node_id' => 'brief',
        'draft_prompt' => '仅限本人查看的起草设想', 'shot_ratios' => ['16:9', '9:16'], 'material_bindings' => [
            ['node_id' => 'actor', 'kind' => 'role', 'id' => $actor],
            ['node_id' => 'product', 'kind' => 'product', 'id' => $sku],
            ['node_id' => 'portrait', 'kind' => 'image', 'id' => 9],
            ['node_id' => 'voice', 'kind' => 'audio', 'id' => 1],
            ['node_id' => 'clip', 'kind' => 'video', 'id' => 7],
        ],
    ],
];
// 旧个人模板继续走原编辑接口，也允许首次从画布回写到同一模板。
$ordinary = MiniDramaTemplates::save(17, ['id' => $legacy['id'], 'name' => '旧编辑器改名', 'script_template' => '原剧本']);
$request->setMethod('GET')->withGet(['id' => $ordinary['id']]);
$beforeCanvas = $api->templateDetail()->getData()['data'];
check($beforeCanvas['template_revision'] === $ordinary['template_revision'] && !isset($beforeCanvas['canvas_graph']),
    '未存过画布的个人模板详情也有版本');
$conversion = ['id' => $ordinary['id'], 'template_revision' => $beforeCanvas['template_revision']] + $input;
reject(fn() => MiniDramaTemplates::save(17, ['template_revision' => $legacy['template_revision']] + $conversion), '拒绝旧版普通模板回写');
$converted = MiniDramaTemplates::save(17, $conversion);
check($converted['id'] === $ordinary['id'] && $converted['template_revision'] !== $beforeCanvas['template_revision']
    && count($converted['shots']) === 2 && $converted['canvas_meta']['mode'] === 'multi_shot', '普通个人模板同 ID 转成多镜画布');
$request->setMethod('POST')->withPost($input);
$result = $api->saveTemplate()->getData();
check($result['code'] === 1, '画布发布失败：' . ($result['msg'] ?? ''));
$t = $result['data'];
check($t['scope'] === 'user' && $t['has_imported_materials'] && $t['ratio'] === '16:9'
    && $t['script_template'] === $script['script_text'] && $t['canvas_meta'] === $input['canvas_meta'], '保存剧本、首镜画幅、原始提示词和绑定');
check(count($t['shots']) === 2 && $t['shots'][0]['dialogue'] === '来喝杯茶。' && $t['shots'][1]['reference_file_ids'] === [7]
    && $t['shots'][0]['reference_file_ids'] === [1, 9] && $t['shots'][0]['prompt_template'] === "摇镜\n" . $cue
    && $t['shots'][1]['model_options']['size'] === '720x1280', '分镜按来源项目顺序保留台词、提示词、音频和模型规格');
$nodes = array_column($t['canvas_graph']['nodes'], null, 'id');
check($nodes['shot-1']['generationDraft']['ratio'] === '16:9' && $nodes['shot-2']['generationDraft']['ratio'] === '9:16'
    && $nodes['edit']['studio']['sourceOrder'] === ['shot-1', 'shot-2'] && $nodes['edit']['studio']['autoSubtitles']
    && $t['canvas_graph']['groups'] === $graph['groups'] && $t['canvas_graph']['viewport'] === $graph['viewport'],
    '画布分组、视口、剪辑顺序及设置完整');
foreach (['actor', 'product', 'portrait', 'voice', 'clip'] as $id) {
    check($nodes[$id]['remoteUrl'] && $nodes[$id]['remoteUri'], '回填角色、商品、图、音频和视频地址');
}
check($nodes['actor']['sourceMeta']['id'] === $actor && $nodes['actor']['remoteUrl'] === $t['canvas_slots'][0]['default_value']['url'],
    '角色身份及可访问地址取自授权资料');
$raw = $db->name('minidrama_template')->where('id', $t['id'])->value('canvas_layout_json');
check(!preg_match('/remoteUrl|remoteUri|https?:|uploads|assetId|projectShot|taskId|invalid/', $raw), '画布库不持久化外部地址和运行时数据');

$request->setMethod('POST')->withPost(['template_id' => $t['id']]);
$prepared = $api->prepareTemplate()->getData()['data'];
check($prepared['shots'] === $t['shots'] && $prepared['draft_prompt'] === $input['canvas_meta']['draft_prompt']
    && $prepared['shot_ratios'] === ['16:9', '9:16'] && $prepared['role_ids'] === [$actor]
    && $prepared['script_text'] === $script['script_text'], '套用 V1 模板保留原始起草提示和所有分镜');
$detail = static fn(): array => MiniDramaTemplates::detail(17, $t['id']);
check($detail()['template_revision'] === $t['template_revision'] && strlen($t['template_revision']) === 64, '模板版本可用于后续修改');
$db->name('tenant_file')->where('id', 1)->update(['uri' => 'uploads/audio/new.wav']);
$fresh = $detail();
check(str_ends_with($fresh['canvas_graph']['nodes'][4]['remoteUrl'], '/uploads/audio/new.wav')
    && $fresh['template_revision'] === $t['template_revision'], '重新签发素材地址不改变模板版本');
$gallery = MiniDramaTemplates::gallery(17, []);
check(!isset($gallery['items'][0]['canvas_graph']), '发现页不传输整张画布');
$edit = ['id' => $t['id'], 'template_revision' => $t['template_revision']] + $input;
reject(fn() => MiniDramaTemplates::save(18, $edit), '他人不能编辑私有模板');
reject(fn() => MiniDramaTemplates::detail(18, $t['id']), '他人不可读本人画布');
$request->tenantId = 8;
reject(fn() => MiniDramaTemplates::save(17, $edit), '跨租户不能修改模板');
reject($detail, '跨租户不能读取模板');
$request->tenantId = 7;
foreach ([
    ['canvas_meta' => ['output_node_ids' => ['shot-1', 'shot-1']]],
    ['canvas_meta' => ['output_node_ids' => ['edit', 'shot-2']]],
    ['canvas_meta' => ['brief_node_id' => 'voice']],
    ['canvas_meta' => ['material_bindings' => [3 => ['id' => 2]]]],
    ['canvas_meta' => ['material_bindings' => [3 => ['id' => 3]]]],
    ['canvas_meta' => ['material_bindings' => [3 => ['id' => 9]]]],
    ['canvas_meta' => ['material_bindings' => [2 => ['node_id' => 'voice']]]],
    ['canvas_meta' => ['material_bindings' => [0 => ['id' => 999]]]],
    ['canvas_graph' => ['edges' => [['target' => 'deleted']]]],
    ['canvas_graph' => ['nodes' => [6 => ['generationDraft' => ['referenceIds' => ['deleted']]]]]],
    ['canvas_graph' => ['nodes' => [0 => ['id' => 'voice']]]],
    ['template_revision' => null], ['source_revision' => 'bad'], ['ratio' => 'invalid'],
] as $bad) {
    reject(fn() => MiniDramaTemplates::save(17, array_replace_recursive($edit, $bad)), '拒绝无效画布、素材或版本');
}
check($detail()['template_revision'] === $edit['template_revision'], '无效修改不能影响已有版本');
$edit['canvas_graph']['nodes'][0]['text'] = '新的剧本设定';
$updated = MiniDramaTemplates::save(17, $edit);
check($updated['id'] === $t['id'] && $updated['template_revision'] !== $t['template_revision'], '支持更新同一模板');
reject(fn() => MiniDramaTemplates::save(17, $edit), '不能以旧模板版本覆盖并发写入');
$changed = ['id' => $project['id'], 'revision' => $source['revision'], 'name' => '项目已更新'] + $script;
MiniDramaScripts::save(17, $changed);
reject(fn() => MiniDramaScripts::save(17, $changed), '更新来源剧本必须持有最新版本');
reject(fn() => MiniDramaTemplates::save(17, $input), '项目修改后不可使用旧项目版本发布');
check($detail()['script_template'] === $script['script_text'], '来源后续更新不改变已保存模板');

// 未选模型的项目也能保存多个画幅，旧的分镜编辑入口按镜头 ID 同步。
$shotDraft = ['name' => '没有模型', 'draft_config' => ['version' => 1, 'prompt' => '', 'seconds' => '', 'provider' => '',
    'model' => '', 'topics' => [], 'style' => '', 'ratio' => 'adaptive', 'shot_ratios' => ['4:3', '9:16']],
    'shots' => array_map(static fn(string $name): array => ['name' => $name, 'duration_ms' => 3000, 'role_ids' => [],
        'use_product' => false, 'prompt_template' => $name], ['开镜', '远景'])];
foreach ([['1:1'], ['bad', '3:2'], ['3:2', null], '3:2'] as $bad) {
    $invalid = $shotDraft;
    $invalid['draft_config']['shot_ratios'] = $bad;
    reject(fn() => MiniDramaScripts::save(17, $invalid), '拒绝长度或格式不正确的画幅');
}
$draftId = MiniDramaScripts::save(17, $shotDraft)['id'];
$draft = MiniDramaShots::list(17, $draftId);
check($draft['project']['draft_config'] === $shotDraft['draft_config'], '未选模型的项目逐镜保留独立画幅');
$reordered = MiniDramaShots::save(17, ['project_id' => $draftId, 'revision' => $draft['revision'],
    'items' => [...array_reverse($draft['items']), $shotDraft['shots'][0]]]);
check($reordered['project']['draft_config']['shot_ratios'] === ['9:16', '4:3', 'adaptive'], '重排镜头并添加镜头后画幅跟随');
$trimmed = MiniDramaScripts::save(17, ['id' => $draftId, 'revision' => $reordered['revision'], 'name' => '剪短',
    'shots' => [$reordered['items'][1]]]);
check($trimmed['draft_config']['shot_ratios'] === ['4:3'], '不带起草配置改镜头时画幅跟随');
reject(fn() => MiniDramaScripts::save(17, ['id' => $draftId, 'revision' => $reordered['revision'], 'name' => '冲突']),
    '只更新项目名称时，提交的旧版本仍会被拒绝');

// 无私有资源的实际共享审批，验证即使审批后沿用同一个模板 ID，也不会暴露私有画布。
$plain = MiniDramaScripts::save(17, ['name' => '可共享故事', 'shots' => [
    ['name' => '一', 'duration_ms' => 3000, 'use_product' => false, 'role_ids' => [], 'prompt_template' => '一杯茶'],
]]);
$publicInput = [
    'name' => '无素材故事', 'source_project_id' => $plain['id'], 'source_revision' => MiniDramaShots::list(17, $plain['id'])['revision'],
    'canvas_meta' => ['mode' => 'multi_shot', 'draft_prompt' => '私人创作笔记', 'output_node_ids' => ['shot-1']],
    'canvas_graph' => ['name' => '私有布局', 'viewport' => $graph['viewport'], 'nodes' => [
        $node('shot-1', 'video', 0) + ['generationDraft' => ['prompt' => '一杯茶', 'referenceIds' => [], 'ratio' => 'adaptive']],
    ], 'edges' => []],
    'canvas_slots' => [],
] + $input;
$personal = MiniDramaTemplates::save(17, $publicInput);
$approval = MiniDramaTemplateApprovals::submit(17, ['template_id' => $personal['id'], 'target_scope' => 'tenant']);
MiniDramaTemplateReview::review(7, 9, ['id' => $approval['id'], 'decision' => 'approved']);
$shared = MiniDramaTemplates::detail(18, $personal['id']);
check($shared['scope'] === 'tenant' && !isset($shared['canvas_graph'], $shared['template_revision'])
    && !str_contains(json_encode($shared, JSON_UNESCAPED_UNICODE), '私人创作笔记')
    && $db->name('minidrama_template')->where('id', $personal['id'])->value('canvas_layout_json') === null,
    '公开成片和分镜，不泄露个人画布及起草输入');
echo "MiniDrama multi-shot canvas round trip, settings, permissions, concurrency and review passed.\n";
