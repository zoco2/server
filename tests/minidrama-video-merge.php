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
        public static int $failedSends = 0;
        public static bool $timeout = false;

        public function dispatchJob(string $queueName, object $job, int $delay): void
        {
            if (self::$timeout) {
                self::$failedSends++;
                throw new \RuntimeException('发送消息失败: cURL error 28: Operation timed out https://mns.invalid/?signature=private');
            }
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
        public static array $storageRequests = [];
        public static string $denyKey = '';

        public function __construct(
            string $accessKey, string $secretKey, private string $endpoint, private bool $isCName = false
        ) {}

        public function setConnectTimeout(int $seconds): void {}
        public function setTimeout(int $seconds): void {}

        public function doesObjectExist(string $bucket, string $key): bool
        {
            self::$storageRequests[] = ['HEAD', $this->endpoint, $this->isCName, $bucket];
            if ($key === self::$denyKey) {
                throw new \OSS\Core\OssException([
                    'status' => '403', 'request-id' => 'OSS-HEAD-576',
                    'code' => '', 'message' => '', 'body' => 'https://private.invalid/?signature=secret',
                ]);
            }
            return isset(self::$uploads[$key]);
        }

        public function uploadFile(string $bucket, string $key, string $filename, array $options): void
        {
            $this->putObject($bucket, $key, file_get_contents($filename), $options);
        }

        public function putObject(string $bucket, string $key, string $content, array $options): void
        {
            self::$storageRequests[] = ['PUT', $this->endpoint, $this->isCName, $bucket];
            self::$uploads[$key] = $content;
        }

        public function signUrl(string $bucket, string $key, int $timeout, string $method): string
        {
            $domain = $this->isCName ? $this->endpoint : 'https://' . $bucket . '.' . parse_url($this->endpoint, PHP_URL_HOST);
            return $domain . '/' . $key . '?signed';
        }
    }
}

namespace WpOrg\Requests {
    final class Requests
    {
        public static array $downloads = [];
        public static array $lookups = [];
        public static array $archives = [];
        public static array $textRequests = [];
        public static array $textEdits = [];
        public static ?string $textReply = null;
        public static array $toolArguments = [];
        public static string $textFinishReason = 'stop';
        public static array $textUsage = ['prompt_tokens' => 900, 'completion_tokens' => 100, 'total_tokens' => 1000];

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

        public static function post(string $url, array $headers, string $payload, array $options): Response
        {
            $request = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            if (str_ends_with($url, '/videos/playback-urls')) {
                self::$lookups[] = $request['video_ids'];
                $reply = array_shift(self::$archives);
                if ($reply instanceof \Throwable) {
                    throw $reply;
                }
                $response = new Response();
                $response->status_code = $reply === null ? 404 : 200;
                $response->body = json_encode(['items' => $reply], JSON_THROW_ON_ERROR);
                return $response;
            }
            self::$textRequests[] = $request;
            $response = new Response();
            $response->status_code = 200;
            $response->headers = new Response\Headers();
            $response->headers['X-Model-Hub-Usage-Source'] = 'upstream';
            $edits = array_map(static fn(array $edit): array => [
                'line' => $edit[0], 'before' => $edit[1], 'after' => $edit[2],
            ] + (isset($edit[3]) ? ['occurrence' => $edit[3]] : []), self::$textEdits);
            $arguments = self::$toolArguments !== [] ? array_shift(self::$toolArguments)
                : (self::$textReply ?? json_encode(['edits' => $edits], JSON_THROW_ON_ERROR));
            $response->body = json_encode([
                'choices' => [['finish_reason' => self::$textFinishReason, 'message' => [
                    'content' => null,
                    'tool_calls' => [['type' => 'function', 'function' => [
                        'name' => 'submit_product_rewrite', 'arguments' => $arguments,
                    ]]],
                ] + (($request['enable_thinking'] ?? false) ? ['reasoning_content' => '模型思考占位文本'] : [])]],
                'usage' => self::$textUsage,
            ], JSON_THROW_ON_ERROR);
            return $response;
        }
    }
}

namespace app\common\service\smart_edit {
    final class ImsApiException extends \Exception
    {
        public int $httpStatus = 429;
        public string $errorCode = 'Throttled';
        public array $response = [];
    }

    final class ImsClient
    {
        public static array $submissions = [];
        public static ?\Throwable $reject = null;
        public static string $status = 'success';

