<?php

declare(strict_types=1);

namespace {
    $root = dirname(__DIR__, 2);
    $vendor = $argv[1] ?? $root . '/vendor';
    $loader = require $vendor . '/autoload.php';
    $loader->setPsr4('app\\', $root . '/app');
    require_once $vendor . '/topthink/framework/src/helper.php';

    function env($name, $default = null)
    {
        return match ($name) {
            'model_hub.base_url' => 'https://hub.test',
            'model_hub.api_key' => 'fixture',
            default => $default,
        };
    }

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
}

namespace tests\minidrama {
    // 只提供内存目录快照，报价、图片数量和 SKU 检查仍由真实目录服务执行。
    final class ChainCatalog extends \think\cache\driver\File
    {
        public static string $mode = 'image';
        public static string $videoRate = '7500000';

        public function get($name, $default = null): mixed
        {
            return self::snapshot();
        }

        public static function snapshot(): array
        {
            $video = [
                'features' => [
                    'reference_image' => true, 'reference_video' => self::$mode === 'video',
                    'first_frame_image' => self::$mode === 'first_frame', 'first_frame_with_references' => true,
                ],
                'limits' => [
                    'min_seconds' => 2, 'max_seconds' => 6, 'sizes' => ['864x480', '480x864'],
                    'max_reference_images' => self::$mode === 'video' ? 1 : 2,
                    'max_reference_videos' => 1, 'max_reference_video_seconds' => 5, 'max_combined_video_seconds' => 10,
                ],
            ];
            $sku = ['model' => 'shared.video', 'capability' => 'video', 'enabled' => true];
            return [
                'synced_at' => time(),
                'models' => [['id' => 'shared.video', 'providers' => [[
                    'id' => 'ark', 'capabilities' => ['video'], 'model_metadata' => ['video' => $video],
                ]]]],
                'skus' => [
                    $sku + ['id' => 'sku_video', 'variant' => '480p', 'version' => 7,
                        'rates' => [['metric' => 'video_seconds', 'price_nano' => '7500000']]],
                    $sku + ['id' => 'sku_clip', 'variant' => '480p-with-video', 'version' => 11,
                        'rates' => [['metric' => 'video_seconds', 'price_nano' => self::$videoRate]]],
                ],
            ];
        }
    }
}

namespace WpOrg\Requests {
    use tests\minidrama\ChainCatalog;

    // 按真实 Model Hub 路径返回内存回执，任何路径都不会访问网络。
    final class Requests
    {
        public static array $submissions = [];
        public static array $quotes = [];
        public static array $completed = [];
        public static array $billed = [];
        public static int $version = 7;
        public static bool $acceptFirst = false;
        public static bool $surcharge = false;

        private static function reply(int $code, array $data): Response
        {
            $response = new Response();
            $response->status_code = $code;
            $response->success = $code >= 200 && $code < 300;
            $response->body = json_encode($data, JSON_THROW_ON_ERROR);
            return $response;
        }

        public static function post(string $url, array $headers, string $body, array $options): Response
        {
            $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            if ($url === 'https://hub.test/v1/billing/quote') {
                self::$quotes[] = $payload;
                $video = isset($payload['reference_videos']);
                $images = count($payload['reference_images'] ?? []);
                $extra = self::$surcharge && ($video || $images > 1 || isset($payload['first_frame_image']));
                return self::reply(200, [
                    'estimated_amount_nano' => $extra ? '40000000' : '30000000', 'sku_id' => $video ? 'sku_clip' : 'sku_video',
                    'price_version' => $video ? 11 : self::$version, 'provider' => 'ark', 'reference_image_count' => $images,
                ] + (self::$acceptFirst && isset($payload['first_frame_image']) ? ['first_frame_image_count' => 1] : []));
            }
            if ($url === 'https://hub.test/v1/videos/playback-urls') {
                return self::reply(200, ['items' => array_map(static fn(string $id): array => [
                    'video_id' => $id, 'object_key' => 'archive/' . $id . '.mp4',
                    'url' => 'https://media.test/' . $id . '.mp4', 'expires_at' => time() + 3600,
                ], $payload['video_ids'])]);
            }
            check($url === 'https://hub.test/v1/videos', '非预期的网关请求');
            $id = 'vid_' . (count(self::$submissions) + 1);
            self::$submissions[$id] = $payload;
            $response = self::reply(202, ['id' => $id, 'status' => 'in_progress']);
            $response->headers['x-request-id'] = 'req_' . $id;
            return $response;
        }

