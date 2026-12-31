<?php
declare(strict_types=1);

// php -d extension=pdo_sqlite tests/viral-remix-las-wallet.php
// Real storyboard service, wallet, ledger and worker. No network or persistent storage.
namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';

    function request(): object { return $GLOBALS['lasRequest']; }
    function env($key, $default = null) {
        return ['model_hub.base_url'=>'https://hub.test', 'model_hub.api_key'=>'offline-test'][$key] ?? $default;
    }
    function config($key, $default = null) { return $key === 'mns.environment' ? 'development' : $default; }
    function generate_sn(...$unused): string { return bin2hex(random_bytes(10)); }
    function check(bool $ok, string $message): void {
        if (!$ok) throw new LogicException($message);
    }
    function reject(callable $action, string $message): void {
        try { $action(); } catch (InvalidArgumentException | RuntimeException $error) {
            if ($error instanceof InvalidArgumentException || str_contains($error->getMessage(), '不足')) return;
            throw $error;
        }
        throw new LogicException($message);
    }
}

namespace app\common\service\point_alert {
    final class AlertService { public static function touch(int $tenant, int $user = 0): void {} }
}
namespace app\common\service {
    final class FileService {
        public static function getFileUrlByStorage($uri, ...$unused): string {
            return 'https://cdn.test/'.$uri.'?Signature=temporary';
        }
    }
}

namespace WpOrg\Requests {
    final class Requests
    {
        private const BASE = 'https://hub.test/v1/';
        private const MODEL = 'las-video-prompt-reverse-pro';
        private static array $byKey = [];
        public static int $submitStatus = 202;
        public static bool $lookupPending = false;
        public static bool $fractionalQuote = false;
        public static array $quoteOverride = [];
        public static ?int $tokens = 891;
        public static ?bool $complete = null;
        public static array $posted = [], $status = [], $bills = [], $lookups = [], $reads = [];
        public static array $seedPosts = [];
        public static string $seedMode = 'ok';
        public static $onSeed;

        private static function reply(int $http, array $body): Response
        {
            $r = new Response();
            $r->status_code = $http;
            $r->body = json_encode($body, JSON_THROW_ON_ERROR);
            return $r;
        }

        public static function post(string $url, array $headers, string $json, array $options): Response
        {
            $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if ($url === self::BASE.'chat/completions') {
                check($body['model'] === 'doubao-seed-2-0-lite-260428' && $headers['X-Model-Hub-Provider'] === 'ark',
                    'Unexpected Seed request');
                self::$seedPosts[] = wallet(request()->tenantId);
                if (self::$onSeed) (self::$onSeed)();
                if (self::$seedMode === 'timeout') throw new \RuntimeException('Lost Seed response');
                $r = self::reply(200, [
                    'choices'=>[['finish_reason'=>'stop', 'message'=>['content'=>self::$seedMode === 'bad'
                        ? '{' : '{"items":[{"id":1,"prompt":"跟拍"}]}']]],
                    'usage'=>['prompt_tokens'=>100,'completion_tokens'=>50,'total_tokens'=>150],
                ]);
                $r->headers['x-request-id'] = 'req_seed_'.count(self::$seedPosts);
                $r->headers['x-model-hub-usage-source'] = 'upstream';
                return $r;
            }
            check($body['model'] === self::MODEL && $headers['X-Model-Hub-Provider'] === 'las', 'Unexpected model');
            if ($url === self::BASE.'billing/quote') {
                check($body['capability'] === 'video_prompt', 'Unexpected capability');
                $count = $body['segment_count'];
                check(is_int($count) && $count > 0 && $count <= 24, 'Invalid segment count');
                $tokens = $count * 1000;
                return self::reply(200, self::$quoteOverride + [
                    'provider'=>'las', 'sku_id'=>'las-pro', 'price_version'=>self::$fractionalQuote ? 5 : 4,
                    'billing_mode'=>'token_usage', 'estimated_tokens'=>$tokens,
                    'reserved_amount_nano'=>(string)(self::$fractionalQuote ? $tokens * 60_000 + 1 : $tokens * 6_000_000),
                ]);
            }
            check($url === self::BASE.'video-prompts', 'Unexpected POST');
            $key = $headers['Idempotency-Key'];
            check($key !== '', 'Missing idempotency key');
            $id = 'req_las_'.(count(self::$posted) + 1);
            self::$posted[$id] = ['key'=>$key, 'balance'=>wallet(request()->tenantId),
                'segments'=>array_column($body['storyboard_segments'], 'segment_id')];
            self::$byKey[$key] = $id;
            if (self::$submitStatus === 0) throw new \RuntimeException('Connection lost after acceptance');
            if (self::$submitStatus === 503) return self::reply(503, ['error'=>['code'=>'las_not_configured']]);
            if (self::$submitStatus !== 202) return self::reply(self::$submitStatus, ['error'=>['code'=>'rejected']]);
            return self::reply(202, ['model'=>self::MODEL, 'id'=>$id, 'status'=>'running']);
        }

