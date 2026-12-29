<?php

declare(strict_types=1);

/** php tests/smart-edit/billing.php (pdo_sqlite and mbstring) */
namespace app\common\service\mq {
    class LightMqService
    {
        public static array $messages = [];
        public static string $failure = '';
        public function dispatchJob($queue, $job, $delay): void
        {
            if (self::$failure !== '') throw new \RuntimeException(self::$failure);
            self::$messages[] = $job;
        }
    }
}

namespace app\common\service\smart_edit {
    class SmartEditImsConfigService
    {
        public static function joinUrl(string $domain, string $uri): string { return $domain . '/' . $uri; }
        public static function requirePlatform(): array { return ['region' => 'fixture', 'domain' => 'example.test', 'access_key' => 'fixture', 'secret_key' => 'fixture']; }
        public static function getPlatform(): array { return self::requirePlatform() + ['private_access' => true]; }
        public static function objectUrl(array $config, string $key): string { return self::joinUrl($config['domain'], $key) . '?signed'; }
    }
    class ImsClient
    {
        public static array $submissions = [];
        public static bool $failJob = false;
        public static bool $failSubmit = false;

        public function submit(array $timeline, string $url, int $width, int $height): string
        {
            self::$submissions[] = $timeline;
            if (self::$failSubmit) throw new \RuntimeException('Fixture submission failure');
            return 'fixture-edit-job';
        }

        public function getJob(string $id): array
        {
            return self::$failJob
                ? ['status' => 'failed', 'code' => 'ASR_FIXTURE_FAILED', 'message' => 'Fixture failure']
                : ['status' => 'success', 'duration' => 3.0];
        }
    }
    class SmartEditMaterialService
    {
        public static function outputTarget($config, $no): array { return ['uri' => $no, 'url' => $no]; }
        public static function mediaUrl($config, $tenant, $uri): string { return $uri; }
    }
}

namespace app\common\service\point_alert {
    class AlertService { public static function touch(int $tenant, int $user): void {} }
}

namespace think\facade {
    class Log
    {
        public static function channel($name): self { return new self(); }
        public function info($message): void {}
        public static array $errors = [];
        public function error($message): void { self::$errors[] = $message; }
    }
}

namespace {
    use app\api\controller\v1\VideoEditController;
    use app\common\enum\AdminTerminalEnum;
    use app\common\job\SmartEditGroupExpandJob;
    use app\common\model\smart_edit\SmartEditGroup as Group;
    use app\common\model\smart_edit\SmartEditTask as Task;
    use app\common\service\smart_edit\SmartEditBillingService as Billing;
    use app\common\service\smart_edit\SmartEditGroupService as Groups;
    use app\common\service\smart_edit\ImsClient;
    use app\common\service\smart_edit\SmartEditService as Tasks;
    use app\common\service\WorkspaceSmartEditAssetService as Library;
    use app\common\service\mq\LightMqService;
    use app\Request;
    use app\common\service\file\MaterialUsageService as MaterialUsage;
    use app\common\service\smart_edit\SmartEditMaterialUsage as SmartEditUsage;
    use think\App;
    use think\facade\Config;
    use think\facade\Db;
    use think\Model;

