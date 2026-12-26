<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaGenerationProgress as Progress;
use app\common\service\minidrama\MiniDramaScripts as Scripts;
use app\common\service\minidrama\MiniDramaShots as Shots;

require __DIR__ . '/visual-plan.php';

$db->execute('CREATE TABLE la_aigc_image_task (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, delete_time INTEGER)');
$db->execute('INSERT INTO la_aigc_image_task VALUES (1,7,17,0),(2,7,18,0),(3,8,17,0),(4,7,17,10)');
$db->execute('CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
    capability TEXT, call_key TEXT, result TEXT, delete_time INTEGER, status TEXT, update_time INTEGER, reason TEXT)');
$pending = ['id' => 'cross-device-draft', 'prompt' => '为茶铺起草分镜'];
$project = Scripts::save(17, ['draft_config' => $config, 'pending_script' => $pending] + $input);
$id = $project['id'];
$board = Shots::list(17, $id);
check($board['supports_generation_progress'] && $board['project']['pending_script'] === $pending, '跨设备读取起草请求');
check(!array_key_exists('pending_script', Scripts::list(17)[0]), '项目卡片不返回起草请求');
$query = ['project_id' => $id, 'request_id' => $pending['id']];
check(Progress::script(17, $query)['status'] === 'not_found' && !$db->name('model_hub_call')->count(), '查询没有回执，不能重新起草');
reject(fn() => Progress::script(18, $query), '不能读取其他人的进度');
reject(fn() => Progress::script(17, ['request_id' => 'other'] + $query), '不能替换起草请求号');

$plan['applied'] = false;
$actor['voice_direction'] = '明亮高音，语速快';
$plan['rows'] = [array_diff_key($actor, array_flip(['reference_id', 'asset_id', 'generated'])), $scene];
Scripts::save(17, ['visual_plan' => $plan] + editInput($board));
$board = Shots::list(17, $id);
check(!isset($board['project']['pending_script']), '起草完成后清除回执');
check(($board['project']['visual_plan']['rows'][0]['voice_direction'] ?? '') === $actor['voice_direction'], '项目保留音色提示词');
$write = ['project_id' => $id, 'revision' => $board['revision'], 'visual_plan' => $plan];
$tampered = $write;
$tampered['visual_plan']['rows'][0]['voice_direction'] = '其他音色';
reject(fn() => Progress::saveVisuals(17, $tampered), '进度更新不能更改角色音色');
$offline = new ReflectionMethod(\app\common\service\minidrama\MiniDramaVisualImages::class, 'offlineVoicePrompt');
$voicePrompt = $offline->invoke(null, $actor);
check(substr_count($voicePrompt, $actor['voice_direction']) === 1 && !str_contains($voicePrompt, '语速适中')
    && str_contains($voicePrompt, '声音要求（不朗读）'), '离线续办沿用角色专属音色');
check(str_contains($offline->invoke(null, ['name'=>'旧角色', 'prompt'=>'短发']), '语速适中'), '旧任务保留默认音色');
$db->name('model_hub_call')->insertAll([
    ['id' => 501, 'tenant_id' => 7, 'user_id' => 17, 'capability' => 'image', 'call_key' => 'img-501', 'result' => '{"minidrama_visual_image":true}', 'delete_time' => null],
    ['id' => 502, 'tenant_id' => 7, 'user_id' => 18, 'capability' => 'image', 'call_key' => 'img-502', 'result' => '{"minidrama_visual_image":true}', 'delete_time' => null],
    ['id' => 503, 'tenant_id' => 8, 'user_id' => 17, 'capability' => 'image', 'call_key' => 'img-503', 'result' => '{"minidrama_visual_image":true}', 'delete_time' => null],
    ['id' => 504, 'tenant_id' => 7, 'user_id' => 17, 'capability' => 'chat', 'call_key' => 'chat-504', 'result' => '{}', 'delete_time' => null],
]);
foreach ([2, 3, 4, 502, 503, 504, 999] as $invalid) {
    $write['visual_plan']['rows'][0]['image_task_id'] = (string)$invalid;
    reject(fn() => Progress::saveVisuals(17, $write), '拒绝非本人、非生图或失效的生图任务');
}
$write['visual_plan']['rows'][0]['image_task_id'] = '501';
$write['visual_plan']['rows'][0]['voice_state'] = 'planned';
$request->setMethod('POST')->withPost($write);
$result = $api->saveGenerationProgress()->getData();
$board = Shots::list(17, $id);
check($result['code'] === 1 && $result['data']['revision'] === $board['revision']
    && $board['project']['visual_plan']['rows'][0]['image_task_id'] === '501', '保存 Model Hub 生图任务，跨设备读取');