        public function submit(array $timeline, string $output, int $width, int $height): string
        {
            self::$submissions[] = [$timeline, $output, $width, $height];
            if (self::$reject !== null) {
                $error = self::$reject;
                self::$reject = null;
                throw $error;
            }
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
    use app\common\service\minidrama\MiniDramaProductRewrite;
    use app\common\service\minidrama\MiniDramaScriptGeneration;
    use app\common\service\minidrama\MiniDramaScripts;
    use app\common\service\minidrama\MiniDramaShots;
    use app\common\service\minidrama\MiniDramaTemplateMaterials;
    use app\common\service\minidrama\MiniDramaTemplates;
    use app\common\service\minidrama\MiniDramaVideoMerge;
    use app\common\service\mq\LightMqService;
    use app\common\service\point\PointService;
    use app\common\service\smart_edit\ImsClient;
    use app\common\service\smart_edit\SmartEditBillingService;
    use app\common\service\smart_edit\SmartEditImsConfigService;
    use app\common\service\smart_edit\SmartEditModelHubClips;
    use app\common\service\smart_edit\SmartEditService;
    use app\common\service\smart_edit\VideoEditService;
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
        form_schema_json TEXT, form_values_json TEXT, delete_time INTEGER, update_time INTEGER, script_text TEXT,
        template_id INTEGER, create_time INTEGER)');
    Db::execute("INSERT INTO la_minidrama_project (id,tenant_id,user_id,name,form_values_json,update_time,script_text)
        VALUES (10, 1, 1, '故事', '{\"role_ids\":[5]}', 123, '故事正文')");
    Db::execute('CREATE TABLE la_minidrama_shot (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, project_id INTEGER, sort_no INTEGER,
        selected_video_asset_id INTEGER, delete_time INTEGER, name TEXT, prompt_template TEXT, dialogue TEXT, duration_ms INTEGER,
        model TEXT, provider TEXT, model_options_json TEXT, bindings_json TEXT, create_time INTEGER, update_time INTEGER)');
    Db::execute('INSERT INTO la_minidrama_shot (id,tenant_id,user_id,project_id,sort_no,selected_video_asset_id,delete_time)
        VALUES (21, 1, 1, 10, 20, 41, NULL), (22, 1, 1, 10, 10, NULL, NULL), (23, 1, 1, 10, 0, NULL, 1)');
    Db::execute('CREATE TABLE la_minidrama_job (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, project_id INTEGER, shot_id INTEGER,
        action TEXT, model_hub_call_id INTEGER, size TEXT, status TEXT, input_json TEXT)');
    Db::execute('CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, capability TEXT,
        status TEXT, result TEXT, call_key TEXT UNIQUE, request_hash TEXT, model TEXT, unit_price REAL, estimated_units INTEGER,
        reserved_points REAL, charged_points REAL, actual_units INTEGER, reason TEXT, create_time INTEGER, update_time INTEGER)');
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
    Db::execute('CREATE TABLE la_minidrama_template (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, category_id INTEGER,
        name TEXT, description TEXT, script_template TEXT, form_schema_json TEXT, shots_json TEXT, enabled INTEGER DEFAULT 1,
        delete_time INTEGER, create_time INTEGER, update_time INTEGER)');
    Db::execute('CREATE TABLE la_minidrama_template_category (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT,
        delete_time INTEGER, create_time INTEGER, update_time INTEGER)');
    Db::execute('CREATE TABLE la_minidrama_role (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, delete_time INTEGER,
        cover_asset_id INTEGER, name TEXT, description TEXT)');
    Db::execute('CREATE TABLE la_minidrama_product (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, delete_time INTEGER,
        cover_asset_id INTEGER, name TEXT, description TEXT, brand TEXT, specification TEXT, selling_points TEXT, demo_action TEXT)');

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
    foreach ([41 => '台词：这句已裁去。', 42 => '台词：订了顿狠的！', 44 => '小林：“二十九块九？”'] as $job => $line) {
        Db::name('minidrama_job')->where('id', $job)->update(['input_json' => json_encode(['prompt' => $line])]);
    }
    $manual = static fn($ids, $clips, $tenant = 1, $user = 1, $ref = 'minidrama:10') => VideoEditService::submit(
        $tenant, $user, [
            'videos' => $clips, 'reference_id' => $ref, 'subtitle_mode' => 'AI_ASR',
            'subtitle_job_ids' => $ids, 'subtitle_font' => 'library:douyin-meihao',
            'subtitle_options' => ['align_dialogue' => true, 'highlight' => true, 'bold' => true],
        ]
    );
    $full = 'https://1.1.1.1/clip.mp4';
    rejects(fn() => $manual([42], [$full, $full]));
    rejects(fn() => $manual([42], [$full], 2));
    rejects(fn() => $manual([42], [$full], 1, 2));
    rejects(fn() => $manual([42], [$full], 1, 1, 'minidrama:22'));
    rejects(fn() => $manual([43], [$full]));
    rejects(fn() => $manual([99], [$full]));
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
    $stale = SmartEditTask::find($id);
    SmartEditService::recoverDueClips();
    SmartEditService::recoverDueClips();
    SmartEditService::recoverClipSubmission($stale);
    check(count(LightMqService::$queue) === 1, 'Expired preparation is queued again');
    $duplicate = LightMqService::$queue[0];
    LightMqService::$queue[] = $duplicate;
    SmartEditSubmitJob::fromPayload(array_shift(LightMqService::$queue))->handle();
    SmartEditBillingService::failSubmission(1, [$id], 0, ['status' => SmartEditTask::STATUS_FAILED], 0);
    check(SmartEditTask::find($id)['status'] === SmartEditTask::STATUS_SUBMITTING && PointService::$settled === [],
        'An expired message cannot fail an assembly whose clip cursor has advanced');
    drainQueue();
    $clips = ImsClient::$submissions[0][0]['VideoTracks'][0]['VideoTrackClips'];
    $head = ['HEAD', 'https://oss-cn-test.aliyuncs.com', false, 'clips'];
    $put = ['PUT', 'https://oss-cn-test.aliyuncs.com', false, 'clips'];
    check(OssClient::$storageRequests === [$head, $put, $head, $put],
        'Clip existence checks and uploads must bypass the playback CDN and use the configured OSS region');
    check(count(ImsClient::$submissions) === 1 && array_column($clips, 'MediaURL') === [
        'https://clips.oss-cn-test.aliyuncs.com/' . SmartEditModelHubClips::objectKey(1, 1, 'vid_first') . '?signed',
        'https://clips.oss-cn-test.aliyuncs.com/' . SmartEditModelHubClips::objectKey(1, 1, 'vid_second') . '?signed',
    ], 'One IMS submission in saved shot order with signed media');
    check(array_values(OssClient::$uploads) === ['vid_first', 'vid_second'] && ImsClient::$submissions[0][2] === 1080
        && ImsClient::$submissions[0][3] === 1920, 'Ordered gateway clips and first-shot format');
    Db::name('smart_edit_task')->where('id', $id)->update(['next_poll_time' => 1]);
    $completed = MiniDramaVideoMerge::status(1, 10);
    check($completed['job']['status'] === 'completed' && str_starts_with($completed['job']['video_url'], 'https://oss.test/')
        && str_ends_with($completed['job']['video_url'], '.mp4?signed')
        && PointService::$settled[0][5] === 7, 'Playable private output and Smart Edit settlement');
    check(MiniDramaVideoMerge::submit(1, 10, $ready['revision'])['job']['id'] === $id && count(PointService::$reserved) === 1, 'Same already merged footage is reused');

    Db::name('minidrama_role')->insert(['id' => 5, 'tenant_id' => 1, 'user_id' => 0, 'name' => '主角', 'description' => '穿灰衣']);
    Db::name('minidrama_product')->insert(['id' => 6, 'tenant_id' => 1, 'user_id' => 1]);
    Db::name('tenant_file')->insert(['id' => 20, 'tenant_id' => 1, 'source' => 1, 'source_id' => 1, 'type' => 10,
        'uri' => 'reference.png', 'name' => '参考图', 'storage_engine' => 'local']);
    $project = Db::name('minidrama_project')->where('id', 10)->find();
    $values = json_decode($project['form_values_json'], true) + ['product_id' => 6, 'reference_file_ids' => [20]];
    Db::name('minidrama_project')->where('id', 10)->update(['form_values_json' => json_encode($values)]);
    Db::name('minidrama_shot')->whereIn('id', [21, 22])->update(['name' => '分镜', 'duration_ms' => 4000]);
    Db::name('minidrama_shot')->where('id', 22)->update(['model' => 'video-test', 'provider' => 'test',
        'model_options_json' => '{"size":"1080x1920"}', 'bindings_json' => '{"role_ids":[5],"use_product":true,"reference_file_ids":[20]}']);
    $templateInput = [
        'name' => '可复用故事', 'source_project_id' => 10, 'source_revision' => MiniDramaShots::list(1, 10)['revision'],
        'cover_file_id' => 20, 'example_video_merge_id' => $id,
    ];
    rejects(fn() => MiniDramaTemplates::save(1, array_replace($templateInput, ['example_video_merge_id' => $id + 1])));
    rejects(fn() => MiniDramaTemplates::save(1, $templateInput + ['example_video_job_id' => 42]));
    $template = MiniDramaTemplates::save(1, $templateInput);
    check($template['example_video_url'] === $completed['job']['video_url'] && $template['ratio'] === '9:16'
        && $template['cover_file_id'] === 20, 'Template resolves the owned completed merge with a Smart Edit signature');
    $prepared = MiniDramaTemplateMaterials::prepare(1, $template['id']);
    check($prepared['role_ids'] === [5] && $prepared['product_id'] === 6 && array_column($prepared['reference_materials'], 'id') === [20],
        'Preparing a native template preserves project assets');
    $restored = MiniDramaScripts::save(1, ['name' => '套用后的项目', 'template_id' => $template['id']]);
    $shot = MiniDramaShots::list(1, $restored['id'])['items'][0];
    check($restored['script_text'] === '故事正文' && $shot['role_ids'] === [5] && $shot['use_product']
        && $shot['reference_file_ids'] === [20] && $shot['model_options']['size'] === '1080x1920',
        'Directly applying the template inherits content, shot settings and bindings');

    seed(45, 21, 'completed', 'settled', '1920x1080', 'vid_replacement');
    $fresh = MiniDramaVideoMerge::status(1, 10);
    check($fresh['job'] === null && $fresh['revision'] !== $ready['revision'], 'New finished shot invalidates the previous output');
    $editedTemplate = MiniDramaTemplates::save(1, ['id' => $template['id'], 'name' => '更新模板']);
    check($editedTemplate['script_template'] === '故事正文' && $editedTemplate['cover_file_id'] === 20
        && $editedTemplate['example_video_file_id'] === $template['example_video_file_id']
        && $editedTemplate['example_video_url'] === $template['example_video_url'],
        'Template media and script survive metadata edits and later changes to the source clips');
    $nextId = MiniDramaVideoMerge::submit(1, 10, $fresh['revision'])['job']['id'];
    drainQueue();
    check(array_slice(OssClient::$storageRequests, 4) === [$head, $head, $put] && count(Requests::$downloads) === 3,
        'Reusing a staged clip only checks OSS and does not repeat the download or upload');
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

    $edit = $manual([44, 41, 42], [$full, ['url' => $full, 'in' => 1, 'out' => 5], $full]);
    drainQueue();
    $asrClips = end(ImsClient::$submissions)[0]['VideoTracks'][0]['VideoTrackClips'];
    check(array_map(static fn($clip) => $clip['Effects'][0]['AlignmentText'] ?? '', $asrClips)
        === ['二十九块九？', '', '订了顿狠的！'], 'Align selected takes in order and skip the cut clip');
    $fx = $asrClips[0]['Effects'][0];
    check($fx['NeedHighlighting'] && $fx['FontFace']['Bold'] && str_ends_with($fx['FontUrl'], '.otf'),
        'The edit worker forwards the custom font and highlighting');
    $savedStyle = SmartEditTask::find($edit['id'])['params_json']['auto_subtitle_style'];
    check($savedStyle['options']['align_dialogue'] && !isset($savedStyle['alignment_texts']),
        'Raw dialogue stays out of the reusable style');

    $public = array_replace(SmartEditImsConfigService::requirePlatform(), [
        'private_access' => false, 'domain' => 'https://cdn.test', 'region' => 'cn-beijing',
    ]);
    SmartEditImsConfigService::putObject($public, 'generated.txt', 'test');
    check(end(OssClient::$storageRequests) === ['PUT', 'https://oss-cn-beijing.aliyuncs.com', false, 'clips']
        && SmartEditImsConfigService::signedOriginUrl($public, 'clip.mp4') === 'https://clips.oss-cn-beijing.aliyuncs.com/clip.mp4?signed'
        && SmartEditImsConfigService::objectUrl($public, 'result.mp4') === 'https://cdn.test/result.mp4',
        'Server writes and staged IMS inputs use OSS even when playback uses a public CDN');

    check($restored['source_template_id'] === $template['id'] && MiniDramaScriptGeneration::options()['supports_template_product_rewrite'],
        'Existing projects can recognize the source template and rewrite capability');
    Db::name('minidrama_product')->where('id', 6)->update(['name' => '茶壶', 'description' => '陶瓷']);
    Db::name('minidrama_product')->insertAll([
        ['id' => 7, 'tenant_id' => 0, 'user_id' => 0, 'name' => '玻璃水杯', 'description' => '可观察水位'],
        ['id' => 8, 'tenant_id' => 2, 'user_id' => 0, 'name' => '其他租户商品', 'description' => '不可读'],
    ]);
    $rewriteInput = [
        'request_id' => 'swap-1', 'template_id' => $template['id'], 'project_id' => $restored['id'],
        'old_product_id' => 6, 'new_product_id' => 7, 'script_text' => "她下班回家。\n茶壶放在桌上。",
        'shots' => [['key' => 'a', 'use_product' => true,
            'prompt_template' => '0-4秒【镜头 1】@角色「5·主角」拿起茶壶。@商品「6·茶壶」', 'dialogue' => '白天聊茶壶，晚上用茶壶。'],
            ['key' => 'b', 'use_product' => false, 'prompt_template' => '她推开门。', 'dialogue' => '我回来了。']],
    ];
    $projectBefore = Db::name('minidrama_project')->where('id', $restored['id'])->find();
    $billsBefore = Db::name('model_hub_call')->count();
    $notFound = MiniDramaProductRewrite::run(1, $rewriteInput + ['lookup_only' => true]);
    check($notFound['status'] === 'not_found' && Db::name('model_hub_call')->count() === $billsBefore && Requests::$textRequests === [],
        'A lookup before confirmation creates no bill or model request');
    rejects(fn() => MiniDramaProductRewrite::run(1, array_replace($rewriteInput, ['new_product_id' => 8])));
    rejects(fn() => MiniDramaProductRewrite::run(1, array_replace($rewriteInput, ['project_id' => 10])));
    Requests::$textEdits = [
        [2, '茶壶', '玻璃水杯', 0],
        [3, '茶壶', '玻璃水杯', 0],
        [4, '用茶壶', '用玻璃水杯', 0],
    ];
    $rewritten = MiniDramaProductRewrite::run(1, $rewriteInput);
    check(Requests::$textRequests[0]['tool_choice'] === 'required'
        && Requests::$textRequests[0]['tools'][0]['function']['name'] === 'submit_product_rewrite',
        'A product rewrite requires the structured submission function');
    check($rewritten['status'] === 'settled' && $rewritten['reserved_points'] === '10.00' && $rewritten['charged_points'] === '1.00'
        && $rewritten['changes'] === ['shots' => [['key' => 'a',
            'prompt_template' => '0-4秒【镜头 1】@角色「5·主角」拿起玻璃水杯。@商品「7·玻璃水杯」',
            'dialogue' => '白天聊茶壶，晚上用玻璃水杯。']], 'script_text' => "她下班回家。\n玻璃水杯放在桌上。"],
        'A rewrite previews only exact edits and replaces the old product mention');
    $facts = json_decode(Requests::$textRequests[0]['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
    check($facts['旧商品']['description'] === '陶瓷' && $facts['新品']['name'] === '玻璃水杯'
        && Db::name('minidrama_project')->where('id', $restored['id'])->find() === $projectBefore,
        'The model uses authorized product facts and leaves the project unchanged');
    check(MiniDramaProductRewrite::run(1, $rewriteInput + ['lookup_only' => true]) === $rewritten && count(Requests::$textRequests) === 1,
        'The same request replays the charged preview');
    rejects(fn() => MiniDramaProductRewrite::run(1, array_replace($rewriteInput, ['script_text' => '已有新编辑'])));

    Requests::$textEdits[] = [3, '主角', '另一个人', 0];
    $invalid = MiniDramaProductRewrite::run(1, array_replace($rewriteInput, ['request_id' => 'swap-2']));
    check($invalid['changes'] === null && $invalid['reason'] === 'invalid_rewrite_result',
        'An edit inside a role reference prevents the entire submission from being previewed');
    Requests::$textEdits = [];
    $firstProduct = MiniDramaProductRewrite::run(1, array_replace($rewriteInput, [
        'request_id' => 'swap-3', 'old_product_id' => null, 'project_id' => null, 'shots' => [],
    ]));
    check($firstProduct['changes'] === ['shots' => []], 'A template draft without an old product or shots may preview a new product');

    Db::name('minidrama_role')->insertAll([
        ['id' => 9, 'tenant_id' => 1, 'user_id' => 1, 'name' => '配角'],
        ['id' => 10, 'tenant_id' => 1, 'user_id' => 1, 'name' => '主角'],
        ['id' => 11, 'tenant_id' => 2, 'user_id' => 1, 'name' => '其他租户角色'],
    ]);
    $stale = array_replace($rewriteInput, [
        'request_id' => 'swap-materials', 'role_ids' => [5, 9], 'reference_file_ids' => [20],
        'script_text' => '@角色「99·主角」遇见@角色「9·配角」。',
        'shots' => [['key' => 'a', 'use_product' => true,
            'prompt_template' => '@角色「99·主角」和@角色「9·配角」拿起茶壶。@商品「6·茶壶」',
            'dialogue' => '@图片 「199·参考图」']],
    ]);
    Requests::$textEdits = [[2, '茶壶', '玻璃水杯', 0]];
    $fixed = MiniDramaProductRewrite::run(1, $stale);
    check($fixed['changes'] === [
        'shots' => [['key' => 'a', 'prompt_template' => '@角色「5·主角」和@角色「9·配角」拿起玻璃水杯。@商品「7·玻璃水杯」',
            'dialogue' => '@图片「20·参考图」']],
        'script_text' => '@角色「5·主角」遇见@角色「9·配角」。',
    ], 'Changing a product repairs only uniquely resolvable old role and image references');
    $request = end(Requests::$textRequests)['messages'];
    $facts = json_decode($request[1]['content'], true, flags: JSON_THROW_ON_ERROR);
    check(str_contains($request[0]['content'], '@角色「ID·名称」')
        && array_column($facts['当前素材']['角色'], '引用') === ['@角色「5·主角」', '@角色「9·配角」']
        && array_column($facts['当前素材']['图片'], '引用') === ['@图片「20·参考图」']
        && $facts['新品']['引用'] === '@商品「7·玻璃水杯」'
        && !str_contains($request[1]['content'], '99·主角') && !str_contains($request[1]['content'], 'reference.png'),
        'The model sees canonical draft tokens and only authorized selected material metadata');
    $calls = count(Requests::$textRequests);
    rejects(fn() => MiniDramaProductRewrite::run(1, array_replace($stale, [
        'request_id' => 'swap-ambiguous', 'role_ids' => [5, 9, 10],
    ])));
    rejects(fn() => MiniDramaProductRewrite::run(1, array_replace($stale, [
        'request_id' => 'swap-unauthorized', 'role_ids' => [5, 9, 11],
    ])));
    check(count(Requests::$textRequests) === $calls, 'Ambiguous or unauthorized materials never trigger a paid model call');

    $scenes = ['@商品「6·茶壶」@商品 「茶壶」[@茶壶]@角色「5·主角」拿起茶壶，又放下茶壶。'];
    for ($scene = 2; $scene <= 8; $scene++) {
        $scenes[] = "分镜{$scene} (4.5s)，@角色「5·主角」递出茶壶。";
    }
    $prompt = implode("\r\n\r\n", $scenes);
    $mirroredInput = array_replace($rewriteInput, [
        'request_id' => 'swap-mirrored', 'script_text' => " \r\n" . $prompt . "\n\n",
        'role_ids' => [5], 'reference_file_ids' => [20],
        'shots' => [['key' => 'a', 'use_product' => true, 'prompt_template' => $prompt, 'dialogue' => '']],
    ]);
    Requests::$textEdits = [[1, '茶壶', '玻璃水杯', 1]];
    for ($line = 2; $line <= 8; $line++) {
        Requests::$textEdits[] = [$line, '茶壶', '玻璃水杯', 0];
    }
    $mirrored = MiniDramaProductRewrite::run(1, $mirroredInput);
    $modelRequest = end(Requests::$textRequests);
    $facts = json_decode($modelRequest['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
    $expected = "@商品「7·玻璃水杯」@商品「7·玻璃水杯」@商品「7·玻璃水杯」@角色「5·主角」拿起茶壶，又放下玻璃水杯。\r\n\r\n"
        . str_replace('茶壶', '玻璃水杯', implode("\r\n\r\n", array_slice($scenes, 1)));
    check(array_values($facts['原稿行']) === $scenes && $modelRequest['max_tokens'] === 4096
        && $mirrored['changes'] === ['shots' => [['key' => 'a', 'prompt_template' => $expected]],
            'script_text' => " \r\n" . $expected . "\n\n"],
        'Eight mirrored scenes are sent once, count only editable occurrences, and retain original line endings and bindings');

    $distinctInput = array_replace($mirroredInput, [
        'request_id' => 'swap-distinct', 'script_text' => "旁白单独介绍茶壶。\n" . $prompt,
    ]);
    Requests::$textEdits = [[1, '茶壶', '玻璃水杯', 0]];
    $distinct = MiniDramaProductRewrite::run(1, $distinctInput);
    $modelRequest = end(Requests::$textRequests);
    $facts = json_decode($modelRequest['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
    check(count($facts['原稿行']) === 17 && str_starts_with($distinct['changes']['script_text'], '旁白单独介绍玻璃水杯。')
        && str_contains($distinct['changes']['shots'][0]['prompt_template'], '放下茶壶。'),
        'Independently authored script and shot lines are edited independently');

    Db::name('minidrama_role')->where('id', 9)->update(['name' => '茶壶']);
    Requests::$textEdits = [];
    $ambiguousTag = MiniDramaProductRewrite::run(1, array_replace($mirroredInput, [
        'request_id' => 'swap-ambiguous-legacy', 'role_ids' => [5, 9],
    ]));
    check(str_contains($ambiguousTag['changes']['shots'][0]['prompt_template'], '@商品「7·玻璃水杯」[@茶壶]'),
        'An untyped legacy label shared by a selected role and product still requires its original reference');

    $legacyInput = array_replace($mirroredInput, ['request_id' => 'swap-no-draft-selection']);
    unset($legacyInput['role_ids'], $legacyInput['reference_file_ids']);
    $legacy = MiniDramaProductRewrite::run(1, $legacyInput);
    check(str_contains($legacy['changes']['shots'][0]['prompt_template'], '@商品「7·玻璃水杯」[@茶壶]'),
        'A client without the current selection cannot resolve ambiguous legacy labels');

    $editable = "茶壶\r\n保留的台词\r\n茶壶";
    Requests::$textEdits = [[1, '茶壶', '', 0], [3, '茶壶', '', 0]];
    $trimmed = MiniDramaProductRewrite::run(1, array_replace($mirroredInput, [
        'request_id' => 'swap-mirrored-deletions', 'script_text' => " \r\n" . $editable . "\n\n",
        'shots' => [['key' => 'a', 'use_product' => true, 'prompt_template' => $editable, 'dialogue' => '']],
    ]));
    check($trimmed['changes'] === ['shots' => [['key' => 'a', 'prompt_template' => "\r\n保留的台词\r\n"]],
        'script_text' => " \r\n\r\n保留的台词\r\n\n\n"], 'Deleting edge lines retains the original spacing in both fields');

    Db::name('minidrama_product')->insertAll([
        ['id' => 12, 'tenant_id' => 1, 'user_id' => 1, 'name' => '烧饼'],
        ['id' => 13, 'tenant_id' => 1, 'user_id' => 1, 'name' => '纸巾包装'],
    ]);
    $scriptLines = array_replace(array_fill(1, 13, '保留画面'), [
        1 => '剧本正文',
        2 => '参考 @商品「12·烧饼」 为画面中 @商品「12·烧饼」 烧饼的形象。',
        7 => '主角喊（卖刚出炉的烧饼咯），灰衣男子听到卖烧饼的突然转过身回头，说他是卖烧饼的，快看啊！他是卖烧饼的！',
        8 => '老人说：什么？居然是卖烧饼的！此等人才怎么会在这',
        9 => '皇帝说：真是卖烧饼的！',
        12 => '前皇帝说：送我两麻袋刚出炉的芝麻烧饼啊？',
    ]);
    $shotLines = array_replace($scriptLines, [1 => '分镜画面']);
    Requests::$textEdits = [
        [2, '烧饼', '纸巾包装', 0],
        [7, '卖刚出炉的烧饼咯', '卖刚拆封的纸巾咯', 0],
        [7, '听到卖烧饼的突然转过身回头', '听到卖纸巾的突然转过身回头', 1],
        [7, '他是卖烧饼的，快看啊！他是卖烧饼的！', '他是卖纸巾的，快看啊！他是卖纸巾的！', 2],
        [8, '什么？居然是卖烧饼的！此等人才怎么会在这', '什么？居然是卖纸巾的！此等人才怎么会在这', 3],
        [9, '真是卖烧饼的！', '真是卖纸巾的！', 4],
        [12, '送我两麻袋刚出炉的芝麻烧饼啊？', '送我两箱纸巾啊？', 5],
        [15, '烧饼', '纸巾包装', 6],
        [20, '卖刚出炉的烧饼咯', '卖刚拆封的纸巾咯', 7],
        [20, '听到卖烧饼的突然转过身回头', '听到卖纸巾的突然转过身回头', 8],
        [20, '他是卖烧饼的，快看啊！他是卖烧饼的！', '他是卖纸巾的，快看啊！他是卖纸巾的！', 9],
        [21, '什么？居然是卖烧饼的！此等人才怎么会在这', '什么？居然是卖纸巾的！此等人才怎么会在这', 10],
        [22, '真是卖烧饼的！', '真是卖纸巾的！', 11],
        [25, '送我两麻袋刚出炉的芝麻烧饼啊？', '送我两箱纸巾啊？', 12],
    ];
    Requests::$textUsage = ['prompt_tokens' => 2518, 'completion_tokens' => 408, 'total_tokens' => 2926];
    $globalIndexes = MiniDramaProductRewrite::run(1, array_replace($rewriteInput, [
        'request_id' => 'swap-global-edit-numbers', 'old_product_id' => 12, 'new_product_id' => 13,
        'script_text' => implode("\n", $scriptLines),
        'shots' => [['key' => 'a', 'use_product' => true, 'prompt_template' => implode("\n", $shotLines), 'dialogue' => '']],
    ]));
    $expectedLines = array_replace($scriptLines, [
        2 => '参考 @商品「13·纸巾包装」 为画面中 @商品「13·纸巾包装」 纸巾包装的形象。',
        7 => '主角喊（卖刚拆封的纸巾咯），灰衣男子听到卖纸巾的突然转过身回头，说他是卖纸巾的，快看啊！他是卖纸巾的！',
        8 => '老人说：什么？居然是卖纸巾的！此等人才怎么会在这',
        9 => '皇帝说：真是卖纸巾的！',
        12 => '前皇帝说：送我两箱纸巾啊？',
    ]);
    check($globalIndexes['status'] === 'settled' && $globalIndexes['charged_points'] === '2.93'
        && $globalIndexes['changes'] === ['shots' => [['key' => 'a',
            'prompt_template' => implode("\n", array_replace($expectedLines, [1 => '分镜画面']))]],
            'script_text' => implode("\n", $expectedLines)],
        'A complete response using global edit numbers still applies when each matched phrase is unique on its line');

    $repeatInput = array_replace($rewriteInput, [
        'script_text' => '@角色「5·主角」拿起茶壶，又拿起茶壶。哈哈哈。', 'shots' => [],
    ]);
    Requests::$textEdits = [[1, '又拿起茶壶', '又拿起玻璃水杯']];
    $withoutIndex = MiniDramaProductRewrite::run(1, array_replace($repeatInput, ['request_id' => 'swap-unique-phrase']));
    check($withoutIndex['changes']['script_text'] === '@角色「5·主角」拿起茶壶，又拿起玻璃水杯。哈哈哈。',
        'A unique short phrase can omit its occurrence number');
    $quotedInput = array_replace($repeatInput, [
        'request_id' => 'swap-unescaped-quote',
        'script_text' => '红色猪蹄礼盒形象。画面切至"美拓秘制猪蹄"店门口。热吃软糯，凉吃Q弹！',
    ]);
    $quotedArguments = json_encode(['edits' => [
        ['line' => 1, 'before' => '红色猪蹄礼盒形象', 'after' => '牛肉干礼盒形象'],
        ['line' => 1, 'before' => '画面切至"美拓秘制猪蹄"店门口', 'after' => '画面切至"美拓牛肉干"店门口'],
        ['line' => 1, 'before' => '热吃软糯，凉吃Q弹！', 'after' => '试试这款牛肉干！'],
    ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    Requests::$toolArguments = ['{"edits":[', $quotedArguments];
    $beforeRetry = count(Requests::$textRequests);
    $quoted = MiniDramaProductRewrite::run(1, $quotedInput);
    check($quoted['status'] === 'settled' && $quoted['charged_points'] === '5.85'
        && $quoted['changes']['script_text'] === '牛肉干礼盒形象。画面切至"美拓牛肉干"店门口。试试这款牛肉干！'
        && count(Requests::$textRequests) === $beforeRetry + 2
        && str_contains(Requests::$textRequests[$beforeRetry + 1]['messages'][2]['content'], '有效的编辑数组'),
        'Malformed tool arguments trigger a correction and only fully validated edits are previewed');

    foreach ([
        'ambiguous' => [1, '茶壶', '玻璃水杯'],
        'overlapping-matches' => [1, '哈哈', '微笑'],
        'invalid-occurrence' => [1, '茶壶', '玻璃水杯', 2],
        'protected' => [1, '主角', '配角', 12],
        'different-punctuation' => [1, '拿起茶壶,', '拿起玻璃水杯,', 0],
    ] as $reason => $edit) {
        Requests::$textEdits = [$edit];
        $badEdit = MiniDramaProductRewrite::run(1, array_replace($repeatInput, ['request_id' => 'swap-' . $reason]));
        check($badEdit['changes'] === null && $badEdit['reason'] === 'invalid_rewrite_result',
            'An unresolvable edit remains invalid: ' . $reason);
    }

    $anchorInput = array_replace($rewriteInput, [
        'request_id' => 'swap-context-anchors', 'role_ids' => [5], 'reference_file_ids' => [],
        'script_text' => "参考 @商品 「茶壶」 和 @商品「6·茶壶」 茶壶展示。\n[@主角]拿着[@茶壶]走近。\n给 @角色「5·主角」 一壶茶。\n收尾喝茶。",
        'shots' => [],
    ]);
    $headerEdit = [1, '@商品 「茶壶」 和 @商品「6·茶壶」 茶壶展示', '@商品「玻璃水杯」 和 @商品「7·玻璃水杯」 水杯展示'];
    Requests::$textEdits = [
        $headerEdit, $headerEdit,
        [2, '[@主角]拿着[@茶壶]走近', '[@主角]拿着[@玻璃水杯]展示'],
        [3, '给 @角色「5·主角」 一壶茶', '给 @角色「9·配角」 一壶水'],
        [4, '收尾喝茶', '收尾喝水'], [4, '喝茶', '饮水'], [99, '未知', '错误'],
    ];
    $anchored = MiniDramaProductRewrite::run(1, $anchorInput);
    check($anchored['status'] === 'settled' && $anchored['reason'] === 'invalid_rewrite_result'
        && $anchored['changes'] === null
        && MiniDramaProductRewrite::run(1, $anchorInput + ['lookup_only' => true]) === $anchored,
        'Invalid anchor changes reject the full submission and lookups do not retry it');
    Requests::$textEdits = [$headerEdit, $headerEdit, [2, '[@主角]拿着[@茶壶]走近', '[@主角]拿着[@玻璃水杯]展示']];
    $fixedAnchors = MiniDramaProductRewrite::run(1, array_replace($anchorInput, ['request_id' => 'swap-fixed-anchors']));
    check($fixedAnchors['changes']['script_text'] === "参考 @商品「7·玻璃水杯」 和 @商品「7·玻璃水杯」 水杯展示。\n[@主角]拿着@商品「7·玻璃水杯」展示。\n给 @角色「5·主角」 一壶茶。\n收尾喝茶。",
        'Valid context anchors survive verified product swaps');

    $truncatedInput = array_replace($mirroredInput, ['request_id' => 'swap-truncated']);
    $beforeCalls = count(Requests::$textRequests);
    Requests::$textFinishReason = 'length';
    Requests::$textReply = '{"edits":[[2,"茶壶","玻璃水杯",0],[';
    Requests::$textUsage = ['prompt_tokens' => 2603, 'completion_tokens' => 2048, 'total_tokens' => 4651];
    $truncated = MiniDramaProductRewrite::run(1, $truncatedInput);
    check($truncated['reason'] === 'rewrite_output_truncated' && $truncated['changes'] === null
        && $truncated['status'] === 'settled' && $truncated['charged_points'] === '13.95'
        && MiniDramaProductRewrite::run(1, $truncatedInput + ['lookup_only' => true]) === $truncated
        && count(Requests::$textRequests) === $beforeCalls + 3,
        'A length-stopped response produces no partial patch, settles reported usage and replays without another request');

    // Reproduce a bodyless OSS HEAD refusal on clip two, after the first clip was staged.
    $before = count(PointService::$settled);
    $submitted = count(ImsClient::$submissions);
    $task = SmartEditService::createTask(1, 1, ['unit_points' => 7], [], modelHubVideoIds: ['vid_first', 'vid_denied']);
    SmartEditBillingService::reserve(1, 1, 7, 1, $task['task_no']);
    OssClient::$denyKey = SmartEditModelHubClips::objectKey(1, 1, 'vid_denied');
    $lines = '';
    $app->event->listen(\think\event\LogRecord::class, static function ($event) use (&$lines) {
        $lines .= $event->message . "\n";
    });
    SmartEditService::dispatch($task);
    drainQueue();
    $task = $task->refresh();
    check($task['status'] === 'failed' && $task['params_json']['next_model_hub_clip'] === 1
        && $task['error_code'] === 'SUBMIT_FAILED' && str_contains($task['error_message'], '分镜视频转存失败')
        && count(ImsClient::$submissions) === $submitted && count(PointService::$settled) === $before + 1
        && PointService::$settled[$before][5] === 0, 'A rejected second clip cannot submit IMS or double settle');
    check(substr_count($lines, 'stage=oss_head') === 3 && str_contains($lines, 'pid=' . getmypid() . ' clip=2')
        && str_contains($lines, 'http=403 code=- request_id=OSS-HEAD-576') && !str_contains($lines, 'signature=')
        && !str_contains($task['error_message'], 'OSS-HEAD-576'), 'Missing safe clip-level diagnostic');
    echo "PASS second-clip OSS refusal, retries, refund and safe diagnostics\n";

    // A read timeout may hide a successful delivery. Do not blindly resend the continuation or the retry.
    foreach (['vid_first' => 1, 'vid_denied' => 0] as $source => $cursor) {
        $task = SmartEditService::createTask(1, 1, ['unit_points' => 7], [], modelHubVideoIds: [$source]);
        SmartEditBillingService::reserve(1, 1, 7, 1, $task['task_no']);
        SmartEditService::dispatch($task);
        $original = LightMqService::$queue[0];
        $before = count(PointService::$settled);
        LightMqService::$timeout = true;
        LightMqService::$failedSends = 0;
        drainQueue();
        SmartEditSubmitJob::fromPayload($original)->handle();
        LightMqService::$timeout = false;
        $task = $task->refresh();
        check(($task['params_json']['next_model_hub_clip'] ?? 0) === $cursor
            && $task['status'] === 'failed' && str_contains($task['error_message'], '投递失败')
            && LightMqService::$failedSends === 1 && count(PointService::$settled) === $before + 1
            && PointService::$settled[$before][5] === 0 && count(ImsClient::$submissions) === $submitted
            && !str_contains($lines, 'signature='), 'Uncertain delivery must not trigger a second send or duplicate settlement');
    }
    echo "PASS clip continuation and retry dispatch timeout with duplicate delivery\n";

    // Only unfinished clip staging is safe to recover. Simulate two workers reading the same snapshot.
    $before = [count(PointService::$reserved), count(PointService::$settled), count(ImsClient::$submissions)];
    $waiting = SmartEditService::createTask(1, 1, [], [], modelHubVideoIds: ['vid_first', 'vid_second']);
    $params = $waiting['params_json'];
    $waiting->save(['next_poll_time' => 1]);
    $stale = SmartEditTask::find($waiting['id']);
    foreach ([
        ['status' => 'failed'], ['status' => 'canceled'], ['status' => 'processing'],
        ['provider_job_id' => 'already-accepted'], ['next_poll_time' => 0], ['next_poll_time' => time() + 600],
        ['params_json' => []], ['params_json' => $params + ['next_model_hub_clip' => 2]],
        ['params_json' => ['model_hub_video_ids' => ['invalid' => 'vid_first']]],
    ] as $invalid) {
        $waiting->save($invalid + ['status' => 'submitting', 'provider_job_id' => '', 'params_json' => $params, 'next_poll_time' => 1]);
        SmartEditService::recoverDueClips();
        SmartEditService::recoverClipSubmission($waiting);
        check(!LightMqService::$queue, 'Recovered a terminal, ineligible, not due or potentially submitted task');
    }
    $waiting->save(['params_json' => $params + ['next_model_hub_clip' => 1]]);
    SmartEditService::recoverClipSubmission($stale);
    $oldRound = SmartEditTask::find($waiting['id']);
    $waiting->save(['params_json' => $params + ['next_model_hub_clip' => 1, 'billing_attempt' => 2]]);
    SmartEditService::recoverClipSubmission($oldRound);
    check(!LightMqService::$queue, 'Stale cursor or billing attempt dispatched');
    $snapshot = SmartEditTask::find($waiting['id']);
    SmartEditService::recoverDueClips();
    $waiting->refresh()->save(['next_poll_time' => 1]);
    SmartEditService::recoverClipSubmission($snapshot);
    check(count(LightMqService::$queue) === 1 && LightMqService::$queue[0]['data']['data'] === [
        'task_ids' => [(int)$waiting['id']], 'billing_attempt' => 2, 'model_hub_clip_index' => 1,
    ] && $before === [count(PointService::$reserved), count(PointService::$settled), count(ImsClient::$submissions)],
        'Recovery must resume the current clip once, without new billing or IMS submission');
    echo "PASS bounded recovery, terminal exclusions, stale snapshots and current billing attempt\n";

    LightMqService::$queue = [];
    $waiting->save(['status' => 'canceled']);
    Requests::$lookups = Requests::$downloads = OssClient::$storageRequests = [];
    $archive = static function (string $id, string $token, int $ttl = 3600): array {
        $key = "archive/videos/$id.mp4";
        return ['video_id' => $id, 'object_key' => $key, 'expires_at' => time() + $ttl,
            'url' => "https://media.oss-cn-beijing.aliyuncs.com/$key?signature=$token"];
    };
    $a = $archive('vid_a', 'one');
    $b = $archive('vid_b', 'two');
    $fresh = $archive('vid_a', 'new');
    $lastUrls = static fn(): array => array_column(
        ImsClient::$submissions[array_key_last(ImsClient::$submissions)][0]['VideoTracks'][0]['VideoTrackClips'], 'MediaURL'
    );
    $before = count(ImsClient::$submissions);
    Requests::$archives = [[$b, $a]];
    $direct = SmartEditService::createTask(1, 1, [], [], modelHubVideoIds: ['vid_a', 'vid_b', 'vid_a']);
    SmartEditService::dispatch($direct);
    $duplicate = LightMqService::$queue[0];
    LightMqService::$queue[] = $duplicate;
    drainQueue();
    check(Requests::$lookups === [['vid_a', 'vid_b']] && $lastUrls() === [$a['url'], $b['url'], $a['url']]
        && count(ImsClient::$submissions) === $before + 1 && !OssClient::$storageRequests && !Requests::$downloads,
        'All direct clips should reach IMS in order with no object checks or downloads');
    check(!str_contains(json_encode([$direct->refresh()->toArray(), $duplicate]), 'signature=')
        && !str_contains($lines, 'signature='), 'Signed archive URL persisted or logged');
    $near = $archive('vid_a', 'near', 120);
    Requests::$archives = [[$near, $b], [$fresh]];
    check(SmartEditModelHubClips::directUrls(['vid_a', 'vid_b']) == ['vid_a' => $fresh['url'], 'vid_b' => $b['url']]
        && end(Requests::$lookups) === ['vid_a'], 'Refresh only the expiring link');
    foreach ([
        $archive('vid_a', 'expired', -10),
        array_replace($a, ['object_key' => 'other.mp4']),
        array_replace($a, ['url' => str_replace('aliyuncs.com', 'aliyuncs.com.invalid', $a['url'])]),
        array_replace($a, ['url' => str_replace('https:', 'http:', $a['url'])]),
        $b,
    ] as $bad) {
        Requests::$archives = [[$bad]];
        check(!SmartEditModelHubClips::directUrls(['vid_a']), 'Rejected invalid archive link');
    }
    echo "PASS trusted archive links, renewal, duplicate clips, redaction, zero staging\n";

    $external = 'https://external.test/video.mp4';
    Requests::$archives = [[$a], [$fresh]];
    $mixed = SmartEditService::createTask(1, 1, [], [['url' => $external], [], ['url' => $external], []],
        modelHubVideoIds: [1 => 'vid_a', 3 => 'vid_b']);
    SmartEditService::dispatch($mixed);
    $duplicate = array_shift(LightMqService::$queue);
    SmartEditSubmitJob::fromPayload($duplicate)->handle();
    SmartEditSubmitJob::fromPayload($duplicate)->handle();
    check(count(LightMqService::$queue) === 1 && $mixed->refresh()['params_json']['model_hub_staged_indexes'] === [1]
        && !str_contains(json_encode([$mixed->toArray(), LightMqService::$queue]), 'signature='),
        'Mixed staging should persist only compact indexes and advance once');
    LightMqService::$queue = [];
    $mixed->save(['next_poll_time' => 1]);
    SmartEditService::recoverDueClips();
    drainQueue();
    $fallback = 'https://clips.oss-cn-test.aliyuncs.com/' . SmartEditModelHubClips::objectKey(1, 1, 'vid_b') . '?signed';
    check($lastUrls() === [$external, $fresh['url'], $external, $fallback]
        && OssClient::$storageRequests === [$head, $put] && count(Requests::$downloads) === 1
        && str_ends_with(Requests::$downloads[0], '/vid_b/content'), 'Only missing clip should stage at its original timeline position');
    echo "PASS mixed canvas positions, single missing clip, recovery and fresh signature\n";

    Requests::$archives = [[$a], [ $fresh ]];
    ImsClient::$reject = new \app\common\service\smart_edit\ImsApiException('rejected ?signature=hidden');
    $retry = SmartEditService::createTask(1, 1, [], [], modelHubVideoIds: ['vid_a']);
    SmartEditService::dispatch($retry);
    $original = array_shift(LightMqService::$queue);
    $before = count(ImsClient::$submissions);
    SmartEditSubmitJob::fromPayload($original)->handle();
    $retry->refresh();
    check((int)$retry['next_poll_time'] === 0 && isset($retry['params_json']['model_hub_submit_attempt']),
        'IMS in-flight stage must not be picked up by clip recovery');
    SmartEditService::recoverDueClips();
    SmartEditSubmitJob::fromPayload($original)->handle();
    check(count(LightMqService::$queue) === 1 && count(ImsClient::$submissions) === $before + 1,
        'Old delivery must not submit on top of the explicit retry');
    drainQueue();
    check(count(ImsClient::$submissions) === $before + 2 && $lastUrls() === [$fresh['url']]
        && !str_contains($lines, 'signature='), 'Explicit rejection retries with a fresh link and safe logs');
    $before = count(ImsClient::$submissions);
    Requests::$archives = [[$a]];
    ImsClient::$reject = new RuntimeException('read timeout');
    $unknown = SmartEditService::createTask(1, 1, [], [], modelHubVideoIds: ['vid_a']);
    SmartEditService::dispatch($unknown);
    drainQueue();
    check($unknown->refresh()['status'] === 'failed' && count(ImsClient::$submissions) === $before + 1,
        'Unknown IMS result may not trigger a duplicate submission');
    echo "PASS explicit IMS rejection refresh and ambiguous result protection\n";

    $reservation = count(PointService::$reserved);
    $manualInput = [
        'project_id' => 10, 'shot_job_ids' => [44, 42, 44], 'subtitle_job_ids' => [44, 42, 44],
        'subtitle_mode' => 'AI_ASR', 'subtitle_options' => ['align_dialogue' => true],
        'expected_unit_points' => 7,
    ];
    foreach ([
        ['videos' => [$full]], ['project_id' => 11], ['reference_id' => 'minidrama:11'],
        ['shot_job_ids' => [43]], ['shot_job_ids' => ['vid_first']], ['shot_job_ids' => [42.5]],
        ['subtitle_job_ids' => [42, 44, 44]],
    ] as $change) {
        rejects(fn() => VideoEditService::submit(1, 1, $change + $manualInput));
    }
    try {
        VideoEditService::submit(1, 1, ['expected_unit_points' => 6] + $manualInput);
        throw new RuntimeException('Expected stale price to be rejected');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), '单价已更新'), 'Reject stale price');
    }
    rejects(fn() => VideoEditService::submit(2, 1, $manualInput));
    rejects(fn() => VideoEditService::submit(1, 2, $manualInput));
    $ref = ['project_id' => 10, 'shot_job_id' => 42];
    rejects(fn() => VideoEditService::submit(1, 1, ['videos' => [$ref + ['url' => $full]]]));
    check(count(PointService::$reserved) === $reservation && !LightMqService::$queue,
        'Invalid IDs, scope, mixed declarations, price and subtitle order must be rejected before billing');

    $first = $archive('vid_first', 'first');
    $second = $archive('vid_second', 'second');
    Requests::$lookups = Requests::$downloads = OssClient::$storageRequests = [];
    Requests::$archives = [[$first, $second]];
    $manualEdit = VideoEditService::submit(1, 1, $manualInput);
    check($manualEdit['reference_id'] === 'minidrama:10' && $manualEdit['unit_points'] === 7
        && count(PointService::$reserved) === $reservation + 1 && count(LightMqService::$queue) === 1
        && !Requests::$lookups, 'Manual edit validates and queues once without fetching media on the HTTP thread');
    drainQueue();
    $clips = end(ImsClient::$submissions)[0]['VideoTracks'][0]['VideoTrackClips'];
    check($lastUrls() === [$second['url'], $first['url'], $second['url']] && count(Requests::$lookups) === 1
        && array_map(static fn($clip) => $clip['Effects'][0]['AlignmentText'] ?? '', $clips)
            === ['二十九块九？', '订了顿狠的！', '二十九块九？']
        && !str_contains(json_encode(SmartEditTask::find($manualEdit['id'])->toArray()), 'signature='),
        'Manual edit resolves ordered duplicates and matching dialogue just before submission');

    Requests::$archives = [[$first, $second]];
    $canvasEdit = VideoEditService::submit(1, 1, [
        'reference_id' => 'canvas:board', 'videos' => [$ref, $full, ['project_id' => 10, 'shot_job_id' => 44]],
    ]);
    drainQueue();
    check(SmartEditTask::find($canvasEdit['id'])['params_json']['model_hub_clip_positions'] === [0, 2]
        && $lastUrls() === [$first['url'], $full, $second['url']] && !OssClient::$storageRequests && !Requests::$downloads,
        'Canvas leaves external clips in place and uses direct links for both shots');

    $items = SmartEditService::decorateRows([SmartEditTask::find($canvasEdit['id'])->toArray()])[0]['items'];
    check(array_column($items, 'source_url') === ['', $full, ''], 'No synthetic source URLs for untransferred shots');
    $legacy = VideoEditService::submit(1, 1, [
        'project_id' => 10, 'shot_job_ids' => [44], 'subtitle_mode' => 'AI_FONT_TEMPLATE',
        'subtitle_template_id' => 'sample',
    ]);
    check((int)SmartEditTask::find($legacy['id'])['duration'] === 4, 'Older snapshots fall back to shot duration');
    Db::name('minidrama_job')->where('id', 42)->update(['input_json' => json_encode(['seconds' => 15])]);
    $font = VideoEditService::submit(1, 1, [
        'project_id' => 10, 'shot_job_ids' => [42], 'subtitle_mode' => 'AI_FONT_TEMPLATE',
        'subtitle_template_id' => 'sample', 'video_duration' => 1,
    ]);
    $source = SmartEditTask::find($font['id']);
    Requests::$archives = [[$first]];
    check((int)$source['duration'] === 15 && $source['params_json']['source_hub_video_id'] === 'vid_first'
        && !isset($source['params_json']['source_video_url']) && !LightMqService::$queue
        && count(PointService::$reserved) === $reservation + 2
        && VideoEditService::templateSourceUrl(1, 1, 'vid_first') === $first['url'] && !Requests::$downloads,
        'Single template uses trusted duration and a fresh URL without a second merge or reservation');
    $params = $source['params_json'];
    $params['font_template'] = ['state' => 'failed', 'task_id' => 51] + $params['font_template'];
    $source->save(['params_json' => $params, 'next_poll_time' => time() + 60]);
    VideoEditService::linkTemplateRetry(1, 1, $font['id'], 51, 52);
    VideoEditService::linkTemplateRetry(1, 1, $font['id'], 51, 53);
    $template = $source->refresh()['params_json']['font_template'];
    check($template['state'] === 'submitted' && $template['task_id'] === 52 && (int)$source['next_poll_time'] === 0,
        'Retry updates the parent while ignoring stale child updates');
    echo "PASS manual job IDs, ownership, billing, dialogue, mixed canvas and single template\n";

    echo "MiniDrama video merge integration passed\n";
}
