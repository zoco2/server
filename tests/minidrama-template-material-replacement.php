<?php

declare(strict_types=1);

use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\service\minidrama\MiniDramaTemplateMaterials as Consumer;
use app\common\service\minidrama\MiniDramaTemplateReview as Review;
use app\platformapi\controller\minidrama\TemplateApprovalController as PlatformController;
use app\tenantapi\controller\minidrama\TemplateApprovalController as TenantController;
use think\App;
use think\DbManager;
use think\Request;
use think\facade\Cache;
use think\facade\Config;

$tree = dirname(__DIR__);
$vendor = $argv[1] ?? $tree . '/vendor';
$loader = require $vendor . '/autoload.php';
$loader->setPsr4('app\\', $tree . '/app');
require_once $vendor . '/topthink/framework/src/helper.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function reject(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

function media(string $name, int $type, string $file): array
{
    return ['tenant_id' => 0, 'name' => $name, 'type' => $type, 'uri' => 'uploads/fixture/' . $file,
        'storage_scope' => 'platform', 'storage_engine' => 'local', 'storage_domain' => ''];
}

function sharedEntity(int $id, string $name, int $cover): array
{
    return ['id' => $id, 'name' => $name, 'description' => '', 'images' => [], 'shared_tenant' => 0, 'shared_cover_id' => $cover];
}

function mention(string $label, int $id, string $name): string
{
    return "@{$label}「{$id}·{$name}」";
}

final class TemplateMaterialPermission
{
    public static array $allowed = [];

    public function __construct(int $adminId)
    {
    }

    public function getAllUri(): array
    {
        return [];
    }

    public function getAdminUri(): array
    {
        return self::$allowed;
    }
}