$write['revision'] = $board['revision'];
$write['visual_plan']['rows'][0]['image_task_id'] = '1';
$request->setMethod('POST')->withPost($write);
$result = $api->saveGenerationProgress()->getData();
$board = Shots::list(17, $id);
check($result['code'] === 1 && $result['data']['revision'] === $board['revision']
    && $board['project']['visual_plan']['rows'][0]['image_task_id'] === '1', '兼容历史生图任务，跨设备读取');
reject(fn() => Progress::saveVisuals(17, $write), '拒绝设备上的旧版本');
$write['revision'] = $board['revision'];
$write['visual_plan']['rows'][0] = $actor + ['voice_state' => 'pending'];
$write['visual_plan']['rows'][0]['prompt'] = '篡改';
reject(fn() => Progress::saveVisuals(17, $write), '进度更新不能覆盖设定');
$write['visual_plan']['rows'][0]['prompt'] = $actor['prompt'];
Progress::saveVisuals(17, $write);
$roleId = $actor['reference_id'];
$assetId = $actor['asset_id'];
$audio = ['project_id' => $id, 'role_id' => $roleId, 'asset_id' => $assetId];
check(Progress::voice(17, $audio)['call_id'] === null, '声音尚未提交');
$key = "drama-voice-$roleId-$assetId";
$db->name('model_hub_call')->insert(['id' => 88, 'tenant_id' => 7, 'user_id' => 17, 'capability' => 'audio_generation',
    'call_key' => hash('sha256', '7:17:audio-generation:' . $key), 'result' => json_encode(['request_id' => $key])]);
check(Progress::voice(17, $audio)['call_id'] === 88, '跨设备取回配音调用单');
reject(fn() => Progress::voice(17, ['asset_id' => 888] + $audio), '拒绝其他角色图');
echo "MiniDrama cross-device progress passed.\n";

// SQLite 内存库模拟同一个项目的 PC 端和 Workerman，无外部任务、无网关。
$images = \app\common\service\minidrama\MiniDramaVisualImages::class;
$advance = new ReflectionMethod($images, 'advanceSingleProjectPlan');
$idle = new ReflectionMethod($images, 'offlineBatchFiles');
$clear = new ReflectionMethod($images, 'clearProjectRowVoiceState');
$cutoff = time() - (new ReflectionClass($images))->getConstant('OFFLINE_ADVANCE_IDLE_SECONDS');
$old = $cutoff - 90;
$recent = $cutoff + 1;
$markCall = static function (int $callId, string $status, int $time, array $fields = []) use ($db): void {
    $db->name('model_hub_call')->where('id', $callId)->update(['status' => $status, 'update_time' => $time] + $fields);
};
$completeImage = static fn(?int $fileId): array => ['result' => json_encode([
    'minidrama_visual_image' => true, 'image_status' => 'completed', 'file_id' => $fileId,
])];
$markCall(501, 'settled', $old, $completeImage(101));
$db->name('model_hub_call')->insert([
    'id' => 505, 'tenant_id' => 7, 'user_id' => 17, 'capability' => 'image', 'call_key' => 'img-505',
    'status' => 'running', 'update_time' => $old, 'result' => '{"minidrama_visual_image":true}',
]);
$batch = $plan;
$batch['rows'] = [
    ['image_task_id' => '501'] + array_diff_key($actor, array_flip(['reference_id', 'asset_id', 'generated'])),
    ['image_task_id' => '505'] + array_diff_key($scene, array_flip(['reference_id', 'generated'])),
];
$batchId = Scripts::save(17, ['visual_plan' => $batch] + $input)['id'];
$age = static fn(int $project, int $timestamp) => $db->name('minidrama_project')->where('id', $project)
    ->update(['update_time' => $timestamp]);
