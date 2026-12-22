<?php

declare(strict_types=1);

use app\common\model\minidrama\MiniDramaAsset;
use app\common\service\minidrama\MiniDramaLibrary as Library;
use app\common\service\minidrama\MiniDramaRoleImages;
use app\common\service\minidrama\MiniDramaRoleManagement as Management;

// 复用旧库、本人角色、共享角色和引用它的项目，随后模拟就地升级。
require __DIR__ . '/role-voice.php';
$sourceId = $role['id'];
$source = ['id' => $sourceId];
$copyInput = ['name' => '角色副本'] + $source;
$archive = ['archived' => true] + $source;
$show = static fn(int $id): array => array_column(Library::list('role', 17), null, 'id')[$id];

check(!Management::available() && !array_key_exists('archived', $show($sourceId)), '旧版保持原角色接口');
reject(fn() => Management::copy(17, $copyInput), '旧版不得创建残缺副本');
$db->name('tenant_file')->where('id', 1)->update(['delete_time' => null]);
$migration = '20261221_minidrama_role_management.sql';
$sql = file_get_contents($root . '/upgrade/' . $migration);
check($sql === file_get_contents($root . '/public/upgrade/' . $migration), '管理升级脚本一致');
check(str_contains(file_get_contents($root . '/public/install/db/like.sql'), trim($sql)), '新安装包含管理表');
$sql = preg_replace(["/ COMMENT '[^']*'/", '/,\n  KEY [^\n]*/', '/ ENGINE=[^;]*/',
    '/bigint unsigned NOT NULL AUTO_INCREMENT/'], ['', '', '', 'INTEGER NOT NULL'], $sql);
foreach (explode(';', trim($sql, ";\n")) as $i => $statement) {
    $db->execute($statement);
    $db->execute($statement);
    $db->connect()->getSchemaInfo('la_minidrama_role_' . ($i ? 'version' : 'management'), true);
    check(Management::available() === ($i === 1), '仅两表均就绪时开放管理能力');
}
$request->setMethod('GET')->withGet(['kind' => 'role']);
check($api->library()->getData()['data']['supports_role_management'] === true, '列表返回管理能力');
check(Management::versions(17, $sourceId) === [], '历史不虚构未迁移的版本');
$request->setMethod('POST')->withPost($archive);
check($api->archiveRole()->getData()['data'] === ['id' => $sourceId, 'archived' => true] && $show($sourceId)['archived'], '移出后仍可获取原资料');
check($show($sourceId)['can_edit'] && isset($references(0)['audio:1'], $references(0)['role:' . $sourceId]),
    '移出不影响编辑授权或已绑定的项目');
check(Management::archive(17, $archive)['archived'], '重复移出幂等');
reject(fn() => Management::archive(17, ['archived' => 'false'] + $source), '只接受 JSON 布尔值');
foreach ([[$sourceId, 18], [$public, 17]] as [$forbidden, $actor]) {
    reject(fn() => Management::archive($actor, ['id' => $forbidden] + $archive), '拒绝移出他人或公有角色');
    reject(fn() => Management::versions($actor, $forbidden), '拒绝查看他人或公有历史');
    reject(fn() => Management::copy($actor, ['id' => $forbidden] + $copyInput), '拒绝复制他人或公有角色');
}
$request->tenantId = 8;
reject(fn() => Management::archive(17, $archive), '跨租户移出失败');
reject(fn() => Management::versions(17, $sourceId), '跨租户历史不可见');
reject(fn() => Management::copy(17, $copyInput), '跨租户不可复制');
$request->tenantId = 7;
$new = $source + ['name' => '版本二', 'description' => '已更新', 'voice_file_id' => 2, 'voice_duration' => 6.25,
    'voice_direction' => '轻柔', 'voice_text' => '你好'];
check(Library::save('role', 17, $new)['archived'] === true, '改资料保持移出状态');
Library::save('role', 17, $new);
$request->setMethod('GET')->withGet($source);
$versions = $api->roleVersions()->getData()['data']['items'];
check(count($versions) === 2 && $versions[0]['name'] === '版本二' && $versions[1]['name'] === '新名称',
    '首次编辑保留旧版，重复保存去重，最新版本排在最前');
check($versions[0]['voice']['text'] === '你好' && $versions[0]['voice']['description'] === '轻柔'
    && $versions[0]['voice']['duration'] === 6.25 && $versions[1]['voice']['id'] === 1, '声音资料按版本隔离');
check(!str_contains(json_encode($db->name('minidrama_role_version')->select()), 'uploads'), '版本中没有签名地址或素材路径');
$historical = ['version_id' => $versions[1]['id']] + $copyInput;
$request->setMethod('POST')->withPost($historical);
$duplicate = $api->copyRole()->getData()['data'];
check($duplicate['id'] !== $sourceId && $duplicate['name'] === '角色副本' && $duplicate['voice']['id'] === 1
    && $duplicate['archived'] === false && $duplicate['can_edit'] && $duplicate['images'][0]['file_id'] === 9
    && $duplicate['cover_asset_id'] !== $show($sourceId)['cover_asset_id'], '历史照片、音频另存独立副本');