    $root = dirname(__DIR__, 2);
    $vendor = $argv[1] ?? $root . '/vendor';
    $loader = require $vendor . '/autoload.php';
    $loader->setPsr4('app\\', [$root . '/app']);
    require $vendor . '/topthink/framework/src/helper.php';
    require_once $root . '/app/common.php';

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }
    function balance(int $expected): void
    {
        $actual = (float)Db::name('user')->where('id', 8)->value('user_money');
        check($actual === (float)$expected, "Expected balance $expected, got $actual");
    }

    $app = new App($root);
    Config::set(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true, 'trigger_sql' => false,
    ]]], 'database');
    Config::set(['default' => 'file', 'stores' => ['file' => ['type' => 'File']]], 'cache');
    Model::setDb($app->make('db'));
    Model::maker(static fn(Model $model) => $model->setDateFormat('Y-m-d H:i:s'));
    $schema = file_get_contents($root . '/public/install/db/like.sql');
    foreach (['smart_edit_task', 'smart_edit_task_item', 'smart_edit_group', 'tenant_file', 'material_usage', 'user_file_cate', 'user', 'user_account_log', 'work_group', 'work_item', 'user_asset_state'] as $table) {
        $pattern = '/CREATE TABLE (?:IF NOT EXISTS )?`la_' . $table . '`\s*\((.*?)\)\s*ENGINE/is';
        check((bool)preg_match($pattern, $schema, $match), "Missing installation table $table");
        preg_match_all('/^\s*`(\w+)`\s+(\w+)/m', $match[1], $columns, PREG_SET_ORDER);
        $fields = [];
        foreach ($columns as [, $name, $type]) {
            $sqliteType = str_contains($type, 'int') ? 'INTEGER' : 'TEXT';
            $fields[] = '"' . $name . '" ' . ($name === 'id' ? 'INTEGER PRIMARY KEY' : $sqliteType);
        }
        Db::execute("CREATE TABLE la_$table (" . implode(',', $fields) . ')');
    }
    Db::execute('CREATE UNIQUE INDEX uk_owner_source ON la_work_item(tenant_id,user_id,source_ref)');
    // 没有 sqliteCreateFunction 的 PHP 构建直接使用 SQLite 内置的 CONCAT。
    $pdo = Db::connect()->getPdo();
    if (method_exists($pdo, 'sqliteCreateFunction')) {
        $pdo->sqliteCreateFunction('CONCAT', static fn (...$args) => implode('', $args));
    }
    Db::execute("INSERT INTO la_work_group (id, tenant_id, user_id, type, delete_time) VALUES
        (10, 3, 8, 'video', NULL), (11, 3, 9, 'video', NULL), (12, 4, 8, 'video', NULL),
        (13, 3, 8, 'copy', NULL), (14, 3, 8, 'video', 500)");
    Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, tactics INTEGER, sn TEXT, delete_time INTEGER)');
    Db::execute('CREATE TABLE la_tenant_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT)');
    Db::execute('CREATE TABLE la_config (id INTEGER PRIMARY KEY, type TEXT, name TEXT, value TEXT)');
    Db::name('tenant')->insert(['id' => 3, 'tactics' => 0, 'sn' => 'test']);
    Db::name('user')->insert(['id' => 8, 'tenant_id' => 3, 'user_money' => 100]);
    Db::name('config')->insert(['type' => 'business_price', 'name' => 'settings', 'value' => '{"smart_edit_points":7}']);
    request()->tenantId = 3;
    request()->source = AdminTerminalEnum::USER;

    // A delayed notification from the original attempt must never refund an admin retry.
    $clips = [['uri' => 'a.mp4', 'out' => 2], ['uri' => 'b.mp4', 'out' => 3]];
    $input = ['clips' => $clips, 'expected_unit_points' => 7];
    foreach ([11, 12, 13, 14, 999, -1, '9e2', true, [], null, '999999999999999999999'] as $invalid) {
        try {
            Tasks::generate(3, 8, $input + ['work_group_id' => $invalid]);
            throw new LogicException('Invalid work group accepted');
        } catch (InvalidArgumentException $expected) {
            check(str_contains($expected->getMessage(), '分组'), $expected->getMessage());
        }
    }
    check(Task::count() === 0 && Db::name('work_item')->count() === 0, 'Invalid group created task or membership');
    balance(100);
    Db::name('user')->where('id', 8)->update(['user_money' => 6]);
    try {
        Tasks::generate(3, 8, $input + ['work_group_id' => 10]);
        throw new LogicException('Underfunded task created');
    } catch (RuntimeException $expected) {
        check(str_contains($expected->getMessage(), '不足'), $expected->getMessage());
    }
    check(Task::count() === 0 && Db::name('work_item')->count() === 0, 'Reservation failure left a task or membership');
    Db::name('user')->where('id', 8)->update(['user_money' => 100]);
    $single = Tasks::generate(3, 8, $input + ['work_group_id' => '10']);
    $singleRef = 'smart_edit:task:' . $single['id'];
    check((int)Db::name('work_item')->where('source_ref', $singleRef)->value('group_id') === 10, 'Missing single membership');
    balance(93);
    $old = Task::findOrFail($single['id']);
    Billing::fail($old, ['status' => Task::STATUS_FAILED]);
    Billing::fail($old, ['status' => Task::STATUS_FAILED]);
    balance(100);
    Db::name('config')->where('name', 'settings')->update(['value' => '{"smart_edit_points":5}']);
    try {
        Tasks::generate(3, 8, $input);
        throw new LogicException('Accepted a stale unit price');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), '单价已更新'), $e->getMessage());
    }
    Tasks::retry(Task::findOrFail($single['id']));
    Billing::fail($old, ['status' => Task::STATUS_FAILED]);
    balance(93);
    Tasks::cancel(3, 8, $single['id']);
    Tasks::delete(3, 8, $single['id']);
    balance(100);

    check(Db::name('work_item')->where('source_ref', $singleRef)->count() === 1, 'Retry duplicated membership');

    // A 2 x 3 group takes its original five-point quote into the expansion worker.
    $groupInput = ['expected_unit_points' => 5, 'work_group_id' => 10, 'shots' => [
        ['videos' => $clips], ['videos' => [...$clips, ['uri' => 'c.mp4', 'out' => 4]]],
    ]];
    try {
        Groups::create(3, 8, array_replace($groupInput, ['work_group_id' => 11]));
        throw new LogicException('Accepted another user\'s group for batch');
    } catch (InvalidArgumentException $expected) {
        check(Group::count() === 0, 'Unauthorized creation reserved a batch');
        balance(100);
    }
    Db::name('user')->where('id', 8)->update(['user_money' => 29]);
    try {
        Groups::create(3, 8, $groupInput);
        throw new LogicException('Underfunded group started');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), '不足'), $e->getMessage());
    }
    check(Group::count() === 0, 'Insufficient balance created a group');
    balance(29);
    Db::name('user')->where('id', 8)->update(['user_money' => 100]);
    $group = Groups::create(3, 8, $groupInput);
    balance(70);
    $job = new SmartEditGroupExpandJob(['batch_no' => $group['batch_no']]);
    Db::name('config')->where('name', 'settings')->update(['value' => '{"smart_edit_points":9}']);
    $job->handle();
    $job->handle();
    balance(70);
    $ids = Task::where('batch_no', $group['batch_no'])->order('id')->column('id');
    check(count($ids) === 6, 'Duplicate expansion or missing combinations');

    $refs = array_map(static fn ($id) => 'smart_edit:task:' . $id, $ids);
    $members = Db::name('work_item')->where(['tenant_id' => 3, 'user_id' => 8, 'type' => 'video', 'group_id' => 10])
        ->whereIn('source_ref', $refs)->count();
    check($members === 6, 'Replayed expansion did not create exactly one membership per combination');
    check(Library::lists(3, 8, 1, 20, '', 10)['count'] === 0, 'Unfinished outputs appeared in group');

    // The standard worker may refresh a task without an HTTP tenant session.
    Task::where('id', $ids[0])->update([
        'provider_job_id' => 'fixture-job', 'status' => Task::STATUS_PROCESSING,
        'poll_attempts' => Tasks::MAX_POLL_ATTEMPTS,
    ]);
    request()->tenantId = null;
    request()->source = null;
    Tasks::refresh((int)$ids[0]);
    Tasks::refresh((int)$ids[0]);
    balance(70);
    request()->tenantId = 3;
    request()->source = AdminTerminalEnum::USER;
    Tasks::retry(Task::findOrFail($ids[0]));
    balance(70);
    Tasks::cancel(3, 8, (int)$ids[0]);
    balance(70);
    Task::where('id', $ids[1])->update(['status' => Task::STATUS_PROCESSING, 'provider_job_id' => 'success-job']);
    Tasks::refresh((int)$ids[1]);
    $published = Library::lists(3, 8, 1, 20, '', 10);
    check($published['count'] === 1 && array_column($published['lists'], 'ref') === [$refs[1]], 'Completed output missing from selected group');
    check(Library::lists(3, 8, 1, 20, '', 0)['count'] === 0, 'Grouped output also appeared in default group');
    check((int)Task::find($ids[1])['user_charge_points'] === 0, 'Settled before the group completed');
    balance(70);
    request()->tenantId = 3;
    request()->source = AdminTerminalEnum::USER;
    foreach (array_slice($ids, 2) as $id) {
        Tasks::cancel(3, 8, (int)$id);
    }
    balance(95);
    check((int)Task::find($ids[1])['user_charge_points'] === 5, 'Settled amount should use the original unit price');
    $settled = Group::where('batch_no', $group['batch_no'])->findOrFail()['config_json'];
    check($settled['reserved_points'] === 0 && $settled['settled_points'] === 5, 'Group did not settle exactly once');
    Groups::delete(3, 8, $group['batch_no']);
    balance(95);
    check(Db::name('user_account_log')->count() === 6, 'Group should have a single final settlement');

    $pending = Groups::create(3, 8, array_replace($groupInput, ['expected_unit_points' => 9]));
    $pendingGroup = Group::where('batch_no', $pending['batch_no'])->findOrFail();
    balance(41);
    Groups::failPending($pendingGroup, 'DUBBING_FAILED', 'fixture');
    Groups::failPending($pendingGroup, 'DUBBING_FAILED', 'duplicate');
    balance(95);
    foreach ([[], ['work_group_id' => 0]] as $selection) {
        $defaultTask = Tasks::generate(3, 8, ['clips' => $clips, 'expected_unit_points' => 9] + $selection);
        $ref = 'smart_edit:task:' . $defaultTask['id'];
        check(!Db::name('work_item')->where('source_ref', $ref)->count(), 'Default selection wrote custom membership');
        Tasks::cancel(3, 8, (int)$defaultTask['id']);
    }
    balance(95);
    $queued = Groups::create(3, 8, array_replace($groupInput, ['expected_unit_points' => 9]));
    Db::name('work_group')->where('id', 10)->update(['delete_time' => time()]);
    $deletedGroupJob = new SmartEditGroupExpandJob([
        'batch_no' => $queued['batch_no'], 'attempt' => SmartEditGroupExpandJob::MAX_ATTEMPTS - 1,
    ]);
    $deletedGroupJob->handle();
    check(Group::where('batch_no', $queued['batch_no'])->value('status') === Group::STATUS_FAILED, 'Deleted output group accepted at expansion');
    check(Task::where('batch_no', $queued['batch_no'])->count() === 0 && Db::name('work_item')->count() === 7, 'Failed expansion left partial results');
    balance(95);
    $raw = '发送消息失败: cURL error 28: Resolving timed out after 3000 milliseconds for https://test.invalid/?signature=private';
    LightMqService::$failure = $raw;
    $rejected = Tasks::generate(3, 8, ['clips' => $clips, 'expected_unit_points' => 9]);
    check($rejected['status'] === 'failed' && str_contains($rejected['error_message'], '投递失败')
        && Task::find($rejected['id'])['error_message'] === $rejected['error_message'], 'Raw dispatch error persisted');
    balance(95);
    $groupParams = ['shots' => [['videos' => [$clips[0]]], ['videos' => [$clips[1]]]]];
    $rejectedGroup = Groups::create(3, 8, $groupParams);
    check($rejectedGroup['status'] === 'failed' && str_contains($rejectedGroup['error_message'], '投递失败')
        && Group::find($rejectedGroup['id'])['error_message'] === $rejectedGroup['error_message'], 'Raw group error persisted');
    balance(95);
    LightMqService::$failure = '';
    $groupSubmit = Groups::create(3, 8, $groupParams);
    balance(86);
    LightMqService::$failure = $raw;
    $expand = new SmartEditGroupExpandJob(['batch_no' => $groupSubmit['batch_no']]);
    $expand->handle();
    $expand->handle();
    $children = Groups::detail(3, 8, $groupSubmit['batch_no'])['tasks'];
    check(count($children) === 1 && $children[0]['status'] === 'failed'
        && str_contains($children[0]['error_message'], '投递失败'), 'A failed chunk must settle once and expose safe details');
    balance(95);
    Task::where('id', $rejected['id'])->update(['error_message' => $raw, 'error_code' => '']);
    Group::where('id', $rejectedGroup['id'])->update(['error_message' => '任务投递失败：' . $raw]);
    $legacy = [
        Tasks::detail(3, 8, $rejected['id']),
        Groups::detail(3, 8, $rejectedGroup['batch_no'])['group'],
        \app\common\service\smart_edit\VideoEditService::historyStatus(Task::find($rejected['id']), [], null),
    ];
    foreach ($legacy as $row) {
        check($row['error_message'] === $rejected['error_message'], 'A legacy error escaped public presentation');
    }
    Task::where('id', $rejected['id'])->update([
        'error_message' => 'cURL error 28: Resolving timed out https://private.invalid/?signature=private',
    ]);
    check(!str_contains(Tasks::detail(3, 8, $rejected['id'])['error_message'], 'private'),
        'A legacy transport error without queue prefix or error code must be sanitized');
    LightMqService::$failure = 'MNS 配置不完整，请配置 mns.endpoint、mns.access_key_id、mns.access_key_secret';
    Tasks::retry(Task::find($rejected['id']));
    $retry = Task::find($rejected['id']);
    check($retry['status'] === 'failed' && str_contains($retry['error_message'], '管理员')
        && !str_contains($retry['error_message'], 'mns.') && Billing::attempt($retry) === 1, 'Failed retry lost its billing round or exposed configuration');
    balance(95);
    LightMqService::$failure = '';
    $logs = implode("\n", \think\facade\Log::$errors);
    check(str_contains($logs, 'code=DNS') && str_contains($logs, 'code=CONFIG')
        && !str_contains($logs, 'private') && !str_contains($logs, 'access_key'), 'Unsafe or missing queue diagnostics');
    echo "PASS queue failure, batch submission, legacy details, admin retry and refunds\n";

    echo "PASS smart-edit billing, owned output groups, retries, batch expansion and completed group listing\n";

    // 仅模拟 IMS，不执行 HTTPS 下载。使用公网地址格式验证直传及签名保留。
    $one = 'https://1.1.1.1/one.mp4?signature=' . str_repeat('x', 600) . '&expires=600';
    $two = 'https://1.1.1.1/two.mp4';

    function editController(App $app, string $method, array $input, int $user = 8): VideoEditController
    {
        $request = (new Request())->setMethod($method)->withHeader(['Content-Type' => 'application/json']);
        if ($method === 'POST') {
            $request->withInput(json_encode($input, JSON_THROW_ON_ERROR));
        } else {
            $request->withGet($input);
        }
        $request->tenantId = 3;
        $request->userInfo = ['user_id' => $user, 'tenant_id' => 3];
        $app->instance('request', $request);
        return new VideoEditController($app);
    }

    $before = Task::count();
    foreach ([
        ['videos' => []],
        ['videos' => array_fill(0, 21, $one)],
        ['videos' => array_fill(0, 9, $one . str_repeat('x', 5500))],
        ['videos' => [$one], 'subtitle_mode' => 'INVALID'],
        ['videos' => [$one], 'reference_id' => ['id' => 123]],
        ['videos' => [['url' => $one, 'in' => 3, 'out' => 1]]],
        ['videos' => [$one], 'expected_unit_points' => 7],
        ['videos' => [['file_id' => 51]]],
        ['videos' => ['https://127.0.0.1/one.mp4']],
        ['videos' => ['http://1.1.1.1/one.mp4']],
    ] as $invalid) {
        $reply = editController($app, 'POST', $invalid)->submit()->getData();
        check($reply['code'] === 0, 'Invalid edit accepted');
    }
    check(editController($app, 'GET', [])->submit()->getData()['code'] === 0, 'GET started an edit');
    check(editController($app, 'POST', ['videos' => [$one]], 0)->submit()->getData()['code'] === 0, 'Anonymous edit accepted');
    check(Task::count() === $before, 'Invalid edits created a task');
    balance(95);
    try {
        Tasks::generate(3, 8, ['clips' => [$clips[0]]]);
        throw new LogicException('The old merge accepted just one clip');
    } catch (Exception $expected) {
        check(str_contains($expected->getMessage(), '2 段'), 'Old merge rule changed');
    }

    $solo = editController($app, 'POST', [
        'videos' => [['url' => $one, 'in' => 0.5, 'out' => 2]],
        'subtitle_mode' => 'AI_ASR', 'reference_id' => 'minidrama:123', 'expected_unit_points' => 9,
    ])->submit()->getData();
    check($solo['code'] === 1 && $solo['data']['subtitle_mode'] === 'AI_ASR'
        && $solo['data']['reference_id'] === 'minidrama:123'
        && $solo['data']['status'] === Task::STATUS_SUBMITTING && $solo['data']['unit_points'] === 9, 'Single video with ASR was not queued');
    $jobId = $solo['data']['id'];
    check(editController($app, 'GET', ['id' => $jobId], 9)->status()->getData()['code'] === 0, 'Another user read the edit');
    editController($app, 'GET', ['id' => $jobId]);
    balance(86);
    end(LightMqService::$messages)->handle();
    $track = ImsClient::$submissions[0]['VideoTracks'][0]['VideoTrackClips'];
    $portraitAsr = [
        'Type' => 'AI_ASR', 'Font' => 'AlibabaPuHuiTi', 'FontSize' => 75, 'FontColor' => '#ffffff',
        'Alignment' => 'TopCenter', 'Y' => 0.84, 'Outline' => 2, 'OutlineColour' => '#000000',
    ];
    check(count($track) === 1 && $track[0]['MediaURL'] === $one
        && $track[0]['In'] === 0.5 && (float)$track[0]['Out'] === 2.0
        && $track[0]['Effects'] === [$portraitAsr], 'Wrong ASR timeline sent to IMS');
    Task::where('id', $jobId)->update(['next_poll_time' => 0]);
    $result = editController($app, 'GET', ['id' => $jobId])->status()->getData()['data'];
    $detail = Tasks::decorateRows([Task::findOrFail($jobId)->toArray()])[0];
    check($detail['items'][0]['source_url'] === $one && $detail['items'][0]['source_uri'] === '',
        'Signed input URL was truncated or used as a storage key');
    check($result['status'] === Task::STATUS_SUCCESS && $result['reference_id'] === 'minidrama:123' && $result['charged_points'] === 9.0
        && str_ends_with($result['video_url'], '?signed'), 'Successful edit did not settle or return its signed output');
    balance(86);

    $failure = editController($app, 'POST', ['videos' => [$two, $one]])->submit()->getData()['data'];
    check($failure['subtitle_mode'] === null && $failure['reference_id'] === null, 'Unexpected default subtitles or project reference');
    balance(77);
    end(LightMqService::$messages)->handle();
    $track = ImsClient::$submissions[1]['VideoTracks'][0]['VideoTrackClips'];
    check(array_column($track, 'MediaURL') === [$two, $one]
        && !isset($track[0]['Effects']) && !isset($track[1]['Effects']), 'Unexpected video order or default subtitles');
    ImsClient::$failJob = true;
    Task::where('id', $failure['id'])->update(['next_poll_time' => 0]);
    $result = editController($app, 'GET', ['id' => $failure['id']])->status()->getData()['data'];
    check($result['status'] === Task::STATUS_FAILED && $result['video_url'] === ''
        && $result['error_code'] === 'ASR_FIXTURE_FAILED' && $result['charged_points'] === 0.0, 'Failed edit did not release billing');
    balance(86);
    $multi = editController($app, 'POST', [
        'videos' => [$one, $two], 'subtitle_mode' => 'AI_ASR', 'aspect_ratio' => '16:9',
    ])->submit()->getData();
    check($multi['code'] === 1 && $multi['data']['subtitle_mode'] === 'AI_ASR', 'Multi-clip edit with ASR was not queued');
    balance(77);
    end(LightMqService::$messages)->handle();
    $track = ImsClient::$submissions[2]['VideoTracks'][0]['VideoTrackClips'];
    $landscapeAsr = array_replace($portraitAsr, ['FontSize' => 42]);
    check(array_column($track, 'MediaURL') === [$one, $two]
        && array_column($track, 'Effects') === [[$landscapeAsr], [$landscapeAsr]],
        'Both inputs must carry correctly styled ASR in clip order');
    ImsClient::$failJob = false;
    Task::where('id', $multi['data']['id'])->update(['next_poll_time' => 0]);
    $result = editController($app, 'GET', ['id' => $multi['data']['id']])->status()->getData()['data'];
    check($result['status'] === Task::STATUS_SUCCESS && $result['charged_points'] === 9.0,
        'Multi-clip edit with ASR did not settle');
    balance(77);
    echo "PASS standalone video edit: single and multiple clips, optional IMS ASR, order, ownership, and settlement\n";

    Db::execute('CREATE UNIQUE INDEX material_usage_document ON la_material_usage (tenant_id,user_id,asset_ref,work_ref)');
    Db::name('user_file_cate')->insert(['id' => 18, 'tenant_id' => 3, 'user_id' => 8, 'max_uses' => 2]);
    Db::name('tenant_file')->insert([
        'id' => 21, 'tenant_id' => 3, 'source_id' => 8, 'source' => 1, 'type' => 20, 'cid' => 18, 'uri' => 'a.mp4',
    ]);
    $limitedGroup = Groups::create(3, 8, ['expected_combo_count' => 2, 'shots' => [
        ['videos' => [$clips[0]]], ['videos' => [...$clips, ['uri' => 'c.mp4', 'out' => 4]]],
    ]]);
    check((int)$limitedGroup['combo_count'] === 2, 'Preview did not enforce the per-file quota');
    $limitedJob = new SmartEditGroupExpandJob(['batch_no' => $limitedGroup['batch_no']]);
    $limitedJob->handle();
    $limitedTasks = Task::where('batch_no', $limitedGroup['batch_no'])->order('combo_index')->select();
    check(count($limitedTasks) === 2, 'Worker did not skip the third combination');
    check(MaterialUsage::summary(3, 8, [21])[21] === ['count' => 0, 'limit' => 2],
        'Creating tasks must not record a use');
    check(MaterialUsage::summary(3, 9, [21]) === [], 'Usage leaked across accounts');
    Billing::fail($limitedTasks[0], ['status' => Task::STATUS_FAILED]);
    Tasks::retry(Task::findOrFail($limitedTasks[0]['id']));
    check(MaterialUsage::summary(3, 8, [21])[21]['count'] === 0, 'Retry must not record a use');
    SmartEditUsage::recordSuccess($limitedTasks[1]);
    SmartEditUsage::recordSuccess($limitedTasks[1]);
    check(MaterialUsage::summary(3, 8, [21])[21]['count'] === 1, 'Repeated success must count only once');
    Tasks::cancel(3, 8, $limitedTasks[0]['id']);
    check(MaterialUsage::summary(3, 8, [21])[21]['count'] === 1, 'Cancellation must not change usage');
    $lastOutput = Tasks::generate(3, 8, ['clips' => [$clips[0], $clips[0]]]);
    SmartEditUsage::recordSuccess(Task::findOrFail($lastOutput['id']));
    check(MaterialUsage::summary(3, 8, [21])[21] === ['count' => 2, 'limit' => 2],
        'A file repeated in the same output must count once');
    $blocked = false;
    try {
        Tasks::generate(3, 8, ['clips' => $clips]);
    } catch (RuntimeException $e) {
        $blocked = str_contains($e->getMessage(), '使用次数上限');
    }
    check($blocked, 'A single task exceeded the shared quota');

    echo "PASS success-only material quotas and stable references\n";

    // 本机复刻按原账单和任务流程提交，只省去 MNS 投递。请求重放不能重复提交 IMS。
    Db::name('user')->where('id', 8)->update(['user_money' => 100]);
    $ref = 'viral-remix:merge:12345678-1234-4321-8123-123456789abc';
    $merge = ['videos' => [$one, $two], 'reference_id' => $ref, 'aspect_ratio' => '16:9'];
    $queued = count(LightMqService::$messages);
    $submitted = count(ImsClient::$submissions);
    $normal = editController($app, 'POST', $merge)->submit()->getData()['data'];
    $queued++;
    check($normal['status'] === Task::STATUS_SUBMITTING && count(LightMqService::$messages) === $queued,
        'Remix must use the queue by default');
    Tasks::cancel(3, 8, $normal['id']);
    balance(100);
    Config::set(['remix_inline' => true], 'mns');
    $merge['reference_id'] = substr($ref, 0, -1) . 'd';
    $local = editController($app, 'POST', $merge)->submit()->getData()['data'];
    $again = editController($app, 'POST', $merge)->submit()->getData()['data'];
    check($local['status'] === Task::STATUS_PROCESSING && $local['id'] === $again['id']
        && count(ImsClient::$submissions) === $submitted + 1 && count(LightMqService::$messages) === $queued,
        'A local merge must submit once without MNS');
    $track = ImsClient::$submissions[$submitted]['VideoTracks'][0]['VideoTrackClips'];
    check(array_column($track, 'MediaURL') === [$one, $two] && !array_column($track, 'Effects'),
        'A merge must preserve the selected clips without adding subtitles');
    Task::where('id', $local['id'])->update(['next_poll_time' => 0]);
    $done = editController($app, 'GET', ['id' => $local['id']])->status()->getData()['data'];
    check($done['status'] === Task::STATUS_SUCCESS && $done['video_url'] !== '', 'Local merge could not be read');
    balance(91);
    ImsClient::$failSubmit = true;
    $merge['reference_id'] = substr($ref, 0, -1) . 'e';
    $failed = editController($app, 'POST', $merge)->submit()->getData()['data'];
    check($failed['status'] === Task::STATUS_FAILED && count(LightMqService::$messages) === $queued
        && count(ImsClient::$submissions) === $submitted + 2, 'A local submission failure must not enqueue retries');
    balance(91);
    ImsClient::$failSubmit = false;
    $caption = editController($app, 'POST', [
        'videos' => [$one], 'subtitle_mode' => 'AI_ASR', 'reference_id' => 'viral-remix:result:merge-' . $local['id'],
    ])->submit()->getData()['data'];
    check($caption['status'] === Task::STATUS_PROCESSING && count(LightMqService::$messages) === $queued,
        'An explicit local result subtitle request should also work without MNS');
    $other = editController($app, 'POST', ['videos' => [$one, $two], 'reference_id' => 'canvas:123'])->submit()->getData()['data'];
    check($other['status'] === Task::STATUS_SUBMITTING && count(LightMqService::$messages) === $queued + 1,
        'Local remix configuration must not affect other edits');
    echo "PASS local remix submission, replay, polling, refunds, optional result captions and queue isolation\n";
}
