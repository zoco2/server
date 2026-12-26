<?php

declare(strict_types=1);

use app\common\enum\FileEnum;
use app\common\service\minidrama\MiniDramaLibrary as Library;

// 内存库包含当前用户、平台及租户共享角色、带音频的项目和个人商品。
require __DIR__ . '/role-voice.php';

$get = static function (string $method, array $query) use ($request, $api): array {
    $request->setMethod('GET')->withGet($query);
    $reply = $api->$method()->getData();
    check($reply['code'] === 1, $method . ' ' . ($reply['msg'] ?? '请求失败'));
    return $reply['data'];
};
$support = $get('scripts', ['view' => 'capabilities']);
check(!$support['items'] && $support['supports_reference_materials'], '空编辑器不返回项目列表');
check(array_column($get('scripts', ['project_id' => $projectId])['items'], 'id') === [$projectId], '直达项目');
$query = ['project_id' => $projectId];
$board = $get('shots', $query + ['view' => 'studio']);
check($board['revision'] === $get('shots', $query)['revision'] && $board['companion_product_ids'] === [],
    '音频不加载搭配商品，补充信息不改变分镜版本');

$selected = ['kind' => 'role', 'view' => 'selected'];
$roleId = $original['id'];
check(array_column($get('library', $selected + ['ids' => (string)$roleId])['items'], 'id') === [$roleId],
    '未安装旧版目录表仍可读取角色');
foreach (['', null, '0', '1,,2', '1,-2', ['1'], implode(',', range(1, 101))] as $invalid) {
    reject(fn() => Library::catalog('role', 17, ['view' => 'selected', 'ids' => $invalid]), '非法编号不得返回全库');
}
reject(fn() => Library::catalog('role', 17, ['view' => 'selected']), '缺少编号不得返回全库');
reject(fn() => Library::catalog('role', 17, ['view' => 'picker', 'before_id' => 0]), '拒绝非法分页游标');
$db->name('minidrama_role')->insertAll([
    ['id' => 50, 'user_id' => 18, 'tenant_id' => 7, 'name' => '私有', 'delete_time' => null],
    ['id' => 51, 'user_id' => 17, 'tenant_id' => 8, 'name' => '其他租户', 'delete_time' => null],
    ['id' => 52, 'user_id' => 17, 'tenant_id' => 7, 'name' => '已删除', 'delete_time' => 1],
    ['id' => 53, 'user_id' => 17, 'tenant_id' => 7, 'name' => 'Test%_!茶', 'delete_time' => null],
]);
$visible = Library::list('role', 17);
$ids = array_column($visible, 'id');
$mixed = implode(',', [...$ids, 50, 51, 52, 53, 999]);
check(array_column($get('library', $selected + ['ids' => $mixed])['items'], 'id') === $ids,
    '去重、排除其他租户和其他用户私有资料、已删除资料，保留平台和租户共享角色');
$picker = ['kind' => 'role', 'view' => 'picker', 'page_size' => '2'];
$page1 = $get('library', $picker);
$page2 = $get('library', $picker + ['before_id' => $page1['next_before_id']]);
$page3 = $get('library', $picker + ['before_id' => $page2['next_before_id']]);
check(array_column(array_merge($page1['items'], $page2['items'], $page3['items']), 'id') === $ids
    && $page3['next_before_id'] === null, '游标翻页完整且无重复');
check(array_column($get('library', $picker + ['keyword' => 'test%_!'])['items'], 'id') === [53]
    && !$get('library', $picker + ['keyword' => '%茶'])['items'], '搜索忽略字母大小写并按字面匹配通配符');

$db->execute('CREATE TABLE la_user_file_cate (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    type INTEGER, pid INTEGER, name TEXT, delete_time INTEGER)');
$db->execute('CREATE TABLE la_user_asset_state (tenant_id INTEGER, user_id INTEGER, asset_ref TEXT,
    hidden_at INTEGER, trashed_at INTEGER)');
foreach (['cid INTEGER', 'create_time INTEGER', 'upload_origin TEXT'] as $column) {
    $db->execute('ALTER TABLE la_tenant_file ADD COLUMN ' . $column);
}
$db->connect()->getSchemaInfo('la_user_file_cate', true);
$db->connect()->getSchemaInfo('la_tenant_file', true);
foreach ([10 => '短剧角色声音', 11 => "角色{$roleId}·原角色", 12 => '角色53·茶', 13 => '角色530·编号前缀相近'] as $id => $name) {
    $db->name('user_file_cate')->insert(['id' => $id, 'name' => $name, 'pid' => $id === 10 ? 0 : 10,
        'tenant_id' => 7, 'user_id' => 17, 'type' => FileEnum::AUDIO_TYPE]);
}
foreach ([20 => 11, 21 => 12, 22 => 11, 23 => 13, 24 => 11] as $id => $folder) {
    $db->name('tenant_file')->insert(['id' => $id, 'name' => '角色 · 上传声音 · 2.5秒.wav', 'cid' => $folder,
        'upload_origin' => 'local', 'create_time' => $id, 'source_id' => $id === 24 ? 18 : 17] + $file);
}
$db->name('user_asset_state')->insert(['tenant_id' => 7, 'user_id' => 17,
    'asset_ref' => 'upload:result:22', 'trashed_at' => 1]);
$withVoices = array_column($get('library', $selected + ['ids' => "$roleId,53"])['items'], null, 'id');
check($withVoices[$roleId]['voice']['id'] === 20 && $withVoices[53]['voice']['id'] === 21
    && $withVoices[53]['voice']['binding'] === 'folder', '只选择本人可见的匹配角色旧音频');
$cover = $get('library', ['view' => 'covers', 'kind' => 'role', 'ids' => '53'])['items'][0];
check(!array_key_exists('voice', $cover), '封面无需声音');

$photo = ['kind' => 'product', 'view' => 'photo', 'file_id' => 9];
$project = ['reference_materials' => [['kind' => 'image', 'id' => 9]]];
check(Library::companionIds(17, $project) === [$product['id']]
    && Library::companionIds(17, $project + ['product_id' => $product['id']]) === []
    && Library::companionIds(18, $project) === [], '只解析唯一归属本人的搭配商品');
check(array_column($get('library', $photo)['items'], 'id') === [$product['id']], '按文件定位已有商品');
Library::save('product', 17, ['name' => '复用同一张照片', 'file_ids' => [9]]);
$item = $get('library', ['kind' => 'product', 'view' => 'picker', 'page_size' => '1'])['items'][0];
check($item['images'][0]['ambiguous_product'] && Library::companionIds(17, $project) === []
    && $get('library', $photo)['ambiguous'], '跨页重图不得误认搭配商品');
echo "MiniDrama selected items, scoped voices, covers, picker and companion photos passed.\n";
