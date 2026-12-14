<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaTemplateReview as Review;
use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\service\minidrama\MiniDramaTemplates as Templates;
use app\common\service\minidrama\MiniDramaScripts as Scripts;
use app\api\controller\v1\MinidramaController;
use app\platformapi\controller\minidrama\TemplateApprovalController as PlatformController;
use app\tenantapi\controller\minidrama\TemplateApprovalController as TenantController;
use think\App;
use think\DbManager;
use think\Request;
use think\facade\Cache;
use think\facade\Config;

$vendor = $argv[1] ?? dirname(__DIR__) . '/vendor';
$loader = require $vendor . '/autoload.php';
$loader->setPsr4('app\\', dirname(__DIR__) . '/app');
require_once $vendor . '/topthink/framework/src/helper.php';

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function rejected(callable $action, string $message): void
{
    try {
        $action();
        throw new RuntimeException('错误操作未被拒绝：' . $message);
    } catch (InvalidArgumentException $error) {
        check($error->getMessage() === $message, '意外错误：' . $error->getMessage());
    }
}

$app = new App(dirname(__DIR__));
$db = new DbManager();
$app->instance(DbManager::class, $db);
$db->setConfig(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
]]]);
$db->execute('CREATE TABLE la_minidrama_template_category (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    name TEXT, sort INTEGER NOT NULL DEFAULT 0, create_time INTEGER, update_time INTEGER, UNIQUE(tenant_id,user_id,name))');
$db->execute('CREATE TABLE la_minidrama_template (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    category_id INTEGER, name TEXT, description TEXT, script_template TEXT, form_schema_json TEXT, shots_json TEXT,
    canvas_layout_json TEXT, enabled INTEGER, create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
$db->execute('CREATE TABLE la_minidrama_template_approval (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    template_id INTEGER, target_scope TEXT, target_tenant_id INTEGER, status TEXT, reason TEXT,
    create_time INTEGER, review_time INTEGER, source_snapshot_json TEXT)');
$db->execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    template_id INTEGER, name TEXT, script_text TEXT, form_values_json TEXT, form_schema_json TEXT, update_time INTEGER, delete_time INTEGER)');
$db->name('minidrama_template_category')->insertAll([
    ['id' => 10, 'tenant_id' => 0, 'user_id' => 0, 'name' => '平台分类'],
    ['id' => 11, 'tenant_id' => 0, 'user_id' => 19, 'name' => '旧平台分类'],
    ['id' => 12, 'tenant_id' => 7, 'user_id' => 0, 'name' => '租户分类'],
    ['id' => 13, 'tenant_id' => 7, 'user_id' => 17, 'name' => '个人分类'],
    ['id' => 14, 'tenant_id' => 8, 'user_id' => 0, 'name' => '其他租户分类'],
]);
$definition = ['description' => '原说明', 'script_template' => '分镜内容', 'form_schema_json' => '{"fields":[]}',
    'shots_json' => '[{"key":"first","name":"第一镜","duration_ms":4000}]', 'canvas_layout_json' => '{"zoom":1}',
    'create_time' => 1, 'update_time' => 1];
