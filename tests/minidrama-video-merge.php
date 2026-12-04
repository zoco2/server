<?php

declare(strict_types=1);

namespace app\common\service {
    final class ConfigService
    {
        public static int $points = 7;

        public static function getPlatform(string $type, string $name, mixed $default): array
        {
            return $type === 'business_price' ? ['smart_edit_points' => self::$points] : [
                'access_key' => 'test', 'secret_key' => 'test', 'region' => 'cn-test', 'bucket' => 'clips',
                'domain' => 'https://oss.test', 'private_access' => true,
            ];
        }
    }
}

namespace app\common\service\point {
    final class PointService
    {
        public static array $reserved = [];
        public static array $settled = [];

        public static function reserveBusinessAmountsInCurrentTransaction(...$arguments): void
        {
            self::$reserved[] = $arguments;
        }

        public static function settleReservedBusinessAmountsInCurrentTransaction(...$arguments): void
        {
            self::$settled[] = $arguments;
        }
    }
}

namespace app\common\service\mq {
    final class LightMqService
    {
        public static array $queue = [];

        public function dispatchJob(string $queueName, object $job, int $delay): void
        {
            self::$queue[] = $job->getPayload();
        }
    }
}

namespace OSS {
    final class OssClient
    {
        public const OSS_HTTP_GET = 'GET';
        public const OSS_CONTENT_TYPE = 'Content-Type';
        public static array $uploads = [];

        public function setConnectTimeout(int $seconds): void {}
        public function setTimeout(int $seconds): void {}

        public function doesObjectExist(string $bucket, string $key): bool
        {
            return isset(self::$uploads[$key]);
        }

        public function uploadFile(string $bucket, string $key, string $filename, array $options): void
        {
            self::$uploads[$key] = file_get_contents($filename);
        }

        public function signUrl(string $bucket, string $key, int $timeout, string $method): string
        {
            return 'https://oss.test/' . $key . '?signed';
        }
    }
}

namespace WpOrg\Requests {
    final class Requests
    {
        public static array $downloads = [];

        public static function get(string $url, array $headers, array $options): Response
        {
            self::$downloads[] = $url;
            file_put_contents($options['filename'], basename(dirname($url)));
            $response = new Response();
            $response->status_code = 200;
            $response->headers = new Response\Headers();
            $response->headers['Content-Type'] = 'video/mp4';
            return $response;
        }
    }
}

namespace app\common\service\smart_edit {
    final class ImsClient
    {
        public static array $submissions = [];
        public static string $status = 'success';

        public function submit(array $timeline, string $output, int $width, int $height): string
        {
            self::$submissions[] = [$timeline, $output, $width, $height];
            return 'ims-test';
        }