$tempRoot = realpath(sys_get_temp_dir());
$fixture = $tempRoot . DIRECTORY_SEPARATOR . 'minidrama-template-replacement-' . bin2hex(random_bytes(8));
mkdir($fixture . '/public/uploads/fixture', 0700, true);
mkdir($fixture . '/runtime', 0700);
try {
    $app = new App($fixture);
    $db = new DbManager();
    $app->instance(DbManager::class, $db);
    $db->setConfig(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
    ]]]);
    Config::set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $fixture . '/cache']]], 'cache');
    Cache::set('STORAGE_ENGINE_PLATFORM', ['scope' => 'platform', 'default' => 'local', 'engine' => ['local' => []]]);
    $app->env->set('model_hub.api_key', 'test');
    Cache::set('model_hub:platform_catalog:v1', [
        'synced_at' => time(),
        'models' => [['id' => 'happywan', 'display_name' => 'HappyWan', 'providers' => [[
            'id' => 'bailian', 'name' => '百炼', 'capabilities' => ['video'],
            'model_metadata' => ['video' => [
                'features' => ['text' => true],
                'limits' => ['min_seconds' => 2, 'max_seconds' => 45, 'sizes' => ['1280x720', '1920x1080']],
            ]],
        ]]]],
        'skus' => [['id' => 'happywan-720p', 'model' => 'happywan', 'capability' => 'video', 'enabled' => true,
            'version' => 1, 'variant' => '720p', 'rates' => [['metric' => 'video_seconds', 'price_nano' => '1000000']]]],
    ]);
    $db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
    $db->name('tenant')->insertAll([['id' => 7, 'sn' => 'editor', 'tactics' => 0], ['id' => 8, 'sn' => 'other', 'tactics' => 0]]);
    $fields = 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT, description TEXT, cover_asset_id INTEGER,
        create_time INTEGER, update_time INTEGER, delete_time INTEGER';
    $db->execute('CREATE TABLE la_minidrama_role (' . $fields . ')');
    $db->execute('CREATE TABLE la_minidrama_product (' . $fields . ', brand TEXT, specification TEXT, selling_points TEXT, demo_action TEXT)');
    $db->execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        target_kind TEXT, target_id INTEGER, file_id INTEGER, job_id INTEGER, gateway_resource_id TEXT,
        create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_minidrama_template (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        category_id INTEGER, name TEXT, description TEXT, script_template TEXT, form_schema_json TEXT, shots_json TEXT,
        canvas_layout_json TEXT, enabled INTEGER, create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
    $fileFields = 'id INTEGER PRIMARY KEY, type INTEGER, source INTEGER, name TEXT, uri TEXT, storage_scope TEXT,
        storage_engine TEXT, storage_domain TEXT, create_time INTEGER, update_time INTEGER, delete_time INTEGER';
    $db->execute('CREATE TABLE la_file (' . $fileFields . ')');
    $db->execute('CREATE TABLE la_tenant_file (' . $fileFields . ', tenant_id INTEGER, source_id INTEGER)');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII=', true);
    $video = pack('N', 24) . 'ftypisom' . pack('N', 512) . 'isommp41';
    $wave = 'RIFF' . pack('V', 52) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
        . 'data' . pack('V', 16) . str_repeat("\0", 16);
    $assets = [
        21 => ['旧角色图.png', FileEnum::IMAGE_TYPE, 'old-role.png', $png . 'role-a'],
        22 => ['新角色图.png', FileEnum::IMAGE_TYPE, 'new-role.png', $png . 'role-b'],
        23 => ['旧物品图.png', FileEnum::IMAGE_TYPE, 'old-product.png', $png . 'product-a'],
        24 => ['新物品图.png', FileEnum::IMAGE_TYPE, 'new-product.png', $png . 'product-b'],
        31 => ['旧场景.png', FileEnum::IMAGE_TYPE, 'old-scene.png', $png . 'scene-a'],
        32 => ['旧视频.mp4', FileEnum::VIDEO_TYPE, 'old-video.mp4', $video . 'video-a'],
        33 => ['旧音频.wav', FileEnum::AUDIO_TYPE, 'old-audio.wav', $wave . 'audio-a'],
        34 => ['旧参考图.png', FileEnum::IMAGE_TYPE, 'old-reference.png', $png . 'reference-a'],
        41 => ['新场景.png', FileEnum::IMAGE_TYPE, 'new-scene.png', $png . 'scene-b'],
        42 => ['新视频.mp4', FileEnum::VIDEO_TYPE, 'new-video.mp4', $video . 'video-b'],
        43 => ['新音频.wav', FileEnum::AUDIO_TYPE, 'new-audio.wav', $wave . 'audio-b'],
        44 => ['新参考图.png', FileEnum::IMAGE_TYPE, 'new-reference.png', $png . 'reference-b'],
    ];
    foreach ($assets as $id => [$name, $type, $path, $bytes]) {
        file_put_contents($fixture . '/public/uploads/fixture/' . $path, $bytes);
        $source = media($name, $type, $path) + ['id' => $id, 'source' => FileEnum::SOURCE_ADMIN];
        $db->name('file')->insert(array_diff_key($source, ['tenant_id' => true]));
        $db->name('tenant_file')->insert(['tenant_id' => 7, 'id' => $id + 100] + $source);
    }
    $db->name('tenant_file')->insert(['id' => 841, 'tenant_id' => 8, 'source' => FileEnum::SOURCE_ADMIN]
        + media('其他租户.png', FileEnum::IMAGE_TYPE, 'new-scene.png'));
    $db->name('tenant_file')->insert(['id' => 941, 'tenant_id' => 7, 'source' => FileEnum::SOURCE_USER, 'source_id' => 17]
        + media('个人.png', FileEnum::IMAGE_TYPE, 'new-scene.png'));

    $roles = [[101, 0, 0, '旧角色', 21], [102, 0, 0, '新角色', 22], [103, 7, 0, '租户角色', 122],
        [104, 8, 0, '其他租户角色', 0], [105, 7, 17, '个人角色', 0], [106, 0, 0, '无图角色', 0],
        [107, 0, 0, '旧配角', 21], [108, 0, 0, '新配角', 22]];
    $products = [[215, 0, 0, '旧物品', 23], [216, 0, 0, '新物品', 24], [217, 7, 0, '租户物品', 124]];
    foreach (['role' => $roles, 'product' => $products] as $kind => $records) {
        foreach ($records as [$id, $tenant, $user, $name, $file]) {
            $db->name('minidrama_' . $kind)->insert(['id' => $id, 'tenant_id' => $tenant, 'user_id' => $user,
                'name' => $name, 'description' => '', 'cover_asset_id' => $file ? $id : null]);
            if ($file) {
                $db->name('minidrama_asset')->insert(['id' => $id, 'tenant_id' => $tenant, 'user_id' => $user,
                    'target_kind' => $kind, 'target_id' => $id, 'file_id' => $file]);
            }
        }
    }

    $published = ['version' => 1, 'ratio' => '9:16', 'cover' => null, 'example_video' => null,
        'roles' => [101 => sharedEntity(101, '旧角色', 21)], 'product' => sharedEntity(215, '旧物品', 23),
        'references' => [
            31 => media('旧场景.png', FileEnum::IMAGE_TYPE, 'old-scene.png'),
            32 => media('旧视频.mp4', FileEnum::VIDEO_TYPE, 'old-video.mp4'),
            33 => media('旧音频.wav', FileEnum::AUDIO_TYPE, 'old-audio.wav'),
        ]];
    $roleMention = mention('角色', 101, '旧角色');
    $productMention = mention('商品', 215, '旧物品');
    $nativePrompt = implode(' ', [$roleMention, $productMention, mention('图片', 31, '旧场景.png'),
        mention('视频', 32, '旧视频.mp4'), mention('音频', 33, '旧音频.wav')]);
    $publishedMulti = $published;
    $publishedMulti['roles'][107] = sharedEntity(107, '旧配角', 21);
    $publishedMulti['references'][34] = media('旧参考图.png', FileEnum::IMAGE_TYPE, 'old-reference.png');
    $multiPrompt = $nativePrompt . ' ' . mention('角色', 107, '旧配角') . ' ' . mention('图片', 34, '旧参考图.png');
    $legacy = ['material_slots' => [
        ['kind' => 'role', 'name' => '旧角色', 'image_indices' => [0]],
        ['kind' => 'product', 'name' => '旧物品', 'image_indices' => [1]],
        ['kind' => 'reference', 'name' => '旧场景.png', 'image_indices' => [2]],
    ], 'shared_material_ids' => [101, 215],
        'reference_images' => array_map(static fn(int $id): array => ['platform_file_id' => $id], [21, 23, 31]),
        'source_image_names' => ['旧角色源图', '旧物品源图', '旧场景.png'],
        'shot_material_slots' => ['first' => [0, 1, 2]]];
    $legacyPrompt = implode(' ', [$roleMention, $productMention, mention('图片', 3, '旧场景.png')]);
    $legacyTenant = array_replace($legacy, [
        'reference_images' => array_map(static fn(int $id): array => ['file_id' => $id], [121, 123, 131]),
    ]);
    $legacyMissing = $legacy;
    $legacyMissing['reference_images'][2] = null;
    $legacyUnclassified = $legacy;
    unset($legacyUnclassified['material_slots'][2]);
    $legacyUnclassified['shot_material_slots']['first'] = [0, 1];
    foreach ([1 => [0, 'published_template', $publishedMulti, $multiPrompt], 2 => [7, 'published_template', $published, $nativePrompt],
        3 => [0, 'legacy_template', $legacy, $legacyPrompt], 4 => [7, 'legacy_template', $legacyTenant, $legacyPrompt],
        5 => [0, 'legacy_template', $legacyMissing, $legacyPrompt], 6 => [0, 'legacy_template', $legacyUnclassified, $legacyPrompt]]
        as $id => [$tenantId, $format, $metadata, $prompt]) {
        $shot = ['key' => 'first', 'name' => '第一镜', 'prompt_template' => $prompt, 'dialogue' => $prompt,
            'duration_ms' => 3000, 'model' => 'happywan', 'model_options' => ['provider' => 'bailian', 'size' => '720p'],
            'role_ids' => $id === 1 ? [101, 107] : [101], 'use_product' => true,
            'reference_file_ids' => $id === 1 ? [31, 32, 33, 34] : [31, 32, 33]];
        $db->name('minidrama_template')->insert(['id' => $id, 'tenant_id' => $tenantId, 'user_id' => 0, 'name' => '测试模板',
            'description' => '', 'script_template' => $prompt, 'enabled' => 1, 'update_time' => 1,
            'form_schema_json' => json_encode(['fields' => [], $format => $metadata], JSON_THROW_ON_ERROR),
            'shots_json' => json_encode([$shot], JSON_THROW_ON_ERROR)]);
    }

    $request = (new Request())->setDomain('https://template-fixture.test');
    $app->instance('request', $request);
    $request->adminInfo = ['admin_id' => 9, 'tenant_id' => 0];
    $platform = new PlatformController($app);
    $request->setMethod('GET')->withGet(['id' => 1, 'material_kind' => 'role', 'keyword' => '新角色']);
    $platformChoices = $platform->catalogDetail()->getData();
    check($platformChoices['code'] === 1 && array_column($platformChoices['data']['lists'], 'id') === [102],
        '平台模板详情可检索平台公共角色');
    $request->withGet(['id' => 2, 'material_kind' => 'role']);
    check($platform->catalogDetail()->getData()['code'] === 0, '平台不能通过租户模板查询候选');
    $request->withGet(['id' => 1, 'material_kind' => ['role']]);
    check($platform->catalogDetail()->getData()['code'] === 0, '拒绝无效候选素材类型');
    $request->withGet(['id' => 1]);
    $before = array_column($platform->catalogDetail()->getData()['data']['material_slots'], null, 'key');
    check(array_keys($before) === ['role:101', 'role:107', 'product:215', 'material:31', 'material:32', 'material:33', 'material:34']
        && str_ends_with($before['role:101']['cover_url'], '/old-role.png')
        && $before['material:33']['media_type'] === 'audio', '平台详情列出多个角色和同类参考图');
    $request->withGet(['id' => 1, 'view' => 'video_models']);
    $videoModels = $platform->catalogDetail()->getData();
    check($videoModels['code'] === 1 && $videoModels['data']['models'] === [[
        'provider' => 'bailian', 'provider_name' => '百炼', 'model' => 'happywan',
        'sizes' => ['1280x720'], 'min_seconds' => 2, 'max_seconds' => 45, 'display_name' => 'HappyWan',
    ]], '分镜模型选项复用 Model Hub 已定价的视频规格');

    $baseEdit = ['name' => '测试模板', 'description' => '', 'category_id' => null];
    $platformReplacements = [['key' => 'role:101', 'item_id' => 102], ['key' => 'role:107', 'item_id' => 108],
        ['key' => 'product:215', 'item_id' => 216], ['key' => 'material:31', 'file_id' => 41],
        ['key' => 'material:32', 'file_id' => 42], ['key' => 'material:33', 'file_id' => 43], ['key' => 'material:34', 'file_id' => 44]];
    foreach ([['key' => 'role:101', 'item_id' => 103], ['key' => 'role:101', 'item_id' => 106], ['key' => 'material:33', 'file_id' => 41],
        ['key' => 'role:99', 'item_id' => 102]] as $invalid) {
        reject(fn() => Review::catalogSave(0, 1, $baseEdit + [
            'material_replacements' => [['key' => 'product:215', 'item_id' => 216], $invalid],
        ]),
            '平台拒绝无权、缺少必需参考图或类型错误的替换');
    }
    $request->setMethod('POST')->withPost(['id' => 1, 'material_replacements' => $platformReplacements,
        'shot_edits' => [['key' => 'first', 'prompt_template' => '补充运镜 ' . $multiPrompt]],
        'generation_edits' => [['key' => 'role:101', 'model' => 'image-1', 'prompt_template' => '保留表现形式 ' . $roleMention]]]
        + $baseEdit);
    $result = $platform->catalogSave()->getData();
    check($result['code'] === 1, '平台模板替换保存：' . ($result['msg'] ?? ''));
    $reopened = Review::catalogDetail(0, 1);
    $reopenedSlots = array_column($reopened['material_slots'], null, 'key');
    check($reopenedSlots['role:101']['name'] === '新角色' && $reopenedSlots['product:215']['name'] === '新物品'
        && $reopenedSlots['role:107']['name'] === '新配角' && $reopenedSlots['material:34']['name'] === '新参考图.png'
        && $reopenedSlots['material:31']['name'] === '新场景.png' && $reopenedSlots['material:32']['name'] === '新视频.mp4'
        && $reopenedSlots['material:33']['name'] === '新音频.wav'
        && $reopened['shots'][0]['model'] === 'happywan' && str_contains($reopened['shots'][0]['prompt_template'], '补充运镜'),
        '保存后重新打开显示全部替换，保留本次编辑和模型');
    $generation = array_column($reopened['generation_items'], null, 'key');
    check($generation['role:101']['model'] === 'image-1' && str_contains($generation['role:101']['prompt_template'], '保留表现形式'),
        '素材替换与生成设置一同保存');

    $request->tenantId = 7;
    $request->adminInfo = ['admin_id' => 9, 'tenant_id' => 7];
    $tenant = new TenantController($app);
    $request->setMethod('GET')->withGet(['id' => 2, 'material_kind' => 'role']);
    $tenantChoices = $tenant->catalogDetail()->getData();
    $choices = array_column($tenantChoices['data']['lists'], 'scope', 'id');
    check(($choices[103] ?? null) === 'tenant' && ($choices[102] ?? null) === 'platform' && !isset($choices[104]) && !isset($choices[105]),
        '租户仅可选择平台与本租户公共角色');
    class_alias(TemplateMaterialPermission::class, \app\common\cache\TenantAdminAuthCache::class);
    $request->adminInfo += ['root' => 0, 'login_ip' => $request->ip()];
    $request->controllerObject = $tenant;
    $request->setController('minidrama.templateApproval')->setAction('catalogDetail');
    $auth = new \app\tenantapi\http\middleware\AuthMiddleware();
    $lookup = fn() => $tenant->catalogDetail();
    TemplateMaterialPermission::$allowed = ['minidrama.templateApproval/catalog'];
    check($auth->handle($request, $lookup)->getData()['code'] === 0, '只有模板列表权限的管理员无法读取素材选项');
    TemplateMaterialPermission::$allowed = ['minidrama.templateApproval/catalogDetail'];
    check($auth->handle($request, $lookup)->getData()['code'] === 1, '既有模板详情权限允许读取素材候选');
    $request->withGet(['id' => 1, 'material_kind' => 'role']);
    check($auth->handle($request, $lookup)->getData()['code'] === 0, '租户不能通过范围外的模板查询候选');
    $request->withGet(['id' => 1, 'view' => 'video_models']);
    check($auth->handle($request, $lookup)->getData()['code'] === 0, '租户不能通过范围外的模板查询分镜模型');
    $request->withGet(['id' => 2, 'view' => 'video_models']);
    check($auth->handle($request, $lookup)->getData()['data'] === $videoModels['data'], '租户复用同一视频模型目录');
    foreach ([['key' => 'role:101', 'item_id' => 104], ['key' => 'role:101', 'item_id' => 105],
        ['key' => 'material:31', 'file_id' => 841], ['key' => 'material:31', 'file_id' => 941]] as $invalid) {
        reject(fn() => Review::catalogSave(7, 2, array_replace($baseEdit, [
            'name' => '拒绝后不保存',
            'material_replacements' => [['key' => 'product:215', 'item_id' => 217], $invalid],
        ])), '租户拒绝跨租户和个人素材');
    }
    $tenantUntouched = Review::catalogDetail(7, 2);
    check($tenantUntouched['name'] === '测试模板' && $tenantUntouched['product']['name'] === '旧物品', '失败操作不局部保存');
    $request->setMethod('POST')->withPost(['id' => 2, 'material_replacements' => [
        ['key' => 'role:101', 'item_id' => 103], ['key' => 'product:215', 'item_id' => 217],
        ['key' => 'material:31', 'file_id' => 141], ['key' => 'material:32', 'file_id' => 142], ['key' => 'material:33', 'file_id' => 143],
    ]] + $baseEdit);
    check($tenant->catalogSave()->getData()['code'] === 1, '租户模板保存同租户角色、物品和参考文件');

    $request->source = AdminTerminalEnum::PLATFORM;
    unset($request->tenantId);
    foreach ([3, 5, 6] as $templateId) {
        $legacyPlatform = Review::catalogSave(0, $templateId, $baseEdit + ['material_replacements' => [
            ['key' => 'role:1', 'item_id' => 102], ['key' => 'product:2', 'item_id' => 216], ['key' => 'material:3', 'file_id' => 41],
        ]]);
        check(array_column($legacyPlatform['material_slots'], 'name') === ['新角色', '新物品', '新场景.png'], '旧平台模板也能替换');
        $legacyAdminPrompt = $legacyPlatform['shots'][0]['prompt_template'];
        check(str_contains($legacyAdminPrompt, '新角色') && str_contains($legacyAdminPrompt, '新物品')
            && str_contains($legacyAdminPrompt, '新场景.png'), '旧平台模板重新打开时提示词显示新素材名称');
    }
    $request->source = AdminTerminalEnum::TENANT;
    $request->tenantId = 7;
    Review::catalogSave(7, 4, $baseEdit + ['material_replacements' => [
        ['key' => 'role:1', 'item_id' => 103], ['key' => 'product:2', 'item_id' => 217], ['key' => 'material:3', 'file_id' => 141],
    ]]);

    $request->source = AdminTerminalEnum::USER;
    foreach ([1 => [102, 216], 2 => [103, 217], 3 => [102, 216], 4 => [103, 217], 5 => [102, 216],
        6 => [102, 216]] as $templateId => [$roleId, $productId]) {
        $prepared = Consumer::prepare(17, $templateId);
        $shot = $prepared['shots'][0];
        $references = array_column($prepared['reference_materials'], null, 'name');
        $image = $references['新场景.png'];
        $prompt = $shot['prompt_template'];
        $expectedRoles = $templateId === 1 ? [$roleId, 108] : [$roleId];
        check($prepared['role_ids'] === $expectedRoles && $prepared['product_id'] === $productId
            && $shot['role_ids'] === $expectedRoles && $shot['use_product'], 'PC 加载模板 ' . $templateId . ' 得到全部新角色和物品');
        check(in_array($image['id'], $shot['reference_file_ids'], true) && $image['name'] === '新场景.png',
            'PC 分镜关联替换后的场景图片');
        check(str_contains($prompt, '@角色「' . $roleId . '·') && str_contains($prompt, '@商品「' . $productId . '·')
            && str_contains($prompt, mention('图片', $image['id'], '新场景.png'))
            && !str_contains($prepared['script_text'] . $shot['dialogue'] . $prompt, '旧角色'),
            'PC 分镜提示词、对白和剧本均替换成当前引用');
        if ($templateId === 1) {
            $otherImage = $references['新参考图.png'];
            check($otherImage['id'] !== $image['id'] && in_array($otherImage['id'], $shot['reference_file_ids'], true)
                && str_contains($prompt, mention('图片', $otherImage['id'], '新参考图.png'))
                && str_contains($prompt, mention('角色', 108, '新配角')), '同一次保存的两个角色和两张图均保留 PC 引用');
        }
        if ($templateId <= 2) {
            $refs = array_column($prepared['reference_materials'], null, 'kind');
            check($refs['video']['name'] === '新视频.mp4' && $refs['audio']['name'] === '新音频.wav'
                && str_contains($prompt, mention('视频', $refs['video']['id'], '新视频.mp4'))
                && str_contains($prompt, mention('音频', $refs['audio']['id'], '新音频.wav')),
                'PC 分镜同时读到替换后的视频和音频');
        }
    }
    echo "PASS: 平台和租户新旧短剧模板，可替换角色、物品和参考素材并同步 PC 分镜绑定\n";
    foreach ([1 => [0, 'role:101', 'product:215', 'material:31', 102, 32, 33],
        4 => [7, 'role:1', 'product:2', 'material:3', 103, 132, 133]]
        as $templateId => [$scope, $removedRole, $removedProduct, $removedImage, $oldRoleId, $videoFile, $audioFile]) {
        $request->source = $scope === 0 ? AdminTerminalEnum::PLATFORM : AdminTerminalEnum::TENANT;
        $request->tenantId = $scope;
        $before = Review::catalogDetail($scope, $templateId);
        $oldSlots = array_column($before['material_slots'], null, 'key');
        $next = $before['material_next_mention_id'];
        check(in_array($oldSlots[$removedRole]['mention_id'], [101], true), '替换后的角色仍然使用原始引用标识');
        $prompt = implode(' ', [mention('角色', $next, '旧配角'), mention('商品', $next + 1, '旧物品'),
            mention('视频', $next + 2, '旧视频.mp4'), mention('音频', $next + 3, '旧音频.wav')]);
        $saved = Review::catalogSave($scope, $templateId, $baseEdit + [
            'material_removals' => [$removedRole, $removedProduct, $removedImage],
            'material_additions' => [
                ['kind' => 'role', 'mention_id' => $next, 'item_id' => 107],
                ['kind' => 'product', 'mention_id' => $next + 1, 'item_id' => 215],
                ['kind' => 'material', 'mention_id' => $next + 2, 'media_type' => 'video', 'file_id' => $videoFile],
                ['kind' => 'material', 'mention_id' => $next + 3, 'media_type' => 'audio', 'file_id' => $audioFile],
            ],
            'shot_edits' => [['key' => 'first', 'prompt_template' => $prompt]],
        ]);
        $slotsByKey = array_column($saved['material_slots'], null, 'key');
        $slotsByName = array_column($saved['material_slots'], null, 'name');
        check(!isset($slotsByKey[$removedRole]) && !isset($slotsByKey[$removedProduct]) && !isset($slotsByKey[$removedImage])
            && $slotsByName['旧配角']['mention_id'] === $next && $slotsByName['旧视频.mp4']['media_type'] === 'video'
            && $slotsByName['旧音频.wav']['media_type'] === 'audio' && $saved['shots'][0]['prompt_template'] === $prompt,
            '批量增删后保留新增素材的稳定引用标识和完整分镜正文');

        $request->source = AdminTerminalEnum::USER;
        $request->tenantId = 7;
        $prepared = Consumer::prepare(17, $templateId);
        $shot = $prepared['shots'][0];
        $refs = array_column($prepared['reference_materials'], null, 'name');
        check(!in_array($oldRoleId, $prepared['role_ids'], true) && in_array(107, $shot['role_ids'], true)
            && $prepared['product_id'] === 215 && $shot['use_product']
            && in_array($refs['旧视频.mp4']['id'], $shot['reference_file_ids'], true)
            && in_array($refs['旧音频.wav']['id'], $shot['reference_file_ids'], true)
            && str_contains($shot['prompt_template'], mention('视频', $refs['旧视频.mp4']['id'], '旧视频.mp4'))
            && str_contains($shot['prompt_template'], mention('音频', $refs['旧音频.wav']['id'], '旧音频.wav')),
            'PC 准备分镜时解析新增素材并清除删除的绑定');

        $request->source = $scope === 0 ? AdminTerminalEnum::PLATFORM : AdminTerminalEnum::TENANT;
        $request->tenantId = $scope;
        $again = Review::catalogSave($scope, $templateId, $baseEdit + [
            'material_removals' => [$slotsByName['旧视频.mp4']['key'], $slotsByName['旧配角']['key']],
        ]);
        check(!str_contains($again['shots'][0]['prompt_template'], '旧视频.mp4')
            && !str_contains($again['shots'][0]['prompt_template'], '旧配角')
            && str_contains($again['shots'][0]['prompt_template'], '旧音频.wav'), '删除已添加的素材时只移除对应引用');
    }
    echo "PASS: 新旧模板可增删角色、商品和多种参考素材，PC 分镜引用与后台同步\n";
} finally {
    $resolved = realpath($fixture);
    if (is_string($resolved) && dirname($resolved) === $tempRoot
        && str_starts_with(basename($resolved), 'minidrama-template-replacement-')) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($resolved);
    }
}