$db->name('minidrama_template')->insertAll([
    ['id' => 1, 'tenant_id' => 0, 'user_id' => 0, 'category_id' => 10, 'name' => '平台模板', 'enabled' => 1, 'delete_time' => null] + $definition,
    ['id' => 2, 'tenant_id' => 0, 'user_id' => 19, 'category_id' => 11, 'name' => '旧平台模板', 'enabled' => 1, 'delete_time' => null] + $definition,
    ['id' => 3, 'tenant_id' => 7, 'user_id' => 0, 'category_id' => 12, 'name' => '租户模板', 'enabled' => 1, 'delete_time' => null] + $definition,
    ['id' => 4, 'tenant_id' => 7, 'user_id' => 17, 'category_id' => 13, 'name' => '待审核私有模板', 'enabled' => 1, 'delete_time' => null] + $definition,
    ['id' => 5, 'tenant_id' => 8, 'user_id' => 0, 'category_id' => 14, 'name' => '其他租户模板', 'enabled' => 0, 'delete_time' => null] + $definition,
    ['id' => 6, 'tenant_id' => 7, 'user_id' => 0, 'category_id' => 12, 'name' => '已删除模板', 'enabled' => 0, 'delete_time' => 1] + $definition,
]);
$pending = ['id' => 1, 'tenant_id' => 7, 'user_id' => 17, 'template_id' => 4, 'target_scope' => 'platform',
    'target_tenant_id' => 0, 'status' => 'pending', 'reason' => '', 'review_time' => 0, 'create_time' => 10,
    'source_snapshot_json' => json_encode(['name' => '待审核私有模板'])];
$db->name('minidrama_template_approval')->insert($pending);
$db->name('minidrama_project')->insert(['id' => 1, 'tenant_id' => 7, 'user_id' => 17, 'template_id' => 3,
    'name' => '已有草稿', 'script_text' => '草稿内容', 'form_values_json' => '{}', 'form_schema_json' => '{}', 'update_time' => 1]);
$pending = $db->name('minidrama_template_approval')->where('id', 1)->find();
$private = $db->name('minidrama_template')->where('id', 4)->find();

check(array_column(Review::catalog(0, [])['lists'], 'id') === [2, 1], '平台含历史模板及启停状态');
check(array_column(Review::catalog(7, [])['lists'], 'id') === [3], '租户目录排除私有和已删除模板');
check(Review::catalog(8, ['enabled' => '0'])['count'] === 1, '后台可检索下架模板');
check(Review::catalogDetail(0, 2)['category_id'] === 11, '历史平台分类有效');
$changes = ['name' => '更新模板', 'description' => '用途', 'category_id' => null];
rejected(fn() => Review::catalogSave(7, 4, $changes), '共享模板不存在');
rejected(fn() => Review::catalogSave(7, 5, $changes), '共享模板不存在');
rejected(fn() => Review::catalogStatus(0, 3, ['enabled' => 0]), '共享模板不存在');
rejected(fn() => Review::catalogStatus(7, 6, ['enabled' => 1]), '共享模板不存在');
rejected(fn() => Review::catalogStatus(0, 1, ['enabled' => 2]), '请选择有效的上下架状态');
rejected(fn() => Review::catalog(0, ['enabled' => '01']), '请选择有效的上下架状态');
rejected(fn() => Review::catalogSave(0, 1, array_replace($changes, ['name' => str_repeat('名', 121)])), '模板名称最多 120 字');
rejected(fn() => Review::catalogSave(0, 1, array_replace($changes, ['description' => str_repeat('说', 501)])), '说明最多 500 字');
rejected(fn() => Review::catalogCategorySave(0, ['name' => str_repeat('类', 61)]), '分类名称最多 60 字');
rejected(fn() => Review::catalogSave(7, 3, array_replace($changes, ['category_id' => 13])), '该分类不属于当前共享范围');
rejected(fn() => Review::catalogSave(7, 3, array_replace($changes, ['category_id' => 10])), '该分类不属于当前共享范围');
rejected(fn() => Review::catalogSave(0, 1, array_replace($changes, ['category_id' => 12])), '该分类不属于当前共享范围');
rejected(fn() => Review::catalogCategorySave(7, ['id' => 13, 'name' => '更名']), '该分类不属于当前共享范围');
rejected(fn() => Review::catalogCategorySave(7, ['id' => 14, 'name' => '更名']), '该分类不属于当前共享范围');
rejected(fn() => Review::catalogCategorySave(0, ['name' => '平台分类']), '当前共享范围已有同名分类');

