<?php

declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';

    function request(): object { return $GLOBALS['geoFixtureRequest']; }
    function env($key, $default = null) { return $GLOBALS['geoFixtureEnv'][$key] ?? $default; }
    function generate_sn(...$unused): string { return bin2hex(random_bytes(10)); }
}

namespace app\common\service\mq {
    use app\common\job\Job;

    final class LightMqService
    {
        public function dispatchJob(string $queueName, Job $job, int $delaySeconds = 0): array
        {
            $GLOBALS['geoFixtureJobs'][] = $job->getPayload();
            return [];
        }
    }
}

namespace app\common\service\point_alert {
    final class AlertService { public static function touch(int $tenant, int $user = 0): void {} }
}

namespace WpOrg\Requests {
    final class Requests
    {
        public static function post(string $url, array $headers, string $body, array $options): Response
        {
            $GLOBALS['geoFixtureRequests'][] = [$url, array_change_key_case($headers), json_decode($body, true, 512, JSON_THROW_ON_ERROR), $options];
            [$status, $requestId, $usageSource, $payload] = array_shift($GLOBALS['geoFixtureReplies']);
            $response = new Response();
            $response->status_code = $status;
            $response->headers['x-request-id'] = $requestId;
            $response->headers['x-model-hub-usage-source'] = $usageSource;
            $response->body = json_encode($payload, JSON_THROW_ON_ERROR);
            return $response;
        }
    }
}

namespace {
    use app\common\http\middleware\OpenGatewayMiddleware;
    use app\common\job\GeoArticleGenerationJob;
    use app\common\job\ModelHubGeoArticleGenerationJob;
    use app\common\service\geo\GeoArticleGenerationService;
    use think\App;
    use think\DbManager;