check($show($sourceId)['voice']['id'] === 2 && $show($sourceId)['archived'] === true, '原角色不受副本影响');
reject(fn() => Management::copy(17, ['id' => $duplicate['id']] + $historical), '不能把本人其他角色的版本混用');
reject(fn() => Management::copy(17, ['name' => ' '] + $copyInput), '复制名称不可为空');
$restore = ['archived' => false] + $source;
check(Management::archive(17, $restore) === ['id' => $sourceId, 'archived' => false] && !$show($sourceId)['archived'], '恢复原角色');
$total = $db->name('minidrama_role')->count();
$db->name('tenant_file')->where('id', 1)->update(['delete_time' => 1]);
reject(fn() => Management::copy(17, $historical), '失效声音不可复制');
check(Management::versions(17, $sourceId)[1]['voice'] === null && $total === $db->name('minidrama_role')->count(),
    '失效声音不阻碍历史，复制失败完整回滚');
$db->name('tenant_file')->where('id', 1)->update(['delete_time' => null]);
$plain = Library::save('role', 17, ['name' => '空白角色']);
check(Management::versions(17, $plain['id'])[0]['cover_asset_id'] === null, '无图历史封面值为 null');
check(Management::copy(17, ['id' => $plain['id']] + $copyInput)['images'] === [], '无图角色也可安全复制');

// 模拟已归档图片回调。仅使用仍有效的本地测试回执，禁止网络访问或重复创建计费任务。
foreach (['gateway_resource_id TEXT', 'output_no INTEGER DEFAULT 1'] as $column) {
    $db->execute('ALTER TABLE la_minidrama_asset ADD COLUMN ' . $column);
}
$db->execute('CREATE UNIQUE INDEX asset_job ON la_minidrama_asset(job_id,output_no)');
foreach (['role_id INTEGER', 'model_hub_call_id INTEGER', 'status TEXT', 'gateway_task_id TEXT'] as $column) {
    $db->execute('ALTER TABLE la_minidrama_job ADD COLUMN ' . $column);
}
$db->execute('CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    capability TEXT, result TEXT, update_time INTEGER)');
foreach (['la_minidrama_job', 'la_minidrama_asset'] as $table) {
    $db->connect()->getSchemaInfo($table, true);
}
$owner = ['tenant_id' => 7, 'user_id' => 17];
$preview = 'https://example.invalid/archived-image';
$db->name('model_hub_call')->insert($owner + ['id' => 1, 'capability' => 'image', 'update_time' => time(),
    'result' => json_encode(['images' => [['url' => $preview, 'id' => 'img_v1']], 'three_view' => true, 'role_image_before' => 1])]);
$db->name('minidrama_job')->insert($owner + ['id' => 1, 'action' => 'role_image', 'role_id' => $sourceId,
    'model_hub_call_id' => 1, 'status' => 'completed', 'gateway_task_id' => 'imgt_v1']);
$previous = $show($sourceId)['cover_asset_id'];
$generatedId = $db->name('minidrama_asset')->insertGetId($owner + ['target_id' => $sourceId, 'target_kind' => 'role',
    'job_id' => 1, 'gateway_resource_id' => 'img_v1']);
$generated = MiniDramaAsset::where('id', $generatedId)->findOrFail();
Library::replaceRoleImage($generated, $previous);
$history = Management::versions(17, $sourceId);
check(count($history) === 3 && $history[0]['cover_asset_id'] === $generatedId
    && $history[0]['images'][0]['url'] === $preview && $history[0]['images'][0]['three_view'],
    'AI 形象更新也进入版本记录');
$db->name('minidrama_asset')->where('id', $generatedId)->update(['gateway_resource_id' => 'img_other']);
reject(fn() => Management::copy(17, $copyInput), '归档资源与任务回执不符时不可复制');
$db->name('minidrama_asset')->where('id', $generatedId)->update(['gateway_resource_id' => 'img_v1']);
$ai = Management::copy(17, $copyInput);
check($ai['voice']['id'] === 2 && $ai['description'] === '已更新' && $ai['images'][0]['url'] === $preview
    && $ai['images'][0]['three_view'] && $ai['cover_asset_id'] !== $generatedId, '完整复制当前 AI 三视图与声音');
$alias = Library::videoCovers(17, [$ai['id']], null)['role:' . $ai['id']]['asset'];
check(!$alias['job_id'] && MiniDramaRoleImages::imageUrl($alias, 60) === $preview, '副本图可用于视频和试音且未复用任务 ID');
Management::archive(17, ['id' => $ai['id']] + $archive);
Management::archive(17, ['id' => $ai['id']] + $restore);
$again = Management::copy(17, ['id' => $ai['id']] + $copyInput);
check($again['images'][0]['url'] === $preview && $db->name('minidrama_job')->count() === 1, '再次复制仍指向原图，移出恢复不破坏关联');
Library::save('role', 17, $new + ['file_ids' => [9]]);
$fromHistory = Management::copy(17, ['version_id' => $history[0]['id']] + $copyInput);
check($fromHistory['images'][0]['url'] === $preview && $show($sourceId)['images'][0]['file_id'] === 9,
    '原角色换图后仍可另存 AI 历史图片');
$db->name('minidrama_asset')->where('id', $generatedId)->update(['delete_time' => 1]);
reject(fn() => Management::copy(17, ['id' => $ai['id']] + $copyInput), '失效归档图不能继续复制');
check($show($ai['id'])['images'][0]['url'] === '', '失效归档图不能继续签出');
echo "MiniDrama role versions, reversible archive, safe photo and AI copies passed.\n";
