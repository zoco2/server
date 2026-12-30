<?php

declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';

    function request(): object { return $GLOBALS['modelHubRequest']; }
    function env($key, $default = null) { return $GLOBALS['modelHubEnv'][$key] ?? $default; }
}

namespace app\common\service {
    final class FileService {
        public static function getFileUrlByStorage($uri, $scope, $engine, $domain, $ttl): string {
            check($engine === 'aliyun' && $ttl === 3600, 'signed upload only');
            return 'https://cdn.example.test/'.$uri.'?Signature=temporary';
        }
    }
}

namespace WpOrg\Requests {
    final class Requests {
        public static int $count = 0;
        public static string $status = 'ok';
        public static array $body = [];
        public static ?\Closure $during = null;
        public static function post(string $url, array $headers, string $body, array $options): object {
            self::$count++;
            self::$body = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            check($url === 'https://hub.test/v1/chat/completions' && $headers['X-Model-Hub-Provider'] === 'ark', 'Ark only');
            check(($headers['X-Remix-Vision'] ?? '') === '1', 'dedicated remix vision request');
            $schema = self::$body['response_format']['json_schema']['name'] ?? '';
            $timeout = match ($schema) { 'remix_cut_review'=>45, 'remix_story_semantics'=>90, default=>180 };
            check(!$options['follow_redirects'] && $options['timeout'] === $timeout, 'single bounded request');
            if (self::$during) {
                $callback = self::$during;
                self::$during = null;
                $callback();
            }
            if (self::$status === 'unknown') throw new \RuntimeException('timeout');
            if (self::$status === 'reject') {
                return (object)['status_code'=>400, 'headers'=>[], 'body'=>'{"error":{"code":"invalid_video"}}'];
            }
            if (self::$status === 'unavailable' || str_starts_with(self::$status, 'offline')) {
                $code = self::$status === 'unavailable' ? 'upstream_unavailable' : 'offline_mode';
                $payload = ['error'=>['code'=>$code, 'message'=>'本地网关未开放此推理请求。']];
                $headers = self::$status === 'offline_id' ? ['x-request-id'=>'receipt'] : [];
                if (self::$status === 'offline_usage') $payload['usage'] = ['total_tokens'=>100];
                return (object)['status_code'=>503, 'headers'=>$headers, 'body'=>json_encode($payload)];
            }
            $usage = 1500;
            $headers = ['x-model-hub-usage-source'=>'upstream'];
            if ($schema === 'remix_story_semantics') $headers['x-request-id'] = 'req_pass';
            return (object)['status_code'=>200, 'headers'=>$headers,
                'body'=>json_encode(['choices'=>[['message'=>['content'=>$GLOBALS['reply']],
                    'finish_reason'=>self::$status === 'truncated' ? 'length' : 'stop']],
                    'usage'=>['prompt_tokens'=>$usage-100, 'completion_tokens'=>100, 'total_tokens'=>$usage]])];
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\service\model_hub\RemixSemanticService;
    use WpOrg\Requests\Requests as Hub;
    use think\Container;
    use think\DbManager;

    function check(bool $passed, string $message): void
    {
        if (!$passed) {
            throw new RuntimeException($message);
        }
    }

    $request = new class {
        public int $tenantId = 1;
        public int $userId = 1;
        public string $source = AdminTerminalEnum::USER;
        public function header(string $key): ?string { return null; }
    };
    $GLOBALS['modelHubRequest'] = $request;
    Container::getInstance()->instance('request', $request);
    $db = new DbManager();
    Container::getInstance()->instance(DbManager::class, $db);
    $db->setConfig(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
    ]]]);

    $db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, point_balance REAL, delete_time INTEGER, update_time INTEGER)');
    $db->execute('CREATE TABLE la_user (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_money REAL, delete_time INTEGER, create_time INTEGER, update_time INTEGER)');
    $db->execute("CREATE TABLE la_ai_app_task (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        task_no TEXT, app_code TEXT, action_code TEXT, business_table TEXT, business_id INTEGER, status TEXT,
        progress INTEGER, request_summary TEXT, result_summary TEXT, estimated_user_price REAL,
        estimated_tenant_cost REAL, actual_user_price REAL, actual_tenant_cost REAL,
        idempotency_key TEXT UNIQUE, create_time INTEGER, update_time INTEGER, finish_time INTEGER)");
    $db->name('tenant')->insert(['id' => 1, 'sn' => 'test', 'tactics' => 0, 'point_balance' => 40]);
    $db->name('user')->insert(['id' => 1, 'tenant_id' => 1, 'user_money' => 35]);
    $db->name('tenant')->insert(['id' => 2, 'sn' => 'other', 'tactics' => 0, 'point_balance' => 50]);
    $db->name('user')->insert(['id' => 2, 'tenant_id' => 2, 'user_money' => 50]);
    $db->execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source INTEGER, source_id INTEGER,
        type INTEGER, uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
    $file = ['id'=>11, 'tenant_id'=>2, 'source_id'=>2, 'source'=>\app\common\enum\FileEnum::SOURCE_USER,
        'type'=>\app\common\enum\FileEnum::VIDEO_TYPE, 'uri'=>'clip.mp4', 'storage_scope'=>'tenant',
        'storage_engine'=>'aliyun', 'storage_domain'=>'cdn.example.test'];
    $db->name('tenant_file')->insert($file);
    $db->name('tenant_file')->insert(['id'=>12, 'tenant_id'=>1] + $file);
    $GLOBALS['modelHubEnv'] = ['model_hub.api_key'=>'fixture-key', 'model_hub.base_url'=>'https://hub.test'];
    require_once dirname(__DIR__) . '/vendor/topthink/framework/src/helper.php';
    $app = new \think\App(dirname(__DIR__));
    $app->setNamespace('app\api');
    $app->instance(DbManager::class, $db);
    $app->config->set(array_merge(
        require dirname(__DIR__) . '/config/route.php',
        require dirname(__DIR__) . '/app/api/config/route.php'
    ), 'route');
    $cachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'model-hub-route-' . bin2hex(random_bytes(8));
    $app->config->set(['default' => 'file', 'stores' => ['file' => [
        'type' => 'File', 'path' => $cachePath, 'cache_subdir' => false,
    ]]], 'cache');

    $cache = $app->cache->store();
    $token = 'model-hub-fixture';
    $cacheKey = 'token_user_' . $token;
    $sameTenantOtherToken = 'model-hub-other-user';
    $otherCacheKey = 'token_user_' . $sameTenantOtherToken;
    $cache->set($cacheKey, ['user_id' => 2, 'tenant_id' => 2, 'expire_time' => time() + 3600], 3600);
    $cache->set($otherCacheKey, ['user_id' => 3, 'tenant_id' => 2, 'expire_time' => time() + 3600], 3600);
    $dispatch = static function (
        array $body, string $token = '', string $method = 'POST', int $tenantId = 2, string $path = 'viral_remix/remixSubjectLocate',
        array $headers = [], array $query = []
    ) use ($app): \think\Response {
        $request = new \app\Request();
        $request->tenantId = $tenantId;
        $request->withServer(['REQUEST_METHOD' => $method]);
        $request->setMethod($method)->setPathinfo('api/' . $path);
        $request->withHeader($headers + ['content-type' => 'application/json', 'token' => $token]);
        $request->withGet($query);
        $request->withInput(json_encode($body, JSON_THROW_ON_ERROR));
        $GLOBALS['modelHubRequest'] = $request;
        $app->instance('request', $request);

        return (new \app\common\http\middleware\OpenGatewayMiddleware())->handle(
            $request,
            static function ($request) use ($app, $path) {
                // 多应用路由收到的是去掉 /api 前缀的相对路径。
                $request->setPathinfo($path);
                return $app->route->dispatch($request);
            }
        );
    };
    $send = static fn(array $body, string $token = '', string $method = 'POST', int $tenantId = 2,
        string $path = 'viral_remix/remixSubjectLocate', array $query = []): array =>
        json_decode($dispatch($body, $token, $method, $tenantId, $path, query: $query)->getContent(), true, 512, JSON_THROW_ON_ERROR);
    try {
        $input = ['owner_id'=>2, 'tenant_id'=>2, 'file_id'=>11, 'duration_ms'=>5000, 'subjects'=>[
            ['code'=>'人物A','description'=>'红衣女子'], ['code'=>'物品A','description'=>'包'],
            ['code'=>'场景B','description'=>'大街'], ['code'=>'人物B','description'=>'蓝衣男子'],
        ]];
        $locate = static fn($args) => $send($args, $token);
        $empty = ['locations'=>[], 'points'=>0];
        $las = static function (int $id, int $start, int $end) use ($db) {
            $db->name('ai_app_task')->insert([
                'tenant_id'=>2, 'user_id'=>2, 'business_id'=>$id,'business_table'=>'tenant_file',
                'app_code'=>'viral_remix', 'action_code'=>'remix_describe', 'status'=>'success',
                'request_summary'=>json_encode(['model'=>'las-video-prompt-reverse-pro']),
                'result_summary'=>json_encode(['items'=>[['start'=>$start, 'end'=>$end, 'prompt'=>'【人物A】（红衣女子）在【场景B】拿着【物品A】']]]),
                'idempotency_key'=>'las-'.$id.'-'.$end,
            ]);
        };
        check($send($input)['code'] !== 1, 'authentication required');
        check($send(['owner_id'=>3]+$input, $sameTenantOtherToken)['code'] === 0, 'another owner');
        check($send($input, $token, 'GET', query: $input)['code'] === 0, 'POST only');
        check($send($input, $token, tenantId:1)['code'] === 0, 'cross-tenant request');
        foreach ([['file_id'=>12], ['file_id'=>'11'], ['duration_ms'=>360001],
            ['duration_ms'=>0], ['subjects'=>[]], ['subjects'=>array_fill(0,33,$input['subjects'][0])],
            ['subjects'=>array_fill(0,2,$input['subjects'][0])], ['subjects'=>[['code'=>'人物AA','description'=>'示例']]],
            ['subjects'=>[['code'=>'人物A','description'=>' ']]],
            ['subjects'=>[['code'=>'物品A','description'=>str_repeat('甲',201)]]],
            ['source_video_url'=>'https://elsewhere.test/video']] as $change) {
            check($locate($change+$input)['code'] === 0, 'invalid input rejected');
        }
        $result = $locate($input);
        check($result['code'] === 1 && $result['data'] === $empty, 'routing/no LAS: '.json_encode($result,JSON_UNESCAPED_UNICODE));
        $las(11, 0, 5000);
        check($locate(['duration_ms'=>4999]+$input)['data'] === $empty && Hub::$count === 0, 'LAS duration');
        $a = ['code'=>'人物A', 'time'=>1.5, 'box'=>[0,10,500,800]];
        $b = ['code'=>'场景B', 'time'=>3, 'box'=>[0,0,1000,1000]];
        $item = ['code'=>'物品A']+$a;
        $GLOBALS['reply'] = json_encode(['locations'=>[
            $a+['confidence'=>0.95,'caption'=>'private text'],
            ['code'=>'场景B','time'=>3,'confidence'=>1],
            ['confidence'=>0.84]+$item, ['time'=>5,'confidence'=>1]+$item,
            ['box'=>[0,1,200,1001],'confidence'=>1]+$item,
            ['box'=>[0,1,0,500],'confidence'=>1]+$item,
            ['time'=>1.2,'code'=>'人物C','confidence'=>1]+$item,
            ['confidence'=>'0.93']+$item, $item
        ]]);
        $GLOBALS['reply'] = "```json\n".$GLOBALS['reply']."\n```";
        $overlap = null;
        Hub::$during = static function () use ($input, &$overlap) {
            $overlap = \app\common\service\model_hub\RemixSubjectService::locate(2, 2, $input);
        };
        $result = $locate($input);
        check($overlap == $empty + ['pending'=>true] && Hub::$count === 1, 'running request cannot dispatch twice');
        check($result['code'] === 1 && $result['data'] === ['locations'=>[$a,$b],'points'=>0],
            'strict output: '.json_encode($result,JSON_UNESCAPED_UNICODE));
        check(Hub::$body['model'] === 'doubao-seed-2-0-lite-260428' && Hub::$body['thinking']['type'] === 'disabled' &&
            Hub::$body['messages'][1]['content'][1]['video_url'] === ['url'=>'https://cdn.example.test/clip.mp4?Signature=temporary','fps'=>1], 'source');
        $stored = $db->name('ai_app_task')->where('action_code','remix_subject_locate')->value('result_summary');
        check(!str_contains($stored, 'private text') && !str_contains($stored, 'Signature'), 'no raw outputs');
        check($locate($input) === $result && Hub::$count === 1, 'receipt replay');
        $changed = $input;
        $changed['subjects'][0]['description'] = '其他角色';
        check($locate($changed)['data']['locations'] === [$b] && Hub::$count === 1, 'matching codes and descriptions only');
        $db->name('tenant_file')->where('id',11)->update(['delete_time'=>time()]);
        check($locate($input)['code'] === 0 && Hub::$count === 1, 'removed source cannot read cached frames');
        $db->name('tenant_file')->insert(['id'=>15, 'uri'=>'https://untrusted.test/video'] + $file);
        $las(15, 0, 5000);
        check($locate(['file_id'=>15]+$input)['data'] === $empty && Hub::$count === 1, 'external URL');
        foreach ([13=>'reject', 14=>'unknown'] as $id=>$status) {
            Hub::$status = $status;
            $db->name('tenant_file')->insert(['id'=>$id]+$file);
            $las($id,0,44000);
            $las($id,44000,88000);
            $body = ['file_id'=>$id, 'duration_ms'=>88000] + $input;
            $calls = Hub::$count;
            $first = $locate($body);
            $again = $locate($body);
            check($first['data'] === $empty && $again['data'] === $empty && Hub::$count === $calls + 1,
                'long/replay '.$status.json_encode([$first, $again, Hub::$count], JSON_UNESCAPED_UNICODE));
        }
        $states = $db->name('ai_app_task')->where('action_code','remix_subject_locate')->order('id')->column('status');
        check($states === ['success','failed','needs_review'], 'only one call per source, unknown receipts retained');
        $db->name('ai_app_task')->where(['action_code'=>'remix_subject_locate','business_id'=>14])
            ->update(['status'=>'running', 'create_time'=>time()-211]);
        check($locate($body)['data'] === $empty && Hub::$count === 3, 'stale request is neither polled nor resubmitted');
        $task = static fn(int $fileId) => $db->name('ai_app_task')
            ->where(['action_code'=>'remix_subject_locate','business_id'=>$fileId]);
        foreach ([16=>'offline_id', 17=>'offline_usage', 18=>'unavailable'] as $id=>$status) {
            Hub::$status = $status;
            $db->name('tenant_file')->insert(['id'=>$id]+$file);
            $las($id, 0, 5000);
            $body = ['file_id'=>$id]+$input;
            $calls = Hub::$count;
            check($locate($body)['data'] === $empty && $task($id)->value('status') === 'needs_review',
                'ambiguous rejection: '.$status);
            Hub::$status = 'ok';
            check($locate($body)['data'] === $empty && Hub::$count === $calls + 1, 'no retry: '.$status);
        }
        Hub::$status = 'offline';
        $db->name('tenant_file')->insert(['id'=>19]+$file);
        $las(19, 0, 5000);
        $body = ['file_id'=>19]+$input;
        $calls = Hub::$count;
        check($locate($body)['data'] === $empty && Hub::$count === $calls + 1, 'local 503');
        $rejected = $task(19)->find();
        $rejection = json_decode($rejected['result_summary'], true);
        check($rejected['status'] === 'failed' && $rejection['error_code'] === 'offline_mode'
            && $rejection['model_hub_request_id'] === '' && $rejection['usage_units'] === null, 'verified rejection');
        $task(19)->update(['create_time'=>time()-600]);
        Hub::$status = 'ok';
        check($locate(['duration_ms'=>5001]+$body)['data'] === $empty && Hub::$count === $calls + 1,
            'retry still requires matching LAS duration');
        $overlap = null;
        Hub::$during = static function () use ($body, &$overlap) {
            $overlap = \app\common\service\model_hub\RemixSubjectService::locate(2, 2, $body);
        };
        $recovered = $locate($body);
        check($overlap == $empty + ['pending'=>true] && $recovered === $result, 'one active retry after recovery');
        check($locate($body) === $recovered && Hub::$count === $calls + 2 && $task(19)->count() === 1,
            'completed retry is replayed');
        $finished = $task(19)->find();
        check($finished['id'] === $rejected['id'] && $finished['task_no'] === $rejected['task_no']
            && $finished['status'] === 'success' && json_decode($finished['result_summary'],true)['usage_units'] === 1500,
            'original task holds the single accepted receipt');

        // A complete Seed run may have descriptions but omit individual crop boxes.
        $db->name('tenant_file')->insert(['id'=>29]+$file);
        $las(29,3000,5000);
        $db->name('ai_app_task')->where(['business_id'=>29, 'action_code'=>'remix_describe'])->update([
            'request_summary'=>json_encode(['model'=>'doubao-seed-2-0-lite-260428', 'engine'=>'seed', 'duration_ms'=>5000])
        ]);
        $calls = Hub::$count;
        check($locate(['file_id'=>29, 'duration_ms'=>5001]+$input)['data'] === $empty && Hub::$count === $calls,
            'Seed supplemental location requires matching source duration');
        $seedResult = $locate(['file_id'=>29]+$input);
        check($seedResult === $result && $locate(['file_id'=>29]+$input) === $result
            && Hub::$count === $calls+1 && $task(29)->count() === 1, 'one zero-point lookup after Seed, replayed across shots');

        // The cut reviewer examines the uploaded original before any prompt or LAS task exists.
        $route = 'viral_remix/remixCutReview';
        $review = static fn(array $args) => $send($args, $token, path: $route);
        $db->name('tenant_file')->insert(['id'=>20]+$file);
        $body = ['file_id'=>20,'owner_id'=>2,'tenant_id'=>2,'duration_ms'=>66154,'candidates'=>[
            ['time'=>6000,'kind'=>'scene'], ['time'=>19200,'kind'=>'split'], ['time'=>23000,'kind'=>'scene'],
            ['time'=>28200,'kind'=>'scene'], ['time'=>33200,'kind'=>'split'], ['time'=>37000,'kind'=>'split'],
            ['time'=>47000,'kind'=>'scene'], ['time'=>57000,'kind'=>'split'], ['time'=>65000,'kind'=>'split'],
        ]];
        $count = Hub::$count;
        check($send($body, path: $route)['code'] !== 1, 'review requires authentication');
        check($send(['owner_id'=>3]+$body, $sameTenantOtherToken, path: $route)['code'] === 0, 'review owner');
        check($send($body, $token, 'GET', path: $route, query: $body)['code'] === 0, 'review POST only');
        check($send($body, $token, tenantId:1, path: $route)['code'] === 0, 'review tenant');
        foreach ([['file_id'=>12], ['file_id'=>'20'], ['duration_ms'=>360001], ['duration_ms'=>0],
            ['candidates'=>[]], ['candidates'=>array_fill(0,81,$body['candidates'][0])],
            ['candidates'=>array_fill(0,2,$body['candidates'][0])], ['candidates'=>array_reverse($body['candidates'])],
            ['candidates'=>[['time'=>66154,'kind'=>'scene']]], ['candidates'=>[['time'=>0,'kind'=>'scene']]],
            ['candidates'=>[['time'=>'500','kind'=>'scene']]], ['candidates'=>[['time'=>500,'kind'=>'flash']]],
            ['candidates'=>[['time'=>500,'kind'=>'scene','prompt'=>'unsafe']]],
            ['source_video_url'=>'https://elsewhere.test/video']] as $change) {
            check($review($change + $body)['code'] === 0, 'invalid review input');
        }
        check(Hub::$count === $count, 'no dispatch for invalid candidates');
        $decision = static fn($id,$kind,$time) => ['id'=>$id, 'kind'=>$kind, 'suggested_ms'=>$time];
        $GLOBALS['reply'] = json_encode(['decisions'=>[
            $decision(7,'flash',47000), $decision(1,'scene',6033), $decision(2,'continuous',21200),
            $decision(3,'pause',22000), $decision(4,'scene',28200), $decision(4,'flash',28200),
            $decision(5,'pause',35201), $decision(6,'unsafe',37000), $decision('8','pause',57000),
            $decision(9,'pause',66154), $decision(10,'pause',57000), $decision(-1,'scene',6000),
        ],'comment'=>'private text']);
        $during = null;
        Hub::$during = static function () use ($body, &$during) {
            $during = \app\common\service\model_hub\RemixCutReviewService::review(2, 2, $body);
        };
        $result = $review($body);
        check($during === ['status'=>'pending','decisions'=>[]], 'overlap must not resubmit');
        $kept = [
            ['time'=>6000,'kind'=>'scene','suggested'=>6033], ['time'=>19200,'kind'=>'continuous','suggested'=>21200],
            ['time'=>23000,'kind'=>'pause','suggested'=>22000], ['time'=>47000,'kind'=>'flash','suggested'=>47000],
        ];
        check($result['code'] === 1 && $result['data'] === ['status'=>'done','decisions'=>$kept], 'validated time mapping');
        $sent = Hub::$body;
        $content = $sent['messages'][1]['content'];
        check($sent['model'] === 'doubao-seed-2-0-lite-260428' && $sent['thinking']['type'] === 'disabled'
            && $sent['response_format']['json_schema']['strict'] === true
            && $content[1]['video_url'] === ['url'=>'https://cdn.example.test/clip.mp4?Signature=temporary','fps'=>1]
            && json_decode($content[0]['text'],true)['candidates'][1] === ['id'=>2,'time_ms'=>19200,'kind'=>'split'],
            'review uses the signed source, fixed model, schema and server IDs');
        $task = static fn(int $fileId) => $db->name('ai_app_task')
            ->where(['action_code'=>'remix_cut_review','business_id'=>$fileId]);
        $record = $task(20)->find();
        check($record['status'] === 'success' && json_decode($record['result_summary'], true)['usage_units'] === 1500
            && !str_contains(json_encode($record),'Signature') && !str_contains(json_encode($record),'private text'),
            'review stores receipt without URL or raw reply');
        check($review($body) === $result, 'review replays decisions');
        $changed = ['candidates'=>[['time'=>6000,'kind'=>'split'],$body['candidates'][1]]] + $body;
        check($review($changed)['data']['decisions'] === [$kept[1]], 'only replay matching candidates');
        check($review(['duration_ms'=>66155]+$body)['data']['decisions'] === [] && Hub::$count === $count + 1,
            'duration changes cannot cause a second dispatch');
        $db->name('tenant_file')->where('id',20)->update(['delete_time'=>time()]);
        check($review($body)['code'] === 0, 'no access to cached cuts after deletion');
        $empty = ['status'=>'done','decisions'=>[]];
        $db->name('tenant_file')->insert(['id'=>21, 'uri'=>'https://untrusted.test/video'] + $file);
        check($review(['file_id'=>21]+$body)['data'] === $empty && Hub::$count === $count + 1, 'external source ignored');
        foreach ([22=>'offline', 23=>'unknown', 24=>'truncated', 25=>'invalid_json', 26=>'reject', 27=>'offline_id'] as $id=>$mode) {
            $db->name('tenant_file')->insert(['id'=>$id]+$file);
            Hub::$status = $mode;
            if ($mode === 'invalid_json') $GLOBALS['reply'] = '{"decisions":[';
            $args = ['file_id'=>$id]+$body;
            $count = Hub::$count;
            check($review($args)['data'] === $empty && $review($args)['data'] === $empty && Hub::$count === $count + 1,
                'review fallback with no redispatch: '.$mode);
            $expected = in_array($mode, ['unknown','offline_id'], true) ? 'needs_review' : 'failed';
            check($task($id)->value('status') === $expected, 'review receipt: '.$mode);
        }
        $count = Hub::$count;
        $task(23)->update(['status'=>'running', 'create_time'=>time()-120]);
        check($review(['file_id'=>23]+$body)['data'] === $empty && Hub::$count === $count, 'no stale retry');
        $db->name('tenant_file')->insert(['id'=>28]+$file);
        Hub::$status = 'ok';
        $GLOBALS['reply'] = json_encode(['decisions'=>array_map(
            static fn($i) => $decision($i, 'scene', $i*4000), range(1,80)
        )]);
        $max = ['file_id'=>28, 'duration_ms'=>360000, 'candidates'=>array_map(
            static fn($i) => ['time'=>$i*4000,'kind'=>'scene'], range(1,80)
        )] + $body;
        check($review(['candidates'=>[...$max['candidates'], ['time'=>324000,'kind'=>'scene']]]+$max)['code'] === 0
            && count($review($max)['data']['decisions']) === 80 && Hub::$body['max_tokens'] <= 3200
            && Hub::$count === $count + 1, 'a six-minute original fits one bounded semantic review');

        // One semantic pass reads the successful batches from the same user's imported video.
        $route = 'viral_remix/remixStoryNormalize';
        $calls = Hub::$count;
        $normalize = static fn(array $args) => $send($args, $token, path: $route);
        $db->name('tenant_file')->insert(['id'=>30]+$file);
        $describe = static function (array $items, array $extra = [], array $scope = []) use ($db): int {
            $shots = array_map(static fn($item) => ['start'=>$item['start'], 'end'=>$item['end']], $items);
            return (int)$db->name('ai_app_task')->insertGetId($scope + [
                'tenant_id'=>2, 'user_id'=>2, 'business_id'=>30, 'business_table'=>'tenant_file',
                'app_code'=>'viral_remix', 'action_code'=>'remix_describe', 'status'=>'success',
                'request_summary'=>json_encode($extra + ['model'=>'las-video-prompt-reverse-pro', 'shots'=>$shots]),
                'result_summary'=>json_encode(['items'=>$items, 'receipt'=>'private-receipt']),
            ]);
        };
        $seed = ['engine'=>'seed', 'model'=>'doubao-seed-2-0-lite-260428', 'duration_ms'=>360000];
        $first = ['start'=>0,'end'=>10000,'prompt'=>'【人物A】手捧【物品A】（黄皮小土豆）'];
        $last = ['start'=>350000,'end'=>360000,'prompt'=>'说话人1拿着裂开的土豆'];
        // Later shots may be older cached tasks. Locked shots can leave a gap.
        $b = $describe([$last]);
        $a = $describe([$first+['brief'=>'legacy']], ['output_template'=>'private-template']);
        $seedB = $describe([$last], $seed);
        $seedA = $describe([$first], $seed);
        $body = ['owner_id'=>2, 'tenant_id'=>2, 'file_id'=>30, 'task_ids'=>[$a, $b]];
        $fallback = ['status'=>'fallback','mapping'=>[],'points'=>0];
        check($send($body, path: $route)['code'] !== 1, 'semantic auth');
        check($send($body, $token, 'GET', path: $route, query: $body)['code'] === 0, 'semantic POST');
        check($send($body, $token, tenantId:1, path:$route)['code'] === 0, 'semantic tenant');
        foreach ([['owner_id'=>3], ['file_id'=>'30'], ['file_id'=>12], ['source_video_url'=>'https://example.org'],
            ['prompt'=>'unsafe'], ['items'=>[$first]], ['instructions'=>'unsafe'], ['task_ids'=>[]],
            ['task_ids'=>range(1,129)], ['task_ids'=>[$a,$a]], ['task_ids'=>[(string)$a]],
            ['task_ids'=>['id'=>$a]], ['task_ids'=>[0]], ['task_ids'=>[999999]],
            ['task_ids'=>[$b,$a]], ['task_ids'=>[$a,$seedB]], ['task_ids'=>[$a,$describe([$first])]],
            ['task_ids'=>[$describe([$first],['duration_ms'=>60000]+$seed),$seedB]],
            ['task_ids'=>[$describe([$first],['model'=>'other'])]],
            ['task_ids'=>[$describe([$first],['shots'=>[['start'=>0,'end'=>5000]]])]],
            ['task_ids'=>[$describe([['prompt'=>'  ']+$first])]],
            ['task_ids'=>[$describe([['end'=>360001]+$last])]]] as $change) {
            check($normalize($change + $body)['code'] === 0, 'invalid semantic input '.json_encode($change));
        }
        foreach ([['user_id'=>3],['tenant_id'=>1],['business_id'=>20],['business_table'=>'other'],
            ['app_code'=>'other'],['action_code'=>'remix_subject_locate'],['status'=>'running'],['status'=>'failed']] as $scope) {
            check($normalize(['task_ids'=>[$describe([$first], [], $scope)]]+$body)['code'] === 0, 'task scope');
        }
        $external = $describe([$first], [], ['business_id'=>15]);
        check($normalize(['file_id'=>15,'task_ids'=>[$external]]+$body)['data'] === $fallback && Hub::$count === $calls,
            'no dispatch for invalid input or external source');

        $mention = ['anchor'=>'裂开的土豆','word'=>'土豆','code'=>'物品A'];
        $speaker = ['id'=>1,'code'=>'人物A'];
        $mapping = [['start'=>$last['start'], 'end'=>$last['end'], 'codes'=>[], 'mentions'=>[$mention], 'speakers'=>[$speaker]]];
        $GLOBALS['reply'] = json_encode(['codes'=>[],
            'mentions'=>[['shot'=>2, 'confidence'=>0.99]+$mention, ['shot'=>2,'confidence'=>0.2]+$mention],
            'speakers'=>[['shot'=>2, 'confidence'=>0.98]+$speaker], 'note'=>'private details']);
        $during = null;
        Hub::$during = static function () use (&$during, $body, $db) {
            check(!$db->connect()->getPdo()->inTransaction(), 'semantic call after transaction commit');
            $during = RemixSemanticService::normalize(2, 2, $body);
        };
        $original = $db->name('ai_app_task')->where('id',$a)->find();
        $record = static fn() => $db->name('ai_app_task')->where('action_code','remix_story_normalize')->order('id','desc')->find();
        $response = $normalize($body);
        check($during === ['status'=>'pending','mapping'=>[],'points'=>0], 'concurrent semantic request');
        check($response['data'] === ['status'=>'done','mapping'=>$mapping,'points'=>0]
            && $normalize($body) === $response && Hub::$count === $calls+1, 'replay one ordered full-film pass');
        $sent = Hub::$body;
        check($sent['model'] === $seed['model'] && is_string($sent['messages'][1]['content'])
            && json_decode($sent['messages'][1]['content'],true) === ['shots'=>[['id'=>1]+$first,['id'=>2]+$last]]
            && !str_contains(json_encode($sent),'private-'), 'only ordered stored prompts are sent to Seed');
        check($db->name('ai_app_task')->where('id',$a)->find() === $original, 'original task unchanged');
        $saved = $record();
        $result = json_decode($saved['result_summary'],true);
        check($result['usage_units'] === 1500 && $result['model_hub_request_id'] === 'req_pass'
            && $result['mapping'] === $mapping && !isset($result['reply']) && !str_contains($saved['result_summary'],'private details')
            && json_decode($saved['request_summary'],true) === ['model'=>$seed['model'],'task_ids'=>[$a,$b]]
            && (float)$saved['actual_user_price'] === 0.0 && (float)$saved['actual_tenant_cost'] === 0.0,
            'usage and validated mapping only, no second copy of scripts or wallet charge');
        $GLOBALS['reply'] = '{"codes":[],"mentions":[],"speakers":[]}';
        $seedBody = ['task_ids'=>[$seedA,$seedB]]+$body;
        check($normalize($seedBody)['data'] === ['status'=>'done','mapping'=>[],'points'=>0]
            && Hub::$count === $calls+2 && Hub::$body === $sent, 'separate Seed group');
        $retry = ['task_ids'=>[$describe([$first])]]+$body;
        Hub::$status = 'offline';
        check($normalize($retry)['data'] === $fallback && Hub::$count === $calls+3, 'offline rejection returns immediately');
        $refused = $record();
        check($refused['status'] === 'failed' && json_decode($refused['result_summary'],true)['offline_rejection'] === true,
            'only a confirmed pre-dispatch refusal allows recovery');
        Hub::$status = 'ok';
        $during = null;
        Hub::$during = static function () use (&$during, $retry) {
            $during = RemixSemanticService::normalize(2, 2, $retry);
        };
        check($normalize($retry)['data']['status'] === 'done' && $during['status'] === 'pending'
            && $normalize($retry)['data']['status'] === 'done' && $record()['id'] === $refused['id']
            && Hub::$count === $calls+4, 'offline recovery claims the original row once');
        $shots = array_map(static fn(int $n) =>
            ['start'=>$n*1000, 'end'=>($n+1)*1000, 'prompt'=>'镜头'.$n], range(0,359));
        $ids = array_map(static fn($batch) => $describe($batch, $seed), array_chunk($shots, 4));
        check($normalize(['task_ids'=>$ids]+$body)['data']['status'] === 'done' && Hub::$count === $calls+5
            && count(json_decode(Hub::$body['messages'][1]['content'],true)['shots']) === 360,
            'six minutes of Seed batches use one full-film pass');
        foreach (['unknown','unavailable','offline_id','offline_usage','reject','truncated','invalid'] as $mode) {
            Hub::$status = $mode;
            if ($mode === 'invalid') $GLOBALS['reply'] = '{"codes":[';
            $args = ['task_ids'=>[$describe([$first])]]+$body;
            $before = Hub::$count;
            check($normalize($args)['data'] === $fallback && $normalize($args)['data'] === $fallback
                && Hub::$count === $before + 1, 'semantic fallback with no redispatch: '.$mode);
            $saved = $record();
            $ambiguous = in_array($mode,['unknown','unavailable','offline_id','offline_usage'],true);
            check($saved['status'] === ($ambiguous ? 'needs_review' : 'failed')
                && !isset(json_decode($saved['result_summary'],true)['mapping'])
                && !str_contains($saved['result_summary'],'private details'), 'semantic failure evidence: '.$mode);
        }
        $before = Hub::$count;
        $db->name('ai_app_task')->where('id',$saved['id'])->update(['status'=>'running','update_time'=>time()-180]);
        check($normalize($args)['data'] === $fallback && Hub::$count === $before, 'stale claim never resubmitted');
        $db->name('tenant_file')->where('id',30)->update(['delete_time'=>time()]);
        check($normalize($body)['code'] === 0, 'removed video cannot replay mappings');
        check((float)$db->name('user')->where('id',2)->value('user_money') === 50.0 &&
            (float)$db->name('tenant')->where('id',2)->value('point_balance') === 50.0, 'wallet untouched');
    } finally {
        $cache->clear();
        if (is_dir($cachePath)) rmdir($cachePath);
    }
    echo "PASS remix subject routing, ownership, validation, platform payment, replay and timeout\n";
    echo "PASS semantic cut review routing, validation, duplicate protection, fallback and zero wallet cost\n";
    echo "PASS full-film semantic routing, task ownership, ordered LAS/Seed batches, replay and zero wallet cost\n";
}
