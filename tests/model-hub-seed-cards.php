<?php

declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';

    function request(): object { return $GLOBALS['seedCardFixtureRequest']; }
    function env($key, $default = null) { return $GLOBALS['seedCardFixtureEnv'][$key] ?? $default; }
    function generate_sn(...$unused): string { return bin2hex(random_bytes(10)); }
}

namespace app\common\service\point_alert {
    final class AlertService { public static function touch(int $tenant, int $user = 0): void {} }
}

namespace WpOrg\Requests {
    // 使用真实客户端和结算逻辑，只替换 Model Hub 的网络请求。
    final class Requests
    {
        public static function post(string $url, array $headers, string $body, array $options): Response
        {
            return ($GLOBALS['seedCardFixturePost'])($url, $headers, $body, $options);
        }
    }
}

namespace {
    use app\common\http\middleware\OpenGatewayMiddleware;
    use app\common\service\model_hub\ModelHubSeedCardJobService;
    use app\common\service\wenan\SeedCardJobService;
    use think\App;
    use think\DbManager;
    use WpOrg\Requests\Response;

    function check(bool $passed, string $message): void
    {
        if (!$passed) {
            throw new RuntimeException($message);
        }
    }

    require_once dirname(__DIR__) . '/vendor/topthink/framework/src/helper.php';
    $app = new App(dirname(__DIR__));
    $app->setNamespace('app\\api');
    $db = new DbManager();
    $app->instance(DbManager::class, $db);
    $db->setConfig(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
    ]]]);

    $jobColumns = "id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, store_id INTEGER, mode TEXT,
        output_group_id INTEGER, quantity INTEGER, processed INTEGER DEFAULT 0, context TEXT, items TEXT,
        error TEXT DEFAULT '', status TEXT DEFAULT 'pending', lease_until INTEGER DEFAULT 0";
    foreach ([
        'wenan_seed_card_job' => $jobColumns,
        'model_hub_seed_card_job' => $jobColumns,
        'merchant_store' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT, intro TEXT,
            province TEXT, city TEXT, district TEXT, address TEXT, delete_time INTEGER',
        'merchant_copy' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT, content TEXT,
            create_time INTEGER, update_time INTEGER',
        'merchant_topic' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT,
            create_time INTEGER, update_time INTEGER',
        'work_group' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, type TEXT, delete_time INTEGER',
        'work_item' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, type TEXT, group_id INTEGER,
            source_ref TEXT, title TEXT, create_time INTEGER, update_time INTEGER',
        'tenant' => 'id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, point_balance REAL, delete_time INTEGER, update_time INTEGER',
        'user' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_money REAL, delete_time INTEGER, create_time INTEGER, update_time INTEGER',
        'tenant_config' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT',
        'tenant_point_bucket' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, status INTEGER, expire_time INTEGER, remaining_points REAL',
        'tenant_point_log' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, sn TEXT, change_type TEXT, action INTEGER,
            change_amount REAL, left_amount REAL, source_sn TEXT, remark TEXT, extra TEXT, create_time INTEGER, update_time INTEGER',
        'user_account_log' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, sn TEXT, change_object INTEGER,
            change_type INTEGER, action INTEGER, change_amount REAL, left_amount REAL, source_sn TEXT, remark TEXT, extra TEXT,
            delete_time INTEGER, create_time INTEGER, update_time INTEGER',
        'model_hub_call' => "id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, call_key TEXT NOT NULL UNIQUE,
            request_hash TEXT, capability TEXT, model TEXT, unit_price NUMERIC, estimated_units INTEGER,
            reserved_points NUMERIC, actual_units INTEGER, charged_points NUMERIC DEFAULT 0, status TEXT, reason TEXT DEFAULT '',
            result TEXT, create_time INTEGER, update_time INTEGER",
    ] as $table => $columns) {
        $db->execute("CREATE TABLE la_$table ($columns)");
    }
    $owner = ['tenant_id' => 3, 'user_id' => 7];
    $db->name('tenant')->insert(['id' => 3, 'sn' => 'seed-card', 'tactics' => 0, 'point_balance' => 40]);
    $db->name('user')->insert(['id' => 7, 'tenant_id' => 3, 'user_money' => 40]);
    $db->name('merchant_store')->insert($owner + ['id' => 8, 'name' => '沿河咖啡店', 'intro' => '周末提供手冲体验', 'address' => '河岸路 3 号']);
    $db->name('work_group')->insert($owner + ['id' => 9, 'type' => 'copy']);
    $balance = static fn(): array => [
        round((float)$db->name('tenant')->where('id', 3)->value('point_balance'), 2),
        round((float)$db->name('user')->where('id', 7)->value('user_money'), 2),
    ];

    $app->config->set(array_merge(
        require dirname(__DIR__) . '/config/route.php',
        require dirname(__DIR__) . '/app/api/config/route.php'
    ), 'route');
    $cachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'model-hub-seed-card-' . bin2hex(random_bytes(8));
    $app->config->set(['default' => 'file', 'stores' => ['file' => [
        'type' => 'File', 'path' => $cachePath, 'cache_subdir' => false,
    ]]], 'cache');
    $cache = $app->cache->store();
    $token = 'seed-card-fixture';
    $otherToken = 'seed-card-other';
    foreach ([$token => 7, $otherToken => 8] as $fixtureToken => $userId) {
        $cache->set('token_user_' . $fixtureToken, ['user_id' => $userId, 'tenant_id' => 3, 'expire_time' => time() + 600], 600);
    }

    $send = static function (string $action, string $method, array $input, string $session) use ($app): array {
        $path = 'v1.seed_card/' . $action;
        $request = new \app\Request();
        $request->tenantId = 3;
        $request->setMethod($method)->setPathinfo('api/' . $path);
        $request->withHeader(['content-type' => 'application/json', 'token' => $session]);
        $request->withGet($method === 'GET' ? $input : []);
        $request->withInput(json_encode($method === 'POST' ? $input : [], JSON_THROW_ON_ERROR));
        $GLOBALS['seedCardFixtureRequest'] = $request;
        $app->instance('request', $request);
        $response = (new OpenGatewayMiddleware())->handle($request, static function ($request) use ($app, $path) {
            $request->setPathinfo($path);
            return $app->route->dispatch($request);
        });
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    };

    $GLOBALS['seedCardFixtureEnv'] = ['model_hub.base_url' => 'https://hub.example.test', 'model_hub.api_key' => 'fixture-hub-key'];
    $titles = ['河岸咖啡的新一周，来店里体验一杯亲手冲泡的咖啡', '周末慢下来，在沿河咖啡店完成你的手冲初体验',
        '把河景装进周末，沿河咖啡店的手冲体验等你参加', '沿河咖啡店的手冲时光，给亲友安排一场周末小聚',
        '河岸路的周末仪式，在沿河咖啡店亲手冲一杯咖啡', '趁周末去河岸路，体验一杯属于自己的手冲咖啡'];
    $topics = ['#手冲体验', '#河岸周末'];
    $paragraph = str_repeat('沿河咖啡店的周末手冲体验提供交流、聚会与休闲的机会。', 4);
    $replies = [
        implode("\n", [
            '1. 短标题', '2、' . $paragraph,
            '3) 周末到河岸路和朋友们一起体验手冲咖啡#周末手冲',
            '4) 周末到河岸路和家人们一起体验手冲咖啡＃河岸手冲',
            ...array_map(static fn (int $index): string => ($index + 5) . '. ' . $titles[$index], range(0, 4)),
        ]),
        json_encode([$titles[5]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        "1. #短\n2、#" . str_repeat('长', 16) . "\n3) ＃手冲体验\n4. # 手冲体验\n5. 河岸周末",
    ];
    $httpCalls = [];
    $GLOBALS['seedCardFixturePost'] = static function (string $url, array $headers, string $body, array $options) use (
        &$replies, &$httpCalls, $balance
    ): Response {
        $httpCalls[] = [$url, array_change_key_case($headers), json_decode($body, true, 512, JSON_THROW_ON_ERROR), $balance()];
        $reply = array_shift($replies);
        $response = new Response();
        $response->status_code = $reply === null ? 502 : 200;
        $response->headers['x-request-id'] = 'req_seed_card_' . count($httpCalls);
        $response->headers['x-model-hub-usage-source'] = 'upstream';
        $body = $reply === null ? ['error' => ['code' => 'upstream_error']] : [
            'choices' => [['message' => ['content' => $reply]]],
            'usage' => ['prompt_tokens' => 60, 'completion_tokens' => 40, 'total_tokens' => 100],
        ];
        $response->body = json_encode($body, JSON_THROW_ON_ERROR);
        return $response;
    };

    try {
        $copy = ['store_id' => 8, 'mode' => 'copy', 'output_group_id' => 9, 'count' => 6, 'prompt' => '周末咖啡体验'];
        check($send('submit', 'POST', $copy, '')['code'] === 0, '新提交接口需要登录');
        check($send('submit', 'POST', $copy, $otherToken)['code'] === 0, '不能为其他用户的门店提交任务');
        $quote = $send('quote', 'GET', ['count' => 6], $token);
        check($quote['code'] === 1 && $quote['data']['batch_count'] === 2
            && $quote['data']['reserved_points_per_batch'] === '10.00'
            && $quote['data']['points_per_1000_tokens'] === '1.00' && $balance() === [40.0, 40.0],
            '报价显示两批、单批预占和实际计费单价，查询时无扣费');

        $legacy = SeedCardJobService::submit(3, 7, $copy);
        $submitted = $send('submit', 'POST', $copy, $token);
        check($submitted['code'] === 1 && $submitted['data']['status'] === 'pending'
            && $db->name('model_hub_seed_card_job')->count() === 1 && $db->name('wenan_seed_card_job')->count() === 1,
            '旧链路同门店同模式任务排队时，新入口仍创建独立任务');
        check($send('submit', 'POST', $copy, $token)['data']['id'] === $submitted['data']['id']
            && $db->name('model_hub_seed_card_job')->count() === 1 && $httpCalls === [], '任务运行前重提复用当前排队任务');

        $topic = array_replace($copy, ['mode' => 'topic', 'output_group_id' => 0, 'count' => 2]);
        check($send('submit', 'POST', $topic, $token)['data']['status'] === 'pending', '文案与话题各自排队');

        // 常驻 Worker 没有 HTTP 登录态，调用归属应取任务记录。
        $workerRequest = new \app\Request();
        $GLOBALS['seedCardFixtureRequest'] = $workerRequest;
        $app->instance('request', $workerRequest);
        check(ModelHubSeedCardJobService::work(), 'Worker 认领文案第一批');
        $partial = ModelHubSeedCardJobService::latest(3, 7, 8, 'copy');
        check($partial['items'] === array_slice($titles, 0, 5) && $partial['status'] === 'pending',
            '编号列表保留五条合规标题，过滤长段落、短标题和带话题的标题');
        check(ModelHubSeedCardJobService::work(), 'Worker 认领文案第二批');
        check(ModelHubSeedCardJobService::work() && !ModelHubSeedCardJobService::work(), 'Worker 完成话题后没有剩余任务');
        check(($workerRequest->tenantId ?? null) === null && ($workerRequest->source ?? null) === null,
            'Worker 回收租户上下文');
        check(SeedCardJobService::latest(3, 7, 8, 'copy') === $legacy, '新 Worker 未修改旧队列');

        $copyStatus = $send('status', 'GET', ['store_id' => 8, 'mode' => 'copy'], $token)['data'];
        $topicStatus = $send('status', 'GET', ['store_id' => 8, 'mode' => 'topic'], $token)['data'];
        check($copyStatus['items'] === $titles && $copyStatus['status'] === 'success' && $copyStatus['output_group_id'] === 9
            && $topicStatus['items'] === $topics && $topicStatus['status'] === 'success', '两个模式的结果按原顺序查询');
        check($send('status', 'GET', ['store_id' => 8, 'mode' => 'copy'], $otherToken)['data'] === [], '用户不能查到其他人的任务');
        check($db->name('work_item')->where($owner + ['type' => 'copy', 'group_id' => 9])->count() === 6
            && $db->name('merchant_topic')->where($owner)->count() === 2, '结果入原作品组和话题库');

        $copyMessages = $httpCalls[0][2]['messages'];
        $nextCopyMessages = $httpCalls[1][2]['messages'];
        $topicMessages = $httpCalls[2][2]['messages'];
        $storeContext = "门店：沿河咖啡店\n门店简介：周末提供手冲体验\n门店地址：河岸路 3 号\n用户提示词：周末咖啡体验\n避免重复：";
        check($httpCalls[0][0] === 'https://hub.example.test/v1/chat/completions'
            && $httpCalls[0][1]['authorization'] === 'Bearer fixture-hub-key' && $httpCalls[0][2]['model'] === 'qwen3.8-flash'
            && $copyMessages[0]['role'] === 'system'
            && str_contains($copyMessages[0]['content'], '生成 5 条可直接用于视频发布的不同标题')
            && str_contains($copyMessages[0]['content'], '每条 15–50 字，不含话题标签。每行一条')
            && $copyMessages[1] === ['role' => 'user', 'content' => $storeContext]
            && str_contains($nextCopyMessages[0]['content'], '生成 1 条可直接用于视频发布的不同标题')
            && $nextCopyMessages[1]['content'] === $storeContext . implode('、', array_slice($titles, 0, 5))
            && str_contains($topicMessages[0]['content'], '生成 2 条适用于视频发布的不同 #话题，每条 2–15 字。')
            && $topicMessages[1]['content'] === $storeContext,
            '专用系统消息传原批量提示，用户消息只包含门店背景和去重内容');
        check(array_column($httpCalls, 3) === [[30.0, 30.0], [29.9, 29.9], [29.8, 29.8]]
            && $db->name('model_hub_call')->where($owner + ['status' => 'settled', 'actual_units' => 100])->count() === 3
            && $balance() === [39.7, 39.7], '每批按报价预占 10 点，收到可信用量后各批实际扣 0.10 点');

        $partialTopics = ['#咖啡香气', '#手冲日常', '#沿河漫步', '#周末聚会', '#河岸手冲'];
        $replies = [implode("\n", $partialTopics), null];
        check($send('submit', 'POST', array_replace($topic, ['count' => 6]), $token)['data']['status'] === 'pending',
            '上一任务结束后可提交新任务');
        $GLOBALS['seedCardFixtureRequest'] = $workerRequest;
        $app->instance('request', $workerRequest);
        check(ModelHubSeedCardJobService::work() && ModelHubSeedCardJobService::work() && !ModelHubSeedCardJobService::work(),
            '第二批网关结果不明时停止任务，后续轮询不再调用上游');
        $failedTask = $send('status', 'GET', ['store_id' => 8, 'mode' => 'topic'], $token)['data'];
        check($failedTask['status'] === 'failed' && str_contains($failedTask['error'], '待核对')
            && $failedTask['items'] === $partialTopics, '已完成的第一批结果仍可查询');
        check(count($httpCalls) === 5 && $balance() === [29.6, 29.6]
            && $db->name('model_hub_call')->where($owner + ['status' => 'needs_review', 'reason' => 'upstream_unknown'])->count() === 1,
            '未确认受理的第二批保留预占供核对');

        // 整批裁到 400 字会把最后一条裁成看似合规的 24 字标题。
        $replies = [str_repeat('长', 375) . "\n" . str_repeat('字', 55)];
        check($send('submit', 'POST', $copy, $token)['data']['status'] === 'pending', '提交需要分两批的文案任务');
        $GLOBALS['seedCardFixtureRequest'] = $workerRequest;
        $app->instance('request', $workerRequest);
        check(ModelHubSeedCardJobService::work() && !ModelHubSeedCardJobService::work(),
            '首批只返回超长内容时停止，后续 Worker 不补发或重试');
        $invalidCopy = $send('status', 'GET', ['store_id' => 8, 'mode' => 'copy'], $token)['data'];
        check($invalidCopy['status'] === 'failed' && $invalidCopy['items'] === []
            && $db->name('merchant_copy')->where($owner)->count() === 6
            && $db->name('work_item')->where($owner + ['type' => 'copy', 'group_id' => 9])->count() === 6,
            '整段文案不入文案库或作品组，先前的合规结果保留');
        check(count($httpCalls) === 6 && $balance() === [29.5, 29.5]
            && $db->name('model_hub_call')->where($owner + ['status' => 'settled', 'actual_units' => 100])->count() === 5,
            '格式不合规的已执行批次仅按确认用量结算一次');

        echo "PASS: Model Hub 种草卡接口、独立队列、批量结果和结算\n";
    } finally {
        foreach ([$token, $otherToken] as $fixtureToken) {
            $cache->delete('token_user_' . $fixtureToken);
        }
        foreach (glob($cachePath . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($cachePath);
    }
}