$category = Review::catalogCategorySave(0, ['name' => '新平台分类']);
$categoryRow = $db->name('minidrama_template_category')->where('id', $category['id'])->find();
check($categoryRow['tenant_id'] === 0 && $categoryRow['user_id'] === 0, '新平台分类采用平台归属');
Review::catalogCategorySave(0, ['id' => 11, 'name' => '旧分类更名']);
check(Review::catalogDetail(0, 2)['category'] === '旧分类更名', '历史分类更名保留关联');
check(array_column(Review::catalogCategories(7)['lists'], 'id') === [12], '租户分类目录不含其他范围');
$updated = Review::catalogSave(0, 2, array_replace($changes, ['category_id' => $category['id']]));
check($updated['category_id'] === $category['id'] && $updated['name'] === '更新模板', '历史平台模板可关联新平台分类');
$updatedRow = $db->name('minidrama_template')->where('id', 2)->find();
check($updatedRow['user_id'] === 19 && $updatedRow['tenant_id'] === 0, '编辑不迁移模板归属');
foreach (['script_template', 'form_schema_json', 'shots_json', 'canvas_layout_json'] as $field) {
    check($updatedRow[$field] === $definition[$field], '编辑保留 ' . $field);
}

$request = new Request();
$app->instance('request', $request);
$request->adminInfo = ['admin_id' => 7, 'tenant_id' => 7];
$request->setMethod('POST')->withPost(['id' => 3, 'enabled' => 0, 'tenant_id' => 8]);
$tenant = new TenantController($app);
$status = $tenant->catalogStatus()->getData();
check($status['code'] === 1 && $status['data']['enabled'] === 0 && $status['data']['id'] === 3, '租户接口使用鉴权归属');
$request->setMethod('GET')->withGet(['enabled' => '0']);
$platform = new PlatformController($app);
check($platform->catalog()->getData()['data']['count'] === 0, '平台接口不返回租户下架模板');
check($tenant->catalog()->getData()['data']['count'] === 1, '租户接口返回本租户下架模板');
check($tenant->catalogStatus()->getData()['code'] === 0, 'GET 不能修改上下架状态');

$request->tenantId = 7;
$request->source = '__saas__user__';
$clientTemplates = array_column(Templates::list(17)['items'], null, 'id');
check($clientTemplates[2]['category_id'] === $category['id'] && $clientTemplates[2]['category'] === '新平台分类',
    '用户端展示旧平台模板的新分类');
check(!isset($clientTemplates[3]) && !isset($clientTemplates[5]) && $clientTemplates[4]['approval']['status'] === 'pending',
    '用户端隐藏下架并保留私有模板申请');
$project = Scripts::save(17, ['id' => 1, 'name' => '继续编辑已有草稿', 'script_text' => '新草稿内容']);
check($project['source_template_id'] === 3 && $project['script_text'] === '新草稿内容', '下架后源项目草稿仍可编辑');
Review::catalogStatus(7, 3, ['enabled' => 1]);
$clientTemplates = array_column(Templates::list(17)['items'], null, 'id');
check(isset($clientTemplates[3]), '重新上架后在用户端可见');
check($db->name('minidrama_template')->where('id', 4)->find() === $private, '私有模板内容不变');
check($db->name('minidrama_template_approval')->where('id', 1)->find() === $pending, '审核记录不变');
echo "PASS: 共享模板管理接口、分类归属、上下架和用户端可见性\n";

