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
            check(!$options['follow_redirects'] && $options['timeout'] === 180, 'single bounded request');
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
            return (object)['status_code'=>200, 'headers'=>['x-model-hub-usage-source'=>'upstream'],
                'body'=>json_encode(['choices'=>[['message'=>['content'=>$GLOBALS['reply']]]],
                    'usage'=>['prompt_tokens'=>$usage-100, 'completion_tokens'=>100, 'total_tokens'=>$usage]])];
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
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
        check((float)$db->name('user')->where('id',2)->value('user_money') === 50.0 &&
            (float)$db->name('tenant')->where('id',2)->value('point_balance') === 50.0, 'wallet untouched');
    } finally {
        $cache->clear();
        if (is_dir($cachePath)) rmdir($cachePath);
    }
    echo "PASS remix subject routing, ownership, validation, platform payment, replay and timeout\n";
}