        public static function get(string $url, array $headers, array $options): Response
        {
            if ($url === 'https://hub.test/v1/billing/catalog') {
                return self::reply(200, ChainCatalog::snapshot());
            }
            $id = basename($url);
            check(isset(self::$submissions[$id]), '未派单的任务不能查询网关');
            if ($url === 'https://hub.test/v1/billing/charges/' . $id) {
                return isset(self::$billed[$id]) ? self::reply(200, [
                    'id' => $id, 'request_id' => 'req_' . $id, 'status' => 'settled', 'charged_amount_nano' => '20000000',
                ]) : self::reply(404, []);
            }
            check($url === 'https://hub.test/v1/videos/' . $id, '非预期的网关查询');
            return self::reply(200, ['id' => $id, 'status' => isset(self::$completed[$id]) ? 'completed' : 'in_progress']);
        }
    }
}

namespace app\common\service\point {
    final class PointService
    {
        public static array $ledger = [];

        public static function reserveBusinessAmountsInCurrentTransaction(...$args): void
        {
            self::$ledger[] = ['reserve', $args[6]['model_hub_call_id'], $args[2]];
        }

        public static function settleReservedBusinessAmountsInCurrentTransaction(...$args): void
        {
            self::$ledger[] = ['settle', $args[8]['model_hub_call_id'], $args[4]];
        }

        public static function releaseReservedBusinessAmountsInCurrentTransaction(...$args): void
        {
            self::$ledger[] = ['release', $args[6]['model_hub_call_id'], $args[2]];
        }
    }
}

namespace app\common\service\minidrama {
    final class MiniDramaTailFrame
    {
        public const URL = 'https://media.test/tail.jpg?signature=fixture';
        public static array $sources = [];
        public static bool $unavailable = false;