$age($batchId, $old);
$before = Shots::list(17, $batchId);
$roleCount = $db->name('minidrama_role')->count();
$preserve = static function (string $label) use ($advance, $batchId, $cutoff, $before, $db, $roleCount): void {
    $advance->invoke(null, 7, 17, $batchId, $cutoff);
    check(Shots::list(17, $batchId)['revision'] === $before['revision']
        && $db->name('minidrama_role')->count() === $roleCount, $label);
};
$preserve('同批还有图片生成中时，已完成的角色图不提前建档');
$markCall(505, 'settled', $old, $completeImage(null));
$preserve('图片未转存时不接管整批');
$markCall(505, 'settled', $recent, $completeImage(103));
$preserve('项目空闲但图片刚落库时不改动编辑器版本');
$markCall(505, 'settled', $old);
$age($batchId, $recent);
$advance->invoke(null, 7, 17, $batchId, $cutoff);
check(Shots::list(17, $batchId)['project']['visual_plan']['rows'][0]['image_task_id'] === '501',
    '扫描和锁定之间项目有更新时不能接管');
$age($batchId, $old);
$advance->invoke(null, 7, 17, $batchId, $cutoff);
$after = Shots::list(17, $batchId);
$finished = $after['project']['visual_plan']['rows'];
check($after['revision'] !== $before['revision'] && $finished[0]['reference_id'] !== $roleId
    && $finished[1]['file_id'] === 103 && !isset($finished[0]['image_task_id']) && !isset($finished[1]['image_task_id'])
    && $db->name('minidrama_role')->count() === $roleCount + 1, '整批空闲后恢复，不能按同图同名覆盖已有角色');
reject(fn() => Scripts::save(17, editInput($before)), '后台真正推进后仍拒绝旧版本覆盖');
$age($batchId, $old);
$advance->invoke(null, 7, 17, $batchId, $cutoff);
check($db->name('minidrama_role')->count() === $roleCount + 1, '重复轮询不重建角色');

// 声音仅检查是否可接管和本地回写，不调用生成、对账等外部接口。
$rows = [$batch['rows'][0], $actor + ['voice_state' => 'pending']];
$checks = [];
$markCall(88, 'running', $old);
check($idle->invokeArgs(null, [17, $rows, $cutoff, &$checks]) === null, '声音生成中，整批让给前端');
$markCall(88, 'needs_review', $old, ['reason' => 'submission_unknown']);
check($idle->invokeArgs(null, [17, $rows, $cutoff, &$checks]) === null && !$checks, '试音受理状态未知时不另行派单');
$markCall(88, 'settled', $recent);
check($idle->invokeArgs(null, [17, $rows, $cutoff, &$checks]) === null, '刚完成试音时不抢写');
$markCall(88, 'needs_review', $old, ['reason' => 'billing_pending', 'result' => '{"billing_quote":{}}']);
check($idle->invokeArgs(null, [17, $rows, $cutoff, &$checks]) === null && $checks === [88],
    '已有待结算配音单仅安排对账，不接管项目');
$checks = [];
$markCall(88, 'settled', $old);
check($idle->invokeArgs(null, [17, $rows, $cutoff, &$checks]) === [501 => 101], '长时间无人接续时可以继续办理');
$age($id, $old);
$voiceBoard = Shots::list(17, $id);
$clear->invoke(null, 17, $id, $roleId, $assetId, 'pending');
$clear->invoke(null, 17, $id, $roleId, $assetId + 1, null);
check(Shots::list(17, $id)['revision'] === $voiceBoard['revision'], '相同状态或旧图片的试音回执不能改变版本');
$clear->invoke(null, 17, $id, $roleId, $assetId, 'incomplete');
check(Shots::list(17, $id)['project']['visual_plan']['rows'][0]['voice_state'] === 'incomplete', '可更新待办理配音');
$age($id, $old);
$protected = Shots::list(17, $id);
$clear->invoke(null, 17, $id, $roleId, $assetId, null);
check(Shots::list(17, $id)['revision'] === $protected['revision'], '过期回执不能清掉已经更改的配音状态');
Progress::saveVisuals(17, ['revision' => $protected['revision']] + $write);
$clear->invoke(null, 17, $id, $roleId, $assetId, null);
check(!isset(Shots::list(17, $id)['project']['visual_plan']['rows'][0]['voice_state']), '成功回执可以清除待办理状态');
$age($id, $old);
$completed = Shots::list(17, $id);
$clear->invoke(null, 17, $id, $roleId, $assetId, 'incomplete');
check(Shots::list(17, $id)['revision'] === $completed['revision'], '重复失败回执不能覆盖已经完成的声音');
echo "MiniDrama offline visual progress and revision guards passed.\n";