$db->startTrans();
try {
    $rows = [];
    for ($i = 101; $i <= 200; $i++) {
        $rows[] = ['id' => $i, 'tenant_id' => 7, 'user_id' => 17, 'category_id' => 13, 'name' => '发现模板' . $i,
            'enabled' => 1, 'delete_time' => null, 'update_time' => 2000000000] + $definition;
    }
    $db->name('minidrama_template')->insertAll($rows);
    $hidden = ['name' => '不可见', 'category_id' => 13, 'enabled' => 1, 'delete_time' => null] + $definition;
    $db->name('minidrama_template')->insert(['id' => 201, 'tenant_id' => 7, 'user_id' => 18] + $hidden);
    $db->name('minidrama_template')->insert(['id' => 202, 'tenant_id' => 8, 'user_id' => 0] + $hidden);
    $db->name('minidrama_template')->insert(['id' => 203, 'tenant_id' => 7, 'user_id' => 17,
        'category_id' => 14, 'description' => 'Code%_100'] + $hidden);
    $request->userId = 17;
    $request->withGet(['view' => 'gallery', 'recent_ids' => '101,201,202,6']);
    $controller = new MinidramaController($app);
    $first = $controller->templates()->getData()['data'];
    check(array_column($first['items'], 'id') === range(200, 151) && $first['has_uncategorized'], '首页有界，未分类不限于首批');
    check($first['supports_inline_shots'] && $first['supports_template_delete'], '首页保留功能标识');
    check(array_map('intval', array_column($first['recent'], 'id')) === [101], '最近使用跨页并检查可见性');
    $card = $first['items'][0];
    check($card['duration_ms'] === 4000 && $card['category'] === '个人分类'
        && !array_intersect(['shots', 'description', 'script_template', 'reference_materials', 'approval', 'form_schema_json'], array_keys($card)),
        '首页只返回卡片资料与时长');
    $db->name('minidrama_template')->insert(['id' => 204, 'tenant_id' => 7, 'user_id' => 17, 'update_time' => 2000000001] + $hidden);
    $second = Templates::gallery(17, ['cursor' => $first['next_cursor']]);
    check(array_column($second['items'], 'id') === range(150, 101), '同时间按 ID 分页，新增模板不挤占后续页');
    $last = Templates::gallery(17, ['cursor' => $second['next_cursor']]);
    check($last['next_cursor'] === null && count($last['items']) === 5, '末页无越权、下架或删除记录');
    $search = Templates::gallery(17, ['category' => 'uncategorized', 'keyword' => 'code%_']);
    check(array_column($search['items'], 'id') === [203] && $search['items'][0]['category'] === '未分类', '跨租户关联无效，说明可按字面搜索');
    check(array_column(Templates::gallery(17, ['category' => 'category:个人分类', 'keyword' => '发现模板101'])['items'], 'id') === [101],
        '分类和搜索先于分页');
    $request->withGet(['id' => 101]);
    $detail = $controller->templateDetail()->getData()['data'];
    check($detail['script_template'] === '分镜内容' && $detail['shots'][0]['duration_ms'] === 4000, '单个模板恢复完整剧本和分镜');
    foreach ([6, 201, 202] as $id) {
        rejected(fn() => Templates::detail(17, $id), '模板不存在或已停用');
    }
    rejected(fn() => Templates::gallery(17, ['cursor' => 'bad']), '分页标记无效');
} finally {
    $db->rollback();
}
echo "PASS: 短剧发现页分页、搜索、详情与访问范围\n";

check(Review::catalogCategories(7)['lists'] === [['id' => 12, 'name' => '租户分类']], '租户接口返回既有分类结构');
$empty = Review::catalogCategorySave(0, ['name' => '空分类']);
$disabledCategory = Review::catalogCategorySave(0, ['name' => '仅有下架模板']);
$deletedCategory = Review::catalogCategorySave(0, ['name' => '仅有软删除模板']);
$db->name('minidrama_template')->insertAll([
    ['id' => 7, 'tenant_id' => 0, 'user_id' => 0, 'category_id' => $disabledCategory['id'],
        'name' => '下架平台模板', 'enabled' => 0, 'delete_time' => null] + $definition,
    ['id' => 8, 'tenant_id' => 0, 'user_id' => 0, 'category_id' => $deletedCategory['id'],
        'name' => '已删除平台模板', 'enabled' => 1, 'delete_time' => 1] + $definition,
    ['id' => 9, 'tenant_id' => 8, 'user_id' => 18, 'category_id' => $deletedCategory['id'],
        'name' => '历史错误关联的模板', 'enabled' => 0, 'delete_time' => 1] + $definition,
]);
$counts = array_column(Review::catalogCategories(0)['lists'], 'template_count', 'id');
check($counts[10] === 1 && $counts[$empty['id']] === 0
    && $counts[$disabledCategory['id']] === 1 && $counts[$deletedCategory['id']] === 2, '平台统计所有保留的分类引用');