        public static function url(int $user, int $projectId, int $shotId, int $jobId): string
        {
            [$assets] = MiniDramaShotVideos::mergeSources($user, $projectId, [$shotId]);
            self::$sources[] = [$user, $projectId, $shotId, $jobId, $assets[0]['job_id'] ?? null];
            if (self::$unavailable) {
                throw new \RuntimeException('尾帧暂不可用');
            }
            return self::URL;
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\enum\FileEnum;
    use app\common\service\minidrama\MiniDramaShotVideos as Videos;
    use app\common\service\minidrama\MiniDramaStores as Stores;
    use app\common\service\minidrama\MiniDramaTailFrame as Tail;
    use app\common\service\model_hub\ModelHubMediaWebhook;
    use app\common\service\model_hub\ModelHubVideoService;
    use app\common\service\point\PointService as Points;
    use app\Request;
    use tests\minidrama\ChainCatalog;
    use think\App;
    use think\DbManager;
    use WpOrg\Requests\Requests as Hub;

    $app = new App($root);
    $db = new DbManager();
    $app->instance(DbManager::class, $db);
    $db->setConfig(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
    ]]]);
    $app->config->set(['default' => 'test', 'stores' => ['test' => ['type' => ChainCatalog::class, 'path' => ':memory:']]], 'cache');
    $request = new Request();
    $app->instance('request', $request);
    $request->source = AdminTerminalEnum::USER;
    $request->tenantId = 7;
    $request->userId = 17;
    $request->withServer(['HTTP_HOST' => 'media.test', 'HTTPS' => 'on', 'SERVER_PORT' => 443]);

    $db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source_id INTEGER, source INTEGER,
        type INTEGER, uri TEXT, name TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        name TEXT, form_values_json TEXT, create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_minidrama_shot (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        project_id INTEGER, sort_no INTEGER, name TEXT, prompt_template TEXT, dialogue TEXT, duration_ms INTEGER,
        bindings_json TEXT, selected_video_asset_id INTEGER, create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
    $db->execute("CREATE TABLE la_minidrama_job (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        action TEXT, project_id INTEGER, shot_id INTEGER, provider TEXT, model TEXT, size TEXT, request_key TEXT UNIQUE,
        model_hub_call_id INTEGER UNIQUE, input_json TEXT, status TEXT DEFAULT 'queued', reason TEXT DEFAULT '',
        gateway_task_id TEXT, create_time INTEGER, update_time INTEGER)");
    $db->execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        target_kind TEXT, target_id INTEGER, media_kind TEXT, job_id INTEGER, file_id INTEGER, gateway_resource_id TEXT,
        output_no INTEGER DEFAULT 1, create_time INTEGER, update_time INTEGER, delete_time INTEGER, UNIQUE(job_id, output_no))');
    $db->execute("CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        call_key TEXT UNIQUE, request_hash TEXT, capability TEXT, model TEXT, unit_price NUMERIC, estimated_units INTEGER,
        reserved_points NUMERIC, actual_units INTEGER, charged_points NUMERIC DEFAULT 0, status TEXT, reason TEXT DEFAULT '',
        result TEXT, create_time INTEGER, update_time INTEGER)");
    $db->name('tenant')->insert(['id' => 7, 'sn' => 'fixture', 'tactics' => 0]);
    $db->name('tenant_file')->insert([
        'id' => 101, 'tenant_id' => 7, 'source' => FileEnum::SOURCE_USER, 'source_id' => 17, 'storage_engine' => 'local',
        'storage_scope' => 'platform', 'storage_domain' => '', 'type' => FileEnum::IMAGE_TYPE,
        'name' => '茶室', 'uri' => 'uploads/tea.png',
    ]);

    // 分镜 ID 与保存顺序相反，故意让不同项目共用同一张场景参考图。
    function story(int $id, bool $third = false): array
    {
        global $db;
        $owner = ['tenant_id' => 7, 'user_id' => 17];
        $db->name('minidrama_project')->insert($owner + [
            'id' => $id, 'name' => '茶室', 'form_values_json' => json_encode(['reference_file_ids' => [101]]),
        ]);
        $options = ['project_id' => $id, 'provider' => 'ark', 'model' => 'shared.video', 'size' => '864x480', 'seconds' => 4];
        $first = $options + ['shot_id' => $id * 10 + 2];
        $second = $options + ['shot_id' => $id * 10 + 1, 'previous_shot_id' => $first['shot_id']];
        $shots = [$first, $second];
        if ($third) {
            $shots[] = $options + ['shot_id' => $id * 10 + 3, 'previous_shot_id' => $second['shot_id']];
        }
        foreach ($shots as $index => $shot) {
            $db->name('minidrama_shot')->insert($owner + [
                'id' => $shot['shot_id'], 'project_id' => $id, 'sort_no' => $index + 1,
                'name' => ['提壶', '倒茶', '递茶'][$index], 'duration_ms' => 4000,
                'bindings_json' => json_encode(['reference_file_ids' => [101]]),
                'prompt_template' => ($index ? "衔接：连续动作\n" : '') . "场景：茶室\n动作："
                    . ['抬起茶壶', '继续将茶水倒入杯中', '将茶杯递给客人'][$index],
                'dialogue' => ['我来泡茶。', '请尝尝。', ''][$index],
            ]);
        }
        return $shots;
    }

    function order(array $options): array
    {
        $quote = Videos::quote(17, $options);
        check($quote['reserved_points'] === '3.00' && $quote['reference_image_count'] === 1, '报价保留原图和原价');
        if (isset($options['previous_shot_id'])) {
            check($quote['continuity_mode'] === ChainCatalog::$mode && $quote['wait_for_shot_id'] === $options['previous_shot_id'],
                '同批次相邻分镜须等待前段实际任务');
        }
        return $options + ['quote_key' => $quote['quote_key'], 'request_id' => 'shot-' . $options['shot_id']];
    }

    [$first, $second] = story(1);
    [$other] = story(2);
    $draftSpec = array_intersect_key($first, array_flip(['provider','model','size','seconds']));
    check(Videos::estimateDraft($draftSpec) === ['reserved_points' => '3.00'], '首页只返回预估点数，无分镜提交凭据');
    reject(fn() => Videos::estimateDraft(['seconds'=>0] + $draftSpec), '首页拒绝无效视频时长');
    reject(fn() => Videos::quote(17, ['previous_shot_id' => $other['shot_id']] + $second), '不能跨剧本衔接');
    reject(fn() => Videos::quote(17, ['previous_shot_id' => $second['shot_id']] + $first), '不能倒序衔接');
    $a = order($first);
    $b = order($second);
    check(Hub::$quotes === [] && Hub::$submissions === [], '批量预估不请求网关');
    $parent = Videos::submit(17, $a);
    check($parent['status'] === 'in_progress' && count(Hub::$submissions) === 1, '首段直接派单');
    reject(fn() => Videos::submit(17, $b), '不能缺少前段任务号');
    reject(fn() => Videos::submit(17, $b + ['previous_job_id' => 999]), '必须校验前段任务号');
    $b['previous_job_id'] = $parent['job_id'];
    $child = Videos::submit(17, $b);
    $job = static fn(int $id): array => $db->name('minidrama_job')->where('id', $id)->find();
    $queued = $job($child['job_id']);
    $billId = $queued['model_hub_call_id'];
    check($child['status'] === 'queued' && $queued['status'] === 'queued' && empty($queued['gateway_task_id'])
        && count(Hub::$submissions) === 1 && Tail::$sources === [] && count(Points::$ledger) === 2,
        '第二段仅预占并持久化，未取得首段视频前不得抽帧、派单');
    $db->name('model_hub_call')->where('id', $billId)->update(['create_time' => time() - 7200]);
    $db->name('minidrama_job')->where('id', $child['job_id'])->update(['create_time' => time() - 7200]);
    check(ModelHubVideoService::refresh(ModelHubVideoService::ownedCall($billId, 17))['status'] === 'running'
        && Videos::submit(17, $b)['job_id'] === $child['job_id'] && Videos::status(17, $second)['status'] === 'queued',
        '等待两小时不是提交超时，重放和刷新仍复用待派单任务');
    Hub::$completed['vid_1'] = true;
    check(Videos::status(17, $first)['status'] === 'needs_review' && Videos::status(17, $second)['status'] === 'queued'
        && Tail::$sources === [] && count(Hub::$submissions) === 1, '网关已出片但未结算时，后段继续等待');
    Hub::$billed['vid_1'] = true;
    check(Videos::status(17, $first)['status'] === 'completed' && count(Hub::$submissions) === 2,
        '只轮询前段也应在结算后自动唤醒后段');
    check(Tail::$sources === [[17, 1, $first['shot_id'], $parent['job_id'], $parent['job_id']]],
        '抽帧前，前段结算及视频产物均已落库，且来源对应同用户、项目、分镜和任务');
    $payload = Hub::$submissions['vid_2'];
    check($payload['reference_images'] === ['https://media.test/uploads/tea.png', Tail::URL]
        && $payload['reference_images'] === end(Hub::$quotes)['reference_images']
        && str_contains($payload['prompt'], '最后一张参考图是上一段尾帧') && str_contains($payload['prompt'], '图片1为茶室')
        && str_contains($payload['prompt'], '请尝尝。') && !str_contains($payload['prompt'], '我来泡茶。'),
        '保留原图顺序、追加真实上一段尾帧、按最终素材重新报价，且不复制上段台词');
    $sent = $job($child['job_id']);
    check($sent['gateway_task_id'] === 'vid_2' && !str_contains($sent['input_json'], 'signature=fixture')
        && json_decode($sent['input_json'], true)['continuity']['phase'] === 'sent', '已派单且未把临时签名持久化进任务');
    Hub::$completed['vid_2'] = Hub::$billed['vid_2'] = true;
    Videos::status(17, $first);
    $finished = Videos::status(17, $second);
    check($finished['status'] === 'completed' && Videos::submit(17, $b)['asset'] === $finished['asset']
        && count(Hub::$submissions) === 2 && count(Tail::$sources) === 1 && $db->name('minidrama_asset')->count() === 2
        && Points::$ledger === [['reserve', 1, 3.0], ['reserve', 2, 3.0], ['settle', 1, 2.0], ['settle', 2, 2.0]],
        '重复查询和重放不会再次抽帧、发单、预占、结算或创建视频');

    function complete(array $shot, string $video): void
    {
        Hub::$completed[$video] = Hub::$billed[$video] = true;
        check(Videos::status(17, $shot)['status'] === 'completed', '模拟前段结算');
    }

    // 原生首帧要等报价网关确认，旧网关则尝试追加图片。第三段只能使用第二段的回执。
    ChainCatalog::$mode = 'first_frame';
    [$first, $second, $third] = story(3, true);
    $a = Videos::submit(17, order($first));
    $b = order($second);
    reject(fn() => Videos::submit(17, $b + ['previous_job_id' => $parent['job_id']]), '不接受相同场景其他项目的成片');
    $b = Videos::submit(17, $b + ['previous_job_id' => $a['job_id']]);
    $c = order($third);
    reject(fn() => Videos::submit(17, $c + ['previous_job_id' => $a['job_id']]), '不能跳过第二段直接指向首段');
    $c = Videos::submit(17, $c + ['previous_job_id' => $b['job_id']]);
    $offset = count(Hub::$quotes);
    complete($first, 'vid_3');
    $fallback = Hub::$submissions['vid_4'];
    check(Hub::$quotes[$offset]['first_frame_image'] === Tail::URL && !isset($fallback['first_frame_image'])
        && $fallback['reference_images'] === ['https://media.test/uploads/tea.png', Tail::URL]
        && str_contains($fallback['prompt'], '最后一张参考图') && count(Tail::$sources) === 2
        && count(Hub::$submissions) === 4 && Videos::status(17, $third)['status'] === 'queued',
        '首帧未确认时复用已抽取的尾帧降级到图片，不重复抽帧或提前发送第三段');
    Hub::$acceptFirst = true;
    complete($second, 'vid_4');
    $native = Hub::$submissions['vid_5'];
    check($native['first_frame_image'] === Tail::URL && $native['reference_images'] === ['https://media.test/uploads/tea.png']
        && str_contains($native['prompt'], '尾帧作为首帧')
        && end(Tail::$sources) === [17, 3, $second['shot_id'], $b['job_id'], $b['job_id']]
        && $job($c['job_id'])['gateway_task_id'] === 'vid_5', '第三段使用第二段的尾帧作为原生首帧，原图仍在');
    complete($third, 'vid_5');

    // 图片名额已满时，只有同价的参考视频 SKU 能参与自动衔接。
    ChainCatalog::$mode = 'video';
    [$first, $second] = story(4);
    ChainCatalog::$videoRate = '9000000';
    $quote = Videos::quote(17, $second);
    check($quote['continuity_mode'] === 'text' && !isset($quote['wait_for_shot_id']), '目录中更贵的视频参考应直接跳过');
    ChainCatalog::$videoRate = '7500000';
    $a = Videos::submit(17, order($first));
    $b = Videos::submit(17, order($second) + ['previous_job_id' => $a['job_id']]);
    complete($first, 'vid_6');
    $video = Hub::$submissions['vid_7'];
    $call = ModelHubVideoService::ownedCall($job($b['job_id'])['model_hub_call_id'], 17);
    check(($video['reference_videos'] ?? null) === ['https://media.test/vid_6.mp4']
        && $video['reference_images'] === ['https://media.test/uploads/tea.png'] && str_contains($video['prompt'], '最后一个参考视频')
        && $call['result']['billing_quote']['sku_id'] === 'sku_clip' && (float)$call['reserved_points'] === 3.0,
        '同价参考视频要核对专属 SKU，使用上一段实际视频并保留原场景');
    complete($second, 'vid_7');

    foreach (['video' => 5, 'first_frame' => 6, 'image' => 7] as $mode => $project) {
        ChainCatalog::$mode = $mode;
        [$first, $second] = story($project);
        $a = Videos::submit(17, order($first));
        $b = Videos::submit(17, order($second) + ['previous_job_id' => $a['job_id']]);
        Hub::$surcharge = $mode !== 'image';
        Tail::$unavailable = $mode === 'image';
        $offset = count(Hub::$quotes);
        complete($first, array_key_last(Hub::$submissions));
        $plain = end(Hub::$submissions);
        if (Hub::$surcharge) {
            $field = $mode === 'video' ? 'reference_videos' : 'first_frame_image';
            check(isset(Hub::$quotes[$offset][$field]), '应先为辅助媒体询价');
        }
        check($job($b['job_id'])['gateway_task_id'] === array_key_last(Hub::$submissions)
            && !isset($plain['reference_videos']) && !isset($plain['first_frame_image'])
            && $plain['reference_images'] === ['https://media.test/uploads/tea.png'] && !str_contains($plain['prompt'], '上一段尾帧')
            && str_contains($plain['prompt'], '连续动作') && $b['reserved_points'] === '3.00'
            && ModelHubVideoService::ownedCall($job($b['job_id'])['model_hub_call_id'], 17)['result']['billing_quote']['estimated_amount_nano'] === 30000000,
            '辅助输入加价或尾帧不可用时只保留同价的原始参考及文字衔接');
        Hub::$surcharge = Tail::$unavailable = false;
        complete($second, array_key_last(Hub::$submissions));
    }

    foreach (['改稿' => 8, '变价' => 9] as $case => $project) {
        [$first, $second] = story($project);
        $a = Videos::submit(17, order($first));
        $b = Videos::submit(17, order($second) + ['previous_job_id' => $a['job_id']]);
        $count = count(Hub::$submissions);
        if ($case === '改稿') {
            $db->name('minidrama_shot')->where('id', $second['shot_id'])->update(['prompt_template' => '去院子浇花']);
        } else {
            Hub::$version++;
        }
        complete($first, array_key_last(Hub::$submissions));
        $cancelled = Videos::status(17, $second);
        $id = $job($b['job_id'])['model_hub_call_id'];
        check($cancelled['status'] === 'failed' && $cancelled['charged_points'] === '0.00'
            && ModelHubVideoService::ownedCall($id, 17)['status'] === 'refunded' && count(Hub::$submissions) === $count
            && array_column(array_filter(Points::$ledger, static fn(array $event): bool => $event[1] === $id), 0)
                === ['reserve', 'release'], '等待期间' . $case . '，后段不再派单且只退预占一次');
    }

    // 单独重做也可以匹配旧项目。即使素材 ID 相同，替换文件后不应再引用旧画面。
    Hub::$version = 7;
    ChainCatalog::$mode = 'first_frame';
    [$first, $second] = story(10);
    $parent = Videos::submit(17, order($first));
    complete($first, array_key_last(Hub::$submissions));
    unset($second['previous_shot_id']);
    $second['size'] = '480x864';
    $current = Videos::quote(17, $second);
    check(!isset($current['wait_for_shot_id']) && $current['continuity_mode'] !== 'text', '单独重做匹配上一段成片');
    $row = $db->name('tenant_file')->where('id', 101);
    $row->update(['uri' => 'uploads/new.png']);
    check(Videos::quote(17, $second)['continuity_mode'] === 'text', '同一素材 ID 换图后不能再用旧尾帧');
    $db->name('tenant_file')->where('id', 101)->update(['uri' => 'uploads/tea.png']);
    $oldInput = json_decode($job($parent['job_id'])['input_json'], true);
    unset($oldInput['shot_signature']);
    $oldInput['prompt'] = "参考图对应：图片1为茶室。\n场景：茶室\n动作：抬起茶壶\n台词：我来泡茶。";
    $db->name('minidrama_job')->where('id', $parent['job_id'])->update(['input_json' => json_encode($oldInput)]);
    $receipt = Videos::submit(17, order($second));
    $last = end(Hub::$submissions);
    check($receipt['status'] === 'in_progress' && !isset($last['first_frame_image'])
        && $last['reference_images'] === ['https://media.test/uploads/tea.png', Tail::URL],
        '旧稿的图例、正文、台词和素材全部匹配才复用，横竖屏变化时不强制首帧');
    $db->name('minidrama_shot')->where('id', $first['shot_id'])->update(['dialogue' => '换茶了。']);
    check(Videos::quote(17, $second)['continuity_mode'] === 'text', '改过台词的历史视频不应复用');

    // 只有 @ 标记的旧稿也能识别同一场景。换机位只使用普通图片，切换时空后独立生成。
    [$first, $second] = story(12);
    $db->name('minidrama_shot')->where('project_id', 12)
        ->update(['bindings_json' => '{}', 'prompt_template' => "@图片「101·茶室」\n画面：茶具。"]);
    $quote = Videos::quote(17, $second);
    check($quote['continuity_mode'] === 'image' && $quote['wait_for_shot_id'] === $first['shot_id'],
        '同场换机位只参考原场景和尾帧');
    $db->name('minidrama_shot')->where('id', $second['shot_id'])
        ->update(['prompt_template' => "衔接：转场\n场景：次日，@图片「101·茶室」"]);
    $quote = Videos::quote(17, $second);
    check($quote['continuity_mode'] === 'text' && !isset($quote['wait_for_shot_id']),
        '转场不能因为复用场景图而锁住上段画面');

    // 页面已关闭时不再依赖浏览器轮询。回调从调用单找回租户，收到重复事件也只派单一次。
    $db->execute('CREATE TABLE la_minidrama_auto_edit_plan (id INTEGER PRIMARY KEY, tenant_id INTEGER,
        user_id INTEGER, project_id INTEGER, status TEXT, options TEXT)');
    [$first, $second] = story(11);
    $a = Videos::submit(17, order($first));
    $b = Videos::submit(17, order($second) + ['previous_job_id' => $a['job_id']]);
    $parentJob = $job($a['job_id']);
    $parentBill = ModelHubVideoService::ownedCall($parentJob['model_hub_call_id'], 17);
    $count = count(Hub::$submissions);
    $videoId = $parentJob['gateway_task_id'];
    Hub::$billed[$videoId] = true;
    $request->source = $request->userId = $request->tenantId = 0;
    $event = ['status' => 'completed', 'type' => 'video.completed', 'video_id' => $videoId,
        'event_id' => 'fixture-chain', 'request_key' => $parentBill['call_key']];
    check(ModelHubMediaWebhook::dispatch($event) === 204 && ModelHubMediaWebhook::dispatch($event) === 204
        && $request->tenantId === 0 && count(Hub::$submissions) === $count + 1
        && $job($b['job_id'])['gateway_task_id'] === array_key_last(Hub::$submissions)
        && end(Hub::$submissions)['first_frame_image'] === Tail::URL,
        '无前台会话时重复完成回调须自动唤醒后段且仅派单一次');

    $request->source = AdminTerminalEnum::USER;
    $request->tenantId = 7;
    $request->userId = 17;
    $db->execute('CREATE TABLE la_merchant_store (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        name TEXT, province TEXT, city TEXT, district TEXT, address TEXT, intro TEXT, business_hours TEXT,
        logo_url TEXT, phone TEXT, contact_name TEXT, delete_time INTEGER)');
    $db->name('merchant_store')->insert([
        'id' => 6, 'tenant_id' => 7, 'user_id' => 17, 'name' => '云山茶室', 'intro' => '茶席临窗',
        'address' => '北山路 7 号', 'business_hours' => '09:00-18:00', 'logo_url' => 'https://media.test/logo.png',
        'phone' => 'private-phone', 'contact_name' => 'private-contact',
    ]);
    $db->name('tenant_file')->insert(['id' => 102, 'uri' => 'uploads/store.png'] + $db->name('tenant_file')->where('id', 101)->find());
    Stores::photos(17, ['id' => 6, 'file_ids' => [102, 101]]);
    [$first, $second] = story(13);
    $db->name('minidrama_project')->where('id', 13)->update(['form_values_json' => json_encode([
        'store_id' => 6, 'reference_file_ids' => [101],
    ])]);
    $db->name('minidrama_shot')->where('id', $first['shot_id'])->update(['prompt_template' => '推开@门店「6·茶室」的大门']);
    $quote = Videos::quote(17, $first);
    $outside = Videos::quote(17, $second);
    check($quote['reference_image_count'] === 2 && $outside['reference_image_count'] === 1
        && !isset($outside['wait_for_shot_id']), '只有门店分镜计入实景图，其他镜头不会串用门店尾帧');
    $input = $first + ['request_id' => 'store-shot', 'quote_key' => $quote['quote_key']];
    $before = count(Hub::$submissions);
    Stores::photos(17, ['id' => 6, 'file_ids' => [101]]);
    reject(fn() => Videos::submit(17, $input), '门店首图变更须重新报价');
    check(Videos::quote(17, $first)['reference_image_count'] === 1 && count(Hub::$submissions) === $before,
        '同一张参考图只占一个名额，旧报价未提交');
    Stores::photos(17, ['id' => 6, 'file_ids' => [102]]);
    $input['quote_key'] = Videos::quote(17, $first)['quote_key'];
    Videos::submit(17, $input);
    $payload = end(Hub::$submissions);
    check($payload['reference_images'] === ['https://media.test/uploads/tea.png', 'https://media.test/uploads/store.png']
        && end(Hub::$quotes)['reference_images'] === $payload['reference_images']
        && str_contains($payload['prompt'], '云山茶室') && str_contains($payload['prompt'], '茶席临窗')
        && str_contains($payload['prompt'], '北山路 7 号') && !str_contains($payload['prompt'], 'private-'),
        '实景与原参考图一并进入真实网关客户端，提示词按资料库生成');
    echo "minidrama video chain passed\n";
}