        public function getJob(string $id): array
        {
            return ['status' => self::$status, 'duration' => 8.0, 'code' => '', 'message' => ''];
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\job\SmartEditSubmitJob;
    use app\common\model\smart_edit\SmartEditTask;
    use app\common\service\ConfigService;
    use app\common\service\minidrama\MiniDramaVideoMerge;
    use app\common\service\mq\LightMqService;
    use app\common\service\point\PointService;
    use app\common\service\smart_edit\ImsClient;
    use app\common\service\smart_edit\SmartEditBillingService;
    use app\common\service\smart_edit\SmartEditModelHubClips;
    use app\common\service\smart_edit\SmartEditService;
    use OSS\OssClient;
    use think\facade\Config;
    use think\facade\Db;
    use think\facade\Env;
    use think\Model;
    use WpOrg\Requests\Requests;

    $tree = dirname(__DIR__);
    $vendor = $argv[1] ?? $tree . '/vendor';
    $loader = require $vendor . '/autoload.php';
    $loader->setPsr4('app\\', [$tree . '/app', dirname($vendor) . '/app']);
    require $vendor . '/topthink/framework/src/helper.php';
    $app = new \think\App($tree);
    Config::set(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
    ]]], 'database');
    Config::set(['default' => 'file', 'channels' => ['file' => ['type' => 'File'], 'mns' => ['type' => 'File']]], 'log');
    Config::set(['default' => 'file', 'stores' => ['file' => ['type' => 'File']]], 'cache');
    Env::set(['model_hub' => ['base_url' => 'https://hub.test', 'api_key' => 'fixture']]);
    Model::setDb($app->make('db'));
    $request = new \app\Request();
    $request->tenantId = 1;
    $request->userId = 1;
    $request->source = AdminTerminalEnum::USER;
    $app->instance('request', $request);

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function rejects(callable $action): void
    {
        try {
            $action();
        } catch (\InvalidArgumentException) {
            return;
        }
        throw new \RuntimeException('Expected the request to be rejected');
    }

    function drainQueue(): void
    {
        for ($attempt = 0; $attempt < 10 && LightMqService::$queue !== []; $attempt++) {
            SmartEditSubmitJob::fromPayload(array_shift(LightMqService::$queue))->handle();
        }
        check(LightMqService::$queue === [], 'Smart Edit queue drained');
    }

    Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
    Db::execute("INSERT INTO la_tenant VALUES (1, 'fixture', 0, NULL), (2, 'other', 0, NULL)");
    Db::execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT,
        form_schema_json TEXT, form_values_json TEXT, delete_time INTEGER, update_time INTEGER)');
    Db::execute("INSERT INTO la_minidrama_project VALUES (10, 1, 1, '故事', NULL, '{\"role_ids\":[5]}', NULL, 123)");
    Db::execute('CREATE TABLE la_minidrama_shot (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, project_id INTEGER, sort_no INTEGER,
        selected_video_asset_id INTEGER, delete_time INTEGER)');
    Db::execute('INSERT INTO la_minidrama_shot VALUES (21, 1, 1, 10, 20, 41, NULL), (22, 1, 1, 10, 10, NULL, NULL), (23, 1, 1, 10, 0, NULL, 1)');
    Db::execute('CREATE TABLE la_minidrama_job (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, project_id INTEGER, shot_id INTEGER,
        action TEXT, model_hub_call_id INTEGER, size TEXT, status TEXT, input_json TEXT)');
    Db::execute('CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, capability TEXT, status TEXT, result TEXT)');
    Db::execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, target_kind TEXT, media_kind TEXT,
        output_no INTEGER, target_id INTEGER, job_id INTEGER, gateway_resource_id TEXT, delete_time INTEGER)');
    Db::execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, cid INTEGER, type INTEGER,
        name TEXT, uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, source INTEGER, source_id INTEGER, create_time INTEGER, delete_time INTEGER)');
    Db::execute("CREATE TABLE la_smart_edit_task (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, task_no TEXT, edit_type TEXT, title TEXT,
        batch_no TEXT, combo_index INTEGER, params_json TEXT, timeline_json TEXT, provider TEXT, region TEXT, provider_job_id TEXT,
        output_target TEXT, output_uri TEXT, cover_uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, input_duration REAL,
        duration REAL DEFAULT 0, status TEXT, user_charge_points REAL DEFAULT 0, error_code TEXT DEFAULT '', error_message TEXT DEFAULT '',
        poll_attempts INTEGER DEFAULT 0, next_poll_time INTEGER DEFAULT 0, create_time INTEGER, update_time INTEGER, finish_time INTEGER, delete_time INTEGER)");
    Db::execute('CREATE TABLE la_smart_edit_task_item (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, task_id INTEGER, item_type TEXT,
        sort INTEGER, source_uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, in_sec REAL, out_sec REAL, duration REAL, raw_meta TEXT,
        create_time INTEGER, update_time INTEGER)');

    function seed(int $job, int $shot, string $status, string $billing, string $size, ?string $videoId = null): void
    {
        Db::name('minidrama_job')->insert(['id' => $job, 'tenant_id' => 1, 'user_id' => 1, 'project_id' => 10, 'shot_id' => $shot,
            'action' => 'shot_video', 'model_hub_call_id' => $job, 'size' => $size, 'status' => $status]);
        Db::name('model_hub_call')->insert(['id' => $job, 'tenant_id' => 1, 'user_id' => 1, 'capability' => 'video',
            'status' => $billing, 'result' => '{"minidrama_shot_video":true}']);
        if ($videoId !== null) {
            Db::name('minidrama_asset')->insert(['id' => $job, 'tenant_id' => 1, 'user_id' => 1, 'target_kind' => 'shot',
                'media_kind' => 'video', 'output_no' => 1, 'target_id' => $shot, 'job_id' => $job, 'gateway_resource_id' => $videoId]);
        }
    }

    seed(41, 21, 'completed', 'settled', '1920x1080', 'vid_previous');
    seed(42, 22, 'completed', 'settled', '1080x1920', 'vid_first');
    seed(43, 21, 'in_progress', 'running', '1920x1080');
    $pending = MiniDramaVideoMerge::status(1, 10);
    check(!$pending['ready'] && $pending['completed_shots'] === 1 && $pending['pending_shots'] === 1, 'Latest take blocks an older selected video');
    rejects(fn() => MiniDramaVideoMerge::status(2, 10));
    $request->tenantId = 2;
    rejects(fn() => MiniDramaVideoMerge::status(1, 10));
    $request->tenantId = 1;
    seed(44, 21, 'completed', 'settled', '1920x1080', 'vid_second');
    $ready = MiniDramaVideoMerge::status(1, 10);
    check($ready['ready'] && $ready['total_shots'] === 2 && $ready['reserved_points'] === 7 && $ready['job'] === null, 'Ordered current shots are ready');
    check(Db::name('smart_edit_task')->count() === 0 && LightMqService::$queue === [] && PointService::$reserved === [], 'GET does not start assembly');
    ConfigService::$points = 8;
    rejects(fn() => MiniDramaVideoMerge::submit(1, 10, $ready['revision']));
    ConfigService::$points = 7;
    Db::name('minidrama_shot')->where('id', 21)->update(['sort_no' => 5]);
    rejects(fn() => MiniDramaVideoMerge::submit(1, 10, $ready['revision']));
    Db::name('minidrama_shot')->where('id', 21)->update(['sort_no' => 20]);
    $result = MiniDramaVideoMerge::submit(1, 10, $ready['revision']);
    $id = $result['job']['id'];
    check($result['job']['status'] === 'queued' && Requests::$downloads === [], 'POST queues preparation without downloading in the request');
    check(MiniDramaVideoMerge::submit(1, 10, $ready['revision'])['job']['id'] === $id && count(PointService::$reserved) === 1, 'Repeated POST uses the same reservation');
    $project = Db::name('minidrama_project')->where('id', 10)->find();
    check((int)$project['update_time'] === 123 && json_decode($project['form_values_json'], true)['role_ids'] === [5], 'Assembly preserves editor revision and existing metadata');

    // Remove the initial queue message and recover the durable task when the next poll is due.
    LightMqService::$queue = [];
    Db::name('smart_edit_task')->where('id', $id)->update(['next_poll_time' => 1]);
    SmartEditService::recoverClipSubmission(SmartEditTask::find($id));
    check(count(LightMqService::$queue) === 1, 'Expired preparation is queued again');
    $duplicate = LightMqService::$queue[0];
    LightMqService::$queue[] = $duplicate;
    SmartEditSubmitJob::fromPayload(array_shift(LightMqService::$queue))->handle();
    SmartEditBillingService::failSubmission(1, [$id], 0, ['status' => SmartEditTask::STATUS_FAILED], 0);
    check(SmartEditTask::find($id)['status'] === SmartEditTask::STATUS_SUBMITTING && PointService::$settled === [],
        'An expired message cannot fail an assembly whose clip cursor has advanced');
    drainQueue();
    $clips = ImsClient::$submissions[0][0]['VideoTracks'][0]['VideoTrackClips'];
    check(count(ImsClient::$submissions) === 1 && array_column($clips, 'MediaURL') === [
        'https://oss.test/' . SmartEditModelHubClips::objectKey(1, 1, 'vid_first') . '?signed',
        'https://oss.test/' . SmartEditModelHubClips::objectKey(1, 1, 'vid_second') . '?signed',
    ], 'One IMS submission in saved shot order with signed media');
    check(array_values(OssClient::$uploads) === ['vid_first', 'vid_second'] && ImsClient::$submissions[0][2] === 1080
        && ImsClient::$submissions[0][3] === 1920, 'Ordered gateway clips and first-shot format');
    Db::name('smart_edit_task')->where('id', $id)->update(['next_poll_time' => 1]);
    $completed = MiniDramaVideoMerge::status(1, 10);
    check($completed['job']['status'] === 'completed' && str_ends_with($completed['job']['video_url'], '.mp4?signed')
        && PointService::$settled[0][5] === 7, 'Playable private output and Smart Edit settlement');
    check(MiniDramaVideoMerge::submit(1, 10, $ready['revision'])['job']['id'] === $id && count(PointService::$reserved) === 1, 'Same already merged footage is reused');

    seed(45, 21, 'completed', 'settled', '1920x1080', 'vid_replacement');
    $fresh = MiniDramaVideoMerge::status(1, 10);
    check($fresh['job'] === null && $fresh['revision'] !== $ready['revision'], 'New finished shot invalidates the previous output');
    $nextId = MiniDramaVideoMerge::submit(1, 10, $fresh['revision'])['job']['id'];
    drainQueue();
    ImsClient::$status = 'failed';
    Db::name('smart_edit_task')->where('id', $nextId)->update(['next_poll_time' => 1]);
    $failed = MiniDramaVideoMerge::status(1, 10);
    check($failed['job']['status'] === 'failed' && PointService::$settled[1][5] === 0, 'IMS failure refunds the reservation');
    check(MiniDramaVideoMerge::submit(1, 10, $failed['revision'])['job']['id'] !== $nextId, 'First click after live failure can retry');

    for ($shot = 46; $shot < 65; $shot++) {
        Db::name('minidrama_shot')->insert(['id' => $shot, 'tenant_id' => 1, 'user_id' => 1, 'project_id' => 10, 'sort_no' => $shot]);
        seed($shot, $shot, 'completed', 'settled', '1920x1080', "vid_$shot");
    }
    $tooMany = MiniDramaVideoMerge::status(1, 10);
    check(!$tooMany['ready'] && $tooMany['completed_shots'] === 21 && str_contains($tooMany['blocked_reason'], '20'),
        'All current shots are counted without record pagination and the Smart Edit clip limit is enforced');

    foreach (['regular-one.mp4', 'regular-two.mp4'] as $uri) {
        Db::name('tenant_file')->insert(['tenant_id' => 1, 'source_id' => 1, 'type' => 20, 'uri' => $uri]);
    }
    drainQueue();
    $reads = Requests::$downloads;
    SmartEditService::generate(1, 1, [
        'clips' => [['uri' => 'regular-one.mp4'], ['uri' => 'regular-two.mp4']], 'edit_type' => 'merge',
    ]);
    drainQueue();
    $regularClips = end(ImsClient::$submissions)[0]['VideoTracks'][0]['VideoTrackClips'];
    check(Requests::$downloads === $reads && array_column($regularClips, 'MediaURL') === [
        'https://oss.test/regular-one.mp4?signed', 'https://oss.test/regular-two.mp4?signed',
    ], 'Ordinary Smart Edit still uses its own material library');

    echo "MiniDrama video merge integration passed\n";
}
