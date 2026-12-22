<?php

declare(strict_types=1);

namespace app\common\service {
    final class ConfigService
    {
        public static function getPlatform(...$arguments): array
        {
            return ['region' => 'cn-test', 'bucket' => 'clips', 'domain' => 'https://oss.test',
                'private_access' => true, 'access_key' => 'test', 'secret_key' => 'test'];
        }
    }
}

namespace OSS {
    final class OssClient
    {
        public const OSS_HTTP_GET = 'GET';
        public function setConnectTimeout(int $seconds): void {}
        public function setTimeout(int $seconds): void {}
        public function signUrl(string $bucket, string $key, int $timeout, string $method): string
        {
            return 'https://oss.test/' . $key . '?signed';
        }
    }
}

namespace {
    use app\api\controller\v1\MinidramaController;
    use app\common\enum\AdminTerminalEnum;
    use app\common\service\minidrama\MiniDramaEditHistory as History;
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
    $db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
    $db->execute("INSERT INTO la_tenant VALUES (7,'test',0,NULL),(8,'other',0,NULL)");
    $db->execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        form_values_json TEXT, update_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_smart_edit_task (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        params_json TEXT, timeline_json TEXT, status TEXT, output_uri TEXT, storage_domain TEXT,
        duration REAL DEFAULT 0, input_duration REAL DEFAULT 0, user_charge_points REAL DEFAULT 0,
        error_code TEXT, error_message TEXT, create_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_work_item (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        type TEXT, group_id INTEGER, source_ref TEXT, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_work_group (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        type TEXT, name TEXT, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_smart_clip_task (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        source_result_id INTEGER, status TEXT, user_charge_points REAL, error TEXT, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_smart_clip_result (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        task_id INTEGER, video_uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
    $db->execute("INSERT INTO la_smart_clip_task VALUES (80,7,17,12,'success',5,'',0)");
    $db->execute("INSERT INTO la_smart_clip_result VALUES (1,7,18,80,'uploads/private.mp4','platform','local','',0),
        (2,7,17,80,'uploads/deleted.mp4','platform','local','',1),
        (3,7,17,80,'uploads/ready.mp4','platform','local','',0)");
    $db->execute("INSERT INTO la_work_group VALUES (3,7,17,'video','剪辑组',NULL),(4,7,18,'video','其他用户',NULL)");
    $db->execute("INSERT INTO la_work_item VALUES (1,7,17,'video',3,'smart_edit:task:15',NULL),
        (2,7,17,'video',4,'smart_edit:task:14',NULL)");
    $saved = ['role_ids' => [9], 'subtitle_settings' => ['font' => 'KaiTi'], 'video_merge' => ['task_id' => 11]];
    foreach ([[1, 7, 17], [2, 7, 17], [3, 7, 18], [4, 8, 17], [5, 7, 17], [6, 7, 17], [7, 7, 17]] as [$id, $tenant, $user]) {
        $db->name('minidrama_project')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'user_id' => $user, 'update_time' => 777, 'delete_time' => $id === 5 ? 1 : null,
            'form_values_json' => json_encode(match ($id) {
                1 => $saved, 6 => ['video_merge' => ['task_id' => 71, 'legacy_task_id' => 70]], default => [],
            }, JSON_THROW_ON_ERROR),
        ]);
    }
    $add = static function (int $id, ?string $ref, array $params = [], array $extra = []) use ($db): void {
        if ($ref !== null) {
            $params['reference_id'] = $ref;
        }
        $db->name('smart_edit_task')->insert($extra + [
            'id' => $id, 'tenant_id' => 7, 'user_id' => 17, 'create_time' => 1000 + $id, 'status' => 'success',
            'params_json' => json_encode($params, JSON_THROW_ON_ERROR), 'timeline_json' => '{}',
            'storage_domain' => 'https://oss.test', 'output_uri' => $id . '.mp4', 'user_charge_points' => 2,
        ]);
    };
    $add(10, null);
    $add(11, null, ['model_hub_video_ids' => ['first', 'second']]);
    $add(12, 'minidrama:1', ['font_template' => ['id' => 'demo', 'state' => 'submitted', 'task_id' => 80]]);
    $add(13, 'minidrama:1', ['font_template' => ['id' => 'demo', 'state' => 'waiting']]);
    $add(14, 'minidrama:1', ['subtitle_mode' => 'AI_ASR', 'aspect_ratio' => '9:16'], [
        'status' => 'processing', 'timeline_json' => json_encode(['VideoTracks' => [['VideoTrackClips' => [[
            'Effects' => [['Type' => 'AI_ASR', 'Y' => 0.75, 'FontSize' => 80, 'Font' => 'SimSun']],
        ]]]]], JSON_THROW_ON_ERROR),
    ]);
    $add(15, 'minidrama:1', ['subtitle_mode' => 'AI_ASR', 'unit_points' => 3, 'aspect_ratio' => '16:9',
        'auto_subtitle_style' => ['y_percent' => 0, 'font_size' => 50, 'font' => 'KaiTi'],
        'clips' => [['url' => 'private-input'], ['url' => 'private-input-2']]], ['duration' => 12.25]);
    $add(16, 'minidrama:1', [], ['user_id' => 18]);
    $add(17, 'minidrama:1', [], ['tenant_id' => 8]);
    $add(18, 'minidrama:1', [], ['delete_time' => 1]);
    $add(19, 'minidrama:10');
    $add(20, 'minidrama:1 ');
    $add(21, null, [], ['params_json' => 'bad json']);
    $add(22, 'minidrama:3');
    $add(23, 'minidrama:4');
    $add(24, 'minidrama:5');
    foreach (range(30, 64) as $id) {
        $add($id, 'minidrama:2', [], ['status' => 'failed', 'error_message' => '合并失败']);
    }
    $add(70, null);
    $add(71, 'minidrama:6');
    $project = ['project_id' => 1];
    $request->setMethod('GET')->withGet($project);
    $response = $api->projectEditHistory()->getData();
    check($response['code'] === 1, 'V1 历史查询失败 ' . ($response['msg'] ?? ''));
    $items = $response['data']['items'];
    check(array_column($items, 'id') === [15, 14, 13, 12, 11], '按项目、租户及用户找回历史，并兼容旧合并任务');
    check(!str_contains(json_encode($items), 'private-input') && !isset($items[0]['params_json']), '不可返回素材地址或原始参数');
    check($items[0]['video_url'] === 'https://oss.test/15.mp4?signed' && $items[0]['clip_count'] === 2
        && $items[0]['create_time'] === 1015 && $items[0]['total_seconds'] === 12.25
        && $items[0]['work_group_id'] === 3 && $items[0]['work_group_name'] === '剪辑组'
        && $items[0]['subtitle_y_percent'] === 0 && $items[0]['subtitle_font_size'] === 50, '展示签名地址、真实时长、组及字幕');
    check(!isset($items[1]['work_group_id']) && $items[1]['subtitle_font_size'] === 45
        && $items[1]['subtitle_y_percent'] == 75 && $items[1]['video_url'] === '', '旧任务恢复字幕但不泄漏其他用户分组');
    check($items[2]['status'] === 'processing' && $items[2]['video_url'] === ''
        && str_ends_with($items[3]['video_url'], '/uploads/ready.mp4') && $items[3]['charged_points'] == 7,
        '不把模板处理前的中间产物作为成片');
    check(json_decode($db->name('smart_edit_task')->where('id', 12)->value('params_json'), true)['font_template']['state'] === 'submitted',
        '历史查询不触发模板任务变更');
    check(array_column(History::list(17, ['project_id' => 6])['items'], 'id') === [71, 70], '新合并不丢失旧合并');
    $batch = ['project_ids' => '1,2,3,4,5,6,7'];
    $recent = History::list(17, $batch);
    check(array_column($recent['items'], 'id') === [71, 64, 15] && $recent['next_before_id'] === null,
        '批量摘要每个有权项目仅取最新记录');
    $page = History::list(17, ['project_id' => 2]);
    check(count($page['items']) === 30 && $page['next_before_id'] === 35 && $page['items'][0]['video_url'] === '',
        '首屏只返回 30 个任务，失败无播放地址');
    $next = History::list(17, ['project_id' => 2, 'before_id' => $page['next_before_id']]);
    check(array_column($next['items'], 'id') === range(34, 30) && $next['next_before_id'] === null, '翻页无重复和遗漏');
    check(History::list(17, ['project_id' => 7])['items'] === [], '空项目无记录');
    foreach ([3, 4, 5, 100] as $id) {
        reject(fn() => History::list(17, ['project_id' => $id]), '拒绝无权或已删除的项目');
    }
    foreach (['', '1, 2', '1,0', '1,2,xxx', implode(',', range(1, 31))] as $bad) {
        reject(fn() => History::list(17, ['project_ids' => $bad]), '拒绝无效批量查询');
    }

    $note = ['id' => 15, 'clip_names' => ['开场', '揭晓'], 'total_seconds' => 9, 'work_group_name' => '旧组',
        'charged_points' => 998, 'status' => 'failed', 'video_url' => 'untrusted'];
    $mixed = [$note, ['id' => 14, 'clip_names' => ['中场'], 'total_seconds' => 8, 'work_group_name' => '旧组']];
    foreach ([10, 16, 17, 18, 19, 20, 21, 30, 70, 99] as $id) {
        $mixed[] = ['id' => $id, 'clip_names' => ['不可补录']];
        reject(fn() => History::hide(17, $project + ['task_id' => $id]), '不能隐藏无权、无关或不存在的任务');
    }
    $request->setMethod('POST')->withPost($project + ['items' => $mixed]);
    $response = $api->saveProjectEditNotes()->getData();
    check($response['code'] === 1 && $response['data']['ids'] === [14, 15], '只补录本人当前项目中可核验的任务');
    $items = History::list(17, $project)['items'];
    check($items[0]['clip_names'] === $note['clip_names'] && $items[0]['total_seconds'] === 12.25
        && $items[0]['charged_points'] == 2 && $items[0]['work_group_name'] === '剪辑组'
        && $items[0]['video_url'] === 'https://oss.test/15.mp4?signed' && $items[0]['status'] === 'success',
        '备注不会覆盖真实时长、费用、分组、签名和任务状态');
    check($items[1]['total_seconds'] === 8 && $items[1]['work_group_name'] === '旧组', '未完成任务可回显本地时长与原分组名');
    foreach ([
        ['clip_names' => '不是数组'], ['clip_names' => [str_repeat('字', 121)]], ['clip_names' => range(1, 21)],
        ['total_seconds' => -1], ['total_seconds' => true], ['total_seconds' => INF], ['id' => false],
    ] as $patch) {
        reject(fn() => History::saveNotes(17, $project + ['items' => [$patch + $note]]), '拒绝无效剪辑备注');
    }
    reject(fn() => History::saveNotes(18, $project + ['items' => [$note]]), '其他用户不能写备注');
    $request->tenantId = 8;
    reject(fn() => History::hide(17, $project + ['task_id' => 15]), '跨租户不能隐藏任务');
    $request->tenantId = 7;
    $request->withPost($project + ['task_id' => 15]);
    check($api->hideProjectEdit()->getData()['data']['id'] === 15, 'V1 支持隐藏历史任务');
    History::hide(17, $project + ['task_id' => 15]);
    check(History::saveNotes(17, $project + ['items' => [$note]])['ids'] === [], '旧浏览器不能恢复已隐藏的条目');
    check(array_column(History::list(17, $project)['items'], 'id') === [14, 13, 12, 11]
        && array_column(History::list(17, $batch)['items'], 'id') === [71, 64, 14], '隐藏后单项目和批量摘要都跳过该条');
    check($db->name('smart_edit_task')->where('id', 15)->value('output_uri') === '15.mp4', '隐藏不删除原始成片');
    $stored = $db->name('minidrama_project')->where('id', 1)->find();
    $values = json_decode($stored['form_values_json'], true, flags: JSON_THROW_ON_ERROR);
    check($stored['update_time'] === 777 && array_intersect_key($values, $saved) === $saved
        && !str_contains($stored['form_values_json'], 'untrusted') && !str_contains($stored['form_values_json'], 'signed'),
        '隐藏和补录不改动剧本版本、字幕或合并关联，不保存播放地址');
    echo "MiniDrama edit history, pagination, permissions, legacy merges, notes and hiding passed.\n";
}