foreach ([10, $disabledCategory['id'], $deletedCategory['id']] as $used) {
    rejected(fn() => Review::catalogCategoryDelete(['id' => $used]), '该分类仍有模板使用，无法删除');
}
foreach ([12, 13, 14] as $foreign) {
    rejected(fn() => Review::catalogCategoryDelete(['id' => $foreign]), '平台模板分类不存在或已删除');
}
check(!method_exists($tenant, 'catalogCategoryDelete'), '租户后台没有删除路由');
$request->setMethod('GET')->withGet(['id' => $empty['id']]);
check($platform->catalogCategoryDelete()->getData()['code'] === 0, 'GET 不可删除分类');

final class TemplateAdminPermissionFixture
{
    public static array $allowed = ['minidrama.templateApproval/catalogCategorySave'];

    public function __construct(int $adminId)
    {
    }

    public function getAllUri(): array
    {
        return self::$allowed;
    }

    public function getAdminUri(): array
    {
        return self::$allowed;
    }
}

class_alias(TemplateAdminPermissionFixture::class, \app\common\cache\AdminAuthCache::class);
$request->adminInfo = ['admin_id' => 7, 'root' => 0, 'login_ip' => $request->ip()];
$request->controllerObject = $platform;
$request->setController('minidrama.templateApproval')->setAction('catalogCategoryDelete');
$request->setMethod('POST')->withPost(['id' => $empty['id']]);
$auth = new \app\platformapi\http\middleware\AuthMiddleware();
$delete = fn() => $platform->catalogCategoryDelete();
check($auth->handle($request, $delete)->getData()['code'] === 0, '分类编辑权限不能删除');
check($db->name('minidrama_template_category')->where('id', $empty['id'])->value('id') === $empty['id'], '拒绝时分类未删除');
TemplateAdminPermissionFixture::$allowed[] = 'minidrama.templateApproval/catalogCategoryDelete';
$result = $auth->handle($request, $delete)->getData();
check($result['code'] === 1 && $result['data'] === ['id' => $empty['id']], '平台有专属权限可删除空分类');
check($db->name('minidrama_template_category')->where('id', $empty['id'])->find() === null, '空分类已删除');
rejected(fn() => Review::catalogCategoryDelete(['id' => $empty['id']]), '平台模板分类不存在或已删除');
rejected(fn() => Review::catalogSave(0, 1, array_replace($changes, ['category_id' => $empty['id']])),
    '该分类不属于当前共享范围');
echo "PASS: 平台分类引用统计、空分类删除与独立权限\n";

$before = Review::catalogCategories(0)['lists'];
$order = array_reverse(array_column($before, 'id'));
$request->setAction('catalogCategorySave')->withPost(['category_ids' => $order]);
$sorted = $auth->handle($request, fn() => $platform->catalogCategorySave())->getData();
check($sorted['code'] === 1 && array_column($sorted['data']['lists'], 'id') === $order, '平台分类编辑权限可以批量排序');
foreach ($order as $index => $categoryId) {
    $weight = (int)$db->name('minidrama_template_category')->where('id', $categoryId)->value('sort');
    check($weight === count($order) - $index, '拖拽置顶的分类写入更大的 sort 值');
}
check(Review::catalogCategories(0)['lists'] === array_reverse($before), '读取持久化顺序并保留分类引用计数');
check(array_slice(array_column(Templates::list(17)['categories'], 'id'), 0, count($order)) === $order,
    '用户端平台分类遵循保存的顺序');