        public static function get(string $url, array $headers, array $options): Response
        {
            $id = basename($url);
            if ($url === self::BASE.'billing/charges/'.$id) {
                self::$reads[] = $id;
                return self::reply(200, (self::$bills[$id] ?? ['status'=>'needs_review', 'reason'=>'awaiting_las_bill'])
                    + ['id'=>$id, 'request_id'=>$id]);
            }
            if ($url === self::BASE.'video-prompts/by-key') {
                $key = $headers['Idempotency-Key'] ?? '';
                self::$lookups[] = $key;
                if (self::$lookupPending || !isset(self::$byKey[$key])) return self::reply(404, []);
                $id = self::$byKey[$key];
            } else {
                check($url === self::BASE.'video-prompts/'.$id && isset(self::$posted[$id]), 'Unexpected GET');
            }
            $state = self::$status[$id] ?? 'running';
            return self::reply(200, ['model'=>self::MODEL, 'id'=>$id, 'status'=>$state, 'data'=>[
                'items'=>array_map(fn($segment)=>['segment_id'=>$segment, 'prompt'=>'镜头平移'],
                    self::$posted[$id]['segments'] ?? ['s0-10000']),
                'usage'=>['total_tokens'=>self::$tokens] + (self::$complete === null ? [] : ['complete'=>self::$complete]),
            ]]);
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\enum\FileEnum;
    use app\common\model\ai\AiAppTask;
    use app\common\model\ai\ModelHubCall;
    use app\common\service\model_hub\RemixLasBilling;
    use app\common\service\model_hub\RemixSeedBilling;
    use app\common\service\model_hub\RemixStoryboardService as Story;
    use think\Container;
    use think\DbManager;
    use think\facade\Db;
    use WpOrg\Requests\Requests as Hub;

    $GLOBALS['lasRequest'] = new class {
        public ?int $tenantId = null, $userId = null;
        public ?string $source = null;
        public function header(string $key): ?string { return null; }
    };
    Container::getInstance()->instance('request', request());
    $db = new DbManager();
    Container::getInstance()->instance(DbManager::class, $db);
    $db->setConfig(['default'=>'test', 'connections'=>['test'=>[
        'type'=>'sqlite', 'database'=>':memory:', 'prefix'=>'la_', 'fields_strict'=>true,
    ]]]);
    foreach ([
        'tenant'=>'sn TEXT, tactics INTEGER, point_balance REAL, delete_time INTEGER, update_time INTEGER',
        'user'=>'tenant_id INTEGER, user_money REAL, delete_time INTEGER, create_time INTEGER, update_time INTEGER',
        'tenant_config'=>'tenant_id INTEGER, type TEXT, name TEXT, value TEXT',
        'tenant_point_bucket'=>'tenant_id INTEGER, status INTEGER, expire_time INTEGER, remaining_points REAL',
        'tenant_point_log'=>'tenant_id INTEGER, sn TEXT, change_type TEXT, action INTEGER, change_amount REAL,
            left_amount REAL, source_sn TEXT, remark TEXT, extra TEXT, create_time INTEGER, update_time INTEGER',
        'user_account_log'=>'tenant_id INTEGER, user_id INTEGER, sn TEXT, change_object INTEGER, change_type INTEGER,
            action INTEGER, change_amount REAL, left_amount REAL, source_sn TEXT, remark TEXT, extra TEXT,
            delete_time INTEGER, create_time INTEGER, update_time INTEGER',
        'tenant_file'=>'tenant_id INTEGER, source INTEGER, source_id INTEGER, type INTEGER, uri TEXT,
            storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER',
        'ai_app_task'=>'tenant_id INTEGER, user_id INTEGER, app_code TEXT, action_code TEXT, business_table TEXT,
            business_id INTEGER, idempotency_key TEXT UNIQUE, task_no TEXT, status TEXT, progress INTEGER,
            estimated_tenant_cost REAL, estimated_user_price REAL, actual_tenant_cost REAL, actual_user_price REAL,
            request_summary TEXT, result_summary TEXT, create_time INTEGER, update_time INTEGER, finish_time INTEGER',
        'model_hub_call'=>"tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL, call_key TEXT NOT NULL UNIQUE,
            request_hash TEXT NOT NULL, capability TEXT NOT NULL, model TEXT NOT NULL, unit_price REAL NOT NULL,
            estimated_units INTEGER NOT NULL, reserved_points REAL NOT NULL, actual_units INTEGER,
            charged_points REAL NOT NULL DEFAULT 0, status TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '',
            result TEXT, create_time INTEGER, update_time INTEGER",
    ] as $table=>$columns) {
        Db::execute("CREATE TABLE la_$table (id INTEGER PRIMARY KEY, $columns)");
    }
    foreach ([1=>[3000,2500], 2=>[1800,1600], 3=>[900,599], 4=>[599,900]] as $tenant=>[$cost,$price]) {
        Db::name('tenant')->insert(['id'=>$tenant, 'sn'=>'t'.$tenant, 'tactics'=>0, 'point_balance'=>$cost]);
        Db::name('user')->insert(['id'=>10+$tenant, 'tenant_id'=>$tenant, 'user_money'=>$price]);
        Db::name('tenant_file')->insert(['id'=>100+$tenant, 'type'=>FileEnum::VIDEO_TYPE, 'source'=>FileEnum::SOURCE_USER,
            'tenant_id'=>$tenant, 'source_id'=>10+$tenant, 'uri'=>'clip.mp4', 'storage_scope'=>'platform',
            'storage_engine'=>'aliyun', 'storage_domain'=>'cdn.test']);
    }

    function login(int $tenant): void {
        request()->tenantId = $tenant;
        request()->userId = 10+$tenant;
        request()->source = AdminTerminalEnum::USER;
    }
    function wallet(int $tenant): array {
        return [(float)Db::name('tenant')->where('id', $tenant)->value('point_balance'),
            (float)Db::name('user')->where('id', 10+$tenant)->value('user_money')];
    }
    function order(int $tenant, string $template): array {
        login($tenant);
        $before = wallet($tenant);
        $body = ['engine'=>'las', 'duration_ms'=>10000, 'output_template'=>$template, 'shots'=>[['start'=>0,'end'=>10000]]];
        $price = Story::quote($tenant, 10+$tenant, 100+$tenant, $body);
        check($price['status'] === 'ready' && (float)$price['reserved_fen'] === 600.0 && wallet($tenant) === $before,
            '询价返回 600 点但不扣余额');
        return $body + ['quote_key'=>$price['quote_key'], 'wallet_version'=>1];
    }
    function bill(int $taskId): ModelHubCall {
        $task = AiAppTask::where('id', $taskId)->findOrFail();
        check((float)$task['estimated_tenant_cost'] === 600.0 && (float)$task['estimated_user_price'] === 600.0,
            '任务中保存用户和租户的预占金额');
        $call = ModelHubCall::where('id', $task['request_summary']['model_hub_call_id'])->findOrFail();
        check($call['capability'] === 'video_prompt' && (float)$call['reserved_points'] === 600.0
            && (int)$call['user_id'] === request()->userId, '反推任务绑定对应用户的调用单');
        return $call;
    }
    function checkActual(int $taskId, float $points): void {
        $task = AiAppTask::where('id', $taskId)->findOrFail();
        check($task['actual_user_price'] !== null && $task['actual_tenant_cost'] !== null
            && (float)$task['actual_user_price'] === $points && (float)$task['actual_tenant_cost'] === $points,
            '业务单与用户、租户实际结算金额一致');
    }
    function logCounts(): array {
        return [Db::name('tenant_point_log')->count(), Db::name('user_account_log')->count()];
    }
    function tick(int $callId): void {
        $tenant = request()->tenantId;
        Db::name('model_hub_call')->where('id', $callId)->update(['update_time'=>time()-3600]);
        request()->tenantId = request()->userId = request()->source = null;
        RemixLasBilling::work();
        check(request()->tenantId === null && request()->userId === null && request()->source === null, '后台核账恢复上下文');
        login($tenant);
    }

    foreach ([3,4] as $t) {
        $before = wallet($t);
        $body = order($t, '资金不足');
        reject(fn()=>Story::describe($t, 10+$t, 100+$t, $body), '租户或用户余额不足不能提交');
        check(wallet($t) === $before && !Hub::$posted && !Db::name('model_hub_call')->count()
            && !Db::name('ai_app_task')->count() && !Db::name('tenant_point_log')->count()
            && !Db::name('user_account_log')->count(), '调用单、任务及两侧流水一并回滚');
    }

    // An in-flight LAS job from before wallet integration has a receipt but no wallet call.
    login(1);
    $owner = ['tenant_id'=>1, 'user_id'=>11, 'app_code'=>'viral_remix', 'action_code'=>'remix_describe',
        'business_table'=>'tenant_file', 'business_id'=>101];
    $legacy = ['model'=>'las-video-prompt-reverse-pro', 'shots'=>[['start'=>0, 'end'=>10000]],
        'prompt_profile'=>'general', 'output_template'=>'历史脚本'];
    $legacyBody = ['engine'=>'las', 'duration_ms'=>10000] + $legacy;
    $legacyTask = AiAppTask::create($owner + [
        'task_no'=>'RMS000', 'status'=>'running', 'estimated_tenant_cost'=>0, 'estimated_user_price'=>0,
        'actual_user_price'=>0, 'actual_tenant_cost'=>0, 'update_time'=>time()-3600,
        'request_summary'=>$legacy + ['attempt'=>str_repeat('0', 32), 'reserved_fen'=>600],
        'result_summary'=>['receipt'=>'req_pre_wallet'],
        'idempotency_key'=>sha1(json_encode([$owner, $legacy], JSON_THROW_ON_ERROR)),
    ]);
    Hub::$posted['req_pre_wallet'] = ['key'=>'las-'.str_repeat('0', 32)];
    Hub::$status['req_pre_wallet'] = 'completed';
    $legacyId = (int)$legacyTask['id'];
    check(Story::quote(1,11,101,$legacyBody)['task_id'] === $legacyId, '历史处理中任务不重新报价');
    $legacyDone = Story::status(1,11,101,$legacyId);
    check($legacyDone['status'] === 'done' && Story::describe(1,11,101,$legacyBody) === $legacyDone
        && Story::quote(1,11,101,$legacyBody) === $legacyDone, '历史脚本可正常查回和复用');
    RemixLasBilling::work();
    check(count(Hub::$posted) === 1 && !Hub::$reads && !Hub::$lookups && !Db::name('model_hub_call')->count()
        && logCounts() === [0,0] && wallet(1) === [3000.0,2500.0], '历史任务不补建调用单，不追扣钱包');
    checkActual($legacyId, 0.0);
    unset(Hub::$posted['req_pre_wallet']);

    $body = order(1, '反推');
    foreach ([['billing_mode'=>'upstream_bill_review'], ['billing_mode'=>'per_request'],
        ['estimated_tokens'=>null], ['estimated_tokens'=>0], ['estimated_tokens'=>-1],
        ['estimated_tokens'=>'1000'], ['estimated_tokens'=>1.5]] as $invalid) {
        Hub::$quoteOverride = $invalid;
        foreach (['quote', 'describe'] as $method) {
            try {
                Story::$method(1,11,101,$body);
                throw new LogicException('LAS 询价和确认均应拒绝非 Token 报价及无效预估用量');
            } catch (RuntimeException $error) {
                check($error->getMessage() === 'Model Hub 未返回有效报价', '应在校验网关报价时拒绝');
            }
        }
        check(!Hub::$posted && logCounts() === [0,0] && !Db::name('model_hub_call')->count()
            && Db::name('ai_app_task')->count() === 1 && wallet(1) === [3000.0,2500.0],
            '无效报价不得创建任务、预占或派单');
    }
    Hub::$quoteOverride = [];
    $oldClient = $body;
    unset($oldClient['wallet_version']);
    foreach ([$oldClient, ['wallet_version'=>'1']+$body, ['wallet_version'=>0]+$body] as $outdated) {
        reject(fn()=>Story::describe(1,11,101,$outdated), '未经钱包收费确认的客户端不能派单');
        check(!Hub::$posted && logCounts() === [0,0] && !Db::name('model_hub_call')->count()
            && Db::name('ai_app_task')->count() === 1 && wallet(1) === [3000.0,2500.0],
            '旧客户端提交不能新建任务、预占算力或派单');
    }
    $pending = Story::describe(1, 11, 101, $body);
    $task = $pending['task_id'];
    $call = bill($task);
    check((int)$call['estimated_units'] === 1000, '按网关预估 Token 数预占');
    // Simulate a job reserved before the switch. Retries and its late bill must bypass new-quote validation.
    $legacyResult = $call['result'];
    $legacyResult['billing_quote']['billing_mode'] = 'upstream_bill_review';
    unset($legacyResult['billing_quote']['estimated_tokens']);
    $call->save(['result'=>$legacyResult, 'estimated_units'=>1]);
    Hub::$quoteOverride = ['billing_mode'=>'upstream_bill_review'];
    $id = array_key_last(Hub::$posted);
    check(Hub::$posted[$id]['balance'] === [2400.0,1900.0], '派单前已从两侧钱包各预占 600 点');
    check(Story::describe(1,11,101,$body) === $pending && Story::quote(1,11,101,$body) === $pending
        && Story::describe(1,11,101,$oldClient) === $pending
        && count(Hub::$posted) === 1 && wallet(1) === [2400.0,1900.0], '进行中任务不重复预占或派单');
    Hub::$status[$id] = 'completed';
    $done = Story::status(1,11,101,$task);
    check($done['status'] === 'done' && $done['total_tokens'] === 891 && !isset($done['charged_fen'])
        && bill($task)['status'] === 'needs_review'
        && wallet(1) === [2400.0,1900.0], '成功结果可用，汇总 token 不用于提前结算');
    tick($call['id']);
    check(in_array($id, Hub::$reads, true) && wallet(1) === [2400.0,1900.0], '网关账单待核对时保留预占');
    foreach (['id','request_id'] as $field) {
        Hub::$bills[$id] = [$field=>'req_other', 'status'=>'released', 'charged_amount_nano'=>'0'];
        tick($call['id']);
        check(bill($task)['status'] === 'needs_review' && wallet(1) === [2400.0,1900.0]
            && logCounts() === [1,1], '账单编号不符时不得释放预占');
    }
    login(2);
    reject(fn()=>Story::status(2,12,102,$task), '跨租户不能读取任务');
    check(!ModelHubCall::where('id',$call['id'])->find(), '跨租户不可见调用单');
    Hub::$bills[$id] = ['status'=>'settled','charged_amount_nano'=>'1256450000', 'usage'=>['total_tokens'=>891]];
    tick($call['id']);
    check(wallet(2) === [1800.0,1600.0] && wallet(1) === [2874.35,2374.35], '125.645 点按 125.65 结算，只退给原租户和用户');
    login(1);
    check(bill($task)['status'] === 'settled' && (float)bill($task)['charged_points'] === 125.65
        && (int)bill($task)['actual_units'] === 891 && Story::status(1,11,101,$task)['charged_fen'] === 125.65,
        '后台补账将真实 Token 和算力入账，并可通过缓存脚本读取');
    checkActual($task, 125.65);
    $reads = Hub::$reads;
    tick($call['id']);
    check(Story::describe(1,11,101,$body)['status'] === 'done' && count(Hub::$posted) === 1
        && wallet(1) === [2874.35,2374.35] && Hub::$reads === $reads && logCounts() === [2,2],
        '终态查询和后台重跑均幂等');
    Hub::$quoteOverride = [];

    foreach ([400,402,503] as $http) {
        Hub::$submitStatus = $http;
        $body = order(1, '明确拒绝'.$http);
        $count = count(Hub::$posted);
        reject(fn()=>Story::describe(1,11,101,$body), '明确拒绝应返回错误');
        check(count(Hub::$posted) === $count+1 && wallet(1) === [2874.35,2374.35]
            && ModelHubCall::order('id','desc')->find()['status'] === 'refunded',
            '上游明确拒绝应立即退还双方余额');
    }
    Hub::$submitStatus = 202;
    $body = order(2, '反推');
    $task = Story::describe(2,12,102,$body)['task_id'];
    $id = array_key_last(Hub::$posted);
    Hub::$status[$id] = 'failed';
    reject(fn()=>Story::status(2,12,102,$task), '受理后失败应返回错误');
    check(wallet(2) === [1200.0,1000.0], '受理后失败仍等待上游账单');
    Hub::$bills[$id] = ['status'=>'released','charged_amount_nano'=>'0'];
    tick(bill($task)['id']);
    check(wallet(2) === [1800.0,1600.0] && bill($task)['status'] === 'refunded', '上游确认未收费后释放');
    checkActual($task, 0.0);
    $releasedLogs = logCounts();
    tick(bill($task)['id']);
    check(logCounts() === $releasedLogs && wallet(2) === [1800.0,1600.0], '已释放账单不可重复退款');

    Hub::$submitStatus = 0;
    $body = order(2, '超时');
    $count = count(Hub::$posted);
    try { Story::describe(2,12,102,$body); } catch (InvalidArgumentException) {}
    $id = array_key_last(Hub::$posted);
    $task = AiAppTask::where('tenant_id',2)->order('id','desc')->findOrFail()['id'];
    $callId = bill($task)['id'];
    check(wallet(2) === [1200.0,1000.0], '回执超时不得提前解冻');
    Hub::$lookupPending = true;
    tick($callId);
    check(Hub::$lookups === [Hub::$posted[$id]['key']] && wallet(2) === [1200.0,1000.0]
        && bill($task)['status'] === 'needs_review' && bill($task)['reason'] === 'receipt_missing'
        && count(Hub::$posted) === $count+1, '查回暂缺时保留预占且不重新提交');
    tick($callId);
    check(Hub::$lookups === array_fill(0, 2, Hub::$posted[$id]['key']) && wallet(2) === [1200.0,1000.0],
        '回执待核对时继续按原幂等键查回');
    Hub::$lookupPending = false;
    Hub::$status[$id] = 'completed';
    tick($callId);
    check(in_array(Hub::$posted[$id]['key'], Hub::$lookups, true) && Story::status(2,12,102,$task)['status'] === 'done'
        && count(Hub::$posted) === $count+1, '按原幂等键找回丢失回执，无二次派单');
    Hub::$bills[$id] = ['status'=>'settled','charged_amount_nano'=>'7250000000'];
    tick($callId);
    check(wallet(2) === [1075.0,875.0] && (float)bill($task)['charged_points'] === 725.0
        && wallet(1) === [2874.35,2374.35], '超出预占时只补扣 125 点');
    checkActual($task, 725.0);

    // An accepted LAS task may incur a charge even if it returns no usable result.
    Hub::$submitStatus = 202;
    $body = order(2, '上游已受理但失败');
    $task = Story::describe(2,12,102,$body)['task_id'];
    $id = array_key_last(Hub::$posted);
    Hub::$status[$id] = 'failed';
    reject(fn()=>Story::status(2,12,102,$task), '分镜失败应返回错误');
    Hub::$bills[$id] = ['status'=>'settled','charged_amount_nano'=>'9000000000'];
    $callId = bill($task)['id'];
    tick($callId);
    check(wallet(2) === [475.0,275.0] && bill($task)['reason'] === 'settlement_failed',
        '用户余额不足以补扣时，租户补扣回滚，保留双方原预占和真实账单');
    Db::name('user')->where('id',12)->update(['user_money'=>375]);
    unset(Hub::$bills[$id]);
    tick($callId);
    check(wallet(2) === [175.0,75.0] && (float)bill($task)['charged_points'] === 900.0,
        '用户充值后按已留存的失败任务账单补扣，不能因分镜失败而全额退款');
    checkActual($task, 900.0);
    $settledLogs = logCounts();
    tick($callId);
    check(logCounts() === $settledLogs && wallet(2) === [175.0,75.0], '已结算账单不可重复补扣');

    // The client polls the script independently of the worker reconciling its charge.
    foreach ([[false,'settled'], [false,'released'], [true,'settled'], [true,'released']] as [$billFirst, $outcome]) {
        $template = ($billFirst ? '先核账' : '先查脚本').$outcome;
        $body = order(1, $template);
        $pending = Story::describe(1,11,101,$body);
        $task = $pending['task_id'];
        $id = array_key_last(Hub::$posted);
        $count = count(Hub::$posted);
        $callId = bill($task)['id'];
        $held = wallet(1);
        $points = $outcome === 'settled' ? 100.0 : 0.0;
        $invoice = ['status'=>$outcome, 'charged_amount_nano'=>$points ? '1000000000' : '0'];
        if ($billFirst) {
            Hub::$bills[$id] = $invoice;
            tick($callId);
            checkActual($task, $points);
            check(Story::quote(1,11,101,$body) === $pending, '只有最终账单时仍需等待脚本');
        }
        Hub::$status[$id] = 'unknown';
        reject(fn()=>Story::status(1,11,101,$task), '网关无脚本时应明确提示');
        if (!$billFirst) {
            tick($callId);
            $waiting = AiAppTask::where('id',$task)->findOrFail();
            check($waiting['status'] === 'running' && !empty($waiting['result_summary']['gateway_unknown'])
                && Story::describe(1,11,101,$body) === $pending && count(Hub::$posted) === $count
                && wallet(1) === $held, '脚本结果不明且账单未到时保留预占，禁止重复派单');
            Hub::$bills[$id] = $invoice;
            tick($callId);
        }
        $closed = AiAppTask::where('id',$task)->findOrFail();
        $after = array_map(fn($balance)=>round($balance+600-$points, 2), $held);
        check($closed['status'] === 'failed' && $closed['finish_time'] && wallet(1) === $after
            && bill($task)['status'] === ($points ? 'settled' : 'refunded'), $template.'后应关闭无脚本任务并准确入账');
        checkActual($task, $points);
        reject(fn()=>Story::describe(1,11,101,$body), '不可用旧报价重试');
        $retry = order(1, $template);
        $retryTask = Story::describe(1,11,101,$retry)['task_id'];
        $retryId = array_key_last(Hub::$posted);
        check($retryTask !== $task && $retryId !== $id && count(Hub::$posted) === $count+1
            && $retry['quote_key'] !== $body['quote_key'], $template.'后允许重新报价并独立重试一次');

        // A late poll may still hold a stale running row after another poll saved the script.
        $stale = AiAppTask::where('id',$retryTask)->findOrFail();
        Hub::$status[$retryId] = 'unknown';
        reject(fn()=>Story::status(1,11,101,$retryTask), '脚本未返回时保持待核对状态');
        Hub::$status[$retryId] = 'completed';
        $success = Story::status(1,11,101,$retryTask);
        RemixLasBilling::markUnknown($stale);
        Hub::$bills[$retryId] = ['status'=>'released', 'charged_amount_nano'=>'0'];
        tick(bill($retryTask)['id']);
        RemixLasBilling::markUnknown($stale);
        $saved = AiAppTask::where('id',$retryTask)->findOrFail();
        check($success['status'] === 'done' && $saved['status'] === 'success'
            && empty($saved['result_summary']['gateway_unknown'])
            && Story::quote(1,11,101,$retry) === $success + ['charged_fen'=>0.0]
            && wallet(1) === $after, '核账前后迟到的 unknown 均不得覆盖已成功的脚本');
    }

    // A lost POST can leave the worker as the only observer of the unknown result.
    $before = wallet(1);
    $body = order(1, '后台找回无脚本回执');
    Hub::$submitStatus = 0;
    reject(fn()=>Story::describe(1,11,101,$body), '等待后台按原幂等键查询受理状态');
    $task = Story::quote(1,11,101,$body)['task_id'];
    $id = array_key_last(Hub::$posted);
    Hub::$status[$id] = 'unknown';
    Hub::$bills[$id] = ['status'=>'released', 'charged_amount_nano'=>'0'];
    tick(bill($task)['id']);
    check(end(Hub::$lookups) === Hub::$posted[$id]['key'] && bill($task)['status'] === 'refunded'
        && AiAppTask::where('id',$task)->value('status') === 'failed' && wallet(1) === $before
        && Story::quote(1,11,101,$body)['status'] === 'ready', '后台查回 unknown 并释放后无需前台轮询即可重新报价');
    // Dynamic reservation comes exclusively from the validated shot count and the gateway quote.
    Hub::$submitStatus = 202;
    Hub::$fractionalQuote = true;
    Hub::$complete = true;
    $before = wallet(1);
    $body = ['engine'=>'las', 'duration_ms'=>60000, 'shots'=>[['start'=>0,'end'=>10000],['start'=>10000,'end'=>20000]],
        'segment_count'=>24, 'estimated_tokens'=>50, 'usage'=>['total_tokens'=>123], 'charged_fen'=>1];
    $price = Story::quote(1,11,101,$body);
    check($price['reserved_fen'] === 12.01 && wallet(1) === $before, '按实际两镜报价，预占向上取整且询价不扣款');
    $body += ['quote_key'=>$price['quote_key'], 'wallet_version'=>1];
    $task = Story::describe(1,11,101,$body)['task_id'];
    $id = array_key_last(Hub::$posted);
    $call = ModelHubCall::order('id','desc')->findOrFail();
    check((int)$call['estimated_units'] === 2000 && (float)$call['reserved_points'] === 12.01
        && $call['result']['billing_quote']['billing_mode'] === 'token_usage'
        && Hub::$posted[$id]['balance'] === array_map(fn($v)=>round($v-12.01,2), $before),
        '提交前按网关预估 Token 和分镜数预占');
    Hub::$status[$id] = 'completed';
    Hub::$bills[$id] = ['status'=>'settled', 'charged_amount_nano'=>'37550000',
        'usage'=>['total_tokens'=>891, 'untrusted'=>'discard']];
    $done = Story::status(1,11,101,$task);
    $saved = ModelHubCall::where('id',$call['id'])->findOrFail();
    check($done['charged_fen'] === 3.76 && $done['total_tokens'] === 891 && (int)$saved['actual_units'] === 891
        && $saved['result']['billing_charge']['usage'] === ['total_tokens'=>891]
        && wallet(1) === array_map(fn($v)=>round($v-3.76,2), $before),
        '首个完成回执按终态账单立即结算，只记录真实用量且不信任前端金额');
    checkActual($task, 3.76);
    $reads = Hub::$reads;
    $logs = logCounts();
    tick($call['id']);
    check(Story::status(1,11,101,$task) === $done && Story::quote(1,11,101,$body) === $done
        && Story::describe(1,11,101,$body) === $done && Hub::$reads === $reads && logCounts() === $logs,
        '缓存和后台重试复用同一笔实扣，不重复取账或扣款');

    // An operator may confirm only the invoice amount when the provider omitted usage.
    Hub::$tokens = null;
    $before = wallet(1);
    $body['output_template'] = '缺少用量';
    $body['quote_key'] = Story::quote(1,11,101,$body)['quote_key'];
    $task = Story::describe(1,11,101,$body)['task_id'];
    $call = ModelHubCall::order('id','desc')->findOrFail();
    $id = array_key_last(Hub::$posted);
    Hub::$status[$id] = 'completed';
    $done = Story::status(1,11,101,$task);
    check($done['total_tokens'] === null && !isset($done['charged_fen'])
        && wallet(1) === array_map(fn($v)=>round($v-12.01,2), $before),
        '缺用量时不按预估 Token 或前端输入结算');
    Hub::$bills[$id] = ['status'=>'settled', 'charged_amount_nano'=>'25000000'];
    tick($call['id']);
    $done = Story::status(1,11,101,$task);
    check($done['total_tokens'] === null && $done['charged_fen'] === 2.5
        && ModelHubCall::where('id',$call['id'])->findOrFail()['actual_units'] === null
        && wallet(1) === array_map(fn($v)=>round($v-2.50,2), $before),
        '人工核实账单后释放预占差额，缺失的 Token 保持未知');

    Hub::$tokens = 891;
    Hub::$complete = false;
    $body['output_template'] = '部分调用已返回用量';
    $body['quote_key'] = Story::quote(1,11,101,$body)['quote_key'];
    $task = Story::describe(1,11,101,$body)['task_id'];
    $call = ModelHubCall::order('id','desc')->findOrFail();
    $id = array_key_last(Hub::$posted);
    Hub::$status[$id] = 'completed';
    $done = Story::status(1,11,101,$task);
    check($done['total_tokens'] === null && $done['usage_complete'] === false && !isset($done['charged_fen']),
        '部分上游调用缺少用量时不把已知小计显示为整批实耗');
    Hub::$bills[$id] = ['status'=>'settled', 'charged_amount_nano'=>'25000000',
        'usage'=>['total_tokens'=>891, 'complete'=>false]];
    tick($call['id']);
    $cached = Story::quote(1,11,101,$body);
    check($cached['charged_fen'] === 2.5 && $cached['total_tokens'] === null && $cached['usage_complete'] === false
        && ModelHubCall::where('id',$call['id'])->findOrFail()['actual_units'] === null,
        '人工确认金额后仍不可把不完整的 Token 写为实耗');
    echo "PASS LAS token settlement, wallet, tenant scope, retries, review, release and adjustment\n";

    login(3);
    $plan = [[['start'=>0,'end'=>30000]], [['start'=>30000,'end'=>60000]], [['start'=>60000,'end'=>90000]]];
    $seed = static fn(int $i, array $batches) => ['engine'=>'seed','duration_ms'=>90000,
        'shots'=>$batches[$i], 'seed_batches'=>$batches];
    $quote = static function (array $body, int $price): array {
        $before = wallet(3);
        $q = Story::quote(3,13,103,$body);
        check($q['status'] === 'ready' && $q['reserved_fen'] === $price && $q['seed_wallet_version'] === 1
            && wallet(3) === $before, 'Seed 报价、版本和余额');
        return $body + ['quote_key'=>$q['quote_key'], 'wallet_version'=>1];
    };
    $post = static fn(array $body) => Story::describe(3,13,103,$body);
    $first = $quote($seed(0,$plan),1);
    $second = $quote($seed(1,$plan),0);
    $last = $quote($seed(2,$plan),0);
    $before = wallet(3);
    $old = $first;
    unset($old['wallet_version']);
    reject(fn()=>$post($old), '旧版免费请求应强制刷新');
    reject(fn()=>$post(['wallet_version'=>'1']+$first), '拒绝错误版本');
    reject(fn()=>$post($second), '不能提前提交零价批次');
    reject(fn()=>$post(['seed_batches'=>[$plan[1]]]+$second), '不能移除计划首批沿用零价报价');
    reject(fn()=>$post(['seed_batches'=>[$plan[0],$plan[2]]]+$first), '不能替换已确认的后续镜头');
    reject(fn()=>Story::quote(3,13,103,$seed(0,[$plan[0],$plan[0]])), '拒绝重叠计划');
    reject(fn()=>Story::quote(3,13,103,['seed_batches'=>[$plan[2]]]+$first), '拒绝计划外的批次');
    check(!Hub::$seedPosts && wallet(3) === $before, '无效请求不能预占或派单');

    Db::name('user')->where('id',13)->update(['user_money'=>0.99]);
    reject(fn()=>$post($first), '余额不足不能派单');
    check(!Hub::$seedPosts && wallet(3) === [$before[0],0.99], '余额不足预占回滚');
    Db::name('user')->where('id',13)->update(['user_money'=>$before[1]]);
    Hub::$seedMode = 'bad';
    reject(fn()=>$post($first), '首批未能交付');
    $after = [$before[0]-1,$before[1]-1];
    check(Hub::$seedPosts === [$after] && wallet(3) === $before, '先预占再派单，未交付则退回');
    reject(fn()=>$post($first), '失败旧报价不能重放');
    $first = $quote($seed(0,$plan),1);
    Hub::$seedMode = 'ok';
    $pending = null;
    Hub::$onSeed = static function () use ($post,$first,$second,&$pending) {
        $pending = $post($first);
        reject(fn()=>$post($second), '首批未交付不能白拿下一批');
    };
    $done = $post($first);
    Hub::$onSeed = null;
    check($pending['status'] === 'pending' && $done['charged_fen'] == 1 && wallet(3) === $after
        && count(Hub::$seedPosts) === 2, '首批成功只扣一次，重复提交不再派单');
    checkActual($done['task_id'],1);
    $logs = logCounts();
    check($post($first) === $done && Story::status(3,13,103,$done['task_id']) === $done
        && Story::quote(3,13,103,$first) === $done, '复用首批');
    Hub::$seedMode = 'bad';
    reject(fn()=>$post($second), '续批失败');
    $retry = $quote($seed(1,$plan),0);
    Hub::$seedMode = 'ok';
    $next = $post($retry);
    $end = $post($last);
    check($next['charged_fen'] == 0 && $end['charged_fen'] == 0 && wallet(3) === $after
        && logCounts() === $logs && count(Hub::$seedPosts) === 5, '同一计划续批和重试不重复扣款');
    checkActual($end['task_id'],0);
    $changed = [$plan[0], [['start'=>30000,'end'=>61000]], [['start'=>61000,'end'=>90000]]];
    $new = $quote($seed(1,$changed),1);
    $quote($seed(2,$changed),0);
    Hub::$seedMode = 'timeout';
    reject(fn()=>$post($new), '超时结果未交付');
    reject(fn()=>$post($new), '结果未知禁止重发');
    check(wallet(3) === $after && count(Hub::$seedPosts) === 6, '上游结果未知不扣个人算力');

    // Simulate process interruption after the reservation, before the synchronous result checkpoint.
    $interrupted = $quote(['engine'=>'seed','duration_ms'=>10000,'shots'=>[['start'=>0,'end'=>10000]]],1);
    $recovered = false;
    Hub::$onSeed = static function () use (&$recovered) {
        Db::name('model_hub_call')->where(['capability'=>'remix_seed','status'=>'running'])->update(['update_time'=>time()-600]);
        $recovered = RemixSeedBilling::work();
    };
    try { $post($interrupted); throw new LogicException('超时关闭的任务不能写入迟到结果'); }
    catch (RuntimeException $e) { check(str_contains($e->getMessage(), '任务已变更'), '迟到结果保护'); }
    Hub::$onSeed = null;
    check($recovered && !RemixSeedBilling::work() && wallet(3) === $after, '进程中断由后台退回且只退一次');

    // A pre-upgrade free batch is reusable, but does not pay for a different, new batch.
    $owner = ['tenant_id'=>3, 'user_id'=>13, 'app_code'=>'viral_remix', 'action_code'=>'remix_describe',
        'business_table'=>'tenant_file', 'business_id'=>103];
    $mixed = [[['start'=>0,'end'=>45000]], [['start'=>45000,'end'=>90000]]];
    $legacy = ['engine'=>'seed', 'model'=>'doubao-seed-2-0-lite-260428', 'duration_ms'=>90000,
        'shots'=>$mixed[0], 'prompt_profile'=>'detailed'];
    $task = AiAppTask::create($owner + ['task_no'=>'RMSold', 'status'=>'running', 'update_time'=>time(),
        'request_summary'=>$legacy + ['attempt'=>str_repeat('0',32),'reserved_fen'=>0],
        'result_summary'=>[], 'idempotency_key'=>sha1(json_encode([$owner,$legacy], JSON_THROW_ON_ERROR))]);
    $fresh = $quote($seed(1,$mixed),1);
    reject(fn()=>$post($fresh), '历史任务运行中先等待');
    $task->save(['status'=>'success','result_summary'=>['items'=>[$mixed[0][0] + ['prompt'=>'旧脚本']]]]);
    check($post($seed(0,$mixed))['charged_fen'] == 0 && wallet(3) === $after, '历史脚本不追扣');
    Hub::$seedMode = 'ok';
    check($post($fresh)['charged_fen'] == 1 && wallet(3) === [$after[0]-1,$after[1]-1],
        '同一计划含历史缓存时只在首次新交付扣款');
    echo "PASS Seed fixed wallet, ordered plans, reuse, retries, release and interruption recovery\n";
}
