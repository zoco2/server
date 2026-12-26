<?php

declare(strict_types=1);

use app\api\controller\v1\MinidramaController;
use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaShot;
use app\common\service\minidrama\MiniDramaScriptGeneration as Draft;
use app\common\service\minidrama\MiniDramaScripts as Scripts;
use app\common\service\minidrama\MiniDramaShots as Shots;
use app\common\service\minidrama\MiniDramaShotVideos as Videos;
use app\common\service\minidrama\MiniDramaStores as Stores;
use app\common\service\minidrama\MiniDramaTemplateApprovals as Approvals;
use app\common\service\minidrama\MiniDramaTemplates as Templates;
use app\common\service\minidrama\MiniDramaVideoReferences as References;
use app\Request;
use think\App;
use think\DbManager;

$root = dirname(__DIR__, 2);
$vendor = $argv[1] ?? $root . '/vendor';
$loader = require $vendor . '/autoload.php';
$loader->setPsr4('app\\', $root . '/app');
require_once $vendor . '/topthink/framework/src/helper.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function reject(callable $action, string $message): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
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
$request->withServer(['HTTP_HOST' => 'media.test', 'HTTPS' => 'on', 'SERVER_PORT' => 443]);
$api = new MinidramaController($app);
$db->execute('CREATE TABLE la_minidrama_plot_model_prompt (prompt_key TEXT, version INTEGER, prompt TEXT)');
$db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
$db->execute("INSERT INTO la_tenant VALUES (7,'shared',0,NULL),(8,'separate',1,NULL)");
foreach (['', '_separate'] as $suffix) {
    $db->execute("CREATE TABLE la_merchant_store$suffix (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        name TEXT, province TEXT, city TEXT, district TEXT, address TEXT, intro TEXT, business_hours TEXT,
        logo_url TEXT, phone TEXT, contact_name TEXT, delete_time INTEGER)");
    $db->execute("CREATE TABLE la_tenant_file$suffix (id INTEGER PRIMARY KEY, tenant_id INTEGER, source_id INTEGER,
        source INTEGER, type INTEGER, uri TEXT, name TEXT, storage_scope TEXT, storage_engine TEXT,
        storage_domain TEXT, delete_time INTEGER)");
}
$db->execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    target_kind TEXT, target_id INTEGER, media_kind TEXT, output_no INTEGER DEFAULT 1, file_id INTEGER, job_id INTEGER,
    create_time INTEGER, update_time INTEGER, delete_time INTEGER, UNIQUE(tenant_id,user_id,target_kind,target_id,file_id))');