check($tenant->catalogCategorySave()->getData()['code'] === 0, '租户不能更改平台分类顺序');
rejected(fn() => Review::catalogCategorySave(0, ['category_ids' => [$order[0], $order[0]]]),
    '平台模板分类顺序包含无效或重复的分类');
rejected(fn() => Review::catalogCategorySave(0, ['category_ids' => array_slice($order, 1)]),
    '平台模板分类已变更，请刷新后重新排序');
rejected(fn() => Review::catalogCategorySave(0, ['category_ids' => array_replace($order, [0 => 12])]),
    '平台模板分类已变更，请刷新后重新排序');
check(Review::catalogCategories(0) === $sorted['data'], '无效排序未更改任何分类位置');
check(Review::catalogCategories(7)['lists'] === [['id' => 12, 'name' => '租户分类']], '租户分类保持原状');

$new = Review::catalogCategorySave(0, ['name' => 'A 新分类']);
check((int)$db->name('minidrama_template_category')->where('id', $new['id'])->value('sort') === 0, '新分类 sort 默认为 0');
Review::catalogCategorySave(0, ['id' => $order[0], 'name' => 'Z 改名不改位置']);
check(array_column(Review::catalogCategories(0)['lists'], 'id') === [...$order, $new['id']],
    '新分类排在已排序分类之后，改名保留位置');
echo "PASS: 平台分类批量排序、作用域、持久化和用户端顺序\n";

Config::set(['default' => 'file', 'stores' => ['file' => ['type' => 'File',
    'path' => sys_get_temp_dir() . '/minidrama-catalog-test-' . bin2hex(random_bytes(8))]]], 'cache');
Cache::set('STORAGE_ENGINE_PLATFORM', ['scope' => 'platform', 'default' => 'local', 'engine' => ['local' => []]]);
$db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
$db->name('tenant')->insert(['id' => 7, 'sn' => 'fixture', 'tactics' => 0]);
$columns = 'id INTEGER PRIMARY KEY, type INTEGER, source INTEGER, uri TEXT, name TEXT,
    storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER';
$db->execute('CREATE TABLE la_file (' . $columns . ')');
$db->execute('CREATE TABLE la_tenant_file (' . $columns . ', tenant_id INTEGER, source_id INTEGER)');
foreach ([0 => 1, 7 => 3] as $scope => $templateId) {
    $db->startTrans();
    try {
        $schema = ['fields' => [], 'legacy_template' => [
            'material_slots' => [
                ['kind' => 'role', 'name' => '角色', 'image_indices' => [0]],
                ['kind' => 'product', 'name' => '商品', 'image_indices' => [1]],
            ],
            'reference_images' => [[], [], []],
        ]];
        $stored = [['key' => 'first', 'name' => '第一镜', 'duration_ms' => 4000,
            'role_ids' => [9], 'model_options' => ['custom' => ['value' => 1]]]];
        $db->name('minidrama_template')->where('id', $templateId)->update([
            'form_schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'shots_json' => json_encode($stored, JSON_THROW_ON_ERROR),
        ]);
        $payload = $changes + [
            'shot_edits' => [['key' => 'first', 'prompt_template' => '镜头推进',
                'model' => 'video-1', 'provider' => 'test', 'size' => '720p']],
            'generation_edits' => array_map(static fn(string $key): array => [
                'key' => $key, 'model' => 'image-1', 'prompt_template' => '生成参考',
            ], ['role:1', 'product:2', 'material:3']),
        ];
        Review::catalogSave($scope, $templateId, $payload);
        $detail = Review::catalogDetail($scope, $templateId);
        check($detail['shots'][0]['prompt_template'] === '镜头推进'
            && $detail['shots'][0]['model'] === 'video-1'
            && $detail['shots'][0]['model_options'] === ['provider' => 'test', 'size' => '720p'],
            '分镜模型和提示词在详情中回显');
        check(array_column($detail['generation_items'], 'model') === array_fill(0, 3, 'image-1')
            && array_column($detail['generation_items'], 'prompt_template') === array_fill(0, 3, '生成参考'),
            '角色、商品和素材配置在详情中回显');
        $saved = json_decode($db->name('minidrama_template')->where('id', $templateId)->value('shots_json'), true);
        check($saved[0]['role_ids'] === [9] && $saved[0]['model_options']['custom'] === ['value' => 1],
            '局部更新保留绑定和其他模型选项');
        $payload['generation_edits'][0]['key'] = 'role:999';
        rejected(fn() => Review::catalogSave($scope, $templateId, $payload), '模板条目已变化，请重新打开后编辑');
    } finally {
        $db->rollback();
    }
}
echo "PASS: 双端分镜、角色、商品和参考素材模型与提示词编辑\n";

