<?php

declare(strict_types=1);

use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\service\minidrama\MiniDramaLibrary;
use app\platformapi\controller\minidrama\ProductController as PlatformProduct;
use app\platformapi\controller\minidrama\RoleController as PlatformRole;
use app\platformapi\http\middleware\AuthMiddleware as PlatformAuth;
use app\tenantapi\controller\minidrama\ProductController as TenantProduct;
use app\tenantapi\controller\minidrama\RoleController as TenantRole;
use app\tenantapi\http\middleware\AuthMiddleware as TenantAuth;
use think\App;
use think\DbManager;
use think\Request;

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

$app = new App(dirname(__DIR__));
$db = new DbManager();
$app->instance(DbManager::class, $db);
$db->setConfig(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
]]]);
$materialColumns = 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT, description TEXT,
    cover_asset_id INTEGER, create_time INTEGER, update_time INTEGER, delete_time INTEGER';
$db->execute('CREATE TABLE la_minidrama_role (' . $materialColumns . ')');
$db->execute('CREATE TABLE la_minidrama_product (' . $materialColumns .
    ', brand TEXT, specification TEXT, selling_points TEXT, demo_action TEXT)');
$db->execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    target_kind TEXT, target_id INTEGER, file_id INTEGER, job_id INTEGER, gateway_resource_id TEXT,
    create_time INTEGER, update_time INTEGER, delete_time INTEGER, UNIQUE(tenant_id,user_id,target_kind,target_id,file_id))');
$db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
$db->name('tenant')->insertAll([['id' => 7, 'sn' => 'fixture', 'tactics' => 0], ['id' => 8, 'sn' => 'other', 'tactics' => 0]]);
$fileColumns = 'id INTEGER PRIMARY KEY, type INTEGER, source INTEGER, uri TEXT, name TEXT,
    storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER';
$db->execute('CREATE TABLE la_file (' . $fileColumns . ')');
$db->execute('CREATE TABLE la_tenant_file (' . $fileColumns . ', tenant_id INTEGER, source_id INTEGER)');

$file = ['source' => FileEnum::SOURCE_ADMIN, 'storage_scope' => 'platform', 'storage_engine' => 'local',
    'storage_domain' => '', 'type' => FileEnum::IMAGE_TYPE, 'name' => '测试参考图'];
$db->name('file')->insert($file + ['id' => 21, 'uri' => 'uploads/platform-role.png']);
$db->name('tenant_file')->insertAll([
    ['id' => 21, 'tenant_id' => 7, 'uri' => 'uploads/tenant-role.png'] + $file,
    ['id' => 22, 'tenant_id' => 7, 'uri' => 'uploads/product-front.png'] + $file,
    ['id' => 23, 'tenant_id' => 7, 'uri' => 'uploads/product-side.png'] + $file,
    ['id' => 24, 'tenant_id' => 8, 'uri' => 'uploads/other-tenant.png'] + $file,
    ['id' => 25, 'tenant_id' => 7, 'uri' => 'uploads/private.png', 'source' => FileEnum::SOURCE_USER] + $file,
    ['id' => 26, 'tenant_id' => 7, 'uri' => 'uploads/video.mp4', 'type' => FileEnum::VIDEO_TYPE] + $file,
]);

$db->name('minidrama_role')->insertAll([
    ['id' => 11, 'tenant_id' => 7, 'user_id' => 17, 'name' => '个人角色', 'delete_time' => null],
    ['id' => 12, 'tenant_id' => 8, 'user_id' => 0, 'name' => '其他租户角色', 'delete_time' => null],
    ['id' => 13, 'tenant_id' => 7, 'user_id' => 0, 'name' => '已删除角色', 'delete_time' => 1],
]);

function adminRequest(App $app, int $tenantId): Request
{
    $request = new Request();
    $app->instance('request', $request);
    $request->adminInfo = ['admin_id' => 9, 'tenant_id' => $tenantId, 'root' => 0, 'login_ip' => $request->ip()];
    if ($tenantId > 0) {
        $request->tenantId = $tenantId;
    }
    return $request;
}