    function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new RuntimeException($message);
        }
    }

    require_once dirname(__DIR__) . '/vendor/topthink/framework/src/helper.php';
    $app = new App(dirname(__DIR__));
    $app->setNamespace('app\api');
    $db = new DbManager();
    $app->instance(DbManager::class, $db);
    $db->setConfig(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
    ]]]);

    foreach ([
        'tenant' => 'id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, point_balance REAL, delete_time INTEGER, update_time INTEGER',
        'user' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_money REAL, delete_time INTEGER, create_time INTEGER, update_time INTEGER',
        'tenant_config' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT',
        'tenant_point_bucket' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, status INTEGER, expire_time INTEGER, remaining_points REAL',
        'tenant_point_log' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, sn TEXT, change_type TEXT, action INTEGER,
            change_amount REAL, left_amount REAL, source_sn TEXT, remark TEXT, extra TEXT, create_time INTEGER, update_time INTEGER',
        'user_account_log' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, sn TEXT,
            change_object INTEGER, change_type INTEGER, action INTEGER, change_amount REAL, left_amount REAL, source_sn TEXT,
            remark TEXT, extra TEXT, delete_time INTEGER, create_time INTEGER, update_time INTEGER',
        'model_hub_call' => "id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
            call_key TEXT NOT NULL UNIQUE, request_hash TEXT NOT NULL, capability TEXT NOT NULL, model TEXT NOT NULL,
            unit_price NUMERIC NOT NULL, estimated_units INTEGER NOT NULL, reserved_points NUMERIC NOT NULL,
            actual_units INTEGER, charged_points NUMERIC NOT NULL DEFAULT 0, status TEXT NOT NULL,
            reason TEXT NOT NULL DEFAULT '', result TEXT, create_time INTEGER, update_time INTEGER",
        'geo_article_generation' => "id INTEGER PRIMARY KEY, request_id TEXT UNIQUE, tenant_id INTEGER, user_id INTEGER,
            brand_id INTEGER, prompt TEXT, status TEXT, message TEXT, article_ids TEXT, error TEXT DEFAULT '',
            create_time INTEGER, start_time INTEGER, finish_time INTEGER",
        'geo_article' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, title TEXT, digest TEXT,
            content TEXT, source_question TEXT, source TEXT, status TEXT, preview_token TEXT, preview_url TEXT,
            delete_time INTEGER, create_time INTEGER, update_time INTEGER',
        'merchant_brand' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT, industry TEXT,
            contact_name TEXT, contact_phone TEXT, contact_email TEXT, website TEXT, address TEXT, logo_url TEXT,
            cover_url TEXT, company_intro TEXT, products_services TEXT, target_customers TEXT, competitor_facts TEXT,
            delete_time INTEGER',
        'merchant_brand_knowledge_article' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, brand_id INTEGER,
            folder_id INTEGER, title TEXT, summary TEXT, tags_json TEXT, metadata_json TEXT, token_estimate INTEGER,
            update_time INTEGER, sort INTEGER, content_text TEXT, delete_time INTEGER',
    ] as $table => $columns) {
        $db->execute("CREATE TABLE la_$table ($columns)");
    }
    $db->name('tenant')->insert(['id' => 3, 'sn' => 'articles', 'tactics' => 0, 'point_balance' => 40]);
    $db->name('user')->insert(['id' => 7, 'tenant_id' => 3, 'user_money' => 40]);
    $db->name('merchant_brand')->insert(['id' => 8, 'tenant_id' => 3, 'user_id' => 7, 'name' => '测试品牌']);
    $db->name('merchant_brand_knowledge_article')->insertAll([
        ['id' => 41, 'tenant_id' => 3, 'user_id' => 7, 'brand_id' => 8, 'title' => '案例', 'content_text' => '可供写稿的案例事实'],
        ['id' => 42, 'tenant_id' => 3, 'user_id' => 9, 'brand_id' => 8, 'title' => '他人案例', 'content_text' => '他人资料不可读取'],
    ]);
    $app->config->set(array_merge(
        require dirname(__DIR__) . '/config/route.php',
        require dirname(__DIR__) . '/app/api/config/route.php'
    ), 'route');
    $app->config->set(['http_host' => 'example.test'], 'project');
    $cachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'geo-article-route-' . bin2hex(random_bytes(8));
    $app->config->set(['default' => 'file', 'stores' => ['file' => [
        'type' => 'File', 'path' => $cachePath, 'cache_subdir' => false,
    ]]], 'cache');
    $cache = $app->cache->store();
    $token = 'geo-article-fixture';
    $cacheKey = 'token_user_' . $token;
    $cache->set($cacheKey, ['user_id' => 7, 'tenant_id' => 3, 'expire_time' => time() + 3600], 3600);

    $send = static function (array $body, string $token = '', string $path = 'v1.geo_article/generate', string $method = 'POST') use ($app): array {
        $request = new \app\Request();
        $request->tenantId = 3;
        $request->setMethod($method)->setPathinfo('api/' . $path);
        $request->withHeader(['content-type' => 'application/json', 'token' => $token]);
        $request->withInput(json_encode($body, JSON_THROW_ON_ERROR));
        $GLOBALS['geoFixtureRequest'] = $request;
        $app->instance('request', $request);
        $response = (new OpenGatewayMiddleware())->handle($request, static function ($request) use ($app, $path) {
            $request->setPathinfo($path);
            return $app->route->dispatch($request);
        });
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    };
    $runJob = static function (array $payload) use ($app): void {
        // 使用队列的真实租户上下文恢复，消费进程没有用户会话。
        $request = new \app\Request();
        $GLOBALS['geoFixtureRequest'] = $request;
        $app->instance('request', $request);
        $job = ModelHubGeoArticleGenerationJob::fromPayload($payload);
        try {
            $job->handle();
        } finally {
            $job->clearTenantContext();
        }
    };

    $GLOBALS['geoFixtureEnv'] = ['model_hub.base_url' => 'https://hub.example.test', 'model_hub.api_key' => 'fixture-hub-key'];
    $GLOBALS['geoFixtureJobs'] = [];
    $GLOBALS['geoFixtureRequests'] = [];
    $toolCalls = [];
    foreach ([41, 42] as $id) {
        $toolCalls[] = [
            'id' => "read-$id", 'type' => 'function',
            'function' => ['name' => 'get_brand_article_detail', 'arguments' => '{"article_id":' . $id . '}'],
        ];
    }
    $articles = [
        ['title' => '第一篇', 'digest' => '摘要', 'content' => "案例分析\n\n下一段"],
        ['title' => '第二篇', 'digest' => '摘要', 'content' => '不同角度'],
    ];
    $usage = ['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150];
    $GLOBALS['geoFixtureReplies'] = [
        [200, 'req_tool', 'upstream', ['choices' => [[
            'message' => ['content' => null, 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls',
        ]], 'usage' => $usage]],
        [200, 'req_article', 'upstream', ['choices' => [[
            'message' => ['content' => json_encode(['articles' => $articles], JSON_THROW_ON_ERROR)], 'finish_reason' => 'stop',
        ]], 'usage' => $usage]],
        [502, 'req_unknown', '', ['error' => ['code' => 'upstream_error']]],
    ];

    try {
        $input = ['brand_id' => 8, 'prompt' => '请撰写两篇稿件'];
        check($send($input)['code'] === 0 && $send($input, $token, method: 'GET')['code'] === 0, '新入口限登录用户 POST');
        check($send(['brand_id' => 999, 'prompt' => '写稿'], $token)['code'] === 0
            && $GLOBALS['geoFixtureJobs'] === [], '不能用无权访问的品牌排队');

        $legacy = $send($input, $token, 'geo.article/generate');
        check($legacy['code'] === 1 && $GLOBALS['geoFixtureJobs'][0]['data']['job'] === GeoArticleGenerationJob::class,
            '原入口仍派发原来的队列任务');
        $new = $send($input, $token);
        $requestId = $new['data']['requestId'];
        $newJob = $GLOBALS['geoFixtureJobs'][1];
        check($new['code'] === 1 && $newJob['data']['job'] === ModelHubGeoArticleGenerationJob::class
            && $newJob['data']['data']['request_id'] === $requestId && $GLOBALS['geoFixtureRequests'] === [],
            '新入口返回相同的任务结构，并单独排队');
        $runJob($newJob);
        $done = GeoArticleGenerationService::detail(3, 7, $requestId);
        $persisted = $db->name('geo_article')->whereIn('id', $done['articleIds'])->order('id')->select()->toArray();
        check($done['status'] === 'completed' && count($persisted) === 2 && $persisted[0]['user_id'] === 7
            && $persisted[0]['title'] === '第一篇' && str_contains($persisted[0]['preview_url'], '/api/geo.article/preview?token='),
            '旧详情接口可查询已保存稿件及预览地址');

        [$url, $headers, $first, $options] = $GLOBALS['geoFixtureRequests'][0];
        $second = $GLOBALS['geoFixtureRequests'][1][2];
        check($url === 'https://hub.example.test/v1/chat/completions' && $headers['x-model-hub-provider'] === 'bailian'
            && $first['model'] === 'qwen3.8-flash' && $first['max_tokens'] === 8192 && $options['timeout'] >= 10
            && $first['tools'][0]['function']['name'] === 'get_brand_article_detail' && $first['tool_choice'] === 'auto'
            && $first['messages'][0]['role'] === 'system'
            && str_contains($first['messages'][0]['content'], '最终回复只输出 JSON 对象')
            && str_contains($first['messages'][1]['content'], '【用户原始需求】' . "\n" . $input['prompt'])
            && !str_contains($first['messages'][1]['content'], '他人案例'), '首轮保留原提示词、工具和租户归属');
        check($second['messages'][2]['tool_calls'] === $toolCalls
            && $second['messages'][3]['tool_call_id'] === 'read-41'
            && str_contains($second['messages'][3]['content'], '可供写稿的案例事实')
            && $second['messages'][4]['tool_call_id'] === 'read-42'
            && str_contains($second['messages'][4]['content'], '有效的 offset'), '真实知识库工具只返回归属范围内的资料');
        $settled = $db->name('model_hub_call')->where('status', 'settled')->order('id')->select()->toArray();
        check(count($settled) === 2 && $settled[0]['user_id'] === 7 && $settled[0]['tenant_id'] === 3
            && (float)$settled[0]['reserved_points'] === 10.0 && (float)$settled[0]['charged_points'] === 0.15
            && $settled[0]['call_key'] === hash('sha256', '3:7:geo-article:' . $requestId . ':round-1')
            && $settled[1]['call_key'] === hash('sha256', '3:7:geo-article:' . $requestId . ':round-2'),
            '按任务归属分别预占和实报用量结算');
        $runJob($newJob);
        check(count($GLOBALS['geoFixtureRequests']) === 2 && $db->name('geo_article')->count() === 2,
            '重放队列消息不再次生成或扣费');

        $unknown = $send($input, $token)['data']['requestId'];
        $unknownJob = $GLOBALS['geoFixtureJobs'][2];
        $runJob($unknownJob);
        $runJob($unknownJob);
        $failed = GeoArticleGenerationService::detail(3, 7, $unknown);
        check($failed['status'] === 'failed' && $failed['error'] === '模型结果或费用待核对，请勿重复提交'
            && $failed['articleIds'] === [] && count($GLOBALS['geoFixtureRequests']) === 3
            && $db->name('model_hub_call')->where('status', 'needs_review')->value('reason') === 'upstream_unknown'
            && (float)$db->name('user')->where('id', 7)->value('user_money') === 29.70,
            '上游执行未知则保留预占，任务失败且不重发或切换至旧中转');
    } finally {
        $cache->delete($cacheKey);
        if (is_dir($cachePath)) {
            rmdir($cachePath);
        }
    }
    echo "PASS: GEO Model Hub 路由、队列、知识库工具、稿件保存与结算\n";
}