$prefix = 'uploads/minidrama-catalog-fixture-' . bin2hex(random_bytes(8));
$files = [
    'cover.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII=') . random_bytes(16),
    'video.mp4' => pack('N', 24) . 'ftypisom' . pack('N', 512) . 'isommp41' . random_bytes(16),
];
mkdir(public_path() . $prefix);
try {
    $media = ['source' => FileEnum::SOURCE_ADMIN, 'storage_scope' => 'platform', 'storage_engine' => 'local', 'storage_domain' => ''];
    foreach ($files as $name => $bytes) {
        file_put_contents(public_path() . $prefix . '/' . $name, $bytes);
        $row = $media + ['name' => $name, 'uri' => $prefix . '/' . $name,
            'type' => $name === 'cover.png' ? FileEnum::IMAGE_TYPE : FileEnum::VIDEO_TYPE];
        $db->name('file')->insert($row + ['id' => $name === 'cover.png' ? 21 : 22]);
        $db->name('tenant_file')->insert($row + ['id' => $name === 'cover.png' ? 31 : 32, 'tenant_id' => 7]);
        $db->name('tenant_file')->insert($row + ['id' => $name === 'cover.png' ? 41 : 42, 'tenant_id' => 8]);
    }
    $db->startTrans();
    try {
        $request->tenantId = 7;
        $request->source = AdminTerminalEnum::USER;
        $owned = ['source' => FileEnum::SOURCE_USER, 'source_id' => 17, 'tenant_id' => 7] + $media;
        $db->name('tenant_file')->insert(['id' => 51, 'type' => FileEnum::IMAGE_TYPE, 'uri' => $prefix . '/cover.png'] + $owned);
        $db->name('tenant_file')->insert(['id' => 52, 'type' => FileEnum::VIDEO_TYPE, 'uri' => $prefix . '/video.mp4', 'source_id' => 18] + $owned);
        $schemas = [
            1 => ['legacy_template' => ['cover' => ['platform_file_id' => 21], 'example_video' => ['platform_file_id' => 22]]],
            2 => ['legacy_template' => ['cover' => ['platform_file_id' => 22], 'example_video' => ['platform_file_id' => 22]],
                'catalog_media' => ['example_video' => null]],
            3 => ['legacy_template' => ['cover' => ['file_id' => 31], 'example_video' => ['file_id' => 42]]],
            4 => ['native_template' => ['cover_file_id' => 51, 'example_video_file_id' => 52]],
        ];
        foreach ($schemas as $id => $schema) {
            $db->name('minidrama_template')->where('id', $id)->update(['form_schema_json' => json_encode($schema)]);
        }
        $cards = array_column(Templates::gallery(17, [])['items'], null, 'id');
        foreach (array_keys($schemas) as $id) {
            $detail = Templates::detail(17, $id);
            check($cards[$id]['cover_url'] === $detail['cover_url'] && $cards[$id]['example_video_url'] === $detail['example_video_url'],
                '批量文件读取与单个模板预览一致');
        }
        check($cards[1]['cover_url'] && $cards[1]['example_video_url'] && $cards[3]['cover_url'] && $cards[4]['cover_url'],
            '平台、租户和个人的合法媒体可见');
        check(!$cards[2]['cover_url'] && !$cards[2]['example_video_url'] && !$cards[3]['example_video_url'] && !$cards[4]['example_video_url'],
            '类型错误、已清除、跨租户及其他用户的媒体不可见');
    } finally {
        $db->rollback();
    }
    echo "PASS: 短剧发现页批量媒体解析与单条可见性一致\n";
    $request->source = AdminTerminalEnum::PLATFORM;
    unset($request->tenantId);
    $request->setMethod('POST')->withPost($changes + ['id' => 1, 'cover_file_id' => 21, 'example_video_file_id' => 22]);
    $save = $platform->catalogSave()->getData();
    check($save['code'] === 1, '平台接口保存两类模板素材：' . ($save['msg'] ?? ''));
    $platformMedia = $save['data'];
    check(str_contains($platformMedia['cover_url'], '/uploads/minidrama/published/0/')
        && str_contains($platformMedia['example_video_url'], '/uploads/minidrama/published/0/'), '平台素材归档至平台范围');
    check(Review::catalogSave(0, 1, $changes)['example_video_url'] === $platformMedia['example_video_url'],
        '省略素材字段保留平台示例视频');
    rejected(fn() => Review::catalogSave(0, 1, $changes + ['cover_file_id' => 22]),
        '模板素材不存在、类型不符或不属于当前共享范围');
    $request->source = AdminTerminalEnum::TENANT;
    $request->tenantId = 7;
    $request->adminInfo = ['admin_id' => 7, 'tenant_id' => 7];
    rejected(fn() => Review::catalogSave(7, 3, $changes + ['cover_file_id' => 41]),
        '模板素材不存在、类型不符或不属于当前共享范围');
    $request->withPost($changes + ['id' => 3, 'cover_file_id' => 31, 'example_video_file_id' => 32]);
    $save = $tenant->catalogSave()->getData();
    check($save['code'] === 1, '租户接口保存两类模板素材：' . ($save['msg'] ?? ''));
    $tenantMedia = $save['data'];
    $request->source = AdminTerminalEnum::USER;
    $client = array_column(Templates::list(17)['items'], null, 'id');
    $gallery = array_column(Templates::gallery(17, [])['items'], null, 'id');
    check($gallery[3]['cover_url'] === $tenantMedia['cover_url'] && $gallery[1]['example_video_url'] === $platformMedia['example_video_url'],
        '发现页显示最新的租户及平台素材');
    check($client[3]['cover_url'] === $tenantMedia['cover_url'] && $client[3]['example_video_url'] === $tenantMedia['example_video_url'],
        'PC 列表返回租户更新后的图片及示例视频');
    check($client[1]['cover_url'] === $platformMedia['cover_url'] && $client[1]['example_video_url'] === $platformMedia['example_video_url'],
        'PC 列表返回平台更新后的图片及示例视频');
    $request->source = AdminTerminalEnum::TENANT;
    $request->withPost($changes + ['id' => 3, 'cover_file_id' => null]);
    $cleared = $tenant->catalogSave()->getData()['data'];
    check($cleared['cover_url'] === '' && $cleared['example_video_url'] === $tenantMedia['example_video_url'],
        '显式清除图片时保留示例视频');
} finally {
    Cache::store()->clear();
    foreach ($files as $name => $bytes) {
        @unlink(public_path() . $prefix . '/' . $name);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        foreach ([0, 7] as $tenantId) {
            @unlink(public_path() . 'uploads/minidrama/published/' . $tenantId . '/' . hash('sha256', $bytes) . '.' . $extension);
        }
    }
    @rmdir(public_path() . $prefix);
}
echo "PASS: 平台和租户模板封面、示例视频替换和归属校验\n";