$db->execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, script_text TEXT, template_id INTEGER, form_values_json TEXT, form_schema_json TEXT, create_time INTEGER,
    update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_shot (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    project_id INTEGER, sort_no INTEGER, name TEXT, prompt_template TEXT, dialogue TEXT, duration_ms INTEGER,
    bindings_json TEXT, model_options_json TEXT, model TEXT, provider TEXT, selected_video_asset_id INTEGER,
    create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_template_category (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, sort INTEGER DEFAULT 0, create_time INTEGER, update_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_template (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    category_id INTEGER, name TEXT, description TEXT, script_template TEXT, form_schema_json TEXT, shots_json TEXT,
    enabled INTEGER DEFAULT 1, create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_template_approval (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    template_id INTEGER, target_scope TEXT, target_tenant_id INTEGER, status TEXT, reason TEXT, review_admin_id INTEGER,
    create_time INTEGER, update_time INTEGER, review_time INTEGER, source_revision TEXT, source_snapshot_json TEXT)');

$row = [
    'tenant_id' => 7, 'user_id' => 17, 'name' => '茗香茶铺', 'province' => '浙江省', 'city' => '杭州市',
    'district' => '西湖区', 'address' => '茶园路 3 号', 'intro' => '窗边有古琴', 'business_hours' => '09:00-19:00',
    'logo_url' => 'https://media.test/logo.png', 'phone' => 'private-phone', 'contact_name' => 'private-contact',
];
foreach ([1 => [], 2 => ['name' => '100%_纯茶'], 3 => ['tenant_id' => 8], 4 => ['user_id' => 18], 5 => ['delete_time' => 1]] as $id => $item) {
    $db->name('merchant_store')->insert(['id' => $id] + $item + $row);
}
$db->name('merchant_store_separate')->insert(['id' => 1, 'tenant_id' => 8, 'name' => '分表门店'] + $row);
$file = ['tenant_id' => 7, 'source_id' => 17, 'source' => FileEnum::SOURCE_USER, 'type' => FileEnum::IMAGE_TYPE,
    'name' => '店面', 'storage_scope' => 'platform', 'storage_engine' => 'local', 'storage_domain' => ''];
foreach (array_fill(1, 10, []) + [11 => ['source_id' => 18], 12 => ['tenant_id' => 8], 13 => ['type' => FileEnum::AUDIO_TYPE],
    14 => ['delete_time' => 1], 15 => ['source' => FileEnum::SOURCE_ADMIN]] as $id => $item) {
    $db->name('tenant_file')->insert(['id' => $id, 'uri' => "uploads/$id.png"] + $item + $file);
}
$db->name('tenant_file_separate')->insert(['id' => 2, 'tenant_id' => 8, 'uri' => 'uploads/separate.png'] + $file);
$request->setMethod('GET')->withGet(['page_no' => '2', 'page_size' => '1']);
$page = $api->storeList()->getData()['data'];
$store = $page['items'][0];
check($page['count'] === 2 && $store['id'] === 1 && $store['address'] === '浙江省杭州市西湖区茶园路 3 号'
    && !str_contains(json_encode($page), 'private-'), '仅返回当前用户未删除的门店和公开字段');
check(Stores::list(17, ['keyword' => '%_'])['count'] === 1 && Stores::list(17, ['keyword' => '西湖区'])['count'] === 2,
    '关键词可按地址或名称搜索，LIKE 特殊字符按原文匹配');
$photos = static fn(array $ids): array => Stores::photos(17, ['id' => 1, 'file_ids' => $ids]);
foreach ([3, 4, 5, 6] as $id) {
    check(Stores::list(17, ['id' => $id])['items'] === [], '单店查询严格隔离');
    reject(fn() => Stores::photos(17, ['id' => $id, 'file_ids' => [1]]), '无权替换实景图');
    reject(fn() => Scripts::save(17, ['name' => '无效', 'store_id' => $id]), '无权绑定门店');
}
$request->setMethod('POST')->withPost(['id' => 1, 'file_ids' => [2, 1]]);
$response = $api->storePhotos()->getData();
check($response['code'] === 1 && array_column($response['data']['images'], 'file_id') === [2, 1], '保存实景图顺序');
$savedPhoto = $response['data']['images'][0];
foreach ([range(1, 10), [11], [12], [13], [14], [15], [1, 999]] as $ids) {
    reject(fn() => $photos($ids), '不允许超额、越权、音频或已删除的图片，部分失效也不可写入');
}
check(Stores::list(17, ['id' => 1])['items'][0] === $response['data'], '非法替换不破坏已选图片');
check(count($photos(range(1, 9))['images']) === 9 && $photos([])['images'] === []
    && $photos([2, 1])['images'][0] === $savedPhoto, '允许九张、清空、重新添加及稳定复用素材 ID');
$request->tenantId = 8;
check(Stores::list(17, [])['items'][0]['name'] === '分表门店' && Stores::list(17, [])['items'][0]['images'] === []
    && $photos([2])['images'][0]['url'] === 'https://media.test/uploads/separate.png', '分表租户只读本租户门店与文件');
$request->tenantId = 7;
check(Stores::list(17, ['id' => 1])['items'][0]['images'][0] === $savedPhoto, '分表同号写入不影响主表门店');

$shot = ['name' => '奉茶', 'duration_ms' => 4000, 'role_ids' => [], 'use_product' => false, 'prompt_template' => '奉茶'];
$input = ['name' => '茶香', 'store_id' => 1, 'shots' => [
    ['prompt_template' => '走进@门店「1·旧店名」'] + $shot, ['use_store' => true] + $shot, $shot,
]];
reject(fn() => Scripts::save(17, ['shots' => [['use_store' => 1] + $shot]] + $input), '分镜门店开关严格校验');
reject(fn() => Scripts::save(17, ['store_id' => null] + $input), '未选择门店时禁止分镜伪造引用');
reject(fn() => Scripts::save(17, ['store_id' => 2] + $input), '分镜引用门店必须与剧本一致');
$project = Scripts::save(17, $input);
$id = $project['id'];
$snapshot = Shots::list(17, $id);
check($snapshot['project']['store']['images'][0] === $savedPhoto && Scripts::list(17)[0]['store'] === $project['store']
    && array_column($snapshot['items'], 'use_store') === [true, true, false], '项目列表、详情与分镜绑定往返');
check(!str_contains($db->name('minidrama_project')->where('id', $id)->value('form_values_json'), 'media.test'),
    '只存门店 ID，不存图片临时链接');
$items = array_map(static fn(array $item): array => array_diff_key($item, ['use_store' => true]), $snapshot['items']);
Scripts::save(17, ['id' => $id, 'name' => '旧客户端', 'shots' => $items, 'revision' => $snapshot['revision']]);
$snapshot = Shots::list(17, $id);
check($snapshot['project']['store_id'] === 1 && $snapshot['items'][1]['use_store'], '旧客户端未传时保留门店与镜头选择');
$material = new ReflectionMethod(Videos::class, 'material');
$load = static fn(int $index): array => $material->invoke(null, 17, ['project_id' => $id, 'shot_id' => $snapshot['items'][$index]['id']]);
[$first, $sources, $manifest] = $load(0);
[$second] = $load(1);
[$outside, $none] = $load(2);
check(References::counts($sources)['image'] === 1 && References::urls($sources)['image'] === [$savedPhoto['url']]
    && !str_contains($first['prompt'], '旧店名') && str_contains($first['prompt'], '茗香茶铺')
    && str_contains($first['prompt'], '茶园路 3 号') && str_contains($first['prompt'], '窗边有古琴')
    && str_contains($first['prompt'], '09:00-19:00') && !str_contains($first['prompt'], 'private-')
    && $first['signature'] === $second['previous_signature'], '分镜使用当前资料和首张实景图，连续镜头签名一致');
check($none === [] && !str_contains($outside['prompt'], '茗香茶铺') && $outside['relation'] === 'scene',
    '未引用门店的分镜不带门店图文或上一段画面');
$content = new ReflectionMethod(Draft::class, 'content');
$draft = $content->invoke(null, 17, '探访@门店「1·旧店名」', [], null, 1);
check(count($draft) === 3 && $draft[2]['image_url']['url'] === $savedPhoto['url']
    && str_contains($draft[0]['text'], '@门店「1·茗香茶铺」') && !str_contains($draft[0]['text'], 'private-'),
    '起草使用门店正式标记、资料和一张实景图');
reject(fn() => $content->invoke(null, 17, '@门店「4·其他门店」', [], null, 1), '起草不能越权引用门店');
$photos([1, 2]);
[$changed, , $updatedManifest] = $load(0);
check($changed['signature'] !== $first['signature'] && $updatedManifest !== $manifest
    && Shots::list(17, $id)['revision'] === $snapshot['revision'], '更换首图使旧视频报价和衔接失效，不干扰项目编辑版本');
$db->name('tenant_file')->where('id', 1)->update(['uri' => 'uploads/new.png']);
check($load(0)[0]['signature'] !== $changed['signature'] && $load(2)[0]['signature'] === $outside['signature'],
    '同一文件 ID 的图片被替换时只更新相应分镜签名');
$db->name('merchant_store')->where('id', 1)->update(['intro' => '琴桌靠窗']);
$edited = $load(0)[0];
check(str_contains($edited['prompt'], '琴桌靠窗') && $edited['signature'] === $load(1)[0]['previous_signature'],
    '门店资料变化后以最新内容生成并与下一段保持一致');
$db->name('merchant_store')->where('id', 1)->update(['intro' => $row['intro']]);
$photos([]);
[$bare, $text] = $load(0);
check(References::counts($text)['image'] === 0 && References::urls($text)['image'] === []
    && str_contains($bare['prompt'], '窗边有古琴') && !str_contains($bare['prompt'], 'logo'), '无图仅使用真实门店文字');

$template = Templates::save(17, ['name' => '私有模板', 'source_project_id' => $id, 'source_revision' => $snapshot['revision']]);
$copy = Scripts::save(17, ['name' => '副本', 'template_id' => $template['id']]);
check($copy['store_id'] === 1 && Shots::list(17, $copy['id'])['items'][1]['use_store'], '私有模板恢复分镜门店选择');
reject(fn() => Approvals::submit(17, ['template_id' => $template['id'], 'target_scope' => 'tenant']), '不得共享私人门店关联');
check(!$db->name('minidrama_template_approval')->count(), '不写入包含私人门店的公开审核快照');
Scripts::save(17, ['id' => $id, 'name' => '清空', 'store_id' => null]);
$empty = Shots::list(17, $id);
check($empty['project']['store_id'] === null && $empty['project']['store'] === null
    && !in_array(true, array_column($empty['items'], 'use_store'), true)
    && !str_contains($empty['items'][0]['prompt_template'], '@门店'), '清空门店时解除旧分镜关联');
$db->name('merchant_store')->where('id', 1)->update(['delete_time' => time()]);
check(Shots::list(17, $copy['id'])['project']['store'] === null, '门店删除后不再暴露资料');
reject(fn() => $material->invoke(null, 17, ['project_id' => $copy['id'],
    'shot_id' => Shots::list(17, $copy['id'])['items'][0]['id']]), '已删除门店不再参与视频生成');
$stale = Shots::list(17, $copy['id']);
Scripts::save(17, ['id' => $copy['id'], 'name' => '恢复创作', 'revision' => $stale['revision'],
    'store_id' => null, 'shots' => $stale['items']]);
$recovered = Shots::list(17, $copy['id']);
check(!in_array(true, array_column($recovered['items'], 'use_store'), true)
    && !str_contains($recovered['items'][0]['prompt_template'], '@门店'), '全量保存可解除已删除门店，不被旧标记阻塞');
$migration = '/upgrade/20261222_minidrama_store_profile.sql';
$sql = file_get_contents($root . $migration);
check($sql === file_get_contents($root . '/public' . $migration)
    && str_contains(file_get_contents($root . '/public/install/db/like.sql'), trim($sql)), '部署脚本和新安装表定义一致');
$db->execute('CREATE TABLE la_minidrama_store_profile (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    merchant_store_id INTEGER, name TEXT, address TEXT, business_hours TEXT, intro TEXT, logo_url TEXT,
    media_json TEXT, create_time INTEGER, update_time INTEGER, delete_time INTEGER,
    UNIQUE(tenant_id, user_id, merchant_store_id))');
$db->connect()->getSchemaInfo('la_minidrama_store_profile', true);
$profile = [
    'name' => '云山茶楼', 'address' => '云山路 8 号', 'business_hours' => '08:00-21:00', 'intro' => '临江露台',
    'logo_url' => 'https://media.test/logo.png', 'storefront_file_ids' => [2, 3],
    'interior_file_ids' => [4], 'other_file_ids' => [5],
    'specialties' => [
        ['name' => '花茶', 'description' => '清香', 'file_id' => 6],
        ['name' => '桂花茶', 'description' => '手工窨制', 'file_id' => 7],
        ['name' => '绿豆糕', 'description' => '糕点', 'file_id' => null],
    ],
];
$request->setMethod('POST')->withPost($profile);
$reply = $api->storeSave()->getData();
check($reply['code'] === 1, 'V1 保存独立门店 ' . $reply['msg']);
$created = $reply['data'];
$standalone = $created['id'];
check($standalone > 4294967296 && $standalone <= 9007199254740991
    && array_column($created['images'], 'file_id') === [2, 3, 4, 5]
    && array_column($created['storefront_images'], 'file_id') === [2, 3]
    && array_column($created['interior_images'], 'file_id') === [4] && array_column($created['other_images'], 'file_id') === [5]
    && $created['specialties'][1]['image']['file_id'] === 7 && $created['specialties'][2]['image'] === null,
    '独立门店使用安全整数 ID，实景图分类有序且不含产品图');
check(Stores::list(17, ['id' => (string)$standalone])['items'] === [$created]
    && Stores::list(17, ['keyword' => '云山路'])['items'] === [$created]
    && Stores::list(17, ['page_size' => 1])['count'] === 2
    && Stores::list(17, ['page_size' => 1, 'page_no' => 2])['items'][0]['id'] === 2,
    '独立门店与未编辑商家门店合并检索和分页，旧商家门店不重复');
$merchant = $db->name('merchant_store')->where('id', 2)->find();
$override = Stores::save(17, ['id' => 2, 'name' => '短剧专用茶楼'] + $profile);
check($override['id'] === 2 && $override['address'] === $profile['address']
    && Stores::list(17, ['keyword' => '短剧专用'])['items'] === [$override] && !Stores::list(17, ['keyword' => '纯茶'])['count']
    && $db->name('merchant_store')->where('id', 2)->find() === $merchant, '编辑已有门店沿用原 ID，短剧资料不写回商家');
$request->tenantId = 8;
check(Stores::list(17, ['id' => $standalone])['count'] === 0, '独立门店不跨租户返回');
reject(fn() => Stores::save(17, ['id' => $standalone, 'name' => '跨租户']), '独立门店不能跨租户修改');
reject(fn() => Stores::generation(17, $standalone), '独立门店不能跨租户用于生成');
$request->tenantId = 7;
reject(fn() => Stores::save(18, ['id' => $standalone, 'name' => '跨用户']), '独立门店不能跨用户修改');
reject(fn() => Stores::save(17, ['id' => 4, 'name' => '其他商户']), '不能覆盖其他商户门店');
foreach ([
    ['name' => ' '], ['name' => str_repeat('店', 101)], ['address' => str_repeat('店', 256)],
    ['intro' => str_repeat('店', 1001)], ['business_hours' => str_repeat('店', 65)], ['logo_url' => 'javascript:alert(1)'],
    ['specialties' => array_fill(0, 7, ['name' => '七项'])], ['specialties' => [['name' => str_repeat('茶', 101)]]],
    ['specialties' => [['name' => '茶', 'description' => str_repeat('茶', 301)]]],
    ['specialties' => [['name' => '茶', 'file_id' => 11]]], ['specialties' => [['name' => '茶', 'file_id' => 13]]],
    ['interior_file_ids' => [2]], ['other_file_ids' => range(5, 11)], ['storefront_file_ids' => [14]],
] as $invalid) {
    reject(fn() => Stores::save(17, ['id' => $standalone] + $invalid + $profile), '拒绝无效字段或素材');
}
check(Stores::lookup(17, [$standalone])[$standalone] === $created, '失败时不覆盖已有资料和素材');

$prompts = ['街景推向茶楼门头', '进入店内，转向柜台', '店内特写桂花茶，茶汤透亮'];
$db->execute('CREATE TABLE la_minidrama_product (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, cover_asset_id INTEGER, description TEXT, brand TEXT, specification TEXT, selling_points TEXT,
    demo_action TEXT, delete_time INTEGER)');
$db->name('minidrama_product')->insert(['id' => 9, 'tenant_id' => 7, 'user_id' => 17, 'name' => '双人茶点',
    'selling_points' => '抖音团购29.9热卖中', 'cover_asset_id' => 1001, 'description' => '', 'brand' => '']);
$db->name('minidrama_asset')->insert(['id' => 1001, 'tenant_id' => 7, 'user_id' => 17, 'target_kind' => 'product',
    'target_id' => 9, 'media_kind' => 'image', 'file_id' => 8]);
$productToken = '@商品「9·双人茶点」';
$shopToken = "@门店「{$standalone}·云山茶楼」";
$plan = "画面比例：9:16\n总时长：30–45 秒\n可用素材：{$productToken} {$shopToken}\n"
    . "门店 #{$standalone}名称：云山茶楼\n商品 #9卖点：抖音团购29.9热卖中\n门店 #{$standalone}已有照片：门头照片、门店内景\n";
$fallback = '按爆款剧情「智能模式」创作，输出可直接拍摄的分镜剧本与运营建议。';
$prompt = $plan . "\n用户创作需求\n{$fallback}本片选用素材：{$productToken}、{$shopToken}。";
$selected = $content->invoke(null, 17, $prompt, [], 9, $standalone, true);
$text = implode("\n", array_column($selected, 'text'));
$json = json_decode($selected[0]['text'], true, 32, JSON_THROW_ON_ERROR);
check($json['故事灵感'] === "画面比例：9:16\n总时长：30–45 秒\n\n用户创作需求\n{$fallback}"
    && str_contains($json['商品']['归属'], '所选门店')
    && !isset($json['商品']['brand']) && !isset($json['商品']['description']) && !isset($json['人物']) && !isset($json['参考图片']),
    '商品默认属于所选门店，时长按用户设置保留，空资料不外发');
foreach (['双人茶点', '云山茶楼', '抖音团购29.9热卖中', '30–45 秒'] as $fact) {
    check(substr_count($text, $fact) === 1, '自动拼装资料只出现一次 ' . $fact);
}
$imageUrls = static fn(array $parts): array => array_column(array_column($parts, 'image_url'), 'url');
check($imageUrls($selected) === array_map(static fn(int $id): string => "https://media.test/uploads/$id.png", [8, 2, 3, 4])
    && str_contains($selected[1]['text'], '商品封面') && str_contains($selected[3]['text'], '门头')
    && str_contains($selected[5]['text'], '门头') && str_contains($selected[7]['text'], '内景'),
    '先传商品封面，再依次传全部门头和内景图，不混入其他分类或特色产品图');
$templates = \app\common\service\minidrama\MiniDramaApplicationContext::defaults();
$templates['duration'] = '时长区间 {{总时长}} 秒';
$templates['fallback'] = '按已选资料创作。';
$templates['image_label'] = '附图 {{图片用途}}';
$templates['images'] = '按图片用途对应实景。';
$templates['ownership'] = '关联当前门店';
$auto = $plan . "【使用默认创作需求】\n\n用户创作需求\n{$fallback}";
$customized = $content->invoke(null, 17, $auto, [], 9, $standalone, true, $templates);
$customJson = json_decode($customized[0]['text'], true, 32, JSON_THROW_ON_ERROR);
check($customJson['故事灵感'] === "画面比例：9:16\n时长区间 30–45 秒\n\n用户创作需求\n按已选资料创作。"
    && $customJson['商品']['归属'] === '关联当前门店' && $customJson['素材说明'] === [$templates['images']]
    && $customized[1]['text'] === '附图 商品封面' && $imageUrls($customized) === $imageUrls($selected),
    '应用上下文替换自动需求、规格、归属和图片说明，保留原始图片与顺序');
$manual = "用{$productToken}作道具，拍摄@图片「4·店面」。\n商品 #9卖点：这句是手填要求。";
$chosen = $content->invoke(null, 17, $plan . "场景图 #4说明：临江座位\n\n用户创作需求\n" . $manual, [], 9, $standalone, true);
$details = json_decode($chosen[0]['text'], true, 32, JSON_THROW_ON_ERROR);
check(str_ends_with($details['故事灵感'], $manual) && str_contains($chosen[0]['text'], '临江座位')
    && count($imageUrls($chosen)) === 4 && count(array_unique($imageUrls($chosen))) === 4
    && str_contains(implode('', array_column($chosen, 'text')), '内景'), '保留手写要求和图片用途，显式引用内景图也只传一次');
$shopOnly = $content->invoke(null, 17, '拍摄茶楼。', [], null, $standalone, true);
check(count($imageUrls($shopOnly)) === 3 && !str_contains($shopOnly[0]['text'], '归属'), '单选门店不添加商品归属');
$productOnly = $content->invoke(null, 17, $productToken, [], 9, null, true);
check(count($imageUrls($productOnly)) === 1 && !str_contains($productOnly[0]['text'], '归属'), '单选商品不添加门店归属');
$preset = $content->invoke(null, 17, $plan . "\n用户创作需求\n按爆款剧情「茶楼」创作，结合 {$productToken}、{$shopToken}，输出可直接拍摄的分镜剧本。", [], 9, $standalone);
check(substr_count($preset[0]['text'], '双人茶点') === 1 && str_contains($preset[0]['text'], '按爆款剧情「茶楼」创作，输出')
    && $imageUrls($preset) === $imageUrls($selected), '指定预设使用相同图文资料和去重规则');
reject(fn() => $content->invoke(null, 18, '拍摄茶楼。', [], null, $standalone, true), '起草不能引用其他用户门店图片');
$board = Scripts::save(17, [
    'name' => '探店', 'store_id' => $standalone,
    'shots' => array_map(static fn(string $prompt): array =>
        ['prompt_template' => $prompt, 'use_store' => true, 'dialogue' => '展示花茶。'] + $shot, $prompts),
]);
$bound = Shots::list(17, $board['id']);
check($board['store'] === $created && $bound['project']['store'] === $created, '短剧项目保留独立门店全量资料');
$record = Scripts::project(17, $board['id']);
foreach ([[2, '门头'], [4, '内景'], [7, '特色产品「桂花茶」']] as $index => [$fileId, $label]) {
    [$info, $asset, $file, $picture] = Stores::generation(17, $standalone, $prompts[$index]);
    check($picture === $label && $asset['file_id'] === $fileId && $file['id'] === $fileId
        && str_contains($info['specialty_products'], '桂花茶：手工窨制') && !str_contains(json_encode($info), 'media.test'),
        '门店生成资料根据当前画面选图，文字不含素材地址');
    $segment = MiniDramaShot::find($bound['items'][$index]['id']);
    $sources = References::sources(17, $record, $segment);
    $prompt = References::prompt($prompts[$index], $sources);
    check(References::urls($sources)['image'] === ['https://media.test/uploads/' . $fileId . '.png']
        && str_contains($prompt, $label), '实际分镜使用正确的' . $label . '参考图和说明');
}
$visit = array_map(static fn(array $item): array => $material->invoke(null, 17, [
    'project_id' => $board['id'], 'shot_id' => $item['id'],
])[0], $bound['items']);
check($visit[0]['signature'] === $visit[1]['previous_signature']
    && $visit[1]['signature'] === $visit[2]['previous_signature']
    && str_contains($visit[2]['prompt'], '桂花茶：手工窨制'), '前镜签名使用各自门店图片，特色产品资料随分镜带入');
$labelFor = static fn(string $prompt): string => Stores::generation(17, $standalone, $prompt)[3];
check($labelFor("团购上桌，红亮暴击\n衔接：进门脚步接店内脚步，镜头从门头自然转入大厅。\n场景：门店内大厅，暖色灯光。") === '内景'
    && $labelFor("衔接：从门头转入大厅。\n场景：门店内大厅，暖色灯光。") === '内景'
    && $labelFor("店内故事\r\n衔接：店内切街景。\r\n  场景 : @门店「8·店内茶楼」门头外。") === '门头',
    '分镜的场景行优先于衔接和标题中提及的上一处场景');
check($labelFor("场景：店内大厅。\n动作：展示桂花茶。") === '特色产品「桂花茶」'
    && $labelFor("场景：暖光。\n首镜：坐在餐桌旁。") === '内景'
    && $labelFor('从门头转入大厅。') === '门头',
    '仍优先展示指定特色产品，场景不明时沿用原有全文判断');
check($labelFor("内景\n台词：请展示桂花茶！") === '内景' && $labelFor('店内展示绿豆糕') === '内景'
    && $labelFor('门口拍摄，顾客问桂花茶价格') === '门头' && $labelFor('对准@门店「1·花茶」室内') === '内景',
    '对白、泛称和仅作为店名出现的产品不误选，缺少产品图使用相应实景');
$edited = Stores::photos(17, ['id' => $standalone, 'file_ids' => [4, 2, 8]]);
check(array_column($edited['images'], 'file_id') === [2, 4, 8] && $edited['specialties'] === $created['specialties'],
    '旧接口只替换实景，保留分类和特色产品');
Stores::save(17, ['id' => $standalone, 'name' => $profile['name'], 'specialties' => [['name' => '绿豆糕', 'description' => '糕点']]]);
[$bare, $photo, $file, $label] = Stores::generation(17, $standalone, '展示绿豆糕');
check($bare['specialty_products'] === '绿豆糕：糕点' && !$photo && !$file && $label === '', '无图片仍传递特色产品文字');
$db->name('merchant_store')->where('id', 2)->update(['delete_time' => time()]);
check(!Stores::list(17, ['id' => 2])['count'], '已删除商户门店的短剧副本不可见');
reject(fn() => Stores::generation(17, 2), '商户门店删除后无法从短剧副本生成');
$db->name('minidrama_store_profile')->whereNull('merchant_store_id')->update(['delete_time' => time()]);
check(!Stores::list(17, ['id' => $standalone])['count'], '删除独立门店后不可见');
reject(fn() => Stores::generation(17, $standalone), '软删除的独立门店不可用于生成');
echo "MiniDrama store profiles, access, photos, projects, private templates, script and video references passed.\n";