$request = adminRequest($app, 0);
$platformRoles = new PlatformRole($app);
$platformProducts = new PlatformProduct($app);
$request->tenantId = 7; // 平台域名中间件允许请求附带租户上下文。
$request->setMethod('POST')->withPost(['name' => '平台角色', 'description' => '白衬衫', 'file_ids' => [21],
    'tenant_id' => 7, 'user_id' => 17]);
$response = $platformRoles->add()->getData();
check($response['code'] === 1, '平台角色保存成功：' . ($response['msg'] ?? ''));
$platformRole = $response['data'];
check(str_ends_with($platformRole['cover_url'], '/uploads/platform-role.png'), '平台图片来自平台上传库');
$request->withPost(['name' => '平台物品']);
check($platformProducts->add()->getData()['code'] === 1, '平台可创建暂无图片的物品');
$request->setMethod('GET')->withGet([]);
check(array_column($platformRoles->lists()->getData()['data']['lists'], 'id') === [$platformRole['id']],
    '平台列表在带有租户上下文时仍读取平台范围');
$request->setMethod('POST')->withPost(['id' => $platformRole['id'], 'name' => '编辑平台角色']);
check($platformRoles->edit()->getData()['code'] === 1, '平台编辑在带有租户上下文时仍修改平台范围');
$request->withPost(['id' => 12, 'name' => '越权修改']);
check($platformRoles->edit()->getData()['code'] === 0, '平台角色接口限平台共有资料');

$request = adminRequest($app, 7);
$tenantRoles = new TenantRole($app);
$tenantProducts = new TenantProduct($app);
$request->setMethod('POST')->withPost(['name' => '  租户角色  ', 'file_ids' => [21], 'tenant_id' => 8, 'user_id' => 17]);
$response = $tenantRoles->add()->getData();
check($response['code'] === 1, '租户角色保存成功：' . ($response['msg'] ?? ''));
$tenantRole = $response['data'];
check($tenantRole['name'] === '租户角色' && $tenantRole['cover_file_id'] === 21
    && str_ends_with($tenantRole['cover_url'], '/uploads/tenant-role.png'), '租户同号图片取本租户上传库');
$request->withPost(['name' => '租户角色补充']);
check($tenantRoles->add()->getData()['code'] === 1, '可新建无图角色');
$request->setMethod('GET')->withGet(['keyword' => '租户角色', 'page_no' => 2, 'page_size' => 1, 'tenant_id' => 8]);
$paged = $tenantRoles->lists()->getData()['data'];
check(array_column($paged['lists'], 'id') === [$tenantRole['id']] && $paged['count'] === 2
    && $paged['page_no'] === 2 && $paged['page_size'] === 1,
    '租户搜索分页只返回本租户的有效公共资料 ' . json_encode($paged, JSON_UNESCAPED_UNICODE));
foreach ([11, 12, 13, $platformRole['id']] as $id) {
    $request->setMethod('GET')->withGet(['id' => $id]);
    check($tenantRoles->detail()->getData()['code'] === 0, '拒绝查看范围外角色 ' . $id);
    $request->setMethod('POST')->withPost(['id' => $id, 'name' => '越权修改']);
    check($tenantRoles->edit()->getData()['code'] === 0, '拒绝编辑范围外角色 ' . $id);
}
$request->setMethod('GET');
check($tenantRoles->edit()->getData()['code'] === 0, 'GET 请求禁止编辑');
$request->setMethod('POST')->withPost(['id' => $tenantRole['id'], 'name' => '租户角色更新', 'description' => '灰色外套']);
$editedRole = $tenantRoles->edit()->getData()['data'];
check($editedRole['name'] === '租户角色更新' && $editedRole['cover_file_id'] === 21, '只修改角色内容保留图片');

$request->withPost(['name' => '租户物品', 'brand' => '示例品牌', 'specification' => '500ml',
    'selling_points' => '轻便', 'demo_action' => '旋开瓶盖', 'file_ids' => [22, 23], 'cover_file_id' => 23]);
$response = $tenantProducts->add()->getData();
check($response['code'] === 1, '租户物品保存成功：' . ($response['msg'] ?? ''));
$product = $response['data'];
check($product['brand'] === '示例品牌' && $product['specification'] === '500ml' && $product['selling_points'] === '轻便'
    && $product['demo_action'] === '旋开瓶盖' && array_column($product['images'], 'id') === [22, 23]
    && str_ends_with($product['cover_url'], '/uploads/product-side.png'), '物品保存展示字段、图片与指定封面');
$productId = $product['id'];
foreach ([24, 25, 26] as $fileId) {
    $request->withPost(['id' => $productId, 'name' => '保存失败', 'file_ids' => [$fileId]]);
    check($tenantProducts->edit()->getData()['code'] === 0, '拒绝跨租户、个人或视频文件 ' . $fileId);
}
$request->setMethod('GET')->withGet(['id' => $productId]);
check($tenantProducts->detail()->getData()['data'] === $product, '拒绝图片变更后保留原内容及封面');
$assetId = $db->name('minidrama_asset')->where(['target_kind' => 'product', 'target_id' => $productId, 'file_id' => 23])->value('id');
$request->setMethod('POST')->withPost(['id' => $productId, 'file_ids' => []]);
$cleared = $tenantProducts->edit()->getData()['data'];
check($cleared['images'] === [] && $cleared['cover_file_id'] === null, '清空物品图片时清空封面');
$request->withPost(['id' => $productId, 'file_ids' => [23]]);
$restored = $tenantProducts->edit()->getData()['data'];
check($restored['cover_file_id'] === 23 && $restored['brand'] === '示例品牌'
    && (int)$db->name('minidrama_product')->where('id', $productId)->value('cover_asset_id') === (int)$assetId,
    '重新选择同一图片恢复关联并保留未修改字段');

final class SharedMaterialPermissionFixture
{
    public static array $allowed = [];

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

class_alias(SharedMaterialPermissionFixture::class, \app\common\cache\AdminAuthCache::class);
class_alias(SharedMaterialPermissionFixture::class, \app\common\cache\TenantAdminAuthCache::class);
foreach ([0, 7] as $tenantId) {
    $request = adminRequest($app, $tenantId);
    $controller = $tenantId === 0 ? new PlatformRole($app) : new TenantRole($app);
    $auth = $tenantId === 0 ? new PlatformAuth() : new TenantAuth();
    $request->controllerObject = $controller;
    $request->setController('minidrama.role')->setAction('edit')->setMethod('POST')->withPost([
        'id' => $tenantId === 0 ? $platformRole['id'] : $tenantRole['id'], 'name' => '有权限更新',
    ]);
    $edit = fn() => $controller->edit();
    SharedMaterialPermissionFixture::$allowed = ['minidrama.role/lists'];
    check($auth->handle($request, $edit)->getData()['code'] === 0, '菜单尚未配置时列表权限不可执行编辑');
    SharedMaterialPermissionFixture::$allowed[] = 'minidrama.role/edit';
    check($auth->handle($request, $edit)->getData()['code'] === 1, '编辑权限可以编辑本共享范围');
}

$request->source = AdminTerminalEnum::USER;
$roles = array_column(MiniDramaLibrary::list('role', 17), null, 'id');
$products = array_column(MiniDramaLibrary::list('product', 17), null, 'id');
check($roles[$platformRole['id']]['scope'] === 'platform' && $roles[$tenantRole['id']]['scope'] === 'tenant'
    && !$roles[$tenantRole['id']]['can_edit'] && $roles[11]['can_edit'] && !isset($roles[12]) && !isset($roles[13]),
    'PC 角色库读到平台、本租户及个人角色并保留隔离');
check($products[$productId]['demo_action'] === '旋开瓶盖' && !$products[$productId]['can_edit'],
    'PC 物品库读到公共物品及其提示词字段');
$covers = MiniDramaLibrary::videoCovers(17, [$platformRole['id'], $tenantRole['id']], $productId);
check(count($covers) === 3 && (int)$covers['product:' . $productId]['asset']['file_id'] === 23,
    'PC 生成短剧可使用平台和本租户的参考图');

echo "PASS: 短剧公共角色和物品管理、权限与 PC 素材引用\n";
