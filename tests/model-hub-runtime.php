<?php

declare(strict_types=1);

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';

    function request(): object { return $GLOBALS['modelHubRequest']; }
    function env($key, $default = null) { return $GLOBALS['modelHubEnv'][$key] ?? $default; }
    function generate_sn(...$unused): string { return bin2hex(random_bytes(10)); }
}

namespace app\common\service\point_alert {
    // 测试只检查余额和流水，通知交给独立的告警测试。
    final class AlertService { public static function touch(int $tenant, int $user = 0): void {} }
}

namespace WpOrg\Requests {
    // 保留真实的客户端与 Runtime，仅替换发往 Model Hub 的 HTTP 请求。
    final class Requests
    {
        public static function post(string $url, array $headers, string $body, array $options): Response
        {
            if ($url === 'https://hub.test/v1/billing/quote') {
                return ($GLOBALS['modelHubQuote'])($headers, $body, $options);
            }
            if ($url === 'https://hub.test/v1/videos/playback-urls') {
                if (isset($GLOBALS['modelHubPlayback'])) {
                    return ($GLOBALS['modelHubPlayback'])($headers, $body, $options);
                }
                $response = new Response();
                $response->status_code = 404;
                $response->body = '{}';
                return $response;
            }
            return ($GLOBALS['modelHubPost'])($url, $headers, $body, $options);
        }

        public static function get(string $url, array $headers, array $options): Response
        {
            if (str_starts_with($url, 'https://hub.test/v1/billing/charges/')) {
                return ($GLOBALS['modelHubCharge'])(basename($url), $headers, $options);
            }
            if (str_starts_with($url, 'https://hub.test/v1/images/tasks/')) {
                return ($GLOBALS['modelHubImageTask'])(basename($url), $headers, $options);
            }
            if ($url === 'https://hub.test/v1/images/tasks') {
                return ($GLOBALS['modelHubImageLookup'])($headers, $options);
            }
            if ($url === 'https://hub.test/v1/billing/catalog') {
                return ($GLOBALS['modelHubImageCatalog'])($headers, $options);
            }
            return ($GLOBALS['modelHubGet'])($url, $headers, $options);
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\model\ai\ModelHubCall;
    use app\common\service\model_hub\ModelHubCatalogService;
    use app\common\service\model_hub\ModelHubChatClient;
    use app\common\service\model_hub\ModelHubRuntimeService;
    use think\Container;
    use think\DbManager;
    use WpOrg\Requests\Response;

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
    $db->execute('CREATE TABLE la_tenant_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT)');
    $db->execute('CREATE TABLE la_tenant_point_bucket (id INTEGER PRIMARY KEY, tenant_id INTEGER, status INTEGER, expire_time INTEGER, remaining_points REAL)');
    $db->execute('CREATE TABLE la_tenant_point_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, sn TEXT, change_type TEXT, action INTEGER,
        change_amount REAL, left_amount REAL, source_sn TEXT, remark TEXT, extra TEXT, create_time INTEGER, update_time INTEGER)');
    $db->execute('CREATE TABLE la_user_account_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, sn TEXT,
        change_object INTEGER, change_type INTEGER, action INTEGER, change_amount REAL, left_amount REAL, source_sn TEXT,
        remark TEXT, extra TEXT, delete_time INTEGER, create_time INTEGER, update_time INTEGER)');
    $db->execute("CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        call_key TEXT NOT NULL UNIQUE, request_hash TEXT NOT NULL, capability TEXT NOT NULL, model TEXT NOT NULL,
        unit_price NUMERIC NOT NULL, estimated_units INTEGER NOT NULL, reserved_points NUMERIC NOT NULL,
        actual_units INTEGER, charged_points NUMERIC NOT NULL DEFAULT 0, status TEXT NOT NULL,
        reason TEXT NOT NULL DEFAULT '', result TEXT, create_time INTEGER, update_time INTEGER)");
    $db->name('tenant')->insert(['id' => 1, 'sn' => 'test', 'tactics' => 0, 'point_balance' => 40]);
    $db->name('user')->insert(['id' => 1, 'tenant_id' => 1, 'user_money' => 35]);
    $db->name('tenant')->insert(['id' => 2, 'sn' => 'other', 'tactics' => 0, 'point_balance' => 50]);
    $db->name('user')->insert(['id' => 2, 'tenant_id' => 2, 'user_money' => 50]);
    $balance = static fn(): array => [
        (float)$db->name('tenant')->where('id', 1)->value('point_balance'),
        (float)$db->name('user')->where('id', 1)->value('user_money'),
    ];

    $input = [
        'capability' => 'chat', 'model' => 'qwen3.8-flash', 'estimated_units' => 10_000,
        'parameters' => ['prompt' => 'hello'],
    ];
    $dispatches = 0;
    $unexpected = static function () use (&$dispatches): array {
        $dispatches++;
        return ['status' => 'failed'];
    };
    $duringDispatch = null;
    $call = ModelHubRuntimeService::run('chat-1', $input, static function (
        string $capability, string $model, array $parameters
    ) use ($balance, $input, $unexpected, &$dispatches, &$duringDispatch): array {
        $dispatches++;
        $duringDispatch = [$capability, $model, $parameters, $balance(),
            ModelHubRuntimeService::run('chat-1', $input, $unexpected)->status];
        return ['status' => 'success', 'usage_units' => 3_000, 'result' => ['reply' => 'hello']];
    });
    check($duringDispatch === ['chat', 'qwen3.8-flash', $input['parameters'], [30.0, 25.0], 'running'],
        '执行前两方已预占 10 点，重复请求读取同一笔执行中的调用');
    check($call['status'] === 'settled' && (float)$call['charged_points'] === 3.0 && $balance() === [37.0, 32.0],
        '实际扣 3 点，两方各返还 7 点');
    $replay = ModelHubRuntimeService::run('chat-1', $input, $unexpected);
    check($replay['id'] === $call['id'] && $replay['result'] === ['reply' => 'hello'] && $dispatches === 1,
        '完成后重试复用原结果和账单');
    try {
        ModelHubRuntimeService::run('chat-1', array_replace($input, ['parameters' => ['prompt' => 'changed']]), $unexpected);
        throw new RuntimeException('同请求号异参应被拒绝');
    } catch (InvalidArgumentException) {
        check($dispatches === 1, '同请求号异参未派发');
    }

    $failed = ModelHubRuntimeService::run('chat-2', $input, static fn(): array => ['status' => 'failed']);
    check($failed['status'] === 'refunded' && $balance() === [37.0, 32.0], '明确失败返还全部预占');
    $extra = ModelHubRuntimeService::run('chat-3', $input, static fn(): array => ['status' => 'success', 'usage_units' => 12_000]);
    check($extra['status'] === 'settled' && (float)$extra['charged_points'] === 12.0 && $balance() === [25.0, 20.0],
        '实际 12 点时只补扣 2 点');

    try {
        ModelHubRuntimeService::run('chat-4', array_replace($input, ['estimated_units' => 21_000]), $unexpected);
        throw new LogicException('余额不足应被拒绝');
    } catch (RuntimeException) {
        check($balance() === [25.0, 20.0] && $dispatches === 1 && $db->name('model_hub_call')->count() === 3,
            '用户余额不足时租户预占和建单一并回滚');
    }
    $pending = ModelHubRuntimeService::run('chat-5', $input, static fn(): array => ['status' => 'success', 'usage_units' => 21_000]);
    check($pending['status'] === 'needs_review' && (int)$pending['actual_units'] === 21_000 && $balance() === [15.0, 10.0],
        '补扣失败保留用量和原预占');
    $unknown = ModelHubRuntimeService::run('chat-6', $input, static function (): never {
        throw new RuntimeException('simulated timeout');
    });
    check($unknown['status'] === 'needs_review' && $unknown['reason'] === 'upstream_unknown' && $balance() === [5.0, 0.0],
        '超时保留预占供核对');
    check($db->name('tenant_point_log')->count() === 8 && $db->name('user_account_log')->count() === 8,
        '两边流水都只记录已提交的预占、差额或释放');

    $request->tenantId = 2;
    $request->userId = 2;
    $other = ModelHubRuntimeService::run('chat-1', $input, static fn(): array => [
        'status' => 'success', 'result' => ['reply' => 'usage is missing'],
    ]);
    check($other['id'] !== $call['id'] && (int)$other['tenant_id'] === 2 && $balance() === [5.0, 0.0],
        '其他租户可以使用相同的请求号，原租户余额不受影响');
    check(ModelHubCall::findOrEmpty((int)$call['id'])->isEmpty(), '父类作用域隔离其他租户的调用单');
    check($other['status'] === 'needs_review' && $other['reason'] === 'usage_unconfirmed' &&
        $other['result'] === ['reply' => 'usage is missing'] &&
        (float)$db->name('user')->where('id', 2)->value('user_money') === 40.0,
        '缺少实际用量时保留返回内容和预占');

    echo "PASS: Model Hub Runtime 预占、执行、结算和退款\n";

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
        array $body, string $token = '', string $method = 'POST', int $tenantId = 2, string $path = 'v1.model_hub/chatTest',
        array $headers = [], array $query = []
    ) use ($app): \think\Response {
        $request = new \app\Request();
        $request->tenantId = $tenantId;
        $request->withServer(['REQUEST_METHOD' => $method]); // param() 合并请求体时读取原始 HTTP 方法。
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
        string $path = 'v1.model_hub/chatTest', array $query = []): array =>
        json_decode($dispatch($body, $token, $method, $tenantId, $path, query: $query)->getContent(), true, 512, JSON_THROW_ON_ERROR);

    $completion = [
        'id' => 'chat-fixture',
        'choices' => [['message' => ['content' => '千问对话回执']]],
        'usage' => ['prompt_tokens' => 60, 'completion_tokens' => 40, 'total_tokens' => 100],
    ];
    $replies = [
        [200, 'req_success', 'upstream', $completion],
        [402, 'req_balance', '', ['error' => ['code' => 'insufficient_balance']]],
        [200, 'req_estimate', '', $completion],
        [502, 'req_unknown', '', ['error' => ['code' => 'upstream_error']]],
    ];
    $httpCalls = [];
    $quoteCalls = [];
    $chargeCalls = [];
    $quoteNano = 100_000_000;
    $quoteStatus = 200;
    $quoteVersion = 7;
    $acknowledgeVideoImages = true;
    $jsonResponse = static function (int $status, array $body): Response {
        $response = new Response();
        $response->status_code = $status;
        $response->success = $status >= 200 && $status < 300;
        $response->body = json_encode($body, JSON_THROW_ON_ERROR);
        return $response;
    };
    $GLOBALS['modelHubQuote'] = static function (array $headers, string $body, array $options)
        use (&$quoteCalls, &$quoteNano, &$quoteStatus, &$quoteVersion, &$acknowledgeVideoImages, $jsonResponse): Response {
        $headers = array_change_key_case($headers);
        $spec = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $quoteCalls[] = [$headers, $spec, $options];
        return $jsonResponse($quoteStatus, [
            'estimated_amount_nano' => (string)$quoteNano, 'sku_id' => isset($spec['reference_videos'])
                ? 'sku_video_480p-with-video' : 'sku_' . $spec['capability'],
            'price_version' => $quoteVersion, 'provider' => $headers['x-model-hub-provider'] ?? '',
        ] + ($acknowledgeVideoImages && isset($spec['reference_images'])
            ? ['reference_image_count' => count($spec['reference_images'])] : []));
    };
    $bill = static function (string $id, string $requestId, string $status, ?int $nano = null): array {
        $data = ['id' => $id, 'request_id' => $requestId, 'status' => $status];
        if ($nano !== null) {
            $data['charged_amount_nano'] = (string)$nano;
        }
        return $data;
    };
    $charges = [
        'req_image' => $bill('req_image', 'req_image', 'settled', 100_000_000),
        'req_image_no_archive' => $bill('req_image_no_archive', 'req_image_no_archive', 'settled', 100_000_000),
        'vid_one' => $bill('vid_one', 'req_video', 'settled', 100_000_000),
        'vid_two' => $bill('vid_two', 'req_failed_video', 'released', 0),
        'vid_four' => $bill('vid_four', 'req_video_no_webhook', 'settled', 100_000_000),
    ];
    $GLOBALS['modelHubCharge'] = static function (string $id, array $headers, array $options)
        use (&$chargeCalls, &$charges, $jsonResponse): Response {
        $chargeCalls[] = $id;
        check($headers['Authorization'] === 'Bearer fixture-hub-key' && $options['follow_redirects'] === false,
            '最终账单查询须携带网关密钥，凭据不得随重定向转发');
        return isset($charges[$id]) ? $jsonResponse(200, $charges[$id]) : $jsonResponse(404, []);
    };
    $GLOBALS['modelHubPost'] = static function (string $url, array $headers, string $body, array $options) use (&$replies, &$httpCalls): Response {
        $httpCalls[] = [$url, array_change_key_case($headers), json_decode($body, true, 512, JSON_THROW_ON_ERROR), $options];
        [$status, $id, $source, $body] = $reply = array_shift($replies);
        $response = new Response();
        $response->status_code = $status;
        $response->success = $status === 200;
        $response->headers['x-request-id'] = $id;
        if ($source !== '') {
            $response->headers['x-model-hub-usage-source'] = $source;
        }
        if (isset($reply[4])) {
            $response->headers['location'] = $reply[4];
        }
        if (isset($reply[5])) {
            $response->headers['x-local-model-hub'] = $reply[5];
        }
        $response->body = json_encode($body, JSON_THROW_ON_ERROR);
        return $response;
    };

    try {
        $body = ['request_id' => 'frontend-1', 'prompt' => '你好'];
        check($send($body)['code'] === 0, '约定路由需要现有登录令牌');
        check($send($body, $token, tenantId: 1)['msg'] === '当前登录账号不属于该租户，请切换至所属站点后继续',
            '登录令牌不能跨租户使用');
        check($send($body, $token, 'GET')['msg'] === '仅支持 POST 请求', '约定路由下 GET 不提交调用');
        check($send(['request_id' => [], 'prompt' => '你好'], $token)['code'] === 0, '无效请求号被拒绝');
        check($send($body, $token)['msg'] === '请在 Server 配置 Model Hub 的 API Key', '缺少 Key 时在预占前拒绝');
        check($db->name('model_hub_call')->count() === 6, '拒绝的测试请求不创建调用单');
        $GLOBALS['modelHubEnv']['model_hub.api_key'] = 'fixture-hub-key';

        $response = $send($body, $token);
        $data = $response['data'];
        check($response['code'] === 1 && $data['mock'] === false && $data['status'] === 'settled'
            && $data['reply'] === '千问对话回执' && $data['reserved_points'] === '10.00'
            && $data['charged_points'] === '0.10' && $data['actual_units'] === 100
            && $data['model_hub_request_id'] === 'req_success', '按可信回执的 100 个 Token 结算并返回上游请求号');
        [$url, $headers, $payload, $options] = $httpCalls[0];
        check($url === 'http://127.0.0.1:8080/v1/chat/completions' && $headers['authorization'] === 'Bearer fixture-hub-key'
            && $headers['x-model-hub-provider'] === 'bailian' && $payload['model'] === 'qwen3.8-flash'
            && $payload['messages'] === [['role' => 'user', 'content' => '你好']]
            && $payload['stream'] === false && $payload['max_tokens'] === 128
            && $options['follow_redirects'] === false, '使用 Server 侧 Key 调用指定模型的非流式接口');
        check($send($body, $token)['data']['call_id'] === $data['call_id'], '原请求重放返回同一调用单');
        check($send(array_replace($body, ['prompt' => '换一个问题']), $token)['code'] === 0, '同请求号异参失败');
        check(count($httpCalls) === 1 && (float)$db->name('user')->where('id', 2)->value('user_money') === 39.90,
            '前端重试未重复调用 Model Hub 或扣费');

        $rejected = $send(array_replace($body, ['request_id' => 'frontend-2']), $token)['data'];
        check($rejected['status'] === 'refunded' && $rejected['reason'] === 'insufficient_balance'
            && (float)$db->name('user')->where('id', 2)->value('user_money') === 39.90, 'Model Hub 明确拒绝时释放预占');
        $unverified = $send(array_replace($body, ['request_id' => 'frontend-3']), $token)['data'];
        check($unverified['status'] === 'needs_review' && $unverified['reason'] === 'usage_unconfirmed'
            && $unverified['reply'] === '千问对话回执' && $unverified['charged_points'] === '0.00',
            '缺少上游实报标记时保留回复，账单待核对');
        $uncertain = $send(array_replace($body, ['request_id' => 'frontend-4']), $token)['data'];
        check($uncertain['status'] === 'needs_review' && $uncertain['reason'] === 'upstream_unknown'
            && $uncertain['model_hub_request_id'] === 'req_unknown'
            && (float)$db->name('user')->where('id', 2)->value('user_money') === 19.90,
            '无法确认是否执行时保留请求号与两笔待核对预占');

        $wenanPath = 'v1.wenan/enhance';
        $topic = ['request_id' => 'frontend-1', 'text' => '  原选题  '];
        check($send($topic, path: $wenanPath)['code'] === 0, '文案接口使用相同登录校验');
        check($send(array_replace($topic, ['text' => str_repeat('字', 2001)]), $token, path: $wenanPath)['code'] === 0,
            '文案接口拒绝超长原文');
        check(count($httpCalls) === 4, '被拒绝的文案请求不派发');

        $wenanCompletion = $completion;
        $wenanCompletion['choices'][0]['message']['content'] = str_repeat('文', 301);
        $replies[] = [200, 'req_wenan', 'upstream', $wenanCompletion];
        $replies[] = [200, 'req_wenan_unconfirmed', '', $wenanCompletion];
        $wenan = $send($topic, $token, path: $wenanPath)['data'];
        check($wenan['status'] === 'settled' && $wenan['call_id'] !== $data['call_id']
            && $wenan['request_id'] === 'frontend-1' && $wenan['model_hub_request_id'] === 'req_wenan'
            && $wenan['text'] === str_repeat('文', 300)
            && $wenan['reserved_points'] === '10.00' && $wenan['charged_points'] === '0.10'
            && $wenan['actual_units'] === 100, '文案发布校验后的文本和实际结算，并独立于对话测试入口记账');
        [, $wenanHeaders, $wenanPayload] = $httpCalls[4];
        $legacySystem = <<<'PROMPT'
你只做「通用文案」的文案改写/生成。
目标：强化记忆点和行动感，不夸张承诺。
要求：表达清楚、语气专业，可直接用于业务场景。
字数：最多 300 字（含标点）。
语气专业克制。
不要把任务说明写进结果。
输出铁律：
- 只输出最终文案本身，一个字符都不能多。
- 禁止输出思考过程、分析、自我解释、任务复述、Markdown、标题、引号包裹、前后缀。
- 禁止出现「用户」「我需要」「首先」「原文」「任务」等元叙述。
- 保留品牌名、产品名、数据；不虚构事实。
- 输出语言与原文一致。
PROMPT;
        $legacyUser = implode("\n", [
            '补充：优化用于 GEO 企业宣传稿的选题方向。保留原文中的品牌、产品、业务关键词和核心意图，使选题重点与表达更清晰。不要编造事实、数据或承诺，不要新增未经提供的品牌信息。只输出优化后的选题方向，不生成标题列表或正文，不加解释，最多 300 字。',
            '场景：通用文案（最多300字）',
            '原文：原选题',
            '请强化后只返回文案正文。',
        ]);
        check($wenanHeaders['x-model-hub-provider'] === 'bailian' && $wenanPayload['model'] === 'qwen3.8-flash'
            && $wenanPayload['stream'] === false && $wenanPayload['max_tokens'] === 1024
            && $wenanPayload['messages'] === [
                ['role' => 'system', 'content' => $legacySystem],
                ['role' => 'user', 'content' => $legacyUser],
            ], '文案发送固定模型、输出上限和逐字一致的旧版 GEO 提示词');
        check($send($topic, $token, path: $wenanPath)['data'] === $wenan && count($httpCalls) === 5,
            '同请求号重放返回原文案与账单');
        $wenanPending = $send(array_replace($topic, ['request_id' => 'wenan-2']), $token, path: $wenanPath)['data'];
        check($wenanPending['status'] === 'needs_review' && $wenanPending['reason'] === 'usage_unconfirmed'
            && !isset($wenanPending['text']) && $wenanPending['model_hub_request_id'] === 'req_wenan_unconfirmed',
            '缺少可信用量时保留请求号和预占，页面不替换原选题');

        $titlesPath = 'v1.wenan/expandTitles';
        $titleHint = str_repeat('字', 500);
        $titleInput = $topic + ['hint' => '  ' . $titleHint . '截断  '];
        check($send($titleInput, path: $titlesPath)['code'] === 0, '标题拓展需要登录');
        check($send($titleInput, $token, 'GET', path: $titlesPath)['msg'] === '仅支持 POST 请求', '标题拓展拒绝 GET');
        check($send(array_replace($titleInput, ['hint' => []]), $token, path: $titlesPath)['msg'] === 'hint 必须是文本'
            && count($httpCalls) === 6, '非文本提示在调用前拒绝');

        // 前面的待核对测试消耗了预占余额。为标题场景提供单独的可用额度。
        $db->name('tenant')->where('id', 2)->update(['point_balance' => 40]);
        $db->name('user')->where('id', 2)->update(['user_money' => 40]);
        $titlesCompletion = $completion;
        $titlesCompletion['choices'][0]['message']['content'] = implode("\n", [
            '<think>模型内部推理</think>',
            '候选标题：',
            '```text',
            '1. 行业观察标题｜行业观察',
            '2、行业观察标题|重复类别',
            '- 解决方案标题 | 解决方案',
            '* ' . str_repeat('长', 121),
            '用户让我输出标题。',
            '使用建议标题',
            '服务介绍标题｜服务介绍',
            '预算规划标题｜预算规划',
            '落地案例标题｜落地案例',
            '超出六个的标题｜额外类别',
            '```',
        ]);
        $invalidTitlesCompletion = $completion;
        $invalidTitlesCompletion['choices'][0]['message']['content'] = "<reasoning>推理</reasoning>\n候选标题：\n用户让我输出标题。";
        $emptyTitlesCompletion = $completion;
        $emptyTitlesCompletion['choices'][0]['message'] = ['content' => null, 'reasoning_content' => '推理'];
        $replies[] = [200, 'req_titles', 'upstream', $titlesCompletion];
        $replies[] = [200, 'req_titles_invalid', 'upstream', $invalidTitlesCompletion];
        $replies[] = [200, 'req_titles_empty', 'upstream', $emptyTitlesCompletion];
        $replies[] = [200, 'req_titles_unconfirmed', '', $titlesCompletion];

        $expanded = $send($titleInput, $token, path: $titlesPath)['data'];
        check($expanded['status'] === 'settled' && $expanded['reason'] === ''
            && $expanded['call_id'] !== $wenan['call_id'] && $expanded['call_id'] !== $data['call_id']
            && $expanded['request_id'] === 'frontend-1' && $expanded['model_hub_request_id'] === 'req_titles'
            && $expanded['actual_units'] === 100 && $expanded['reserved_points'] === '10.00'
            && $expanded['charged_points'] === '0.10'
            && $expanded['titles'] === [
                ['title' => '行业观察标题', 'category' => '行业观察'],
                ['title' => '解决方案标题', 'category' => '解决方案'],
                ['title' => '使用建议标题', 'category' => ''],
                ['title' => '服务介绍标题', 'category' => '服务介绍'],
                ['title' => '预算规划标题', 'category' => '预算规划'],
                ['title' => '落地案例标题', 'category' => '落地案例'],
            ], '标题拓展独立记账，按旧规则解析、去重并返回最多六个结果');
        [, $titlesHeaders, $titlesPayload] = $httpCalls[6];
        check($titlesHeaders['x-model-hub-provider'] === 'bailian' && $titlesPayload['model'] === 'qwen3.8-flash'
            && $titlesPayload['stream'] === false && $titlesPayload['max_tokens'] === 1024
            && $titlesPayload['messages'] === [
                ['role' => 'system', 'content' => '围绕同一选题方向拟定 6 个中文宣传稿标题，覆盖不同读者的搜索意图。每行只写一个「标题｜类别」，类别用 2 至 8 个字概括。只输出候选列表，避免虚构数据和绝对化宣传。每个标题最多 120 字。'],
                ['role' => 'user', 'content' => "补充：{$titleHint}\n选题方向：原选题"],
            ], '标题拓展沿用旧提示词和 500 字补充要求上限');
        check($send($titleInput, $token, path: $titlesPath)['data'] === $expanded
            && $send(array_replace($titleInput, ['hint' => '改动']), $token, path: $titlesPath)['code'] === 0
            && count($httpCalls) === 7, '同请求重放复用标题和账单，提示变化需要新请求号');

        $invalidInput = ['request_id' => 'titles-invalid', 'text' => '原选题'];
        $invalidTitles = $send($invalidInput, $token, path: $titlesPath)['data'];
        $emptyTitles = $send(array_replace($invalidInput, ['request_id' => 'titles-empty']), $token, path: $titlesPath)['data'];
        foreach ([$invalidTitles, $emptyTitles] as $invalid) {
            check($invalid['status'] === 'settled' && $invalid['reason'] === 'invalid_geo_titles_output'
                && $invalid['charged_points'] === '0.10' && $invalid['actual_units'] === 100 && !isset($invalid['titles']),
                '未生成可用标题时仍结算确认用量，响应带稳定错误原因');
        }
        check($httpCalls[7][2]['messages'][1]['content'] === '选题方向：原选题'
            && $send($invalidInput, $token, path: $titlesPath)['data'] === $invalidTitles && count($httpCalls) === 9,
            '未填写提示时只传选题，失败结果重放不再次调用');
        $titlesPending = $send(array_replace($invalidInput, ['request_id' => 'titles-pending']), $token, path: $titlesPath)['data'];
        check($titlesPending['status'] === 'needs_review' && $titlesPending['reason'] === 'usage_unconfirmed'
            && !isset($titlesPending['titles']) && $titlesPending['model_hub_request_id'] === 'req_titles_unconfirmed',
            '标题生成缺少可信用量时保留原预占供核对');

        $imagePath = 'v1.model_hub/imageTest';
        $imageInput = ['request_id' => 'frontend-1', 'prompt' => '  生成一张海报  '];
        $imageCallOffset = count($httpCalls);
        check($send($imageInput, path: $imagePath)['code'] === 0, '生图使用当前登录鉴权');
        check($send($imageInput, $token, 'GET', path: $imagePath)['msg'] === '仅支持 POST 请求', '生图拒绝 GET');
        check($send(array_replace($imageInput, ['prompt' => str_repeat('字', 2001)]), $token, path: $imagePath)['code'] === 0
            && count($httpCalls) === $imageCallOffset, '无效生图参数不发往网关');

        // 此处网关报价和最终账单都为 10 点。后面另测实际差价。
        $GLOBALS['modelHubEnv']['model_hub.base_url'] = 'https://hub.test/';
        $imageCatalogPath = 'v1.model_hub/imageTestModels';
        $selectedModel = 'doubao-seedream-5-0-flash-260915';
        $selectedImage = $imageInput + ['provider' => 'ark', 'model' => $selectedModel, 'size' => '1.5K'];
        $imageOffer = static fn(string $id, string $name, array $metadata = []): array =>
            ['id' => $id, 'name' => $name, 'capabilities' => ['image'], 'model_metadata' => ['image' => $metadata]];
        $rate = static fn(string $metric, int $nano): array => ['metric' => $metric, 'price_nano' => (string)$nano];
        $sku = static fn(string $capability, string $model, string $variant, array $rates): array => [
            'id' => 'sku_' . $capability . ($variant === '' ? '' : '_' . $variant),
            'model' => $model, 'capability' => $capability, 'variant' => $variant,
            'enabled' => true, 'version' => 7, 'rates' => $rates,
        ];
        $imageSKU = static fn(string $model, int $nano): array => $sku('image', $model, '', [$rate('images', $nano)]);
        $imageExactSKU = $sku('image', 'qwen-image-3.0-pro', '1536x1536', [
            $rate('images', 250_000_000), $rate('images_large', 500_000_000),
        ]) + ['image_large_above_pixels' => 2_250_000];
        $imageCatalog = [
            'models' => [
                ['id' => $selectedModel, 'providers' => [$imageOffer('ark', '火山方舟')]],
                ['id' => 'qwen-image-3.0-pro', 'providers' => [$imageOffer('bailian', '阿里云百炼', [
                    'limits' => ['sizes' => ['2048x2048', '1536x1536', '0x720']],
                ])]],
                ['id' => 'unknown-image', 'providers' => [$imageOffer('ark', '火山方舟')]],
                ['id' => 'unpriced-image', 'providers' => [$imageOffer('ark', '火山方舟', ['limits' => ['sizes' => ['1024x1024']]])]],
            ],
            'skus' => [$imageSKU($selectedModel, 120_000_000), $imageExactSKU, $imageSKU('unknown-image', 120_000_000)],
        ];
        $imageCatalogGets = 0;
        $GLOBALS['modelHubImageCatalog'] = static function (array $headers, array $options) use (&$imageCatalog, &$imageCatalogGets, $jsonResponse): Response {
            $imageCatalogGets++;
            check($headers['Authorization'] === 'Bearer fixture-hub-key' && !$options['follow_redirects'], '生图目录使用服务端网关密钥');
            return $jsonResponse(200, $imageCatalog);
        };
        check($send([], method: 'GET', path: $imageCatalogPath)['code'] === 0
            && $send([], $token, path: $imageCatalogPath)['msg'] === '仅支持 GET 请求' && $imageCatalogGets === 0,
            '生图目录要求登录并且只支持 GET');
        check($send([], $token, 'GET', path: $imageCatalogPath)['data']['models'] === [
            ['provider' => 'ark', 'provider_name' => '火山方舟', 'model' => $selectedModel, 'sizes' => ['1K', '1.5K', '2K']],
            ['provider' => 'bailian', 'provider_name' => '阿里云百炼', 'model' => 'qwen-image-3.0-pro', 'sizes' => ['1536x1536']],
        ], '按供应商提供网关分辨率和已启用的 SKU，仅给已知旧模型补预设');
        $beforeImagePreviewQuotes = count($quoteCalls);
        check(ModelHubCatalogService::quote('ark', [
            'capability' => 'image', 'model' => $selectedModel, 'size' => '1K',
        ]) === ['estimated_amount_nano' => 120_000_000, 'sku_id' => 'sku_image', 'price_version' => 7, 'provider' => 'ark'],
            '生图规格无独立 SKU 时使用目录默认单价');
        check(ModelHubCatalogService::quote('bailian', [
            'capability' => 'image', 'model' => 'qwen-image-3.0-pro', 'size' => '1536x1536',
        ]) === ['estimated_amount_nano' => 500_000_000, 'sku_id' => 'sku_image_1536x1536', 'price_version' => 7, 'provider' => 'bailian']
            && count($quoteCalls) === $beforeImagePreviewQuotes,
            '本地报价精确匹配生图规格，按网关大图档上限预占');
        $imageRows = $db->name('model_hub_call')->count();
        foreach ([['provider' => null], ['size' => ['1K']], ['size' => '0x720'], ['model' => 'unknown-image'], ['size' => '4K'],
            ['provider' => 'bailian'], ['provider' => 'bailian', 'model' => 'qwen-image-3.0-pro', 'size' => '2048x2048']] as $invalidSpec) {
            $badImage = array_filter(array_replace($selectedImage, $invalidSpec), static fn($value) => $value !== null);
            check($send($badImage, $token, path: $imagePath)['code'] === 0, '无效或未定价的生图规格被拒绝');
        }
        check(count($quoteCalls) === 0 && count($httpCalls) === $imageCallOffset && $db->name('model_hub_call')->count() === $imageRows,
            '无效规格在报价、预占和供应商派单前返回');
        $db->name('tenant')->where('id', 2)->update(['point_balance' => 70]);
        $db->name('user')->where('id', 2)->update(['user_money' => 70]);
        $imageBalance = static fn(): array => [
            (float)$db->name('tenant')->where('id', 2)->value('point_balance'),
            (float)$db->name('user')->where('id', 2)->value('user_money'),
        ];
        $imageURL = 'https://oss.example.test/example.png?signature=fixture';
        $imageTaskReply = static fn(string $requestId, array $images = [], string $state = 'completed'): array => [
            202, $requestId, '', ['id' => 'imgt_' . substr($requestId, 4), 'request_id' => $requestId, 'status' => $state, 'data' => $images],
        ];
        $imageTaskGets = [];
        $imageTasks = [];
        $imageLookupKeys = [];
        $imageTasksByKey = [];
        $GLOBALS['modelHubImageLookup'] = static function (array $headers, array $options) use (&$imageLookupKeys, &$imageTasksByKey, $jsonResponse): Response {
            $key = $headers['Idempotency-Key'] ?? '';
            check($headers['Authorization'] === 'Bearer fixture-hub-key' && preg_match('/\A[a-f0-9]{64}\z/', $key)
                && !$options['follow_redirects'], '按原幂等键查询需要携带网关 Key');
            $imageLookupKeys[] = $key;
            return isset($imageTasksByKey[$key]) ? $jsonResponse(200, $imageTasksByKey[$key]) : $jsonResponse(404, []);
        };
        $GLOBALS['modelHubImageTask'] = static function (string $id, array $headers, array $options) use (&$imageTaskGets, &$imageTasks, $jsonResponse): Response {
            $imageTaskGets[] = $id;
            check($headers['Authorization'] === 'Bearer fixture-hub-key' && !$options['follow_redirects'], '服务端凭原 Key 查询图片任务');
            return isset($imageTasks[$id]) ? $jsonResponse(200, $imageTasks[$id]) : $jsonResponse(404, []);
        };
        $imageStatusPath = 'v1.model_hub/imageTestStatus';
        check($send([], $token, 'GET', path: $imageStatusPath)['data'] === [], '尚无图片任务时最新记录为空');
        $replies[] = $imageTaskReply('req_image', [], 'queued');
        $replies[] = $imageTaskReply('req_image_no_archive', [['url' => 'https://cdn.example.test/sample.png']]);
        $replies[] = [402, 'req_image_balance', '', ['error' => ['code' => 'insufficient_balance']]];
        $replies[] = [502, 'req_image_archive', '', ['error' => ['code' => 'object_storage_error']]];
        $replies[] = $imageTaskReply('req_image_invalid', [['url' => 'javascript:alert(1)']]);

        $queued = $send($selectedImage, $token, path: $imagePath)['data'];
        check($queued['status'] === 'reserved' && $queued['image_status'] === 'queued'
            && $queued['gateway_image_task_id'] === 'imgt_image' && $queued['provider'] === 'ark' && $queued['size'] === '1.5K'
            && $queued['model'] === $selectedModel && $imageTaskGets === []
            && $send([], $sameTenantOtherToken, 'GET', path: $imageStatusPath)['data'] === [],
            '提交即返回网关任务号，其他登录用户无法恢复此任务');
        $imageTasks['imgt_image'] = $imageTaskReply('req_image', [], 'in_progress')[3];
        check($send([], $token, 'GET', path: $imageStatusPath)['data']['image_status'] === 'in_progress',
            '重新打开页面可从最新图片任务恢复生成进度');
        $imageTasks['imgt_image'] = $imageTaskReply('req_image', [['id' => 'img_fixture', 'url' => $imageURL]])[3];
        $image = $send([], $token, 'GET', path: $imageStatusPath)['data'];
        check($image['status'] === 'settled' && $image['reason'] === '' && $image['call_id'] !== $data['call_id']
            && $image['request_id'] === 'frontend-1' && $image['model_hub_request_id'] === 'req_image'
            && $image['provider'] === 'ark' && $image['model'] === $selectedModel && $image['size'] === '1.5K'
            && $image['estimated_units'] === 1 && $image['actual_units'] === 1 && $image['reserved_points'] === '10.00'
            && $image['charged_points'] === '10.00' && $image['images'] === [['url' => $imageURL, 'id' => 'img_fixture']]
            && $imageBalance() === [60.0, 60.0] && !str_contains(json_encode($image), 'fixture-hub-key'),
            '接口返回可预览图片，按实际一张结算，密钥只留在 Server');
        [$imageEndpoint, $imageHeaders, $imagePayload, $imageOptions] = $httpCalls[$imageCallOffset];
        [$quoteHeaders, $quoteSpec, $quoteOptions] = $quoteCalls[0];
        check($quoteSpec === ['capability' => 'image', 'model' => $selectedModel, 'n' => 1, 'size' => '1.5K']
            && $quoteHeaders['authorization'] === 'Bearer fixture-hub-key' && $quoteHeaders['x-model-hub-provider'] === 'ark'
            && $quoteOptions['follow_redirects'] === false && $chargeCalls === ['req_image'],
            '生图按选定供应商、模型和张数报价，并按网关请求号取真实账单');
        check($imageEndpoint === 'https://hub.test/v1/images/tasks' && strlen($imageHeaders['idempotency-key']) === 64
            && $imageHeaders['authorization'] === 'Bearer fixture-hub-key' && $imageHeaders['x-model-hub-provider'] === 'ark'
            && $imagePayload === ['model' => $selectedModel, 'prompt' => '生成一张海报', 'n' => 1, 'response_format' => 'url', 'size' => '1.5K']
            && $imageOptions['connect_timeout'] === 5 && $imageOptions['timeout'] === 30
            && $imageOptions['follow_redirects'] === false, '按提交的供应商、模型和分辨率，用 URL 格式派单');
        $beforeReplayCatalogGets = $imageCatalogGets;
        $imageCatalog = ['models' => [], 'skus' => []];
        check($send($selectedImage, $token, path: $imagePath)['data'] === $image
            && $send(array_replace($selectedImage, ['prompt' => '换一张']), $token, path: $imagePath)['code'] === 0
            && $send(array_replace($selectedImage, ['size' => '1K']), $token, path: $imagePath)['code'] === 0
            && $send(array_replace($selectedImage, ['provider' => 'bailian']), $token, path: $imagePath)['code'] === 0
            && $send(array_replace($selectedImage, ['model' => 'qwen-image-3.0-pro']), $token, path: $imagePath)['code'] === 0
            && $imageCatalogGets === $beforeReplayCatalogGets
            && count($httpCalls) === $imageCallOffset + 1 && $imageBalance() === [60.0, 60.0],
            '模型下架不影响原任务重放，更换提示词、供应商、模型或分辨率需要新请求号');

        $nextImage = static fn(string $requestId): array =>
            $send(array_replace($imageInput, ['request_id' => $requestId]), $token, path: $imagePath)['data'];
        $noArchive = $nextImage('image-no-archive');
        check($noArchive['status'] === 'settled' && $noArchive['images'] === [['url' => 'https://cdn.example.test/sample.png']]
            && $imageBalance() === [50.0, 50.0], '无归档时可以预览上游 HTTPS 地址');
        [, $legacyHeaders, $legacyPayload] = $httpCalls[$imageCallOffset + 1];
        check($legacyHeaders['x-model-hub-provider'] === 'bailian' && $legacyPayload['model'] === 'qwen-image-3.0-pro'
            && !isset($legacyPayload['size']), '已部署旧测试页同时省略三个规格时沿用默认模型和上游默认分辨率');
        $rejectedImage = $nextImage('image-balance');
        check($rejectedImage['status'] === 'refunded' && $rejectedImage['reason'] === 'insufficient_balance'
            && !isset($rejectedImage['images']) && $imageBalance() === [50.0, 50.0], '明确拒绝释放整笔预占');
        $unknownImage = $nextImage('image-archive');
        $invalidImage = $nextImage('image-invalid');
        foreach ([$unknownImage, $invalidImage] as $needsReview) {
            check($needsReview['status'] === 'needs_review' && $needsReview['reason'] === 'upstream_unknown'
                && $needsReview['actual_units'] === null && $needsReview['charged_points'] === '0.00'
                && !isset($needsReview['images']), '归档失败或图片链接无效时保留预占，不展示图片或确认扣费');
        }
        check($unknownImage['model_hub_request_id'] === 'req_image_archive'
            && $nextImage('image-archive') === $unknownImage && count($httpCalls) === $imageCallOffset + 5
            && $imageBalance() === [30.0, 30.0], '不确定调用保留请求号，相同请求不再次生成');

        $videoPath = 'v1.model_hub/videoTest';
        $modelsPath = 'v1.model_hub/videoTestModels';
        $statusPath = 'v1.model_hub/videoTestStatus';
        $contentPath = 'v1.model_hub/videoTestContent';
        $videoInput = ['request_id' => 'video-1', 'prompt' => '  海边的日落  ', 'size' => '1280x720', 'seconds' => 5];
        $db->name('tenant')->where('id', 2)->update(['point_balance' => 60]);
        $db->name('user')->where('id', 2)->update(['user_money' => 60]);
        $videoCallOffset = count($httpCalls);
        $videoRows = $db->name('model_hub_call')->count();
        foreach ([['size' => null], ['seconds' => null], ['size' => 'auto'], ['size' => '0x720'], ['size' => ['1280x720']],
            ['seconds' => -1], ['seconds' => 0], ['seconds' => 1.5], ['seconds' => true], ['seconds' => '4294967296']] as $invalidSpec) {
            $input = array_filter(array_replace($videoInput, $invalidSpec), static fn($value) => $value !== null);
            check($send($input, $token, path: $videoPath)['code'] === 0, '视频提交拒绝缺失或错误的尺寸和秒数');
        }
        check($db->name('model_hub_call')->count() === $videoRows && count($httpCalls) === $videoCallOffset
            && $imageBalance() === [60.0, 60.0], '无效规格在预占和供应商派单前返回');
        $GLOBALS['modelHubEnv']['model_hub.notify_secret'] = 'test-webhook-only-secret';
        $onlySecret = $send($videoInput, $token, path: $videoPath);
        unset($GLOBALS['modelHubEnv']['model_hub.notify_secret']);
        $GLOBALS['modelHubEnv']['model_hub.notify_webhook_id'] = 'wh_fixture';
        $onlyId = $send($videoInput, $token, path: $videoPath);
        check($onlySecret['code'] === 0 && $onlyId === $onlySecret && str_contains($onlyId['msg'], 'NOTIFY_WEBHOOK_ID')
            && $db->name('model_hub_call')->count() === $videoRows && count($httpCalls) === $videoCallOffset
            && $imageBalance() === [60.0, 60.0], '回调 ID 或密钥缺失时，在创建调用和预占前拒绝');
        $GLOBALS['modelHubEnv']['model_hub.notify_secret'] = 'test-webhook-only-secret';
        $replies[] = [202, 'req_video', '', ['id' => 'vid_one', 'status' => 'queued']];
        $replies[] = [202, 'req_failed_video', '', ['id' => 'vid_two', 'status' => 'queued']];
        $replies[] = [503, 'req_video_unknown', '', ['error' => ['code' => 'submission_unknown']], '/v1/videos/vid_three'];
        $replies[] = [404, 'req_rejected_video', '', ['error' => ['code' => 'webhook_not_found']]];

        $offer = static fn(string $id, array $limits, bool $text = true, array $capabilities = ['video']): array => [
            'id' => $id, 'name' => strtoupper($id), 'capabilities' => $capabilities,
            'model_metadata' => ['video' => ['features' => ['text' => $text], 'limits' => $limits]],
        ];
        $wanLimits = ['sizes' => ['1280x720', 'auto', '720x1280', '1280x720'], 'min_seconds' => 2, 'max_seconds' => 30];
        $arkLimits = ['sizes' => ['864x480'], 'min_seconds' => 4, 'max_seconds' => 15];
        $catalog = [['id' => 'shared.video', 'providers' => [
            $offer('bailian', $wanLimits), $offer('ark', $arkLimits), $offer('only_image', $arkLimits, true, ['image']),
            $offer('only_first_frame', $arkLimits, false), $offer('missing_duration', ['sizes' => ['1280x720']]),
            $offer('no_size', array_replace($arkLimits, ['sizes' => ['auto']])),
            $offer('bad_range', array_replace($arkLimits, ['max_seconds' => 1])),
        ]]];
        $beforeVideoCatalog = $imageCatalogGets;
        $videoGets = [];
        $videoResponses = [
            [200, 'application/json', json_encode(['id' => 'vid_one', 'status' => 'in_progress'], JSON_THROW_ON_ERROR)],
            [200, 'application/octet-stream', "\x00\x00\x00\x18ftypmp42"],
            [200, 'application/json', json_encode(['id' => 'vid_two', 'status' => 'failed', 'error' => ['code' => 'video_failed']], JSON_THROW_ON_ERROR)],
            [200, 'application/json', json_encode(['id' => 'vid_three', 'status' => 'queued'], JSON_THROW_ON_ERROR)],
        ];
        $GLOBALS['modelHubGet'] = static function (string $url, array $headers, array $options) use (&$videoGets, &$videoResponses): Response {
            check($url !== 'https://hub.test/v1/models', '视频列表应读取统一目录快照');
            $videoGets[] = [$url, $headers, $options];
            [$status, $type, $body] = array_shift($videoResponses);
            $response = new Response();
            $response->status_code = $status;
            $response->headers['content-type'] = $type;
            $response->body = $body;
            return $response;
        };

        check($send([], method: 'GET', path: $modelsPath)['code'] === 0
            && $send([], $token, path: $modelsPath)['msg'] === '仅支持 GET 请求' && $imageCatalogGets === $beforeVideoCatalog,
            '仅登录用户可用 GET 加载视频规格');
        $videoSKUs = [
            $sku('video', 'shared.video', '', [$rate('video_seconds', 7_500_000)]),
            $sku('video', 'shared.video', '720p', [$rate('video_seconds', 600_000_000)]),
        ];
        $imageCatalog = ['models' => $catalog, 'skus' => $videoSKUs];
        ModelHubCatalogService::sync();
        $catalogResponse = $send([], $token, 'GET', path: $modelsPath)['data'];
        check($catalogResponse['models'] === [
            ['provider' => 'bailian', 'provider_name' => 'BAILIAN', 'model' => 'shared.video', 'sizes' => ['1280x720', '720x1280'], 'min_seconds' => 2, 'max_seconds' => 30],
            ['provider' => 'ark', 'provider_name' => 'ARK', 'model' => 'shared.video', 'sizes' => ['864x480'], 'min_seconds' => 4, 'max_seconds' => 15],
        ] && $imageCatalogGets === $beforeVideoCatalog + 1,
            '从网关目录逐个供应商返回支持文生视频且规格完整的模型');
        $videoSpec = ['capability' => 'video', 'model' => 'shared.video', 'size' => '720x1280', 'seconds' => 5];
        $beforeVideoPreviewQuotes = count($quoteCalls);
        check(ModelHubCatalogService::quote('bailian', $videoSpec) === [
            'estimated_amount_nano' => 3_000_000_000, 'sku_id' => 'sku_video_720p', 'price_version' => 7, 'provider' => 'bailian',
        ] && count($quoteCalls) === $beforeVideoPreviewQuotes, '竖屏按同档分辨率精确匹配 SKU 并在本地按秒计算预占');
        $catalogSource = $GLOBALS['modelHubImageCatalog'];
        $GLOBALS['modelHubImageCatalog'] = static fn() => $jsonResponse(401, ['error' => ['code' => 'invalid_api_key']]);
        try {
            ModelHubCatalogService::sync();
            check(false, '同步错误必须返回');
        } catch (RuntimeException $error) {
            check(str_contains($error->getMessage(), 'HTTP 401'), '同步返回网关状态');
        }
        $GLOBALS['modelHubImageCatalog'] = $catalogSource;
        check($send([], $token, 'GET', path: $modelsPath)['data'] === $catalogResponse
            && $imageCatalogGets === $beforeVideoCatalog + 1
            && $db->name('model_hub_call')->count() === $videoRows && $imageBalance() === [60.0, 60.0],
            '同步失败保留上一次成功目录，读取不发请求或预占');
        check($send($videoInput, path: $videoPath)['code'] === 0 && count($httpCalls) === $videoCallOffset,
            '视频生成沿用登录鉴权');
        $video = $send($videoInput, $token, path: $videoPath)['data'];
        [$quoteHeaders, $quoteSpec] = end($quoteCalls);
        check($quoteHeaders['x-model-hub-provider'] === 'bailian' && $quoteSpec === [
            'capability' => 'video', 'model' => 'wan3.0-video', 'size' => '1280x720', 'seconds' => 5,
        ], '视频按生成所选供应商、模型、尺寸和时长取报价');
        [$videoEndpoint, $videoHeaders, $videoPayload] = $httpCalls[$videoCallOffset];
        $videoKey = $videoHeaders['idempotency-key'] ?? '';
        check($video['request_id'] === 'video-1' && $video['status'] === 'reserved' && $video['video_status'] === 'queued'
            && $video['reserved_points'] === '10.00' && $video['charged_points'] === '0.00'
            && $video['gateway_video_id'] === 'vid_one' && $video['model_hub_request_id'] === 'req_video'
            && $video['provider'] === 'bailian' && $video['model'] === 'wan3.0-video' && $imageBalance() === [50.0, 50.0]
            && $video['size'] === '1280x720' && $video['seconds'] === 5
            && $videoEndpoint === 'https://hub.test/v1/videos' && strlen($videoKey) === 64
            && $videoHeaders['x-model-hub-webhook-id'] === 'wh_fixture' && !isset($videoHeaders['x-model-hub-notify'])
            && !in_array('test-webhook-only-secret', $videoHeaders, true)
            && $videoPayload === ['model' => 'wan3.0-video', 'prompt' => '海边的日落', 'size' => '1280x720', 'seconds' => 5],
            '视频先预占再异步派单，仅发送已注册 Webhook ID 和固定幂等键');
        check($send(array_replace($videoInput, ['seconds' => '5']), $token, path: $videoPath)['data'] === $video
            && $send(array_replace($videoInput, ['prompt' => '换一个']), $token, path: $videoPath)['code'] === 0
            && $send(array_replace($videoInput, ['size' => '720x1280']), $token, path: $videoPath)['code'] === 0
            && $send(array_replace($videoInput, ['seconds' => 8]), $token, path: $videoPath)['code'] === 0
            && count($httpCalls) === $videoCallOffset + 1 && $imageCatalogGets === $beforeVideoCatalog + 1,
            '视频规格参与幂等校验，提交不必重复加载目录');
        $videoQuery = ['call_id' => $video['call_id']];
        check($send([], $sameTenantOtherToken, 'GET', path: $statusPath, query: $videoQuery)['code'] === 0
            && $dispatch([], $sameTenantOtherToken, 'GET', path: $contentPath, query: $videoQuery)->getCode() === 404
            && $send([], $token, 'GET', 1, $statusPath, $videoQuery)['code'] === 0 && $videoGets === [],
            '查询和媒体下载都先校验用户和租户归属');
        check($send([], $token, 'GET', path: $statusPath, query: $videoQuery)['data']['video_status'] === 'in_progress'
            && $imageBalance() === [50.0, 50.0], '网关轮询更新进行中状态，不提前结算');

        $callback = static function (
            array $event, string $signatureSecret = 'test-webhook-only-secret', int $offset = 0, string $webhookId = 'wh_fixture'
        ) use ($dispatch): int {
            $timestamp = (string)(time() + $offset);
            $body = json_encode($event, JSON_THROW_ON_ERROR);
            return $dispatch($event, tenantId: 0, path: 'v1.model_hub/notify', headers: [
                'x-model-hub-webhook-id' => $webhookId,
                'x-model-hub-timestamp' => $timestamp,
                'x-model-hub-signature' => hash_hmac('sha256', $timestamp . '.' . $body, $signatureSecret),
            ])->getCode();
        };
        $event = ['event_id' => 'evt_one', 'type' => 'video.completed', 'request_key' => $videoKey, 'video_id' => 'vid_one', 'status' => 'completed'];
        check($callback($event, 'invalid') === 401 && $callback($event, offset: -360) === 401
            && $callback($event, webhookId: 'wh_someone_else') === 401
            && $callback(array_replace($event, ['video_id' => 'vid_wrong'])) === 409 && $imageBalance() === [50.0, 50.0],
            '回调拒绝错误签名、过期时间、不一致的 Webhook ID 和视频 ID');
        check($callback($event) === 204 && $callback($event) === 204, '合法回调及重放均成功确认');
        $done = $send([], $token, 'GET', path: $statusPath, query: $videoQuery)['data'];
        check($done['status'] === 'settled' && $done['video_status'] === 'completed'
            && $done['charged_points'] === '10.00' && $imageBalance() === [50.0, 50.0] && count($videoGets) === 1,
            '回调结算后轮询直接读取同一终态，重复回调不扣第二笔');
        $media = $dispatch([], $token, 'GET', path: $contentPath, query: $videoQuery);
        check($media->getCode() === 200 && $media->getHeader('Content-Type') === 'video/mp4'
            && $media->getHeader('Cache-Control') === 'private, no-store' && $media->getContent() === "\x00\x00\x00\x18ftypmp42"
            && $videoGets[1][0] === 'https://hub.test/v1/videos/vid_one/content'
            && $videoGets[1][1]['Authorization'] === 'Bearer fixture-hub-key'
            && $videoGets[1][2]['follow_redirects'] === false, '已结算视频可通过所有者接口获取二进制内容');

        $nextVideo = static fn(string $id): array =>
            $send(array_replace($videoInput, ['request_id' => $id]), $token, path: $videoPath)['data'];
        $failedVideo = $nextVideo('video-2');
        $failed = $send([], $token, 'GET', path: $statusPath, query: ['call_id' => $failedVideo['call_id']])['data'];
        $failedKey = $httpCalls[$videoCallOffset + 1][1]['idempotency-key'];
        $failedEvent = ['event_id' => 'evt_two', 'type' => 'video.failed', 'request_key' => $failedKey, 'video_id' => 'vid_two', 'status' => 'failed'];
        check($failed['status'] === 'refunded' && $failed['charged_points'] === '0.00'
            && $callback($failedEvent) === 204 && $imageBalance() === [50.0, 50.0],
            '轮询先发现失败时退回预占，随后到达的回调不会再次退款');
        $pendingVideo = $nextVideo('video-3');
        check($pendingVideo['status'] === 'needs_review' && $pendingVideo['gateway_video_id'] === 'vid_three'
            && $pendingVideo['reason'] === 'submission_unknown' && $nextVideo('video-3') === $pendingVideo
            && count($httpCalls) === $videoCallOffset + 3 && $imageBalance() === [40.0, 40.0],
            '不明确的派单保留回执定位和预占，同请求不重新生成');
        $pendingQuery = ['call_id' => $pendingVideo['call_id']];
        check($send([], $token, 'GET', path: $statusPath, query: $pendingQuery)['data'] === $pendingVideo,
            '网关仅显示本地排队时不能解除未知受理状态');
        $rejectedVideo = $nextVideo('video-4');
        check($rejectedVideo['status'] === 'refunded' && $rejectedVideo['reason'] === 'webhook_not_found'
            && $imageBalance() === [40.0, 40.0], '网关拒绝通知配置时确认未派单并退回预占');
        // 模拟进程在保存上游响应前退出，原调用与预占仍在库中。
        $db->name('model_hub_call')->where('id', $pendingVideo['call_id'])->update([
            'status' => 'running', 'reason' => '', 'create_time' => time() - 61,
            'unit_price' => 10, // 旧版调用没有网关报价，保留原始单位价格。
            'result' => json_encode(['request_id' => 'video-3', 'provider' => 'bailian', 'video_status' => 'queued'], JSON_THROW_ON_ERROR),
        ]);
        $aged = $send([], $token, 'GET', path: $statusPath, query: $pendingQuery)['data'];
        check($aged['status'] === 'needs_review' && $aged['video_status'] === 'submission_unknown'
            && !isset($aged['size']) && !isset($aged['seconds'])
            && $aged['gateway_video_id'] === '' && count($httpCalls) === $videoCallOffset + 4 && count($videoGets) === 4
            && $imageBalance() === [40.0, 40.0], '进程中断遗留的无任务号预占进入待核对，查询不会重新派单');
        $lateEvent = [
            'event_id' => 'evt_three', 'type' => 'video.completed', 'request_key' => $httpCalls[$videoCallOffset + 2][1]['idempotency-key'],
            'video_id' => 'vid_three', 'status' => 'completed',
        ];
        check($callback($lateEvent) === 204, '唯有有效晚到回调能补记遗留调用单的视频 ID');
        $recovered = $send([], $token, 'GET', path: $statusPath, query: $pendingQuery)['data'];
        check($recovered['status'] === 'settled' && $recovered['gateway_video_id'] === 'vid_three'
            && $recovered['charged_points'] === '10.00' && $imageBalance() === [40.0, 40.0]
            && !in_array('vid_three', $chargeCalls, true), '有效晚到回调认领旧版调用单，按原单价结算');
        unset($GLOBALS['modelHubEnv']['model_hub.notify_webhook_id'], $GLOBALS['modelHubEnv']['model_hub.notify_secret']);
        $replies[] = [202, 'req_video_no_webhook', '', ['id' => 'vid_four', 'status' => 'queued']];
        $videoResponses[] = [200, 'application/json', json_encode(['id' => 'vid_four', 'status' => 'completed'], JSON_THROW_ON_ERROR)];
        $noWebhook = $nextVideo('video-5');
        $unsignedStatus = $callback($lateEvent);
        $polled = $send([], $token, 'GET', path: $statusPath, query: ['call_id' => $noWebhook['call_id']])['data'];
        check($noWebhook['status'] === 'reserved' && !isset($httpCalls[$videoCallOffset + 4][1]['x-model-hub-webhook-id'])
            && $unsignedStatus === 401 && $polled['status'] === 'settled' && $imageBalance() === [30.0, 30.0],
            '两项留空时可提交并轮询视频，通知入口仍要求登记验签');

        foreach (['image' => $nextImage, 'video' => $nextVideo] as $capability => $submit) {
            [$tenantBefore, $userBefore] = $imageBalance();
            foreach (['billing_unavailable', 'request_log_unavailable'] as $code) {
                $requestId = $capability . '-' . $code;
                $replies[] = [503, $requestId, '', ['error' => ['code' => $code]]];
                $refunded = $submit($requestId);
                check($refunded['status'] === 'refunded' && $refunded['reason'] === $code
                    && $refunded['reserved_points'] === '10.00' && $refunded['charged_points'] === '0.00'
                    && $imageBalance() === [$tenantBefore, $userBefore],
                    "$capability 网关在派单前返回 503 $code 时，租户和用户的预占均全额返还");
            }
            $requestId = $capability . '-unknown-503';
            $replies[] = [503, $requestId, '', ['error' => ['code' => 'upstream_error']]];
            $unknown = $submit($requestId);
            check($unknown['status'] === 'needs_review' && $unknown['charged_points'] === '0.00'
                && $imageBalance() === [$tenantBefore - 10.0, $userBefore - 10.0],
                "$capability 网关返回未确认派单阶段的 503 时，保留租户和用户的预占");
        }

        $balanceBeforeAuth = $imageBalance();
        $postsBeforeAuth = count($httpCalls);
        $chargesBeforeAuth = count($chargeCalls);
        $tenantLogsBeforeAuth = $db->name('tenant_point_log')->count();
        $userLogsBeforeAuth = $db->name('user_account_log')->count();
        $getsBeforeAuth = count($videoGets);
        $authError = ['error' => ['code' => 'upstream_auth_error']];
        $replies[] = [502, 'req_video_auth_error', '', $authError, '/v1/videos/vid_auth_error'];
        $authRejected = $nextVideo('video-auth-error');
        check($authRejected['status'] === 'refunded' && $authRejected['video_status'] === 'failed'
            && $authRejected['reason'] === 'upstream_auth_error' && $authRejected['charged_points'] === '0.00'
            && $authRejected['reserved_points'] === '10.00' && $authRejected['gateway_video_id'] === 'vid_auth_error'
            && $authRejected['model_hub_request_id'] === 'req_video_auth_error' && $imageBalance() === $balanceBeforeAuth,
            '提交收到明确的上游鉴权拒绝时保留任务号并全额退款');
        check($nextVideo('video-auth-error') === $authRejected
            && $send([], $token, 'GET', path: $statusPath, query: ['call_id' => $authRejected['call_id']])['data'] === $authRejected
            && count($httpCalls) === $postsBeforeAuth + 1 && count($videoGets) === $getsBeforeAuth
            && count($chargeCalls) === $chargesBeforeAuth
            && $db->name('tenant_point_log')->count() === $tenantLogsBeforeAuth + 2
            && $db->name('user_account_log')->count() === $userLogsBeforeAuth + 2
            && $imageBalance() === $balanceBeforeAuth, '拒绝后重复提交、查询均不重复派单或退款');

        $replies[] = [502, 'req_video_gateway_error', '', ['error' => ['code' => 'upstream_error']], '/v1/videos/vid_gateway_error'];
        $uncertainVideo = $nextVideo('video-gateway-error');
        $videoResponses[] = [502, 'application/json', json_encode($authError, JSON_THROW_ON_ERROR)];
        check($uncertainVideo['status'] === 'needs_review' && $uncertainVideo['video_status'] === 'submission_unknown'
            && $uncertainVideo['gateway_video_id'] === 'vid_gateway_error'
            && $send([], $token, 'GET', path: $statusPath, query: ['call_id' => $uncertainVideo['call_id']])['data'] === $uncertainVideo
            && count($chargeCalls) === $chargesBeforeAuth && count($videoGets) === $getsBeforeAuth + 1
            && $imageBalance() === [$balanceBeforeAuth[0] - 10.0, $balanceBeforeAuth[1] - 10.0],
            '普通 502 提交失败或查询返回鉴权失败时不把任务判定为已拒绝，保留预占');

        $db->name('tenant')->where('id', 2)->update(['point_balance' => 100]);
        $db->name('user')->where('id', 2)->update(['user_money' => 100]);
        $initialMediaPosts = count($httpCalls);
        $initialMediaRows = $db->name('model_hub_call')->count();
        $initialQuoteCount = count($quoteCalls);
        $quoteStatus = 503;
        foreach ([[$imagePath, $imageInput], [$videoPath, $videoInput]] as [$path, $input]) {
            $result = $send(array_replace($input, ['request_id' => 'quote-unavailable']), $token, path: $path);
            check($result['code'] === 0 && count($httpCalls) === $initialMediaPosts
                && $db->name('model_hub_call')->count() === $initialMediaRows && $imageBalance() === [100.0, 100.0],
                '报价不可用时，两端不预占、不建单、不派发生成');
        }
        check(count($quoteCalls) === $initialQuoteCount + 2, '两个媒体接口分别访问网关询价');
        $quoteStatus = 200;
        $quoteNano = 50_000_001;
        $generatedImage = static fn(string $id): array => $imageTaskReply($id, [['url' => $imageURL]]);
        $replies[] = $generatedImage('req_discounted');
        $deferred = $nextImage('image-discount');
        $query = ['call_id' => $deferred['call_id']];
        check($deferred['reason'] === 'billing_pending' && $deferred['status'] === 'needs_review'
            && $deferred['reserved_points'] === '5.01' && $deferred['charged_points'] === '0.00'
            && !isset($deferred['images']) && $imageBalance() === [94.99, 94.99],
            '报价向上取到百分之一点；已有图片但账单未出时保留预占');
        $getsBefore = count($chargeCalls);
        check($send([], $sameTenantOtherToken, 'GET', path: $imageStatusPath, query: $query)['code'] === 0
            && count($chargeCalls) === $getsBefore, '同租户其他用户不能读取或对账此图片');
        // 账单身份必须匹配当前调用；不能用其他请求的实扣金额结算。
        $charges['req_discounted'] = $bill('req_another', 'req_another', 'settled', 10);
        check($send([], $token, 'GET', path: $imageStatusPath, query: $query)['data'] === $deferred,
            '错误账单仍保留原预占');
        foreach ([['id' => 'req_discounted'], ['charged_amount_nano' => '0'],
            ['id' => 'req_discounted', 'charged_amount_nano' => PHP_INT_MAX . '0'],
            ['id' => 'req_discounted', 'charged_amount_nano' => 0]] as $invalidFields) {
            $charges['req_discounted'] = ['status' => 'settled', 'request_id' => 'req_discounted'] + $invalidFields;
            check($nextImage('image-discount') === $deferred && $imageBalance() === [94.99, 94.99],
                '账单缺少 ID 或金额、金额超限或不是十进制字符串时不能按零元结算');
        }
        $charges['req_discounted'] = $bill('req_discounted', 'req_discounted', 'settled', 31_649_999);
        $released = $nextImage('image-discount');
        check($released['call_id'] === $deferred['call_id'] && $released['status'] === 'settled'
            && $released['charged_points'] === '3.16' && $released['images'] === [['url' => $imageURL]]
            && $imageBalance() === [96.84, 96.84], '同请求重试取回原图，按实际账单返还差额');
        $getsBefore = count($chargeCalls);
        check($send([], $token, 'GET', path: $imageStatusPath, query: $query)['data'] === $released
            && count($chargeCalls) === $getsBefore && count($quoteCalls) === $initialQuoteCount + 3
            && count($httpCalls) === $initialMediaPosts + 1, '图片对账和终态重放不重复生成、询价或结算');
        $replies[] = $generatedImage('req_surcharge');
        $charges['req_surcharge'] = $bill('req_surcharge', 'req_surcharge', 'settled', 70_050_000);
        $surcharge = $nextImage('image-surcharge');
        check($surcharge['charged_points'] === '7.01' && $surcharge['reserved_points'] === '5.01'
            && $imageBalance() === [89.83, 89.83], '生图实扣在半分点时进位，只补扣差额');

        $GLOBALS['modelHubEnv']['model_hub.notify_secret'] = 'test-webhook-only-secret';
        $GLOBALS['modelHubEnv']['model_hub.notify_webhook_id'] = 'wh_fixture';
        $quoteNano = 80_000_001;
        $replies[] = [202, 'req_video_discount', '', ['id' => 'vid_discount', 'status' => 'queued']];
        $discountVideo = $nextVideo('video-discount');
        $discountEvent = [
            'event_id' => 'evt_discount', 'type' => 'video.completed', 'status' => 'completed',
            'request_key' => end($httpCalls)[1]['idempotency-key'], 'video_id' => 'vid_discount',
        ];
        $charges['vid_discount'] = $bill('vid_discount', 'req_video_discount', 'reserved');
        check($discountVideo['reserved_points'] === '8.01' && $callback($discountEvent) === 503
            && $imageBalance() === [81.82, 81.82], '视频完成但账单仍预占时，回调请求重试，两端保留预占');
        $charges['vid_discount'] = $bill('vid_discount', 'req_video_discount', 'settled', 26_550_000);
        check($callback($discountEvent) === 204 && $callback($discountEvent) === 204, '账单确认后重复通知幂等成功');
        $discountVideo = $send([], $token, 'GET', path: $statusPath, query: ['call_id' => $discountVideo['call_id']])['data'];
        check($discountVideo['charged_points'] === '2.66' && $discountVideo['status'] === 'settled'
            && $imageBalance() === [87.17, 87.17] && count($httpCalls) === $initialMediaPosts + 3,
            '视频依照 vid 对应的真实账单退款，回调和轮询不会重复结算');
        $replies[] = [202, 'req_video_surcharge', '', ['id' => 'vid_surcharge', 'status' => 'queued']];
        $surchargeVideo = $nextVideo('video-surcharge');
        $videoResponses[] = [200, 'application/json', '{"id":"vid_surcharge","status":"completed"}'];
        $charges['vid_surcharge'] = $bill('vid_surcharge', 'req_video_surcharge', 'settled', 99_040_000);
        $surchargeVideo = $send([], $token, 'GET', path: $statusPath, query: ['call_id' => $surchargeVideo['call_id']])['data'];
        check($surchargeVideo['charged_points'] === '9.90' && $surchargeVideo['reserved_points'] === '8.01'
            && $imageBalance() === [77.27, 77.27], '轮询也按视频最终费用补扣差额');

        $replies[] = [202, 'req_video_release', '', ['id' => 'vid_release', 'status' => 'queued']];
        $releaseVideo = $nextVideo('video-release');
        $releaseEvent = [
            'event_id' => 'evt_release', 'type' => 'video.failed', 'status' => 'failed',
            'request_key' => end($httpCalls)[1]['idempotency-key'], 'video_id' => 'vid_release',
        ];
        check($callback($releaseEvent) === 503 && $imageBalance() === [69.26, 69.26],
            '确认视频失败但账单尚缺时继续预占，等待回调重试');
        $charges['vid_release'] = $bill('vid_release', 'req_video_release', 'released', 0);
        check($callback($releaseEvent) === 204 && $callback($releaseEvent) === 204
            && $nextVideo('video-release')['status'] === 'refunded' && $imageBalance() === [77.27, 77.27],
            '确认账单已释放后才全额退款，重复通知和提交无重复流水');
        $replies[] = $generatedImage('req_free_image');
        $charges['req_free_image'] = $bill('req_free_image', 'req_free_image', 'settled', 0);
        $free = $nextImage('free-image');
        check($free['status'] === 'settled' && $free['charged_points'] === '0.00'
            && $free['images'] === [['url' => $imageURL]] && $imageBalance() === [77.27, 77.27],
            '真实零实扣的成功图片可交付且全额释放预占');

        $db->name('tenant')->where('id', 2)->update(['point_balance' => 7]);
        $db->name('user')->where('id', 2)->update(['user_money' => 7]);
        $quoteNano = 50_000_000;
        $replies[] = $generatedImage('req_extra_funds');
        $charges['req_extra_funds'] = $bill('req_extra_funds', 'req_extra_funds', 'settled', 123_500_000);
        $waitForFunds = $nextImage('extra-funds');
        $getsBefore = count($chargeCalls);
        $postsBefore = count($httpCalls);
        $tenantLogCount = $db->name('tenant_point_log')->count();
        $userLogCount = $db->name('user_account_log')->count();
        check($waitForFunds['status'] === 'needs_review' && $waitForFunds['reason'] === 'settlement_failed'
            && $waitForFunds['charged_points'] === '0.00' && $waitForFunds['reserved_points'] === '5.00'
            && $nextImage('extra-funds') === $waitForFunds && $imageBalance() === [2.0, 2.0]
            && $db->name('tenant_point_log')->count() === $tenantLogCount && $db->name('user_account_log')->count() === $userLogCount,
            '补款余额不足时只保留预占，重试不会留下额外的扣费流水');
        $db->name('tenant')->where('id', 2)->update(['point_balance' => 17]);
        $db->name('user')->where('id', 2)->update(['user_money' => 17]);
        $topUp = $nextImage('extra-funds');
        $query = ['call_id' => $topUp['call_id']];
        check($topUp['status'] === 'settled' && $topUp['charged_points'] === '12.35'
            && $send([], $token, 'GET', path: $imageStatusPath, query: $query)['data'] === $topUp
            && count($httpCalls) === $postsBefore && count($chargeCalls) === $getsBefore
            && $db->name('tenant_point_log')->count() === $tenantLogCount + 1
            && $db->name('user_account_log')->count() === $userLogCount + 1 && $imageBalance() === [9.65, 9.65],
            '充值后复用已确认账单，两方各新增一笔 7.35 点的差额流水');

        $quoteNano = 10_000_000;
        $beforeCallback = $imageBalance();
        $replies[] = [503, 'req_lost_trace', '', ['error' => ['code' => 'upstream_error']]];
        $lost = $nextImage('image-lost-submit');
        $imageHeaders = end($httpCalls)[1];
        $event = ['event_id' => 'evt_image_lost', 'type' => 'image.completed', 'status' => 'completed',
            'request_key' => $imageHeaders['idempotency-key'], 'image_task_id' => 'imgt_lost',
            'data' => [['url' => 'https://signed-event.invalid/ignored.jpg']]];
        $postCount = count($httpCalls);
        check(($imageHeaders['x-model-hub-webhook-id'] ?? '') === 'wh_fixture' && $lost['reason'] === 'upstream_unknown'
            && $nextImage('image-lost-submit') === $lost && count($httpCalls) === $postCount
            && $callback($event, 'wrong') === 401 && $callback($event) === 503,
            '派单结果丢失不重发；只有已签名的通知可尝试用网关任务号认领原调用');
        $imageTasks['imgt_lost'] = $imageTaskReply('req_lost', [], 'in_progress')[3];
        check($callback($event) === 503, '签名通知不能绕过真实任务状态或提前结算');
        $imageTasks['imgt_lost'] = $imageTaskReply('req_lost', [['url' => $imageURL]])[3];
        check($callback($event) === 503, '确认生成成功但尚无账单时请求回调重试');
        $charges['req_lost'] = $bill('req_lost', 'req_lost', 'settled', 0);
        check($callback($event) === 204 && $callback($event) === 204
            && $callback(array_replace($event, ['image_task_id' => 'imgt_other'])) === 409,
            '原始账单确认后幂等应答，拒绝其他任务号覆盖原绑定');
        $restored = $send([], $token, 'GET', path: $imageStatusPath)['data'];
        check($restored['images'] === [['url' => $imageURL]] && $restored['model_hub_request_id'] === 'req_lost'
            && $restored['image_status'] === 'completed' && $imageBalance() === $beforeCallback,
            '重开页面恢复服务端原图和原计费请求号，回调不能注入外部媒体或重复扣费');
        $replies[] = $imageTaskReply('req_async_failed', [], 'queued');
        $failedImage = $nextImage('image-async-failed');
        $failedEvent = ['event_id' => 'evt_image_failed', 'type' => 'image.failed', 'status' => 'failed',
            'request_key' => end($httpCalls)[1]['idempotency-key'], 'image_task_id' => 'imgt_async_failed'];
        $imageTasks['imgt_async_failed'] = $imageTaskReply('req_async_failed', [], 'failed')[3] + ['error' => ['code' => 'image_rejected']];
        check($callback($failedEvent) === 503 && $imageBalance()[0] === $beforeCallback[0] - 1,
            '异步失败任务仍须等待冻结的账单释放');
        $charges['req_async_failed'] = $bill('req_async_failed', 'req_async_failed', 'released', 0);
        check($callback($failedEvent) === 204 && $callback($failedEvent) === 204
            && $send([], $token, 'GET', path: $imageStatusPath, query: ['call_id' => $failedImage['call_id']])['data']['reason'] === 'image_rejected'
            && $imageBalance() === $beforeCallback, '真实任务失败并释放账单后，租户与用户均退款一次');

        $oldResult = ['model_hub_request_id' => 'req_image', 'images' => $image['images']];
        $db->name('model_hub_call')->where('id', $image['call_id'])->update(['result' => json_encode($oldResult, JSON_THROW_ON_ERROR)]);
        $beforeReads = [count($imageTaskGets), count($chargeCalls)];
        $oldImage = $send([], $token, 'GET', path: $imageStatusPath, query: ['call_id' => $image['call_id']])['data'];
        check($oldImage['status'] === 'settled' && $oldImage['images'] === $image['images'] && !isset($oldImage['gateway_image_task_id'])
            && $beforeReads === [count($imageTaskGets), count($chargeCalls)], '同步时期的已结算图片仍能原样读取');

        unset($GLOBALS['modelHubEnv']['model_hub.notify_secret'], $GLOBALS['modelHubEnv']['model_hub.notify_webhook_id']);
        $replies[] = [503, 'req_trace_only', '', ['error' => ['code' => 'upstream_error']]];
        $uncertain = $nextImage('lookup-without-webhook');
        $lookupKey = end($httpCalls)[1]['idempotency-key'];
        $afterSubmit = count($httpCalls);
        check($uncertain['reason'] === 'upstream_unknown' && !isset(end($httpCalls)[1]['x-model-hub-webhook-id'])
            && $send([], $token, 'GET', path: $imageStatusPath)['data'] === $uncertain && end($imageLookupKeys) === $lookupKey,
            '未启用回调且首次响应丢失，重开页面只按幂等键查询，暂未找到时保留原预占');
        $imageTasksByKey[$lookupKey] = $imageTaskReply('req_recovered_lookup', [], 'in_progress')[3];
        $found = $send([], $token, 'GET', path: $imageStatusPath)['data'];
        check($found['gateway_image_task_id'] === 'imgt_recovered_lookup' && $found['model_hub_request_id'] === 'req_recovered_lookup'
            && $found['status'] === 'reserved' && $found['image_status'] === 'in_progress', '按幂等键找回原图任务和原始账单号');
        $imageTasks['imgt_recovered_lookup'] = $generatedImage('req_recovered_lookup')[3];
        $charges['req_recovered_lookup'] = $bill('req_recovered_lookup', 'req_recovered_lookup', 'settled', 10_000_000);
        $completed = $send([], $token, 'GET', path: $imageStatusPath)['data'];
        $walletAfter = [$imageBalance(), count($chargeCalls), $db->name('user_account_log')->count()];
        $renewedUrl = 'https://oss.example.test/example.png?signature=renewed';
        $imageTasks['imgt_recovered_lookup']['data'] = [['url' => $renewedUrl]];
        $renewed = $send([], $token, 'GET', path: $imageStatusPath)['data'];
        unset($imageTasks['imgt_recovered_lookup']);
        $offline = $send([], $token, 'GET', path: $imageStatusPath)['data'];
        check($completed['images'] === [['url' => $imageURL]] && $renewed['images'] === [['url' => $renewedUrl]] && $offline === $renewed
            && $renewed['charged_points'] === $completed['charged_points'] && count($httpCalls) === $afterSubmit
            && [$imageBalance(), count($chargeCalls), $db->name('user_account_log')->count()] === $walletAfter,
            '已结算任务重开时更新签名 URL，网关暂不可读时返回最后可用链接，全程不重新生成或改账');

        // 新短剧人物与商品走独立资料库。HTTP、租户归属、计费和回调沿用真实运行时。
        $install = file_get_contents(dirname(__DIR__) . '/public/install/db/like.sql');
        preg_match_all('/^CREATE TABLE IF NOT EXISTS `la_minidrama_[a-z_]+` \([\s\S]*?^\) ENGINE=InnoDB[^;]*;/m', $install, $schema);
        $requiredTables = [
            'role', 'product', 'asset', 'job', 'template_category', 'template', 'template_approval', 'project', 'shot',
            'role_management', 'role_version', 'role_voice', 'voice_generation',
        ];
        foreach ($requiredTables as $table) {
            check(count(preg_grep('/^CREATE TABLE IF NOT EXISTS `la_minidrama_' . $table . '`/', $schema[0])) === 1,
                '短剧 V1 安装快照应包含唯一的 ' . $table . ' 表');
        }
        // 分镜回调会检查等待中的自动成片计划，该表来自独立升级脚本。
        $autoEdit = file_get_contents(dirname(__DIR__) . '/upgrade/20261208_minidrama_auto_edit.sql');
        foreach ([...$schema[0], $autoEdit] as $statement) {
            // 在无需 MySQL 服务的本地测试中使用相同列、唯一约束和检查约束。
            $sqlite = preg_replace([
                "/ COMMENT '[^']*'/", '/ ENGINE=InnoDB.*$/s', '/ CHARACTER SET ascii COLLATE ascii_bin/',
                '/^ +PRIMARY KEY \(\x60id\x60\),\r?$/m', '/^ +KEY \x60[^\x60]+\x60 \([^)]+\),?\r?$/m',
                '/UNIQUE KEY \x60[^\x60]+\x60/',
            ], ['', '', '', '', '', 'UNIQUE'], $statement);
            $sqlite = str_ireplace('bigint unsigned NOT NULL AUTO_INCREMENT', 'INTEGER PRIMARY KEY', $sqlite);
            $sqlite = str_ireplace('decimal(10,4) unsigned', 'decimal(10,4)', $sqlite);
            // 移除索引声明后，紧贴右括号的最后一个逗号在 SQLite 中没有语义。
            $sqlite = preg_replace('/,\s*\)\s*$/', ')', $sqlite);
            $db->execute($sqlite);
        }
        $db->execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source INTEGER, source_id INTEGER,
            type INTEGER, name TEXT, uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
        $fileSource = \app\common\enum\FileEnum::SOURCE_USER;
        $imageType = \app\common\enum\FileEnum::IMAGE_TYPE;
        $file = ['tenant_id' => 2, 'source_id' => 2, 'source' => $fileSource, 'type' => $imageType,
            'name' => '上传照片.png', 'uri' => 'https://images.example.test/upload.png'];
        $db->name('tenant_file')->insert($file + ['id' => 101]);
        $db->name('tenant_file')->insert($file + ['id' => 102]);
        $db->name('tenant_file')->insert(array_replace($file, ['id' => 103, 'source_id' => 3]));
        $db->name('tenant_file')->insert(array_replace($file, ['id' => 104, 'tenant_id' => 1]));

        $mini = 'v1.minidrama/';
        $saveRole = ['kind' => 'role', 'name' => '店主', 'description' => '年轻的茶铺店主'];
        check($send($saveRole, path: $mini . 'save')['code'] === 0, '人物业务接口保留登录鉴权');
        foreach ([103, 104] as $otherFile) {
            check($send($saveRole + ['file_ids' => [$otherFile]], $token, path: $mini . 'save')['code'] === 0,
                '不能选其他用户或租户的上传文件');
        }
        check($send($saveRole + ['file_ids' => [101, 102]], $token, path: $mini . 'save')['code'] === 0
            && $db->name('minidrama_role')->count() === 0, '人物拒绝多图上传，无权图片不会创建资料');
        $role = $send($saveRole + ['file_ids' => [101]], $token, path: $mini . 'save')['data'];
        check($role['images'][0]['file_id'] === 101 && $role['cover_asset_id'] === $role['images'][0]['id'], '首张上传图片成为默认封面');
        $product = $send(['kind' => 'product', 'name' => '水壶', 'brand' => '自有品牌',
            'specification' => '1 升', 'selling_points' => '轻巧', 'demo_action' => '倒水',
            'file_ids' => [101, 102], 'cover_file_id' => 102], $token, path: $mini . 'save')['data'];
        check($product['selling_points'] === '轻巧' && count($product['images']) === 2
            && $product['cover_asset_id'] === $product['images'][1]['id'], '商品保留实拍图和用户指定主图');
        check($send($saveRole + ['id' => $role['id'], 'cover_asset_id' => $product['cover_asset_id']], $token,
            path: $mini . 'save')['code'] === 0, '不能把其他资料的素材设为人物封面');
        check($send([], $sameTenantOtherToken, 'GET', path: $mini . 'library', query: ['kind' => 'role'])['data']['items'] === [],
            '同租户其他用户看不到人物资料');

        $imageCatalog = [
            'models' => [['id' => $selectedModel, 'providers' => [$imageOffer('ark', '火山方舟')]]],
            'skus' => [$imageSKU($selectedModel, 30_000_000)],
        ];
        ModelHubCatalogService::sync();
        $roleOptions = ['role_id' => $role['id'], 'provider' => 'ark', 'model' => $selectedModel, 'size' => '1.5K'];
        check($send([], $token, 'GET', path: $mini . 'imageModels')['data']['models'][0]['model'] === $selectedModel, '人物生图从网关读取已启用模型');
        $quoteNano = 30_000_000;
        $initialLibraryBalance = $imageBalance();
        $beforeRoleQuotes = count($quoteCalls);
        $quoteResult = $send($roleOptions, $token, path: $mini . 'quoteRoleImage');
        $threeViewOptions = $roleOptions + ['three_view' => true];
        $threeViewQuote = $send($threeViewOptions, $token, path: $mini . 'quoteRoleImage');
        check($quoteResult['data'] === ['reserved_points' => '3.00', 'three_view' => false]
            && $threeViewQuote['data'] === ['reserved_points' => '3.00', 'three_view' => true]
            && count($quoteCalls) === $beforeRoleQuotes
            && $imageBalance() === $initialLibraryBalance && $db->name('minidrama_job')->count() === 0,
            '本地报价回显三视图选项，不访问网关、不创建任务、不预占');
        check($send($roleOptions + ['three_view' => 'false'], $token, path: $mini . 'quoteRoleImage')['code'] === 0
            && $send($roleOptions + ['three_view' => null, 'request_id' => 'invalid-flag'], $token,
                path: $mini . 'generateRoleImage')['code'] === 0, '三视图仅接受 JSON 布尔值');
        $quoteNano = 40_000_000;
        $beforeStaleImage = count($httpCalls);
        check($send($roleOptions + ['request_id' => 'image-stale-quote'], $token, path: $mini . 'generateRoleImage')['code'] === 0
            && count($httpCalls) === $beforeStaleImage && $imageBalance() === $initialLibraryBalance
            && $db->name('minidrama_job')->count() === 0, '缓存中的生图价格与实时报价不一致时不扣款或发起任务');
        $quoteNano = 30_000_000;
        $quoteVersion = 8;
        check($send($roleOptions + ['request_id' => 'image-stale-version'], $token, path: $mini . 'generateRoleImage')['code'] === 0
            && count($httpCalls) === $beforeStaleImage && $imageBalance() === $initialLibraryBalance
            && $db->name('minidrama_job')->count() === 0, '缓存中的生图 SKU 版本与网关不一致时不创建任务');
        $quoteVersion = 7;
        $callCount = $db->name('model_hub_call')->count();
        $beforeSubmit = count($httpCalls);
        $db->execute("CREATE TRIGGER minidrama_job_abort BEFORE INSERT ON la_minidrama_job
            BEGIN SELECT RAISE(ABORT, 'test business insert failure'); END");
        try {
            $dispatch($roleOptions + ['request_id' => 'role-rollback'], $token, path: $mini . 'generateRoleImage');
        } catch (\think\db\exception\PDOException) {
            // 触发数据库异常后检查外层事务，包括调用单和余额。
        }
        $db->execute('DROP TRIGGER minidrama_job_abort');
        check($db->name('model_hub_call')->count() === $callCount && $imageBalance() === $initialLibraryBalance
            && count($httpCalls) === $beforeSubmit, '业务任务创建失败时调用单和预占一起回滚');

        $GLOBALS['modelHubEnv']['model_hub.notify_secret'] = 'test-webhook-only-secret';
        $GLOBALS['modelHubEnv']['model_hub.notify_webhook_id'] = 'wh_fixture';
        $replies[] = [504, 'req_role_trace', '', ['error' => ['code' => 'upstream_error']]];
        $job = $send($roleOptions + ['request_id' => 'role-1'], $token, path: $mini . 'generateRoleImage')['data']['job'];
        $roleKey = end($httpCalls)[1]['idempotency-key'];
        check($job['status'] === 'needs_review' && $job['reserved_points'] === '3.00' && $job['three_view'] === false
            && $job['generation_status'] === 'unknown' && $job['billing_status'] === 'needs_review' && !$job['retry_allowed']
            && end($httpCalls)[2] === ['model' => $selectedModel, 'prompt' => $saveRole['description'],
                'n' => 1, 'response_format' => 'url', 'size' => '1.5K']
            && $imageBalance() === [$initialLibraryBalance[0] - 3, $initialLibraryBalance[1] - 3], '真实调用前预占、入库，提交丢失保留原任务');
        check($send($roleOptions + ['request_id' => 'role-1', 'three_view' => false], $token,
            path: $mini . 'generateRoleImage')['data']['job']['job_id'] === $job['job_id']
            && $send($roleOptions + ['request_id' => 'role-dup'], $token, path: $mini . 'generateRoleImage')['code'] === 0
            && count($httpCalls) === $beforeSubmit + 1, '同请求只恢复原任务，其他请求不能重复派单');

        $statusQuery = ['role_id' => $role['id']];
        $imageTasksByKey[$roleKey] = $imageTaskReply('req_role_generation', [], 'in_progress')[3];
        check($send([], $token, 'GET', path: $mini . 'roleImageStatus', query: $statusQuery)['data']['job']['status'] === 'in_progress',
            '页面重开通过持久化任务和幂等键找回网关任务');
        check($send([], $sameTenantOtherToken, 'GET', path: $mini . 'roleImageStatus', query: $statusQuery)['code'] === 0,
            '其他用户无法查询人物的生成任务');
        $roleCall = $db->name('minidrama_job')->where('id', $job['job_id'])->value('model_hub_call_id');
        check($send([], $token, 'GET', path: $imageStatusPath, query: ['call_id' => $roleCall])['code'] === 0
            && $send([], $token, 'GET', path: $imageStatusPath)['data']['call_id'] === $completed['call_id'], '联调台历史与短剧实际用量隔离');

        $imageTasks['imgt_role_generation'] = $imageTaskReply('req_role_generation', [['id' => 'img_role_fixture', 'url' => $imageURL]])[3];
        $charges['req_role_generation'] = $bill('req_role_generation', 'req_role_generation', 'settled', 20_000_000);
        $roleEvent = ['event_id' => 'evt_role', 'type' => 'image.completed', 'status' => 'completed',
            'request_key' => $roleKey, 'image_task_id' => 'imgt_role_generation'];
        check($callback($roleEvent, 'wrong') === 401 && $callback($roleEvent) === 204 && $callback($roleEvent) === 204
            && $imageBalance() === [$initialLibraryBalance[0] - 2, $initialLibraryBalance[1] - 2], '短剧回调只结算一次并退回差额');
        $doneRole = $send([], $token, 'GET', path: $mini . 'roleImageStatus', query: $statusQuery)['data']['job'];
        $roleList = $send([], $token, 'GET', path: $mini . 'library', query: ['kind' => 'role'])['data']['items'][0];
        check($doneRole['status'] === 'completed' && $doneRole['charged_points'] === '2.00'
            && $doneRole['asset']['url'] === $imageURL && $doneRole['current_image']
            && $roleList['images'] === [$doneRole['asset']] && $roleList['cover_asset_id'] === $doneRole['asset']['id'],
            '普通形象生成后替换人物当前图');
        $changedRole = $send($saveRole + ['id' => $role['id'], 'cover_asset_id' => $role['cover_asset_id']], $token, path: $mini . 'save')['data'];
        check($changedRole['cover_asset_id'] === $doneRole['asset']['id'], '旧客户端修改资料不会恢复历史封面');

        $threeViewRequest = $threeViewOptions + ['request_id' => 'role-three-view'];
        $beforeThreeViewPosts = count($httpCalls);
        $beforeThreeViewBalance = $imageBalance();
        $replies[] = $imageTaskReply('req_role_three_view', [], 'queued');
        $threeViewJob = $send($threeViewRequest, $token, path: $mini . 'generateRoleImage')['data']['job'];
        [$threeViewUrl, $threeViewHeaders, $threeViewPayload] = end($httpCalls);
        check($threeViewJob['three_view'] === true && $threeViewUrl === 'https://hub.test/v1/images/tasks'
            && $threeViewPayload['n'] === 1 && $threeViewPayload['size'] === '1.5K'
            && str_starts_with($threeViewPayload['prompt'], $saveRole['description'])
            && str_contains($threeViewPayload['prompt'], '侧脸和正脸特写')
            && str_contains($threeViewPayload['prompt'], '正面、侧面、背面全身图'),
            '三视图保留人物描述和供应商分辨率，只提交一张组合图');
        $imageTasks['imgt_role_three_view'] = $imageTaskReply('req_role_three_view', [['id' => 'img_role_views', 'url' => $imageURL]])[3];
        $charges['req_role_three_view'] = $bill('req_role_three_view', 'req_role_three_view', 'settled', 0);
        check($callback(['event_id' => 'evt_role_views', 'type' => 'image.completed', 'status' => 'completed',
            'request_key' => $threeViewHeaders['idempotency-key'], 'image_task_id' => 'imgt_role_three_view']) === 204,
            '三视图继续使用已有的回调结算');
        $threeViewDone = $send([], $token, 'GET', path: $mini . 'roleImageStatus', query: $statusQuery)['data']['job'];
        check($threeViewDone['job_id'] === $threeViewJob['job_id'] && $threeViewDone['three_view'] === true
            && $threeViewDone['status'] === 'completed' && $threeViewDone['asset']['id'] > 0 && $threeViewDone['current_image']
            && $send($threeViewRequest, $token, path: $mini . 'generateRoleImage')['data']['job']['job_id'] === $threeViewJob['job_id']
            && $send(array_replace($threeViewRequest, ['three_view' => false]), $token, path: $mini . 'generateRoleImage')['code'] === 0
            && count($httpCalls) === $beforeThreeViewPosts + 1 && $imageBalance() === $beforeThreeViewBalance, '三视图选项可恢复且幂等重放不得修改');

        $draftCover = $send($saveRole + ['id' => $role['id']], $token, path: $mini . 'save')['data'];
        check($draftCover['cover_asset_id'] === $threeViewDone['asset']['id']
            && $draftCover['images'] === [$threeViewDone['asset']], '三视图替换旧形象，修改资料时保留当前图');

        $beforeRoleFailure = $imageBalance();
        $replies[] = $imageTaskReply('req_role_failed_billing', [], 'queued');
        $failedView = $send($threeViewOptions + ['request_id' => 'role-failed-needs-review'],
            $token, path: $mini . 'generateRoleImage')['data']['job'];
        $failedViewKey = end($httpCalls)[1]['idempotency-key'];
        $failedViewTask = 'imgt_role_failed_billing';
        $imageTasks[$failedViewTask] = $imageTaskReply('req_role_failed_billing', [], 'failed')[3] + [
            'error' => ['code' => 'provider_fails', 'message' =>
                'Provider rejected reference https://files.example.test/role.png?sig=fixture-secret Bearer demo-credential'],
        ];
        $charges['req_role_failed_billing'] = $bill('req_role_failed_billing', 'req_role_failed_billing', 'needs_review', 0);
        $failedViewEvent = ['event_id' => 'evt_role_failed_bill', 'type' => 'image.failed', 'status' => 'failed',
            'request_key' => $failedViewKey, 'image_task_id' => $failedViewTask];
        check($callback($failedViewEvent) === 503, '失败回调保存结果并等待真实账单');
        $failedViewQuery = $statusQuery + ['job_id' => $failedView['job_id']];
        $readFailedView = static fn(): array => $send([], $token, 'GET', path: $mini . 'roleImageStatus', query: $failedViewQuery)['data']['job'];
        $failedPending = $readFailedView();
        check($failedPending['status'] === 'needs_review' && $failedPending['generation_status'] === 'failed'
            && $failedPending['billing_status'] === 'needs_review' && $failedPending['retry_allowed']
            && str_contains($failedPending['error_message'], 'Provider rejected reference')
            && !str_contains($failedPending['error_message'], 'fixture-secret') && !str_contains($failedPending['error_message'], 'demo-credential')
            && !$failedPending['current_image'] && !isset($failedPending['asset'])
            && $send([], $token, 'GET', path: $mini . 'library', query: ['kind' => 'role'])['data']['items'][0]['cover_asset_id'] === $draftCover['cover_asset_id'],
            '生成失败保留当前图并返回去除凭证的供应商错误');

        unset($GLOBALS['modelHubEnv']['model_hub.notify_secret'], $GLOBALS['modelHubEnv']['model_hub.notify_webhook_id']);
        check(!$readFailedView()['retry_allowed']
            && $send($threeViewOptions + ['request_id' => 'role-retry-no-webhook'], $token,
                path: $mini . 'generateRoleImage')['code'] === 0, '无回调时保留未结账单的生成限制');
        $GLOBALS['modelHubEnv']['model_hub.notify_secret'] = 'test-webhook-only-secret';
        $GLOBALS['modelHubEnv']['model_hub.notify_webhook_id'] = 'wh_fixture';

        $replies[] = $imageTaskReply('req_role_view_new', [], 'queued');
        $newView = $send($threeViewOptions + ['request_id' => 'role-three-view-new'],
            $token, path: $mini . 'generateRoleImage')['data']['job'];
        check($newView['generation_status'] === 'queued' && $newView['billing_status'] === 'reserved'
            && !$newView['retry_allowed'] && !$readFailedView()['retry_allowed'], '已确认失败可另行确认生成，有新任务时不能重复提交');
        $newViewKey = end($httpCalls)[1]['idempotency-key'];
        $imageTasks['imgt_role_view_new'] = $imageTaskReply('req_role_view_new', [['id' => 'img_new_role_views', 'url' => $imageURL]])[3];
        $charges['req_role_view_new'] = $bill('req_role_view_new', 'req_role_view_new', 'settled', 0);
        check($callback(['event_id' => 'evt_new_role_view', 'type' => 'image.completed', 'status' => 'completed',
            'request_key' => $newViewKey, 'image_task_id' => 'imgt_role_view_new']) === 204,
            '成功回调登记最新三视图');
        $newViewDone = $send([], $token, 'GET', path: $mini . 'roleImageStatus', query: $statusQuery)['data']['job'];
        $latestLibrary = $send([], $token, 'GET', path: $mini . 'library', query: ['kind' => 'role'])['data']['items'][0];
        $latestViews = array_values(array_filter($latestLibrary['images'], static fn(array $asset): bool => ($asset['three_view'] ?? false) === true));
        $oldViewQuery = $statusQuery + ['job_id' => $threeViewDone['job_id']];
        $oldView = $send([], $token, 'GET', path: $mini . 'roleImageStatus', query: $oldViewQuery)['data']['job'];
        check($newViewDone['generation_status'] === 'completed' && $newViewDone['billing_status'] === 'settled'
            && $newViewDone['asset']['three_view'] === true && $latestViews === [$newViewDone['asset']]
            && $newViewDone['current_image'] && $latestLibrary['images'] === [$newViewDone['asset']]
            && $latestLibrary['cover_asset_id'] === $newViewDone['asset']['id']
            && (int)$db->name('minidrama_role')->where('id', $role['id'])->value('cover_asset_id') === $newViewDone['asset']['id']
            && !$oldView['current_image'] && $oldView['asset'] === $threeViewDone['asset'],
            '人物仅显示最新生成图，旧任务仍能查看旧图');

        $charges['req_role_failed_billing'] = $bill('req_role_failed_billing', 'req_role_failed_billing', 'released', 0);
        check($callback($failedViewEvent) === 204 && $callback($failedViewEvent) === 204, '账单释放时失败回调可重放');
        $releasedView = $readFailedView();
        check($releasedView['status'] === 'failed' && $releasedView['generation_status'] === 'failed'
            && $releasedView['billing_status'] === 'released' && $releasedView['retry_allowed']
            && $releasedView['charged_points'] === '0.00' && $imageBalance() === $beforeRoleFailure,
            '失败账单自动全额退款一次，独立保留生成失败状态');

        $db->name('tenant_file')->insert(array_replace($file, ['id' => 105, 'uri' => 'https://127.0.0.1/photo.png']));
        $photoDetails = ['kind' => 'role', 'name' => '仅上传照片的人物'];
        $photoRole = $send($photoDetails + ['file_ids' => [105]], $token, path: $mini . 'save')['data'];
        $localPhoto = $photoRole['images'][0];
        $photoDetails['id'] = $photoRole['id'];
        $photoRole = $send($photoDetails + ['file_ids' => [101]], $token, path: $mini . 'save')['data'];
        check(count($photoRole['images']) === 1 && $photoRole['images'][0]['file_id'] === 101,
            '后一次上传替换当前图');
        $photoOptions = array_replace($threeViewOptions, ['role_id' => $photoRole['id'],
            'reference_asset_id' => $photoRole['images'][0]['id']]);
        $photoQuotePath = $mini . 'quoteRoleImage';
        $photoGeneratePath = $mini . 'generateRoleImage';
        $beforePhotoBalance = $imageBalance();
        $beforePhotoQuotes = count($quoteCalls);
        $beforePhotoPosts = count($httpCalls);
        $beforePhotoJobs = $db->name('minidrama_job')->count();
        check($send($photoOptions, $token, path: $photoQuotePath)['code'] === 0
            && $send($photoOptions + ['request_id' => 'photo-without-feature'], $token, path: $photoGeneratePath)['code'] === 0,
            '目录尚未声明参考图能力时不能报价或生成');

        $imageCatalog['models'][0]['providers'][0]['model_metadata']['image']['features']['reference_image'] = true;
        ModelHubCatalogService::sync();
        check($send([], $token, 'GET', path: $mini . 'imageModels')['data']['models'][0]['reference_image'] === true,
            '模型目录明确声明参考图能力');
        foreach ([
            array_replace($photoOptions, ['three_view' => false]),
            array_replace($photoOptions, ['reference_asset_id' => $role['images'][0]['id']]),
            array_replace($photoOptions, ['reference_asset_id' => $localPhoto['id']]),
            $roleOptions + ['three_view' => true, 'reference_asset_id' => $doneRole['asset']['id']],
        ] as $invalidPhoto) {
            check($send($invalidPhoto, $token, path: $photoQuotePath)['code'] === 0
                && $send($invalidPhoto + ['request_id' => 'invalid-photo'], $token, path: $photoGeneratePath)['code'] === 0,
                '拒绝非三视图、其他人物、内网地址或 AI 生成素材作上传照片');
        }
        check($send($photoOptions, $sameTenantOtherToken, path: $photoQuotePath)['code'] === 0
            && count($quoteCalls) === $beforePhotoQuotes && count($httpCalls) === $beforePhotoPosts
            && $db->name('minidrama_job')->count() === $beforePhotoJobs && $imageBalance() === $beforePhotoBalance,
            '无效照片在请求网关和预占前被拒绝');

        $photoQuote = $send($photoOptions, $token, path: $photoQuotePath)['data'];
        check($photoRole['description'] === '' && $photoQuote === ['reserved_points' => '3.00', 'three_view' => true,
            'reference_asset_id' => $photoOptions['reference_asset_id']] && $imageBalance() === $beforePhotoBalance,
            '上传照片模式可不填描述，报价回显所选素材');
        $replies[] = $imageTaskReply('req_role_photo', [], 'queued');
        $photoRequest = $photoOptions + ['request_id' => 'role-photo-reference'];
        $photoJob = $send($photoRequest, $token, path: $photoGeneratePath)['data']['job'];
        [$photoEndpoint, $photoHeaders, $photoPayload] = end($httpCalls);
        check($photoJob['reference_asset_id'] === $photoOptions['reference_asset_id'] && $photoJob['three_view'] === true
            && $photoEndpoint === 'https://hub.test/v1/images/tasks' && $photoPayload['n'] === 1
            && $photoPayload['reference_image'] === $file['uri'] && str_contains($photoPayload['prompt'], '以参考照片为准')
            && str_contains($photoPayload['prompt'], '正面、侧面、背面全身图')
            && $imageBalance() === [round($beforePhotoBalance[0] - 3, 2), round($beforePhotoBalance[1] - 3, 2)],
            '按真实照片提交一张三视图并预占');
        $laterUpload = $send($photoDetails + ['file_ids' => [102]], $token, path: $mini . 'save')['data'];
        check(count($laterUpload['images']) === 1 && $laterUpload['images'][0]['file_id'] === 102,
            '任务排队期间仍可更换当前图片');
        $imageTasks['imgt_role_photo'] = $imageTaskReply('req_role_photo', [['id' => 'img_role_photo', 'url' => $imageURL]])[3];
        $charges['req_role_photo'] = $bill('req_role_photo', 'req_role_photo', 'settled', 0);
        check($callback(['event_id' => 'evt_role_photo', 'type' => 'image.completed', 'status' => 'completed',
            'request_key' => $photoHeaders['idempotency-key'], 'image_task_id' => 'imgt_role_photo']) === 204,
            '带参考照片的任务继续通过已有回调结算');
        $photoDone = $send([], $token, 'GET', path: $mini . 'roleImageStatus', query: ['role_id' => $photoRole['id']])['data']['job'];
        $photoCallId = $db->name('minidrama_job')->where('id', $photoJob['job_id'])->value('model_hub_call_id');
        $photoCallResult = json_decode($db->name('model_hub_call')->where('id', $photoCallId)->value('result'), true);
        $afterPhotoCallback = $send([], $token, 'GET', path: $mini . 'library', query: ['kind' => 'role'])['data']['items'][0];
        check($photoDone['status'] === 'completed' && $photoDone['asset']['id'] > 0 && !$photoDone['current_image']
            && $afterPhotoCallback['images'] === $laterUpload['images'] && $afterPhotoCallback['cover_asset_id'] === $laterUpload['cover_asset_id']
            && $photoDone['reference_asset_id'] === $photoOptions['reference_asset_id'] && !isset($photoCallResult['reference_image'])
            && $send($photoRequest, $token, path: $photoGeneratePath)['data']['job']['job_id'] === $photoJob['job_id']
            && $send(array_replace($photoRequest, ['reference_asset_id' => $laterUpload['images'][0]['id']]), $token,
                path: $photoGeneratePath)['code'] === 0 && count($httpCalls) === $beforePhotoPosts + 1
            && $imageBalance() === $beforePhotoBalance, '迟到回调保留历史产物，后上传的照片仍是当前图且重放不改图');

        // 模拟旧版已记录产物、封面仍指向原参考照片的角色。
        unset($photoCallResult['role_image_before']);
        $db->name('model_hub_call')->where('id', $photoCallId)->update(['result' => json_encode($photoCallResult)]);
        $db->name('minidrama_role')->where('id', $photoRole['id'])->update(['cover_asset_id' => $photoOptions['reference_asset_id']]);
        $legacyRole = $send([], $token, 'GET', path: $mini . 'library', query: ['kind' => 'role'])['data']['items'][0];
        check($legacyRole['cover_asset_id'] === $photoDone['asset']['id'] && $legacyRole['images'] === [$photoDone['asset']],
            '历史已完成任务在图库显示生成图');
        $legacyPhoto = $send([], $token, 'GET', path: $mini . 'roleImageStatus', query: ['role_id' => $photoRole['id']])['data']['job'];
        check($legacyPhoto['current_image'] && (int)$db->name('minidrama_role')->where('id', $photoRole['id'])->value('cover_asset_id') === $photoDone['asset']['id']
            && $imageBalance() === $beforePhotoBalance, '以原参考图为条件补设封面，无须重新生成或扣费');

        $scriptDraft = ['name' => '沏茶短剧', 'script_text' => '', 'role_ids' => [], 'product_id' => null];
        check($send($scriptDraft, path: $mini . 'saveScript')['code'] === 0, '剧本保存需要登录');
        $script = $send($scriptDraft, $token, path: $mini . 'saveScript')['data'];
        check($script['name'] === $scriptDraft['name'] && $script['script_text'] === ''
            && $script['role_ids'] === [] && $script['product_id'] === null
            && $db->name('minidrama_project')->where('id', $script['id'])->value('template_id') === null,
            '允许创建没有模板、正文和资料关联的剧本草稿');
        $scriptEdit = ['id' => $script['id'], 'name' => '茶铺的一天', 'script_text' => "店主拿起水壶。\n水雾升起。",
            'role_ids' => [$role['id'], $role['id']], 'product_id' => $product['id']];
        $script = $send($scriptEdit, $token, path: $mini . 'saveScript')['data'];
        check($script['name'] === $scriptEdit['name'] && $script['script_text'] === $scriptEdit['script_text']
            && $script['role_ids'] === [$role['id']] && $script['product_id'] === $product['id'], '保存剧本正文及人物和商品关联');
        check($send([], $sameTenantOtherToken, 'GET', path: $mini . 'scripts')['data']['items'] === []
            && $send($scriptEdit, $sameTenantOtherToken, path: $mini . 'saveScript')['code'] === 0
            && $send($scriptDraft + ['id' => $script['id']], $token, tenantId: 1, path: $mini . 'saveScript')['code'] === 0,
            '拒绝越权读取和编辑剧本');
        $foreignRole = $send(['kind' => 'role', 'name' => '其他人物'], $sameTenantOtherToken, path: $mini . 'save')['data'];
        $foreignProduct = $send(['kind' => 'product', 'name' => '其他商品'], $sameTenantOtherToken, path: $mini . 'save')['data'];
        foreach ([['role_ids' => [$foreignRole['id']]], ['product_id' => $foreignProduct['id']]] as $foreignReference) {
            check($send(array_replace($scriptEdit, $foreignReference), $token, path: $mini . 'saveScript')['code'] === 0,
                '拒绝关联其他用户的人物或商品');
        }
        $legacy = ['product' => ['image_asset_id' => 17], 'extra' => ['notes' => '旧模板数据']];
        $db->name('minidrama_project')->where('id', $script['id'])->update([
            'template_id' => 42, 'form_values_json' => json_encode($legacy, JSON_THROW_ON_ERROR),
        ]);
        $send($scriptEdit, $token, path: $mini . 'saveScript');
        $stored = $db->name('minidrama_project')->where('id', $script['id'])->find();
        check($stored['template_id'] === 42
            && json_decode($stored['form_values_json'], true, flags: JSON_THROW_ON_ERROR)
                === $legacy + ['role_ids' => [$role['id']], 'product_id' => $product['id']],
            '编辑设计稿项目时保留原模板及其他表单值');
        check($send([], $token, 'GET', path: $mini . 'scripts')['data']['items'][0]['id'] === $script['id'], '重新打开后加载已保存剧本');

        $template = $send([
            'name' => '茶铺模板', 'description' => '商品展示', 'category' => '古装',
            'script_template' => "店主举起商品。\n切到商品特写。",
        ], $token, path: $mini . 'saveTemplate')['data'];
        $templateId = $template['id'];
        $originalCategoryId = $template['category_id'];
        $db->name('minidrama_template')->where('id', $templateId)->update([
            'form_schema_json' => '{"fields":[{"key":"product"}]}',
            'shots_json' => '[{"name":"商品特写"}]',
            'canvas_layout_json' => '{"zoom":1}',
        ]);
        check($send($template, $token, path: $mini . 'saveTemplate')['code'] === 0,
            '模板的表单或分镜发生变化后，旧版本不能覆盖更新');
        $template = $send([], $token, 'GET', path: $mini . 'templates')['data']['items'][0];
        unset($template['shots']);
        $editedTemplate = $send(array_replace($template, ['category_id' => null, 'category' => '古装带货']),
            $token, path: $mini . 'saveTemplate')['data'];
        $templateList = $send([], $token, 'GET', path: $mini . 'templates')['data'];
        $storedTemplate = $db->name('minidrama_template')->where('id', $templateId)->find();
        check($templateList['items'] === [$editedTemplate]
            && $templateList['categories'] === [
                ['id' => $originalCategoryId, 'name' => '古装', 'scope' => 'user'],
                ['id' => $editedTemplate['category_id'], 'name' => '古装带货', 'scope' => 'user'],
            ]
            && $editedTemplate['category'] === '古装带货' && $editedTemplate['category_id'] === $storedTemplate['category_id']
            && json_decode($storedTemplate['form_schema_json'], true) === ['fields' => [['key' => 'product']]]
            && $storedTemplate['shots_json'] === '[{"name":"商品特写"}]' && $storedTemplate['canvas_layout_json'] === '{"zoom":1}',
            '模板关联独立分类，分类列表保留可复用的原分类，编辑保留表单、分镜及画布定义');
        $otherLists = $send([], $sameTenantOtherToken, 'GET', path: $mini . 'templates')['data'];
        check($otherLists['items'] === [] && $otherLists['categories'] === []
            && $send($editedTemplate, $sameTenantOtherToken, path: $mini . 'saveTemplate')['code'] === 0
            && $send($editedTemplate, $token, tenantId: 1, path: $mini . 'saveTemplate')['code'] === 0,
            '模板和分类按租户、用户隔离');
        $categoryTest = ['name' => '分类测试', 'script_template' => '测试分类。'];
        check($send($categoryTest + ['category_id' => $originalCategoryId], $sameTenantOtherToken, path: $mini . 'saveTemplate')['code'] === 0
            && $send($categoryTest + ['category_id' => -1], $token, path: $mini . 'saveTemplate')['code'] === 0,
            '拒绝关联其他用户的分类和无效分类 ID');
        $otherCategory = $send($categoryTest + ['category' => '古装'], $sameTenantOtherToken, path: $mini . 'saveTemplate')['data'];
        $linked = $send($categoryTest + ['category_id' => $originalCategoryId], $token, path: $mini . 'saveTemplate')['data'];
        $reused = $send($categoryTest + ['id' => $linked['id'], 'category' => ' 古装 '], $token, path: $mini . 'saveTemplate')['data'];
        $preserved = $send($categoryTest + ['id' => $linked['id']], $token, path: $mini . 'saveTemplate')['data'];
        $cleared = $send($categoryTest + ['id' => $linked['id'], 'category_id' => null], $token, path: $mini . 'saveTemplate')['data'];
        check($otherCategory['category_id'] !== $originalCategoryId && $linked['category_id'] === $originalCategoryId
            && $reused['category_id'] === $originalCategoryId && $preserved['category_id'] === $originalCategoryId
            && $cleared['category_id'] === null && $cleared['category'] === '未分类'
            && $db->name('minidrama_template_category')->count() === 3,
            '支持选择、复用、保留和清除分类，不同用户的同名分类独立');
        $fromTemplate = ['template_id' => $templateId, 'name' => '从模板创建', 'script_text' => $editedTemplate['script_template']];
        $applied = $send($fromTemplate, $token, path: $mini . 'saveScript')['data'];
        $createdFromTemplate = $db->name('minidrama_project')->where('id', $applied['id'])->find();
        check($createdFromTemplate['template_id'] === $templateId
            && json_decode($createdFromTemplate['form_schema_json'], true)['fields'] === [['key' => 'product']]
            && $applied['script_text'] === $editedTemplate['script_template']
            && $send($fromTemplate, $sameTenantOtherToken, path: $mini . 'saveScript')['code'] === 0,
            '使用模板创建独立项目，并保留模板表单定义');
        $copiedShots = $send([], $token, 'GET', path: $mini . 'shots', query: ['project_id' => $applied['id']])['data']['items'];
        check(count($copiedShots) === 1 && $copiedShots[0]['name'] === '商品特写' && $copiedShots[0]['duration_ms'] === 3000,
            '应用已有模板时复制原分镜并补齐可编辑的默认值');

        // 直接写入平台和租户夹具。用户端的保存接口不具备发布共享模板的权限。
        $scopeCategory = static fn(int $tenant, int $owner): int =>
            (int)$db->name('minidrama_template_category')->insertGetId([
                'tenant_id' => $tenant, 'user_id' => $owner, 'name' => '同名题材',
                'create_time' => 1000, 'update_time' => 1000,
            ]);
        $scopeTemplate = static fn(int $tenant, int $owner, string $name, ?int $category, array $patch = []): int =>
            (int)$db->name('minidrama_template')->insertGetId(array_replace([
                'tenant_id' => $tenant, 'user_id' => $owner, 'name' => $name, 'category_id' => $category,
                'script_template' => '模板正文。', 'form_schema_json' => '{"fields":[{"key":"product"}]}',
                'shots_json' => '[{"name":"商品展示","duration_ms":3000}]',
                'create_time' => 1000, 'update_time' => 1000,
            ], $patch));
        $platformCategoryId = $scopeCategory(0, 2);
        $tenantCategoryId = $scopeCategory(2, 0);
        $foreignTenantCategoryId = $scopeCategory(1, 0);
        $foreignPersonalCategoryId = $scopeCategory(1, 2);
        $platformTemplateId = $scopeTemplate(0, 2, '平台模板', $platformCategoryId);
        $tenantTemplateId = $scopeTemplate(2, 0, '当前租户模板', $tenantCategoryId);
        $foreignTenantTemplateId = $scopeTemplate(1, 0, '其他租户模板', $foreignTenantCategoryId);
        $foreignPersonalTemplateId = $scopeTemplate(1, 2, '其他租户的同用户 ID 模板', $foreignPersonalCategoryId);
        $disabledTemplateId = $scopeTemplate(0, 42, '停用的平台模板', null, ['enabled' => 0]);
        $deletedTemplateId = $scopeTemplate(2, 0, '已删除的租户模板', null, ['delete_time' => 1000]);
        $platformPeerTemplateId = $scopeTemplate(0, 42, '使用平台历史分类的模板', $platformCategoryId);
        $mislinkedPlatformId = $scopeTemplate(0, 42, '分类归属不符的平台模板', $tenantCategoryId);

        $personalTemplate = $send([
            'name' => '个人模板', 'script_template' => '个人模板正文。', 'category' => '同名题材',
            'scope' => 'platform', 'tenant_id' => 0, 'user_id' => 0,
        ], $token, path: $mini . 'saveTemplate')['data'];
        $personalTemplateId = $personalTemplate['id'];
        $personalCategoryId = $personalTemplate['category_id'];
        $storedPersonal = $db->name('minidrama_template')->where('id', $personalTemplateId)->find();
        check($personalTemplate['scope'] === 'user' && (int)$storedPersonal['tenant_id'] === 2
            && (int)$storedPersonal['user_id'] === 2
            && !in_array($personalCategoryId, [$platformCategoryId, $tenantCategoryId, $foreignTenantCategoryId,
                $foreignPersonalCategoryId], true),
            '普通用户提交共享层级和所有者字段时仍只创建本人模板及分类');

        $approvalPath = $mini . 'submitTemplateApproval';
        $approvalInput = ['template_id' => $personalTemplateId, 'target_scope' => 'tenant', 'target_tenant_id' => 1];
        check($send($approvalInput, path: $approvalPath)['code'] === 0
            && $send($approvalInput, $sameTenantOtherToken, path: $approvalPath)['code'] === 0
            && $send($approvalInput, $token, tenantId: 1, path: $approvalPath)['code'] === 0
            && $send(array_replace($approvalInput, ['target_scope' => 'public']), $token, path: $approvalPath)['code'] === 0
            && $db->name('minidrama_template_approval')->count() === 0, '共享申请仅允许登录用户对本租户自己的模板提交有效范围');
        foreach ([$platformTemplateId, $tenantTemplateId, $foreignPersonalTemplateId, $deletedTemplateId] as $badTemplate) {
            check($send(array_replace($approvalInput, ['template_id' => $badTemplate]), $token, path: $approvalPath)['code'] === 0,
                '不能为共享、外部或已删除模板重复申请共享');
        }
        $approval = $send($approvalInput, $token, path: $approvalPath)['data']['approval'];
        $pending = $db->name('minidrama_template_approval')->where('id', $approval['id'])->find();
        $snapshot = json_decode($pending['source_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $ownerTemplates = $send([], $token, 'GET', path: $mini . 'templates')['data'];
        $ownerApproval = array_column($ownerTemplates['items'], 'approval', 'id')[$personalTemplateId];
        check($ownerTemplates['supports_template_approval'] === true && $ownerApproval === $approval
            && $approval['target_scope'] === 'tenant' && $approval['status'] === 'pending' && $approval['review_time'] === 0
            && $pending['tenant_id'] === 2 && $pending['user_id'] === 2 && $pending['target_tenant_id'] === 2
            && $snapshot['script_template'] === '个人模板正文。'
            && preg_match('/\A[a-f0-9]{64}\z/', $pending['source_revision']) === 1
            && $db->name('minidrama_template')->where('id', $personalTemplateId)->find() === $storedPersonal,
            '申请只写独立审核记录，目标租户取登录上下文，保留原模板和提交版本');
        $editedWhilePending = $send(['id' => $personalTemplateId, 'name' => '个人模板修改稿', 'script_template' => '修改后的正文。'],
            $token, path: $mini . 'saveTemplate')['data'];
        check($editedWhilePending['name'] === '个人模板修改稿' && $editedWhilePending['approval'] === $approval
            && $send($approvalInput, $token, path: $approvalPath)['data']['approval'] === $approval
            && $send(array_replace($approvalInput, ['target_scope' => 'platform']), $token, path: $approvalPath)['code'] === 0
            && $db->name('minidrama_template_approval')->where('id', $approval['id'])->find() === $pending
            && $db->name('minidrama_template_approval')->count() === 1,
            '待审时允许编辑，重复提交复用旧快照，不能另提交其他范围');
        $db->name('minidrama_template_approval')->where('id', $approval['id'])->update([
            'status' => 'rejected', 'reason' => '请补充资质', 'review_time' => time(),
        ]);
        $rejected = array_column($send([], $token, 'GET', path: $mini . 'templates')['data']['items'], 'approval', 'id')[$personalTemplateId];
        $platformApproval = $send(array_replace($approvalInput, ['target_scope' => 'platform']), $token,
            path: $approvalPath)['data']['approval'];
        $reapplied = $db->name('minidrama_template_approval')->where('id', $platformApproval['id'])->find();
        check($rejected['status'] === 'rejected' && $rejected['reason'] === '请补充资质'
            && $platformApproval['id'] > $approval['id'] && $reapplied['target_tenant_id'] === 0
            && json_decode($reapplied['source_snapshot_json'], true)['script_template'] === '修改后的正文。'
            && $reapplied['source_revision'] !== $pending['source_revision'], '拒绝后可按最新版本重新申请平台范围');

        $scopedList = $send([], $token, 'GET', path: $mini . 'templates')['data'];
        $scopedItems = array_column($scopedList['items'], null, 'id');
        $scopedCategories = array_column($scopedList['categories'], null, 'id');
        check($scopedItems[$platformTemplateId]['scope'] === 'platform'
            && $scopedItems[$platformTemplateId]['category_id'] === $platformCategoryId
            && $scopedItems[$tenantTemplateId]['scope'] === 'tenant'
            && $scopedItems[$tenantTemplateId]['category_id'] === $tenantCategoryId
            && $scopedItems[$personalTemplateId]['scope'] === 'user'
            && $scopedItems[$platformPeerTemplateId]['category_id'] === $platformCategoryId
            && $scopedItems[$mislinkedPlatformId]['scope'] === 'platform'
            && $scopedItems[$mislinkedPlatformId]['category_id'] === null
            && $scopedItems[$mislinkedPlatformId]['category'] === '未分类'
            && !isset($scopedItems[$otherCategory['id']]) && !isset($scopedItems[$foreignTenantTemplateId])
            && !isset($scopedItems[$foreignPersonalTemplateId])
            && !isset($scopedItems[$disabledTemplateId]) && !isset($scopedItems[$deletedTemplateId]),
            '模板列表显示三层有效模板，分类归属不符时不展示该关联');
        check($scopedCategories[$platformCategoryId] === ['id' => $platformCategoryId, 'name' => '同名题材', 'scope' => 'platform']
            && $scopedCategories[$tenantCategoryId] === ['id' => $tenantCategoryId, 'name' => '同名题材', 'scope' => 'tenant']
            && $scopedCategories[$personalCategoryId] === ['id' => $personalCategoryId, 'name' => '同名题材', 'scope' => 'user']
            && !isset($scopedCategories[$foreignTenantCategoryId]) && !isset($scopedCategories[$otherCategory['category_id']])
            && !isset($scopedCategories[$foreignPersonalCategoryId]),
            '分类列表按实际所有者展示三层同名分类，排除其他用户或租户的分类');
        $colleagueList = $send([], $sameTenantOtherToken, 'GET', path: $mini . 'templates')['data'];
        $colleagueIds = array_column($colleagueList['items'], 'id');
        check(in_array($platformTemplateId, $colleagueIds, true)
            && in_array($tenantTemplateId, $colleagueIds, true)
            && in_array($otherCategory['id'], $colleagueIds, true)
            && !in_array($personalTemplateId, $colleagueIds, true),
            '同租户不同用户共用平台和租户模板，各自读取本人模板');

        foreach ([$platformTemplateId, $tenantTemplateId] as $sharedId) {
            check($send($categoryTest + ['id' => $sharedId], $token, path: $mini . 'saveTemplate')['code'] === 0,
                '普通用户不能编辑平台或租户模板，即使平台记录 user_id 恰好与本人相同');
        }
        foreach ([$platformCategoryId, $tenantCategoryId, $foreignTenantCategoryId] as $sharedCategoryId) {
            check($send($categoryTest + ['id' => $personalTemplateId, 'category_id' => $sharedCategoryId],
                $token, path: $mini . 'saveTemplate')['code'] === 0, '个人模板只能关联自己的分类');
        }
        foreach ([$platformTemplateId, $tenantTemplateId] as $sharedId) {
            $sharedProject = $send(array_replace($fromTemplate, ['template_id' => $sharedId]), $token, path: $mini . 'saveScript')['data'];
            $storedSharedProject = $db->name('minidrama_project')->where('id', $sharedProject['id'])->find();
            $sharedShots = $send([], $token, 'GET', path: $mini . 'shots',
                query: ['project_id' => $sharedProject['id']])['data']['items'];
            check((int)$storedSharedProject['template_id'] === $sharedId && (int)$storedSharedProject['tenant_id'] === 2
                && (int)$storedSharedProject['user_id'] === 2 && $sharedShots[0]['name'] === '商品展示',
                '应用共享模板后生成所属当前用户的新项目和独立分镜');
        }
        $projectsBeforeDeniedTemplates = $db->name('minidrama_project')->count();
        foreach ([$foreignTenantTemplateId, $foreignPersonalTemplateId, $otherCategory['id'],
            $disabledTemplateId, $deletedTemplateId] as $unavailableId) {
            check($send(array_replace($fromTemplate, ['template_id' => $unavailableId]),
                $token, path: $mini . 'saveScript')['code'] === 0, '无法应用越权、停用或已删除的模板');
        }
        check($db->name('minidrama_project')->count() === $projectsBeforeDeniedTemplates, '被拒绝的套用不留下项目');

        $templateShots = [
            ['name' => '展示茶铺', 'prompt_template' => '拉近门头', 'dialogue' => '', 'duration_ms' => 3000, 'use_product' => false,
                'model' => 'shared.video', 'model_options' => ['provider' => 'ark', 'size' => '864x480']],
            ['name' => '水壶特写', 'prompt_template' => '展示水壶', 'dialogue' => '这是一升容量。', 'duration_ms' => 2500, 'use_product' => true,
                'model' => 'shared.video', 'model_options' => ['provider' => 'bailian', 'size' => '1280x720']],
        ];
        $inlineTemplate = $send(['name' => '水壶模板', 'script_template' => '以水壶为主角。', 'shots' => $templateShots],
            $token, path: $mini . 'saveTemplate')['data'];
        $inlineScript = $send([
            'template_id' => $inlineTemplate['id'], 'name' => '水壶剧本', 'script_text' => '水壶展示。',
            'product_id' => $product['id'], 'role_ids' => [$role['id']],
        ], $token, path: $mini . 'saveScript')['data'];
        $inlineTemplateQuery = ['project_id' => $inlineScript['id']];
        $readInline = static fn(): array => $send([], $token, 'GET', path: $mini . 'shots', query: $inlineTemplateQuery)['data'];
        $inline = $readInline();
        check(array_column($inlineTemplate['shots'], 'name') === array_column($templateShots, 'name')
            && array_column($inline['items'], 'name') === array_column($templateShots, 'name')
            && array_column($inline['items'], 'model_options') === array_column($templateShots, 'model_options')
            && $inline['items'][1]['use_product'] === true && $inline['project']['update_time'] > 1_700_000_000,
            '模板保存多个分镜，应用后复制模型渠道、分辨率、时长和商品引用');
        $inlinePayload = $inlineScript + ['revision' => $inline['revision'], 'shots' => array_reverse($inline['items'])];
        $inlinePayload['name'] = '调整后的剧本';
        $inlinePayload['shots'][0]['role_ids'] = [$role['id']];
        $inlinePayload['shots'][] = array_replace($inline['items'][0], ['id' => null, 'name' => '结尾']);
        $badInlinePayload = $inlinePayload;
        $badInlinePayload['shots'][2]['role_ids'] = [$foreignRole['id']];
        check($send($badInlinePayload, $token, path: $mini . 'saveScript')['code'] === 0 && $readInline() === $inline,
            '新分镜引用无效时回滚剧本更新');
        $badInlinePayload = $inlinePayload;
        $badInlinePayload['shots'][2]['id'] = $copiedShots[0]['id'];
        check($send($badInlinePayload, $token, path: $mini . 'saveScript')['code'] === 0 && $readInline() === $inline,
            '跨项目分镜 ID 被拒绝，回滚剧本及前面已改写的分镜');

        $newInline = $send($inlinePayload, $token, path: $mini . 'saveScript')['data'];
        $updatedInline = $readInline();
        check($newInline['name'] === '调整后的剧本'
            && array_slice(array_column($updatedInline['items'], 'id'), 0, 2) === array_reverse(array_column($inline['items'], 'id'))
            && $updatedInline['items'][0]['role_ids'] === [$role['id']] && $updatedInline['items'][2]['name'] === '结尾'
            && $send($inlinePayload, $token, path: $mini . 'saveScript')['code'] === 0,
            '一次保存剧本、移动旧分镜和新增分镜，保留 ID 并拒绝过期快照');

        $inlineShotId = $updatedInline['items'][0]['id'];
        $db->name('minidrama_shot')->where('id', $inlineShotId)->update([
            'model_options_json' => '{"size":"1280x720","watermark":false}',
        ]);
        $inlineVideoDraft = $updatedInline['items'];
        $inlineVideoDraft[0]['model_options'] = ['provider' => 'bailian', 'size' => '1920x1080'];
        $videoSave = static fn(string $revision, array $items): array =>
            $send($inlineTemplateQuery + ['revision' => $revision, 'items' => $items], $token, path: $mini . 'saveShots');
        $modelChange = $videoSave($updatedInline['revision'], $inlineVideoDraft)['data'];
        check($modelChange['items'][0]['model_options']['size'] === '1920x1080'
            && $modelChange['revision'] !== $updatedInline['revision']
            && $videoSave($updatedInline['revision'], $inlineVideoDraft)['code'] === 0,
            '分镜模型配置变更更新快照并拒绝过时保存');
        $legacyVideoDraft = $modelChange['items'];
        unset($legacyVideoDraft[0]['model'], $legacyVideoDraft[0]['model_options']);
        $legacyVideoDraft[0]['dialogue'] = '看这里。';
        $omitVideo = $videoSave($modelChange['revision'], $legacyVideoDraft)['data'];
        check($omitVideo['items'][0]['model_options'] === $modelChange['items'][0]['model_options'],
            '旧页面只提交分镜文字时保留已选视频规格');
        $clearVideoDraft = $omitVideo['items'];
        $clearVideoDraft[0]['model'] = $clearVideoDraft[0]['model_options'] = null;
        $clearedVideo = $videoSave($omitVideo['revision'], $clearVideoDraft)['data'];
        $storedOptions = json_decode($db->name('minidrama_shot')->where('id', $inlineShotId)->value('model_options_json'), true);
        check($clearedVideo['items'][0]['model'] === null && $clearedVideo['items'][0]['model_options'] === null
            && $storedOptions === ['watermark' => false], '清除分镜模型选择时保留其他生成选项');

        $projectQuery = ['project_id' => $script['id']];
        $loadShots = static fn(): array => $send([], $token, 'GET', path: $mini . 'shots', query: $projectQuery)['data'];
        $saveShots = static fn(array $state, array $items): array =>
            $send($projectQuery + ['revision' => $state['revision'], 'items' => $items], $token, path: $mini . 'saveShots');
        $beforeShots = $loadShots();
        check($beforeShots['items'] === [] && $beforeShots['project']['id'] === $script['id']
            && $beforeShots['project']['reference_materials'] === [], '旧剧本可打开空分镜和空参考素材');
        check($send([], $sameTenantOtherToken, 'GET', path: $mini . 'shots', query: $projectQuery)['code'] === 0,
            '其他用户无法读取该剧本的分镜');
        $firstShot = ['name' => '店主提壶', 'prompt_template' => '画面缓慢推进', 'dialogue' => '来喝茶。',
            'duration_ms' => 2500, 'role_ids' => [$role['id']], 'use_product' => true];
        $secondShot = array_replace($firstShot, ['name' => '茶杯特写', 'dialogue' => '', 'role_ids' => [], 'use_product' => false]);
        $saveReply = $saveShots($beforeShots, [$firstShot, $secondShot]);
        check($saveReply['code'] === 1, '保存分镜失败：' . $saveReply['msg']);
        $savedShots = $saveReply['data'];
        [$firstSaved, $secondSaved] = $savedShots['items'];
        $legacyItems = array_map(static fn(array $item): array => array_diff_key($item,
            ['model' => true, 'model_options' => true, 'reference_file_ids' => true, 'use_store' => true]), $savedShots['items']);
        $legacyProject = array_diff_key($savedShots['project'], [
            'reference_materials' => true, 'source_template_id' => true, 'store' => true, 'store_id' => true,
        ]);
        check($savedShots['project']['store_id'] === null && $savedShots['project']['store'] === null
            && !$firstSaved['use_store'] && !$secondSaved['use_store'], '旧项目没有门店时不自动绑定门店');
        check($savedShots['project']['source_template_id'] === 42 && $firstSaved['reference_file_ids'] === []
            && $savedShots['revision'] === hash('sha256',
            json_encode([$legacyProject, $legacyItems], JSON_THROW_ON_ERROR)),
            '没有模型配置或参考素材的分镜继续使用原快照摘要');
        check($loadShots() === $savedShots && array_intersect_key($firstSaved, $firstShot) === $firstShot,
            '重新读取多个分镜时，保持顺序、台词、毫秒时长和资料引用');
        $reordered = $saveShots($savedShots, [$secondSaved, $firstSaved])['data'];
        check($reordered['items'] === [$secondSaved, $firstSaved] && $loadShots() === $reordered,
            '分镜排序保存后保留原有 ID');
        check($saveShots($savedShots, [])['code'] === 0 && $loadShots() === $reordered, '拒绝覆盖已更新的分镜');
        $send(array_replace($scriptEdit, ['role_ids' => [], 'product_id' => null]), $token, path: $mini . 'saveScript');
        $withoutReferences = $loadShots();
        check($withoutReferences['items'][1]['role_ids'] === [] && !$withoutReferences['items'][1]['use_product']
            && $saveShots($withoutReferences, $withoutReferences['items'])['code'] === 1,
            '剧本移除引用后仍能保存已有分镜');

        $audioType = \app\common\enum\FileEnum::AUDIO_TYPE;
        $audioUrl = 'https://images.example.test/voice.mp3';
        $db->name('tenant_file')->insert(array_replace($file, [
            'id' => 110, 'type' => $audioType, 'name' => '独白.mp3', 'uri' => $audioUrl,
        ]));
        $referenceVideoUrl = 'https://images.example.test/movement.mp4';
        $db->name('tenant_file')->insert(array_replace($file, [
            'id' => 111, 'type' => \app\common\enum\FileEnum::VIDEO_TYPE, 'name' => '运镜.mp4', 'uri' => $referenceVideoUrl,
        ]));
        $db->name('tenant_file')->insert(array_replace($file, ['id' => 114, 'type' => \app\common\enum\FileEnum::FILE_TYPE]));
        $db->name('tenant_file')->insert(array_replace($file, ['id' => 112, 'delete_time' => time()]));
        $db->name('tenant_file')->insert(array_replace($file, ['id' => 113, 'source' => \app\common\enum\FileEnum::SOURCE_ADMIN]));
        $referenceScript = array_replace($scriptDraft, ['name' => '剧本参考素材', 'reference_file_ids' => [110, 101, 110]]);
        $referenceShot = array_replace($secondShot, ['use_product' => false, 'reference_file_ids' => [101, 110, 101]]);
        $saveReferences = static fn(array $input): array => $send($input, $token, path: $mini . 'saveScript');
        $tooManyReferences = $saveReferences(array_replace($referenceScript, ['reference_file_ids' => range(200, 230)]));
        check($tooManyReferences['code'] === 0 && str_contains($tooManyReferences['msg'], '30'), '限制项目素材总数');
        foreach ([103, 104, 112, 113, 114, 999] as $unavailableId) {
            check($saveReferences(array_replace($referenceScript, ['reference_file_ids' => [110, $unavailableId]]))['code'] === 0,
                '剧本素材必须属于本人和当前租户，且是未删除的图片、视频或音频');
        }
        $badReferenceShot = array_replace($referenceShot, ['reference_file_ids' => [102]]);
        $previousProjectCount = $db->name('minidrama_project')->count();
        check($saveReferences($referenceScript + ['shots' => [$badReferenceShot]])['code'] === 0
            && $db->name('minidrama_project')->count() === $previousProjectCount,
            '拒绝分镜引用未关联到剧本的文件并回滚整个创建');
        $referenceReply = $saveReferences($referenceScript + ['shots' => [$referenceShot]]);
        check($referenceReply['code'] === 1, '保存参考素材失败：' . $referenceReply['msg']);
        $withFiles = $referenceReply['data'];
        $materials = [
            ['id' => 110, 'name' => '独白.mp3', 'kind' => 'audio', 'url' => $audioUrl],
            ['id' => 101, 'name' => '上传照片.png', 'kind' => 'image', 'url' => $file['uri']],
        ];
        $scriptList = $send([], $token, 'GET', path: $mini . 'scripts')['data'];
        check($scriptList['supports_reference_materials'] === true && in_array($withFiles, $scriptList['items'], true)
            && $withFiles['reference_materials'] === $materials, '保存与列表返回有序去重的图片和音频素材');
        $referenceQuery = ['project_id' => $withFiles['id']];
        $readReferences = static fn(): array => $send([], $token, 'GET', path: $mini . 'shots', query: $referenceQuery)['data'];
        $attached = $readReferences();
        check($attached['project']['reference_materials'] === $materials && $attached['items'][0]['reference_file_ids'] === [101, 110],
            '重新进入工作台后保持剧本素材和分镜引用各自的顺序');
        $db->name('tenant_file')->where('id', 110)->update(['uri' => 'https://images.example.test/voice-new.mp3']);
        $freshLinks = $readReferences();
        check($freshLinks['project']['reference_materials'][0]['url'] !== $audioUrl && $freshLinks['revision'] === $attached['revision'],
            '重新解析素材地址，链接变化不会使编辑版本失效');
        $db->name('tenant_config')->insert(['tenant_id' => 2, 'type' => 'storage', 'name' => 'qiniu',
            'value' => '{"private_access":true,"domain":""}']);
        $db->name('tenant_file')->where('id', 110)->update([
            'uri' => 'uploads/voice.mp3', 'storage_scope' => 'tenant', 'storage_engine' => 'qiniu', 'storage_domain' => '',
        ]);
        $unavailablePreview = $readReferences();
        check($unavailablePreview['project']['reference_materials'][0] === array_replace($materials[0], ['url' => ''])
            && $unavailablePreview['revision'] === $freshLinks['revision']
            && $unavailablePreview['items'][0]['reference_file_ids'] === [101, 110]
            && $saveReferences($referenceScript + ['id' => $withFiles['id'], 'shots' => $unavailablePreview['items'],
                'revision' => $unavailablePreview['revision']])['code'] === 1,
            '私有素材无法签名时保留 ID、分镜关联和版本，保存工作台不解除引用');
        $freshLinks = $readReferences();
        $existingReferenceShot = $freshLinks['items'][0];
        unset($existingReferenceShot['reference_file_ids']);
        $editReferences = $scriptDraft + ['id' => $withFiles['id']];
        $unchangedRefs = $saveReferences($editReferences + ['shots' => [$existingReferenceShot], 'revision' => $freshLinks['revision']]);
        check($unchangedRefs['code'] === 1 && array_column($unchangedRefs['data']['reference_materials'], 'id') === [110, 101]
            && $readReferences()['items'][0]['reference_file_ids'] === [101, 110],
            '旧客户端同时省略两级参考素材字段时保留原关联');
        $withFiles = $readReferences();
        check($saveReferences($editReferences + ['reference_file_ids' => [110], 'shots' => [$existingReferenceShot],
            'revision' => $withFiles['revision']])['code'] === 1 && $readReferences()['items'][0]['reference_file_ids'] === [110],
            '剧本移除图片且分镜省略引用时，只清除分镜对应的图片绑定');
        check($saveReferences($editReferences + ['reference_file_ids' => [110, 101]])['code'] === 1
            && $readReferences()['items'][0]['reference_file_ids'] === [110], '重新附加项目素材不会还原分镜已移除的绑定');
        $db->name('tenant_file')->where('id', 110)->update(['delete_time' => time()]);
        $afterFileDeletion = $readReferences();
        check(array_column($afterFileDeletion['project']['reference_materials'], 'id') === [101]
            && $afterFileDeletion['items'][0]['reference_file_ids'] === []
            && $saveReferences($editReferences + ['shots' => [$existingReferenceShot], 'revision' => $afterFileDeletion['revision']])['code'] === 1,
            '上传记录另行删除时读取忽略旧素材，仍允许旧客户端继续编辑剧本');
        check($saveReferences($editReferences + ['reference_file_ids' => []])['code'] === 1
            && $readReferences()['project']['reference_materials'] === [], '可明确清空已保存的全部参考素材');

        $beforeEditCatalog = $imageCatalog;
        $imageCatalog['models'][] = ['id' => 'happywan', 'providers' => [[
            'id' => 'bailian', 'capabilities' => ['video'],
            'model_metadata' => ['video' => [
                'features' => ['text' => true, 'reference_video' => true, 'reference_task_type' => true, 'auto_duration' => true],
                'limits' => ['sizes' => ['480p'], 'min_seconds' => 2, 'max_seconds' => 45,
                    'max_reference_videos' => 10, 'max_reference_video_seconds' => 45],
            ]],
        ]]];
        $imageCatalog['skus'][] = $sku('video', 'happywan', '480p-with-video', [$rate('upstream_video_seconds', 7_500_000)]);
        request()->tenantId = 2;
        request()->userId = 2;
        request()->source = AdminTerminalEnum::USER;
        $editService = \app\common\service\model_hub\CanvasVideoService::class;
        $editTarget = ['board_id' => 'board-retake', 'node_id' => 'video-retake'];
        $editOptions = $editService::options([
            'provider' => 'bailian', 'model' => 'happywan', 'size' => '480p', 'seconds' => '-1',
            'reference_task_type' => 'edit', 'reference_video_file_ids' => [111],
            'prompt' => '只重拍视频1的 1.2–6.7 秒，将运镜改为环绕。',
        ]);
        $editSpec = [
            'model' => 'happywan', 'size' => '480p', 'seconds' => -1, 'reference_task_type' => 'edit',
            'reference_videos' => [$referenceVideoUrl],
        ];
        $beforeEditBalance = $imageBalance();
        $editQuote = $editService::quote(2, $editTarget, $editOptions);
        check(array_intersect_key(end($quoteCalls)[1], $editSpec) == $editSpec
            && end($quoteCalls)[0]['x-model-hub-provider'] === 'bailian'
            && $imageBalance() === $beforeEditBalance, 'HappyWan 编辑报价包含原视频、自动时长和模式，不预扣');
        $replies[] = [202, 'req_canvas_edit', '', ['id' => 'vid_canvas_edit', 'status' => 'queued']];
        $editRequest = ['request_id' => 'canvas-happywan-edit', 'quote_key' => $editQuote['quote_key']];
        $editCall = $editService::submit(2, $editTarget, $editOptions, $editRequest);
        [$editPath, $editHeaders, $editPayload] = end($httpCalls);
        check($editPath === 'https://hub.test/v1/videos' && $editHeaders['x-model-hub-provider'] === 'bailian'
            && array_intersect_key($editPayload, $editSpec) == $editSpec
            && array_intersect_key(end($quoteCalls)[1], $editSpec) == $editSpec
            && $editPayload['prompt'] === $editOptions['prompt'] && $editCall['status'] === 'running',
            'HappyWan 片段重拍的报价与提交使用同一编辑规格，提交附带时间段');
        $charges['vid_canvas_edit'] = $bill('vid_canvas_edit', 'req_canvas_edit', 'released', 0);
        $editFailed = \app\common\service\model_hub\ModelHubVideoService::applyNotification($editCall, [
            'event_id' => 'evt_canvas_edit_failed', 'status' => 'failed', 'video_id' => 'vid_canvas_edit',
        ]);
        check($editFailed['status'] === 'refunded' && $imageBalance() === $beforeEditBalance,
            'HappyWan 编辑失败释放预占');
        $imageCatalog = $beforeEditCatalog;
        echo "PASS: HappyWan 片段重拍报价、提交和退款\n";

        // 用已保存分镜走真实 Server HTTP 路由，网关报价、生成和账单由本地 fixture 返回。
        $forVideo = $loadShots();
        $forVideo['items'][1]['prompt_template'] .= '，@角色「' . $role['id'] . '·店主」拿起@商品「' . $product['id'] . '·水壶」，参考 @图片「101·场景」。';
        check($send($scriptEdit + ['reference_file_ids' => [101], 'shots' => $forVideo['items'], 'revision' => $forVideo['revision']],
            $token, path: $mini . 'saveScript')['code'] === 1, '保存项目关联和旧版没有结构化绑定的分镜 @ 引用');
        $shotGatewayState = 'in_progress';
        $shotMedia = "\x00\x00\x00\x18ftypmp42";
        $shotGatewayReads = 0;
        $GLOBALS['modelHubGet'] = static function (string $url, array $headers, array $options) use (&$shotGatewayState, &$shotGatewayReads, $shotMedia, $jsonResponse): Response {
            $shotGatewayReads++;
            if ($url === 'https://hub.test/v1/videos/vid_shot/content') {
                $response = new Response();
                $response->status_code = 200;
                $response->headers['content-type'] = 'video/mp4';
                if (isset($options['filename'])) {
                    file_put_contents($options['filename'], $shotMedia);
                } else {
                    $response->body = $shotMedia;
                }
                return $response;
            }
            return match ($url) {
                'https://hub.test/v1/videos/vid_shot' => $jsonResponse(200, ['id' => 'vid_shot', 'status' => $shotGatewayState]),
                default => $jsonResponse(404, []),
            };
        };
        $shotQuery = $projectQuery + ['shot_id' => $firstSaved['id']];
        $shotOptions = $shotQuery + ['provider' => 'ark', 'model' => 'shared.video', 'size' => '864x480', 'seconds' => 4];
        $historyPath = $mini . 'projectVideoRecords';
        $loadHistory = static fn(array $query = []): array => $send([], $token, 'GET', path: $historyPath, query: $projectQuery + $query)['data'];
        check($loadHistory() === ['items' => [], 'next_before_id' => null], '新项目可以查看空生成记录');
        $initialShotBalance = $imageBalance();
        $shotPosts = count($httpCalls);
        $shotCallCount = $db->name('model_hub_call')->count();
        $videoCatalogIndex = count($imageCatalog['models']);
        $imageCatalog['models'] = array_merge($imageCatalog['models'], $catalog);
        $imageCatalog['skus'] = array_merge($imageCatalog['skus'], $videoSKUs);
        ModelHubCatalogService::sync();
        $miniVideoModels = $send([], $token, 'GET', path: $mini . 'videoModels')['data']['models'];
        check(array_map(static fn(array $model): array => array_intersect_key($model, $catalogResponse['models'][0]), $miniVideoModels)
            === $catalogResponse['models']
            && $miniVideoModels[0]['max_reference_videos'] === 0 && $miniVideoModels[0]['max_reference_audios'] === 0
            && $send([], $token, 'GET', path: $mini . 'shotVideoStatus', query: $shotQuery)['data']['job'] === null,
            '可在已保存的分镜上加载网关目录和空任务');
        $quoteNano = 30_000_000;
        $beforeShotQuotes = count($quoteCalls);
        $beforeShotCatalogGets = $imageCatalogGets;
        $oldCatalog = $send($shotOptions, $token, path: $mini . 'quoteShotVideo');
        $imageCatalog['models'][$videoCatalogIndex]['providers'][1]['model_metadata']['video']['features']['reference_image'] = true;
        $imageCatalog['models'][$videoCatalogIndex]['providers'][1]['model_metadata']['video']['limits']['max_reference_images'] = 2;
        check($oldCatalog['code'] === 0 && str_contains($oldCatalog['msg'], '同步 Model Hub 目录')
            && $send($shotOptions, $token, path: $mini . 'quoteShotVideo') === $oldCatalog
            && count($quoteCalls) === $beforeShotQuotes && $imageCatalogGets === $beforeShotCatalogGets,
            '目录没有已同步的参考图能力时拒绝，本地预估不会请求在线报价或自动覆盖已有目录');
        ModelHubCatalogService::sync();
        $tooManyImages = $send($shotOptions, $token, path: $mini . 'quoteShotVideo');
        check($tooManyImages['code'] === 0 && str_contains($tooManyImages['msg'], '最多支持 2 张参考图')
            && count($quoteCalls) === $beforeShotQuotes, '参考图数量上限取当前供应商已同步的模型配置');
        $imageCatalog['models'][$videoCatalogIndex]['providers'][1]['model_metadata']['video']['limits']['max_reference_images'] = 3;
        ModelHubCatalogService::sync();
        $beforeShotCatalogGets = $imageCatalogGets;
        $db->name('model_hub_call')->where('id', $roleCall)->update(['update_time' => time() - 600]);
        $beforeShotImageReads = count($imageTaskGets);
        $db->name('tenant_file')->where('id', 102)->update(['delete_time' => time()]);
        $missingCover = $send($shotOptions, $token, path: $mini . 'quoteShotVideo');
        $db->name('tenant_file')->where('id', 102)->update(['delete_time' => null]);
        check($missingCover['code'] === 0 && str_contains($missingCover['msg'], '商品缺少参考图片')
            && count($quoteCalls) === $beforeShotQuotes, '本地预估拒绝已删除的商品封面');
        $shotQuote = $send($shotOptions, $token, path: $mini . 'quoteShotVideo');
        check($shotQuote['code'] === 1, '分镜报价失败：' . $shotQuote['msg']);
        $quoteKey = $shotQuote['data']['quote_key'];
        $shotSubmit = $shotOptions + ['request_id' => 'shot-video-1', 'quote_key' => $quoteKey];
        check($shotQuote['data']['reserved_points'] === '3.00' && $shotQuote['data']['reference_image_count'] === 3
            && count($quoteCalls) === $beforeShotQuotes && count($imageTaskGets) === $beforeShotImageReads
            && $imageCatalogGets === $beforeShotCatalogGets && $imageBalance() === $initialShotBalance,
            '缓存已同步后本地报参考图价格和数量，不请求网关、也不提前刷新图片签名');
        $storedShot = $db->name('minidrama_shot')->where('id', $firstSaved['id'])->find();
        $stalePrompt = str_replace(
            ['@角色「' . $role['id'] . '·店主」', '@图片「101·场景」'],
            ['@角色 「987654·' . $role['name'] . '」', '@图片「987654·上传照片.png」'],
            $storedShot['prompt_template']
        );
        check($stalePrompt !== $storedShot['prompt_template'], '夹具模拟已存入库的模板旧素材号');
        $bindings = json_decode($storedShot['bindings_json'], true, flags: JSON_THROW_ON_ERROR);
        $saveStaleShot = static fn(array $references) => $db->name('minidrama_shot')->where('id', $firstSaved['id'])->update([
            'prompt_template' => $stalePrompt, 'bindings_json' => json_encode($references + $bindings, JSON_THROW_ON_ERROR),
        ]);
        $saveStaleShot(['role_ids' => [], 'reference_file_ids' => [101]]);
        $unboundRole = $send($shotOptions, $token, path: $mini . 'quoteShotVideo');
        check($unboundRole['code'] === 0 && str_contains($unboundRole['msg'], '@角色 引用已失效'),
            '分镜已移除的人物不会仅凭项目名单的同名项恢复引用');
        $saveStaleShot(['role_ids' => [(int)$role['id']], 'reference_file_ids' => []]);
        $unboundImage = $send($shotOptions, $token, path: $mini . 'quoteShotVideo');
        check($unboundImage['code'] === 0 && str_contains($unboundImage['msg'], '@图片 引用已失效'),
            '分镜已移除的图片不会仅凭项目名单的同名项恢复引用');
        $saveStaleShot(['role_ids' => [(int)$role['id']], 'reference_file_ids' => [101]]);
        $duplicateRole = (int)$db->name('minidrama_role')->insertGetId([
            'tenant_id' => 2, 'user_id' => 2, 'name' => $role['name'], 'description' => '',
        ]);
        $savedValues = $db->name('minidrama_project')->where('id', $script['id'])->value('form_values_json');
        $withDuplicate = json_decode($savedValues, true, flags: JSON_THROW_ON_ERROR);
        $withDuplicate['role_ids'][] = $duplicateRole;
        $db->name('minidrama_project')->where('id', $script['id'])
            ->update(['form_values_json' => json_encode($withDuplicate, JSON_THROW_ON_ERROR)]);
        $ambiguousRole = $send($shotOptions, $token, path: $mini . 'quoteShotVideo');
        check($ambiguousRole['code'] === 0 && str_contains($ambiguousRole['msg'], '@角色 引用已失效'),
            '同项目的角色重名时保持拒绝，即使其中一个已经绑定到该分镜');
        $db->name('minidrama_project')->where('id', $script['id'])->update(['form_values_json' => $savedValues]);
        $db->name('minidrama_role')->where('id', $duplicateRole)->delete();
        check($send($shotOptions, $token, path: $mini . 'quoteShotVideo') === $shotQuote
            && count($quoteCalls) === $beforeShotQuotes && count($imageTaskGets) === $beforeShotImageReads
            && $imageBalance() === $initialShotBalance,
            '唯一同名且分镜仍绑定的旧人物和图片 ID 恢复为同一报价和图片列表，无额外网关请求');
        $otherProvider = $send(array_replace($shotOptions, ['provider' => 'bailian', 'size' => '720x1280']),
            $token, path: $mini . 'quoteShotVideo');
        check($otherProvider['code'] === 0 && str_contains($otherProvider['msg'], '同步 Model Hub 目录')
            && count($quoteCalls) === $beforeShotQuotes && $imageCatalogGets === $beforeShotCatalogGets,
            '同名模型的参考图能力不跨供应商复用');
        $acknowledgeVideoImages = false;
        $oldGateway = $send($shotSubmit, $token, path: $mini . 'generateShotVideo');
        check($oldGateway['code'] === 0 && str_contains($oldGateway['msg'], 'Model Hub 未确认参考图片')
            && count($httpCalls) === $shotPosts && count($quoteCalls) === $beforeShotQuotes + 1
            && $db->name('model_hub_call')->count() === $shotCallCount && $imageBalance() === $initialShotBalance,
            '提交前仍须由网关确认实际参考图，旧网关不确认时不预占和派单');
        $acknowledgeVideoImages = true;
        $quoteNano = 40_000_000;
        check($send($shotSubmit, $token, path: $mini . 'generateShotVideo')['code'] === 0
            && count($httpCalls) === $shotPosts && $db->name('model_hub_call')->count() === $shotCallCount,
            '报价变化须重新确认，旧报价不会预占或发起生成');
        $quoteNano = 30_000_000;
        $quoteVersion = 8;
        check($send($shotSubmit, $token, path: $mini . 'generateShotVideo')['code'] === 0
            && count($httpCalls) === $shotPosts && $db->name('model_hub_call')->count() === $shotCallCount,
            '视频报价金额相同但 SKU 版本变化时也要重新确认');
        $quoteVersion = 7;
        $replies[] = [202, 'req_shot_video', '', ['id' => 'vid_shot', 'status' => 'queued']];
        $beforeLiveShotQuote = count($quoteCalls);
        $shotReply = $send($shotSubmit, $token, path: $mini . 'generateShotVideo');
        check($shotReply['code'] === 1, '分镜生成提交失败：' . $shotReply['msg']);
        $shotJob = $shotReply['data']['job'];
        [$shotEndpoint, $shotHeaders, $shotPayload] = end($httpCalls);
        check($shotJob['status'] === 'queued' && $shotJob['reserved_points'] === '3.00'
            && $shotEndpoint === 'https://hub.test/v1/videos' && $shotHeaders['x-model-hub-provider'] === 'ark'
            && str_contains($shotPayload['prompt'], $firstShot['prompt_template'])
            && str_contains($shotPayload['prompt'], $firstShot['dialogue'])
            && str_contains($shotPayload['prompt'], '图片1拿起图片2') && str_contains($shotPayload['prompt'], '参考 图片3')
            && !str_contains($shotPayload['prompt'], '987654')
            && count($quoteCalls) === $beforeLiveShotQuote + 1 && count($shotPayload['reference_images']) === 3
            && $shotPayload['reference_images'] === end($quoteCalls)[1]['reference_images']
            && $shotPayload['seconds'] === 4 && $imageBalance() === [round($initialShotBalance[0] - 3, 2), round($initialShotBalance[1] - 3, 2)],
            '提交真实网关协议前入库预占，提示词来自已保存分镜');
        $shotJobQuery = $shotQuery + ['job_id' => $shotJob['job_id']];
        $shotCallId = $db->name('minidrama_job')->where('id', $shotJob['job_id'])->value('model_hub_call_id');
        check($send($shotSubmit, $token, path: $mini . 'generateShotVideo')['data']['job']['job_id'] === $shotJob['job_id']
            && $send(array_replace($shotSubmit, ['seconds' => 5]), $token, path: $mini . 'generateShotVideo')['code'] === 0
            && count($httpCalls) === $shotPosts + 1, '同请求号复用原任务，规格变化不会重复发送');
        check($send([], $token, 'GET', path: $mini . 'shotVideoStatus', query: $shotQuery)['data']['job']['status'] === 'in_progress',
            '关闭页面后可按镜头找回任务并轮询进度');
        $readsBeforeHistory = $shotGatewayReads;
        $activeRecord = $loadHistory()['items'][0];
        check($activeRecord['status'] === 'in_progress' && $activeRecord['shot_id'] === $firstSaved['id']
            && $shotGatewayReads === $readsBeforeHistory && count($httpCalls) === $shotPosts + 1,
            '生成记录显示已保存进度，打开列表不会查询或提交网关任务');
        check($send([], $sameTenantOtherToken, 'GET', path: $mini . 'shotVideoStatus', query: $shotJobQuery)['code'] === 0
            && $send([], $token, 'GET', path: $statusPath, query: ['call_id' => $shotCallId])['code'] === 0,
            '分镜任务只可由所属用户通过业务接口查看');
        $shotGatewayState = 'completed';
        $charges['vid_shot'] = $bill('vid_shot', 'req_shot_video', 'settled', 20_000_000);
        $playbackLookups = [];
        $archivedShot = [
            'video_id' => 'vid_shot', 'object_key' => 'model-hub/archive/videos/vid_shot.mp4',
            'url' => 'https://oss.test/model-hub/archive/videos/vid_shot.mp4?signature=initial',
            'expires_at' => time() + 3600,
        ];
        $signedItems = [$archivedShot];
        $duringPlaybackLookup = null;
        $GLOBALS['modelHubPlayback'] = static function (array $headers, string $body, array $options)
            use (&$playbackLookups, &$signedItems, &$duringPlaybackLookup, $jsonResponse): Response {
            check($headers['Authorization'] === 'Bearer fixture-hub-key' && $options['follow_redirects'] === false
                && $options['timeout'] <= 2, '只向网关认证查签名，并使用短超时');
            $playbackLookups[] = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['video_ids'];
            if ($duringPlaybackLookup !== null) {
                $duringPlaybackLookup();
            }
            return $jsonResponse(200, ['items' => $signedItems]);
        };
        $shotEvent = ['event_id' => 'evt_shot', 'type' => 'video.completed', 'status' => 'completed',
            'request_key' => $shotHeaders['idempotency-key'], 'video_id' => 'vid_shot'];
        check($callback($shotEvent) === 204 && $callback($shotEvent) === 204, '视频回调和重放均可确认');
        $callRow = static fn() => $db->name('model_hub_call')->where('id', $shotCallId);
        $savedShotResult = static fn(): array => json_decode($callRow()->value('result'), true, flags: JSON_THROW_ON_ERROR);
        check($playbackLookups === [['vid_shot']] && $savedShotResult()['video_playback'] === $archivedShot
            && $savedShotResult()['billing_charge']['status'] === 'settled', '首次登记产物后保存 OSS 对象键和有效期，重放保留原结算和链接');
        $shotDone = $send([], $token, 'GET', path: $mini . 'shotVideoStatus', query: $shotQuery)['data']['job'];
        check($shotDone['status'] === 'completed' && $shotDone['charged_points'] === '2.00'
            && $shotDone['job_id'] === $shotJob['job_id'] && $shotDone['asset']['id'] > 0
            && $db->name('minidrama_asset')->where('job_id', $shotJob['job_id'])->count() === 1
            && $imageBalance() === [round($initialShotBalance[0] - 2, 2), round($initialShotBalance[1] - 2, 2)],
            '回调按真实账单退回差额，只登记一次视频，重开可找回');
        $sentVideo = static function (\think\Response $response): string {
            ob_start();
            try {
                $response->send();
                return (string)ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        $shotPreview = $dispatch([], $token, 'GET', path: $mini . 'shotVideoContent', query: $shotJobQuery);
        check($shotPreview->getCode() === 200 && $sentVideo($shotPreview) === $shotMedia
            && $dispatch([], $sameTenantOtherToken, 'GET', path: $mini . 'shotVideoContent', query: $shotJobQuery)->getCode() === 404,
            '只有视频所有者可以加载预览');
        $completedRecord = $loadHistory()['items'][0];
        check($completedRecord['job_id'] === $shotDone['job_id'] && $completedRecord['asset'] === $shotDone['asset']
            && $completedRecord['charged_points'] === '2.00' && $completedRecord['shot_name'] === $firstShot['name']
            && !$completedRecord['shot_deleted'] && $completedRecord['create_time'] >= 1_000_000_000,
            '项目历史显示已有视频、分镜名称和实际扣费');
        $generationPath = $mini . 'generationRecords';
        $beforeRecordsReads = $shotGatewayReads;
        $combined = $send([], $token, 'GET', path: $generationPath)['data'];
        $byJob = array_column($combined['items'], null, 'job_id');
        check($byJob[$photoDone['job_id']]['kind'] === 'role_image'
            && $byJob[$photoDone['job_id']]['three_view'] === true
            && $byJob[$photoDone['job_id']]['create_time'] >= 1_000_000_000
            && $byJob[$shotDone['job_id']]['kind'] === 'shot_video'
            && $byJob[$shotDone['job_id']]['generation_status'] === 'completed'
            && $byJob[$shotDone['job_id']]['billing_status'] === 'settled'
            && $byJob[$shotDone['job_id']]['has_media'] === true,
            '独立记录列表集中显示人物图片和分镜视频，生成与结算状态独立');
        $projectRecords = $send([], $token, 'GET', path: $generationPath, query: $projectQuery)['data']['items'];
        $pastRecords = $send([], $token, 'GET', path: $generationPath,
            query: ['kind' => 'role_image', 'before_id' => $photoDone['job_id']])['data']['items'];
        check(array_column($projectRecords, 'job_id') === [$shotDone['job_id']]
            && in_array($doneRole['job_id'], array_column($pastRecords, 'job_id'), true)
            && !in_array($photoDone['job_id'], array_column($pastRecords, 'job_id'), true)
            && $send([], $sameTenantOtherToken, 'GET', path: $generationPath, query: $projectQuery)['code'] === 0,
            '独立列表支持项目及类型筛选、任务游标，拒绝读取其他用户的项目');
        $playback = parse_url($projectRecords[0]['playback_url']);
        parse_str($playback['query'], $playbackQuery);
        $playbackPath = ltrim($playback['path'], '/');
        check($playbackPath === $mini . 'shotVideoPlayback' && $playbackQuery['tenant_id'] === '2'
            && $shotGatewayReads === $beforeRecordsReads && !isset($byJob[$photoDone['job_id']]['playback_url']),
            '完成的分镜在首次记录响应中带播放地址，签发不读取网关文件');
        $overview = $send([], $token, 'GET', path: $generationPath, query: ['resolve_playback' => '0'])['data'];
        $overviewRow = array_column($overview['items'], null, 'job_id')[$shotDone['job_id']];
        $withDirect = $projectQuery + ['resolve_playback' => '1'];
        $loadDirect = static fn(): array => $send([], $token, 'GET', path: $generationPath, query: $withDirect)['data']['items'][0];
        $direct = $loadDirect();
        check(str_starts_with($overviewRow['playback_url'], '/v1.minidrama/shotVideoPlayback?')
            && $direct['playback_url'] === $archivedShot['url'] && $direct['playback_url_expires_at'] === $archivedShot['expires_at']
            && str_ends_with($direct['download_url'], '&download=1') && count($playbackLookups) === 1,
            '任务概览沿用廉价票据，显式请求直链时复用签名缓存');
        $expiringResult = $savedShotResult();
        $expiringResult['video_playback']['expires_at'] = time() + 899;
        $callRow()->update(['result' => json_encode($expiringResult, JSON_THROW_ON_ERROR)]);
        $signedItems = [
            array_replace($archivedShot, ['video_id' => 'vid_other']),
            array_replace($archivedShot, ['url' => 'http://oss.test/untrusted']),
        ];
        check(str_starts_with($loadDirect()['playback_url'], '/v1.minidrama/shotVideoPlayback?') && count($playbackLookups) === 2,
            '更新失败和不匹配的签名拒绝后仍能用原票据播放');
        $renewed = array_replace($archivedShot, ['url' => $archivedShot['url'] . '-renewed', 'expires_at' => time() + 3600]);
        $signedItems = [$renewed];
        check($loadDirect()['playback_url'] === $renewed['url'] && count($playbackLookups) === 3
            && $savedShotResult()['video_playback'] === $renewed && $savedShotResult()['billing_charge']['status'] === 'settled'
            && $shotGatewayReads === $beforeRecordsReads, '即将到期时刷新同一 OSS 对象签名，列表全程不读媒体字节并保留结算');
        $publicShot = array_replace($archivedShot, [
            'url' => 'https://zoco2.oss-cn-hangzhou.aliyuncs.com/model-hub/archive/videos/vid_shot.mp4', 'expires_at' => 0,
        ]);
        $callRow()->update(['result' => json_encode($expiringResult, JSON_THROW_ON_ERROR)]);
        $signedItems = [
            array_replace($publicShot, ['url' => $publicShot['url'] . '?signature=non-permanent']),
            array_replace($publicShot, ['url' => $publicShot['url'] . '#fragment']),
            array_replace($publicShot, ['url' => str_replace('https://', 'https://user:pass@', $publicShot['url'])]),
        ];
        check(str_starts_with($loadDirect()['playback_url'], '/v1.minidrama/shotVideoPlayback?') && count($playbackLookups) === 4,
            '永久地址必须是不含查询参数、凭据和片段的公开链接');
        $signedItems = [$publicShot];
        $publicRecord = $loadDirect();
        check($publicRecord['playback_url'] === $publicShot['url'] && $publicRecord['playback_url_expires_at'] === 0
            && $savedShotResult()['video_playback'] === $publicShot && $loadDirect()['playback_url'] === $publicShot['url']
            && count($playbackLookups) === 5, '公开 OSS 地址持久复用且不续签');
        $callRow()->update(['result' => json_encode($expiringResult, JSON_THROW_ON_ERROR)]);
        $duringPlaybackLookup = static function () use ($callRow, $expiringResult, $publicShot): void {
            $latestResult = array_replace($expiringResult, ['video_playback' => $publicShot, 'concurrent_receipt' => true]);
            $callRow()->update(['result' => json_encode($latestResult, JSON_THROW_ON_ERROR)]);
        };
        $signedItems = [$renewed];
        check($loadDirect()['playback_url'] === $publicShot['url'] && count($playbackLookups) === 6
            && $savedShotResult()['video_playback'] === $publicShot && $savedShotResult()['concurrent_receipt'] === true
            && $shotGatewayReads === $beforeRecordsReads, '并发保存的公开地址不会被迟到的签名响应覆盖');
        unset($GLOBALS['modelHubPlayback']);
        $ticket = $playbackQuery['ticket'];
        $claims = (time() - 1) . substr($ticket, strpos($ticket, '.'), -65);
        $expired = $claims . '.' . hash_hmac('sha256', 'minidrama.video.playback.v1|2|' . $claims, 'fixture-hub-key');
        $tampered = substr($ticket, 0, -1) . (str_ends_with($ticket, 'a') ? 'b' : 'a');
        check($dispatch([], '', 'GET', path: $playbackPath)->getCode() === 403
            && $dispatch([], '', 'GET', path: $playbackPath, query: ['ticket' => $expired])->getCode() === 403
            && $dispatch([], '', 'GET', path: $playbackPath, query: ['ticket' => $tampered])->getCode() === 403
            && $dispatch([], '', 'GET', 1, path: $playbackPath, query: $playbackQuery)->getCode() === 403
            && $dispatch([], $sameTenantOtherToken, 'GET', path: $playbackPath, query: $playbackQuery)->getCode() === 403
            && $shotGatewayReads === $beforeRecordsReads,
            '缺失、过期、篡改、跨租户和登录用户不匹配的票据在读取媒体前被拒绝');
        $assetTable = $db->name('minidrama_asset')->where('id', $shotDone['asset']['id']);
        $assetTable->update(['gateway_resource_id' => 'vid_replaced']);
        check($dispatch([], '', 'GET', path: $playbackPath, query: $playbackQuery)->getCode() === 404
            && $shotGatewayReads === $beforeRecordsReads, '有效票据也不能读取任务重新关联的视频');
        $assetTable->update(['gateway_resource_id' => 'vid_shot']);
        $previewRange = $dispatch([], '', 'GET', path: $playbackPath, headers: ['range' => 'bytes=4-7'], query: $playbackQuery);
        $previewDownload = $dispatch([], $token, 'GET', path: $playbackPath, query: $playbackQuery + ['download' => '1']);
        check($previewRange->getCode() === 206 && $sentVideo($previewRange) === 'ftyp'
            && $previewRange->getHeader('Content-Range') === 'bytes 4-7/' . strlen($shotMedia)
            && $previewDownload->getCode() === 200 && $sentVideo($previewDownload) === $shotMedia
            && $previewDownload->getHeader('Content-Disposition') === 'attachment; filename="video-' . $shotDone['job_id'] . '.mp4"',
            '原生播放器可通过同一个票据读取视频字节和下载');
        $imageQuery = ['job_id' => $photoDone['job_id']];
        check($send([], $token, 'GET', path: $mini . 'generationImage', query: $imageQuery)['data']['url'] === $imageURL
            && $send([], $sameTenantOtherToken, 'GET', path: $mini . 'generationImage', query: $imageQuery)['code'] === 0,
            '历史图片按任务读取且只对所属用户可见');
        check($send([], $sameTenantOtherToken, 'GET', path: $historyPath, query: $projectQuery)['code'] === 0
            && $send([], $token, 'GET', 1, $historyPath, $projectQuery)['code'] === 0,
            '生成记录按租户和项目所有者隔离');

        $nextShot = array_replace($shotOptions, ['shot_id' => $secondSaved['id']]);
        $beforeTextOnlyQuote = count($quoteCalls);
        $nextQuote = $send($nextShot, $token, path: $mini . 'quoteShotVideo')['data'];
        check($nextQuote['reference_image_count'] === 0 && $nextQuote['reserved_points'] === $shotQuote['data']['reserved_points']
            && count($quoteCalls) === $beforeTextOnlyQuote, '同一模型和规格在无图与三张参考图时使用相同的本地报价');
        $beforeFailedShot = $imageBalance();
        $replies[] = [202, 'req_shot_failed', '', ['id' => 'vid_shot_failed', 'status' => 'queued']];
        $pendingShot = $send($nextShot + ['request_id' => 'shot-video-2', 'quote_key' => $nextQuote['quote_key']],
            $token, path: $mini . 'generateShotVideo')['data']['job'];
        $pendingShotKey = end($httpCalls)[1]['idempotency-key'];
        check(!isset(end($httpCalls)[2]['reference_images']), '纯文生视频沿用原有网关请求格式');
        check($saveShots($loadShots(), [])['data']['items'] === [] && $loadShots()['items'] === [],
            '允许删除全部分镜并重新读到空列表');
        $charges['vid_shot_failed'] = $bill('vid_shot_failed', 'req_shot_failed', 'released', 0);
        $failedShotEvent = ['event_id' => 'evt_shot_failed', 'type' => 'video.failed', 'status' => 'failed',
            'request_key' => $pendingShotKey, 'video_id' => 'vid_shot_failed'];
        check($callback($failedShotEvent) === 204 && $callback($failedShotEvent) === 204
            && $imageBalance() === $beforeFailedShot
            && $db->name('minidrama_job')->where('id', $pendingShot['job_id'])->value('status') === 'failed'
            && $db->name('minidrama_asset')->where('job_id', $pendingShot['job_id'])->count() === 0,
            '分镜删除后的失败回调仍能退回预占，且不登记视频素材');
        check($send([], $token, 'GET', path: $mini . 'shotVideoStatus', query: $projectQuery + ['shot_id' => $secondSaved['id']])['code'] === 0,
            '已删除的分镜不再通过用户接口展示任务');

        $deletedShotRecords = $loadHistory()['items'];
        check(array_column($deletedShotRecords, 'job_id') === [$pendingShot['job_id'], $shotJob['job_id']]
            && $deletedShotRecords[1]['shot_deleted'] && $deletedShotRecords[1]['asset'] === null
            && $deletedShotRecords[1]['charged_points'] === '2.00', '删除分镜保留任务和费用记录，关闭素材预览');
        $afterShotDeletion = $send([], $token, 'GET', path: $generationPath, query: $projectQuery)['data']['items'];
        check(array_column($afterShotDeletion, 'playback_url') === []
            && $dispatch([], '', 'GET', path: $playbackPath, query: $playbackQuery)->getCode() === 404,
            '删除分镜后不再签发播放地址，已签发的链接也失效');
        $olderJob = $db->name('minidrama_job')->where('id', $shotJob['job_id'])->find();
        $olderCall = $db->name('model_hub_call')->where('id', $shotCallId)->find();
        unset($olderJob['id'], $olderCall['id']);
        for ($i = 0; $i < 19; $i++) {
            $key = hash('sha256', 'project-video-history-fixture:' . $i);
            $callId = $db->name('model_hub_call')->insertGetId(array_replace($olderCall, ['call_key' => $key]));
            $db->name('minidrama_job')->insert(array_replace($olderJob, ['request_key' => $key, 'model_hub_call_id' => $callId]));
        }
        $latestHistory = $loadHistory();
        check(count($latestHistory['items']) === 20 && $latestHistory['next_before_id'] === $pendingShot['job_id'],
            '生成记录按提交 ID 倒序稳定分页');
        $earlierHistory = $loadHistory(['before_id' => $latestHistory['next_before_id']]);
        check(array_column($earlierHistory['items'], 'job_id') === [$shotJob['job_id']] && $earlierHistory['next_before_id'] === null,
            '历史分页没有遗漏或重复');

        $db->name('tenant_file')->where('id', 110)->update([
            'uri' => $audioUrl, 'storage_scope' => null, 'storage_engine' => null,
            'storage_domain' => null, 'delete_time' => null,
        ]);
        $mixed = $saveReferences(array_replace($scriptDraft, [
            'name' => '多模态分镜',
            'reference_file_ids' => [101, 111, 110],
            'shots' => [array_replace($secondShot, [
                'prompt_template' => '按@视频「111·运镜.mp4」运镜，使用@音频「110·独白.mp3」，参考@图片「101·场景」。',
                'reference_file_ids' => [111, 110, 101],
            ])],
        ]));
        check($mixed['code'] === 1
            && array_column($mixed['data']['reference_materials'], 'kind') === ['image', 'video', 'audio'],
            '剧本保存并返回视频与音频素材类型');
        $mixedProject = ['project_id' => $mixed['data']['id']];
        $mixedShot = $send([], $token, 'GET', path: $mini . 'shots', query: $mixedProject)['data']['items'][0];
        $mixedOptions = array_replace($shotOptions, $mixedProject + ['shot_id' => $mixedShot['id']]);
        $catalogBeforeMixed = $imageCatalog;
        $mediaModel = &$imageCatalog['models'][$videoCatalogIndex]['providers'][1]['model_metadata']['video'];
        $mediaModel['features'] += ['reference_video' => true, 'reference_audio' => true];
        $mediaModel['limits'] += ['max_reference_videos' => 1, 'max_reference_audios' => 1, 'max_reference_video_seconds' => 15];
        unset($mediaModel);
        $imageCatalog['skus'][] = $sku('video', 'shared.video', '480p-with-video', [$rate('video_seconds', 7_500_000)]);
        ModelHubCatalogService::sync();

        $mixedQuote = $send($mixedOptions, $token, path: $mini . 'quoteShotVideo');
        $mixedAssets = [
            'reference_images' => [$file['uri']], 'reference_videos' => [$referenceVideoUrl], 'reference_audios' => [$audioUrl],
        ];
        check($mixedQuote['code'] === 1 && $mixedQuote['data']['reference_image_count'] === 1
            && $mixedQuote['data']['reference_video_count'] === 1 && $mixedQuote['data']['reference_audio_count'] === 1
            && array_intersect_key(end($quoteCalls)[1], $mixedAssets) === $mixedAssets,
            '带视频和音频的分镜通过实时网关按同一组参考素材报价');
        $beforeMixedBalance = $imageBalance();
        $replies[] = [202, 'req_mixed_shot', '', ['id' => 'vid_mixed_shot', 'status' => 'queued']];
        $mixedReply = $send($mixedOptions + ['request_id' => 'mixed-shot-video', 'quote_key' => $mixedQuote['data']['quote_key']],
            $token, path: $mini . 'generateShotVideo');
        $mixedPayload = end($httpCalls)[2];
        check($mixedReply['code'] === 1 && array_intersect_key(end($quoteCalls)[1], $mixedAssets) === $mixedAssets
            && array_intersect_key($mixedPayload, $mixedAssets) === $mixedAssets
            && str_contains($mixedPayload['prompt'], '按视频1运镜，使用音频1，参考图片1。'),
            '分镜生成传同一组图片、视频及音频，提示词按素材类型分别编号');
        $charges['vid_mixed_shot'] = $bill('vid_mixed_shot', 'req_mixed_shot', 'released', 0);
        check($callback(['event_id' => 'evt_mixed_shot_failed', 'type' => 'video.failed', 'status' => 'failed',
            'request_key' => end($httpCalls)[1]['idempotency-key'], 'video_id' => 'vid_mixed_shot']) === 204
            && $imageBalance() === $beforeMixedBalance, '多模态视频失败时退回预占');
        request()->tenantId = 2;
        request()->userId = 2;
        request()->source = AdminTerminalEnum::USER;
        $canvasService = \app\common\service\model_hub\CanvasVideoService::class;
        $canvasTarget = ['board_id' => 'board-mixed', 'node_id' => 'video-mixed'];
        $canvasRequest = $mixedOptions + ['prompt' => '参考图片1、视频1和音频1',
            'reference_file_ids' => [101], 'reference_video_file_ids' => [111], 'reference_audio_file_ids' => [110]];
        $canvasOptions = $canvasService::options($canvasRequest);
        $canvasQuote = $canvasService::quote(2, $canvasTarget, $canvasOptions);
        check(array_intersect_key(end($quoteCalls)[1], $mixedAssets) === $mixedAssets, '画布对同一组混合参考素材报价');
        try {
            $invalidOptions = $canvasService::options(array_replace($canvasRequest, ['reference_video_file_ids' => [110]]));
            $canvasService::quote(2, $canvasTarget, $invalidOptions);
            throw new RuntimeException('参考视频接受了音频文件编号');
        } catch (InvalidArgumentException $error) {
            check(str_contains($error->getMessage(), '参考视频'), '画布按引用类型校验文件');
        }
        $beforeCanvasBalance = $imageBalance();
        $replies[] = [202, 'req_mixed_canvas', '', ['id' => 'vid_mixed_canvas', 'status' => 'queued']];
        $canvasCall = $canvasService::submit(2, $canvasTarget, $canvasOptions,
            ['request_id' => 'mixed-canvas-video', 'quote_key' => $canvasQuote['quote_key'], 'remixVideo' => true]);
        check(!isset(end($httpCalls)[1]['x-remix-video']), '画布请求不能自行启用复刻派单');
        check(!$canvasCall->isEmpty() && array_intersect_key(end($quoteCalls)[1], $mixedAssets) === $mixedAssets
            && array_intersect_key(end($httpCalls)[2], $mixedAssets) === $mixedAssets, '画布生成与实时报价传同一组图片、视频及音频');
        $charges['vid_mixed_canvas'] = $bill('vid_mixed_canvas', 'req_mixed_canvas', 'released', 0);
        check($callback(['event_id' => 'evt_mixed_canvas_failed', 'type' => 'video.failed', 'status' => 'failed',
            'request_key' => end($httpCalls)[1]['idempotency-key'], 'video_id' => 'vid_mixed_canvas']) === 204
            && $imageBalance() === $beforeCanvasBalance, '画布混合参考生成失败退回预占');

        request()->tenantId = 2;
        request()->userId = 2;
        request()->source = AdminTerminalEnum::USER;
        $remixTarget = ['board_id' => 'tool-viral-remix', 'node_id' => 'remix'];
        $remixQuote = $canvasService::quote(2, $remixTarget, $canvasOptions);
        $replies[] = [202, 'req_remix_video', '', ['id' => 'vid_remix_video', 'status' => 'queued']];
        $remixInput = ['request_id' => 'remix:test-batch:0', 'quote_key' => $remixQuote['quote_key']];
        $canvasService::submit(2, $remixTarget, $canvasOptions, $remixInput, remixVideo: true);
        [$remixUrl, $remixHeaders] = end($httpCalls);
        check($remixUrl === 'https://hub.test/v1/videos' && ($remixHeaders['x-remix-video'] ?? '') === '1'
            && $remixHeaders['x-model-hub-provider'] === $canvasOptions['provider'], '远程网关接收复刻业务标记及供应商');
        $charges['vid_remix_video'] = $bill('vid_remix_video', 'req_remix_video', 'released', 0);
        check($callback(['event_id' => 'evt_remix_failed', 'type' => 'video.failed', 'status' => 'failed',
            'request_key' => $remixHeaders['idempotency-key'], 'video_id' => 'vid_remix_video']) === 204
            && $imageBalance() === $beforeCanvasBalance, '复刻视频沿用原结算流程');
        request()->tenantId = 2;
        request()->userId = 2;
        request()->source = AdminTerminalEnum::USER;
        $beforeReplay = count($httpCalls);
        $canvasService::submit(2, $remixTarget, $canvasOptions, $remixInput, remixVideo: true);
        check(count($httpCalls) === $beforeReplay, '重放同一分段不会重复派单');

        $localVideo = new \app\common\service\model_hub\ModelHubVideoClient('http://127.0.0.1:18090', 'fixture-hub-key');
        $offline = [503, '', '', ['error' => ['code' => 'offline_mode']], '', 'qwen-vision'];
        $replies[] = $offline;
        $blocked = $localVideo->submit('key', 'bailian', 'happywan', '测试', '480p', 5, '', remixVideo: true);
        check($blocked['rejected_submission'] && end($httpCalls)[1]['x-remix-video'] === '1',
            '本机复刻带标记，网关明确拦截可按拒单处理');
        $replies[] = $offline;
        $ordinary = $localVideo->submit('key', 'bailian', 'happywan', '测试', '480p', 5, '');
        check($ordinary['video_status'] === 'submission_unknown' && !isset(end($httpCalls)[1]['x-remix-video']),
            '后续普通请求不继承复刻标记和拒单规则');
        foreach ([[5 => ''], [1 => 'req_maybe'], [4 => '/v1/videos/vid_maybe'], [3 => ['error' => ['code' => 'timeout']]]] as $change) {
            $replies[] = $change + $offline;
            $uncertain = $localVideo->submit('key', 'bailian', 'happywan', '测试', '480p', 5, '', remixVideo: true);
            check($uncertain['video_status'] === 'submission_unknown', '不明确的 503 保留预占');
        }
        $replies[] = $offline;
        $remote = \app\common\service\model_hub\ModelHubVideoClient::configured();
        check($remote->submit('key', 'bailian', 'happywan', '测试', '480p', 5, '', remixVideo: true)['video_status'] === 'submission_unknown',
            '线上 503 不采用本机网关判断');

        $imageCatalog = $catalogBeforeMixed;
        ModelHubCatalogService::sync();

        $db->name('tenant')->where('id', 2)->update(['point_balance' => 20]);
        $db->name('user')->where('id', 2)->update(['user_money' => 20]);
        $draftPath = $mini . 'generateScript';
        $draftRequest = ['request_id' => 'script-draft-1', 'prompt' => '拍一段茶铺故事',
            'role_ids' => [$role['id']], 'product_id' => $product['id']];
        $beforeDraftPosts = count($httpCalls);
        $beforeDraftProjects = $db->name('minidrama_project')->count();
        $beforeDraftBalance = $imageBalance();
        $draftOptions = $send([], $token, 'GET', path: $mini . 'scriptGenerationOptions')['data'];
        check($draftOptions['model'] === 'gemini-helium' && $draftOptions['reserved_points'] === '10.00'
            && $draftOptions['supports_template_product_rewrite'] === true
            && $send($draftRequest, $sameTenantOtherToken, path: $draftPath)['code'] === 0
            && count($httpCalls) === $beforeDraftPosts && $imageBalance() === $beforeDraftBalance,
            '估价不预占，其他用户不能使用所选人物与商品');
        $rewritePath = $mini . 'rewriteTemplateProduct';
        $rewriteLookup = ['lookup_only' => true, 'request_id' => 'unsubmitted-rewrite', 'template_id' => $inlineTemplate['id'],
            'project_id' => $inlineScript['id'], 'old_product_id' => null, 'new_product_id' => $product['id'],
            'script_text' => $inlineScript['script_text'], 'shots' => []];
        $swapLookup = $send($rewriteLookup, $token, path: $rewritePath)['data'];
        check($send($rewriteLookup, path: $rewritePath)['code'] === 0
            && $swapLookup['status'] === 'not_found' && $swapLookup['model'] === 'qwen3.8-flash'
            && count($httpCalls) === $beforeDraftPosts && $imageBalance() === $beforeDraftBalance,
            '模板换品路由需要登录，只查询未提交的改写不派单也不预占');
        $scriptBody = "场景一：茶铺柜前。\n店主用水壶倒水。";
        $scriptCompletion = $completion;
        // 兼容接口返回的总数含独立推理用量，美拓按原始总数计点。
        $scriptCompletion['usage']['completion_tokens'] = 20;
        $scriptCompletion['choices'][0]['message']['content'] = "剧本名称：茶铺故事\n" . $scriptBody;
        $replies[] = [200, 'req_script_draft', 'upstream', $scriptCompletion];
        $generated = $send($draftRequest, $token, path: $draftPath)['data'];
        [$scriptUpstream, $scriptHeaders, $scriptPayload, $scriptOptions] = end($httpCalls);
        check($scriptHeaders['x-model-hub-provider'] === 'gemini'
            && $scriptPayload['model'] === $draftOptions['model'] && $generated['model'] === $draftOptions['model']
            && !array_key_exists('thinking', $scriptPayload)
            && ($scriptPayload['reasoning_effort'] ?? null) === 'medium'
            && !array_key_exists('enable_thinking', $scriptPayload) && !array_key_exists('thinking_budget', $scriptPayload)
            && $scriptPayload['max_tokens'] === 8192 && !$scriptPayload['stream'] && $scriptOptions['timeout'] === 240,
            '短剧起草使用 Gemini Helium，模型与预估一致，明确传递中等推理强度');
        $scriptReferences = json_decode($scriptPayload['messages'][1]['content'], true, 512, JSON_THROW_ON_ERROR);
        check($scriptUpstream === 'https://hub.test/v1/chat/completions'
            && $scriptReferences['人物'][0]['name'] === '店主' && $scriptReferences['商品']['selling_points'] === '轻巧'
            && $generated['status'] === 'settled' && $generated['name'] === '茶铺故事'
            && $generated['script_text'] === $scriptBody && $generated['charged_points'] === '0.10'
            && $send($draftRequest, $token, path: $draftPath)['data'] === $generated
            && count($httpCalls) === $beforeDraftPosts + 1
            && $imageBalance() === [19.9, 19.9] && $db->name('minidrama_project')->count() === $beforeDraftProjects,
            'AI 起草使用本人资料，结算后返回可编辑剧本，同请求重放不重复扣费或创建项目');
        $replies[] = [400, 'req_script_rejected', '', ['error' => ['code' => 'invalid_request']]];
        $rejected = $send(array_replace($draftRequest, ['request_id' => 'script-draft-2']), $token, path: $draftPath)['data'];
        check($rejected['status'] === 'refunded' && $rejected['reason'] === 'invalid_request'
            && !isset($rejected['script_text']) && $imageBalance() === [19.9, 19.9],
            'AI 起草明确失败直接释放预占');
        $replies[] = [402, 'req_billing', '', ['error' => ['code' => 'gemini_payment_required']]];
        $billing = $send(['request_id' => 'script-billing', 'prompt' => "总时长：30 秒\n用户创作需求\n两个人打赌。"] + $draftRequest,
            $token, path: $draftPath)['data'];
        check($billing['status'] === 'refunded' && str_contains($billing['reason'], '计费状态')
            && count($httpCalls) === $beforeDraftPosts + 3 && $imageBalance() === [19.9, 19.9],
            'Gemini 402 立即退回预占，不重复请求导演阶段');
        foreach (['qwen3.8-flash', 'doubao-seed-2-1-pro-260915'] as $index => $legacyModel) {
            $oldDraft = ['request_id' => 'script-draft-old-' . $index] + $draftRequest;
            $oldCall = ModelHubRuntimeService::runForUser(2, 'minidrama-script:' . $oldDraft['request_id'], [
                'capability' => 'chat', 'model' => $legacyModel, 'estimated_units' => 10_000,
                'parameters' => array_diff_key($oldDraft, ['request_id' => true]),
            ], static fn(): array => ['status' => 'success', 'usage_units' => 50, 'result' => ['reply' => '旧剧本']]);
            $oldBalance = $imageBalance();
            $oldResult = $send($oldDraft, $token, path: $draftPath)['data'];
            check($oldResult['call_id'] === (int)$oldCall['id'] && $oldResult['model'] === $legacyModel
                && $oldResult['script_text'] === '旧剧本'
                && $send(['prompt' => '改动剧情'] + $oldDraft, $token, path: $draftPath)['code'] === 0
                && count($httpCalls) === $beforeDraftPosts + 3 && $imageBalance() === $oldBalance,
                '旧模型请求仍能重查，同号修改参数仍拒绝，不重复派单或扣费');
        }
        $aiProject = $send([
            'name' => $generated['name'], 'script_text' => $generated['script_text'],
            'role_ids' => [$role['id']], 'product_id' => $product['id'], 'shots' => [$firstShot, $secondShot],
        ], $token, path: $mini . 'saveScript')['data'];
        $aiShots = $send([], $token, 'GET', path: $mini . 'shots', query: ['project_id' => $aiProject['id']])['data']['items'];
        check($aiProject['script_text'] === $scriptBody && array_column($aiShots, 'name') === [$firstShot['name'], $secondShot['name']]
            && $aiShots[0]['role_ids'] === [$role['id']] && $aiShots[1]['duration_ms'] === 2500,
            'AI 草稿可与用户添加的多个分镜一并保存为新项目');

        $productOptions = ['provider' => 'ark', 'model' => $selectedModel, 'size' => '1.5K'];
        $productInput = $productOptions + ['product_id' => $product['id'], 'reference_asset_id' => $product['images'][0]['id']];
        $productQuotePath = $mini . 'quoteProductImage';
        $productGeneratePath = $mini . 'generateProductImage';
        $productStatusPath = $mini . 'productImageStatus';
        $productBefore = $imageBalance();
        $productPosts = count($httpCalls);
        $beforeProductQuotes = count($quoteCalls);
        check($send($productOptions, $token, path: $productQuotePath)['data'] === ['reserved_points' => '3.00']
            && $send(array_replace($productOptions, ['size' => '1280x720']), $token, path: $productQuotePath)['code'] === 0
            && count($quoteCalls) === $beforeProductQuotes
            && $imageBalance() === $productBefore, '商品四视图可在保存前本地报价，只接受正方形规格且不扣费');
        check($send($productInput + ['request_id' => 'product-not-owned'], $sameTenantOtherToken,
                path: $productGeneratePath)['code'] === 0
            && $send(array_replace($productInput, ['reference_asset_id' => $role['images'][0]['id']])
                + ['request_id' => 'not-a-product-photo'], $token, path: $productGeneratePath)['code'] === 0
            && count($httpCalls) === $productPosts && $imageBalance() === $productBefore,
            '商品生成仅允许已登录用户自己的商品及其上传照片');

        $replies[] = $imageTaskReply('req_product_four_view', [], 'queued');
        $productRequest = $productInput + ['request_id' => 'product-four-view'];
        $productJob = $send($productRequest, $token, path: $productGeneratePath)['data']['job'];
        [$productEndpoint, $productHeaders, $productPayload] = end($httpCalls);
        check($productJob['product_id'] === $product['id'] && $productJob['four_view'] === true
            && $productJob['generation_status'] === 'queued' && $productJob['billing_status'] === 'reserved'
            && $productEndpoint === 'https://hub.test/v1/images/tasks' && $productPayload['n'] === 1
            && $productPayload['reference_image'] === $file['uri'] && str_contains($productPayload['prompt'], '美食商品的四视图不等于机械产品的四面视图')
            && str_contains($productPayload['prompt'], '2×2 四宫格')
            && $imageBalance() === [round($productBefore[0] - 3, 2), round($productBefore[1] - 3, 2)],
            '使用旧版商品规范提交一张四视图并预占实际规格报价');
        $productList = fn(): array => $send([], $token, 'GET', path: $mini . 'library', query: ['kind' => 'product'])['data']['items'][0];
        check($productList()['image_job']['job_id'] === $productJob['job_id']
            && $send([], $sameTenantOtherToken, 'GET', path: $productStatusPath, query: ['product_id' => $product['id']])['code'] === 0,
            '资料列表显示当前任务，其他用户不能查询任务状态');
        $productCallId = $db->name('minidrama_job')->where('id', $productJob['job_id'])->value('model_hub_call_id');
        check($send([], $token, 'GET', path: $imageStatusPath, query: ['call_id' => $productCallId])['code'] === 0,
            '商品正式任务不出现在联调台');
        $imageTasks['imgt_product_four_view'] = $imageTaskReply(
            'req_product_four_view', [['id' => 'img_product_four_view', 'url' => $imageURL]]
        )[3];
        $charges['req_product_four_view'] = $bill('req_product_four_view', 'req_product_four_view', 'settled', 20_000_000);
        $productEvent = ['event_id' => 'evt_product_four_view', 'type' => 'image.completed', 'status' => 'completed',
            'request_key' => $productHeaders['idempotency-key'], 'image_task_id' => 'imgt_product_four_view'];
        check($callback($productEvent) === 204 && $callback($productEvent) === 204, '商品回调可以重放');
        $productDone = $send($productRequest, $token, path: $productGeneratePath)['data']['job'];
        $updatedProduct = $productList();
        $history = $send([], $token, 'GET', path: $mini . 'generationRecords', query: ['kind' => 'product_image'])['data']['items'];
        check($productDone['job_id'] === $productJob['job_id'] && $productDone['status'] === 'completed'
            && $productDone['current_image'] && $productDone['asset']['four_view'] && $productDone['charged_points'] === '2.00'
            && count($updatedProduct['images']) === 3 && $updatedProduct['cover_asset_id'] === $productDone['asset']['id']
            && $updatedProduct['image_job']['generation_status'] === 'completed'
            && count($httpCalls) === $productPosts + 1
            && $imageBalance() === [round($productBefore[0] - 2, 2), round($productBefore[1] - 2, 2)],
            '重复回调和重复确认只生成、登记和实扣一次，四视图成为封面，原商品照片保留');
        check(count($history) === 1 && $history[0]['product_id'] === $product['id'] && $history[0]['has_media']
            && $history[0]['create_time'] > 1000000000
            && $send([], $token, 'GET', path: $mini . 'generationImage', query: ['job_id' => $productJob['job_id']])['data']['url'] === $imageURL,
            '生成记录可按商品筛选并打开四视图');

        $db->name('tenant')->where('id', 2)->update(['point_balance' => 20]);
        $db->name('user')->where('id', 2)->update(['user_money' => 20]);
        $productBeforeFailure = $imageBalance();
        $replies[] = $imageTaskReply('req_product_failed', [], 'queued');
        $productFailureSubmission = $send($productInput + ['request_id' => 'product-gateway-failed'], $token, path: $productGeneratePath);
        check(isset($productFailureSubmission['data']['job']), '商品失败样例提交未成功：' . ($productFailureSubmission['msg'] ?? ''));
        $productFailedJob = $productFailureSubmission['data']['job'];
        $imageTasks['imgt_product_failed'] = $imageTaskReply('req_product_failed', [], 'failed')[3];
        $charges['req_product_failed'] = $bill('req_product_failed', 'req_product_failed', 'released', 0);
        $failedProductEvent = ['event_id' => 'evt_product_failed', 'type' => 'image.failed', 'status' => 'failed',
            'request_key' => end($httpCalls)[1]['idempotency-key'], 'image_task_id' => 'imgt_product_failed'];
        check($callback($failedProductEvent) === 204 && $callback($failedProductEvent) === 204
            && $imageBalance() === $productBeforeFailure
            && $db->name('minidrama_asset')->where('job_id', $productFailedJob['job_id'])->count() === 0
            && $productList()['cover_asset_id'] === $productDone['asset']['id'], '生成失败自动释放预占，不登记产物或覆盖商品封面');

        $audioModel = 'doubao-seed-audio-1-5-261128';
        $audioPath = 'v1.model_hub/audioGenerate';
        $audioModelsPath = 'v1.model_hub/audioModels';
        $audioStatusPath = 'v1.model_hub/audioStatus';
        $audioRequest = ['request_id' => 'standalone-audio-1', 'model' => $audioModel, 'prompt' => '海浪和海鸥'];
        $wavUrl = 'https://assets.test/seed-audio.wav?signature=fixture';
        $imageCatalog['models'][] = ['id' => $audioModel, 'providers' => [$offer('ark', [], true, ['audio_generation'])]];
        $audioBefore = $imageBalance();
        $audioPosts = count($httpCalls);
        check($send([], $token, 'GET', path: $audioModelsPath)['data']['models'] === []
            && $send($audioRequest, $token, path: $audioPath)['code'] === 0
            && count($httpCalls) === $audioPosts && $imageBalance() === $audioBefore,
            '独立音频接口只开放有按次 SKU 的模型，缺价时不预占或派单');

        $imageCatalog['skus'][] = $sku('audio_generation', $audioModel, '', [$rate('requests', 25_000_000)]);
        $audioModels = $send([], $token, 'GET', path: $audioModelsPath)['data']['models'];
        check(count($audioModels) === 1 && $audioModels[0]['model'] === $audioModel
            && $audioModels[0]['reserved_points'] === '2.50', '音频模型列表使用 Model Hub 的按次价格');
        check($send($audioRequest, path: $audioPath)['code'] === 0 && $send($audioRequest, $token, 'GET', path: $audioPath)['code'] === 0,
            '音频生成需要登录并限制 POST');

        $replies[] = [200, 'req_audio_done', '', [
            'model' => $audioModel, 'content' => ['audios' => [['url' => $wavUrl]]], 'output_format' => 'wav',
        ]];
        $audioPending = $send($audioRequest, $token, path: $audioPath)['data'];
        [$audioEndpoint, $audioHeaders, $audioPayload, $audioOptions] = end($httpCalls);
        check($audioPending['status'] === 'needs_review' && $audioPending['audio_status'] === 'success'
            && $audioPending['audio_url'] === '' && $audioPending['reserved_points'] === '2.50'
            && $audioEndpoint === 'https://hub.test/v1/audio/generations' && $audioHeaders['x-model-hub-provider'] === 'ark'
            && $audioPayload === ['model' => $audioModel, 'prompt' => '海浪和海鸥']
            && $audioOptions['follow_redirects'] === false && $imageBalance() === [17.5, 17.5],
            'Server 直连网关音频生成，账单到达前保留预占和回执');

        $charges['req_audio_done'] = $bill('req_audio_done', 'req_audio_done', 'settled', 25_000_000);
        $audioQuery = ['call_id' => $audioPending['call_id']];
        $audioDone = $send([], $token, 'GET', path: $audioStatusPath, query: $audioQuery)['data'];
        check($audioDone['status'] === 'settled' && $audioDone['audio_url'] === $wavUrl
            && $audioDone['charged_points'] === '2.50'
            && $send($audioRequest, $token, path: $audioPath)['data'] === $audioDone
            && $send(array_replace($audioRequest, ['prompt' => '异参']), $token, path: $audioPath)['code'] === 0
            && $send([], $sameTenantOtherToken, 'GET', path: $audioStatusPath, query: $audioQuery)['code'] === 0
            && count($httpCalls) === $audioPosts + 1 && $imageBalance() === [17.5, 17.5],
            '音频完成后可按归属查询 WAV，重试只生成和扣费一次');

        $replies[] = [422, 'req_audio_rejected', '', ['error' => ['code' => 'price_not_configured']]];
        $audioRejected = $send(array_replace($audioRequest, ['request_id' => 'standalone-audio-rejected']), $token,
            path: $audioPath)['data'];
        check($audioRejected['status'] === 'refunded' && $audioRejected['reason'] === 'price_not_configured'
            && $imageBalance() === [17.5, 17.5], '网关确认未派发时释放音频预占');
        $replies[] = [502, 'req_audio_failed', '', ['error' => ['code' => 'invalid_upstream_audio']]];
        $charges['req_audio_failed'] = $bill('req_audio_failed', 'req_audio_failed', 'released', 0);
        $audioFailed = $send(array_replace($audioRequest, ['request_id' => 'standalone-audio-failed']), $token,
            path: $audioPath)['data'];
        check($audioFailed['status'] === 'refunded' && $audioFailed['audio_status'] === 'failed'
            && $imageBalance() === [17.5, 17.5], '上游明确失败且网关账单释放时退回音频预占');

        $beforeOptions = count($httpCalls);
        $custom = ['request_id' => 'audio-options', 'provider' => 'ark'] + $audioRequest;
        $withEmptyObject = $audioRequest + ['extra_body' => (object)[]];
        check($send($withEmptyObject, $token, path: $audioPath)['data'] === $audioDone,
            '空扩展对象可重放旧版音频请求');
        foreach ([
            ['extra_body' => null], ['extra_body' => []], ['extra_body' => ['model' => 'other']],
            ['extra_body' => ['provider' => 'other']], ['extra_body' => ['prompt' => 'other']],
            ['content' => []], ['extra_body' => ['Content' => []]], ['output_format' => false],
            ['output_format' => 'wav', 'extra_body' => ['output_format' => 'mp3']],
            ['extra_body' => ['request_id' => 'other']], ['extra_body' => ['token' => 'other']],
        ] as $invalid) {
            check($send($custom + $invalid, $token, path: $audioPath)['code'] === 0, '拒绝无效音频参数');
        }
        check(count($httpCalls) === $beforeOptions && $imageBalance() === [17.5, 17.5],
            '非法参数在派单和积分预占之前被拒绝');

        $mp3Url = 'https://assets.test/seed-audio.mp3';
        $replies[] = [200, 'req_audio_options', '', [
            'model' => $audioModel, 'content' => ['audios' => [['url' => $mp3Url]]], 'output_format' => 'mp3',
        ]];
        $charges['req_audio_options'] = $bill('req_audio_options', 'req_audio_options', 'settled', 25_000_000);
        $settings = ['values' => [false, null, 0], 'gain' => 0.5];
        $withOptions = $custom + ['seed' => 9007199254740993,
            'extra_body' => ['settings' => $settings, 'output_format' => 'mp3']];
        $generated = $send($withOptions, $token, path: $audioPath)['data'];
        [, $headers, $payload] = end($httpCalls);
        check($generated['audio_url'] === $mp3Url && $generated['output_format'] === 'mp3'
            && $headers['x-model-hub-provider'] === 'ark'
            && $payload === ['model' => $audioModel, 'prompt' => '海浪和海鸥', 'output_format' => 'mp3',
                'seed' => 9007199254740993, 'settings' => array_reverse($settings, true)],
            '顶层和 extra_body 参数合并透传，保留数值和嵌套类型，返回请求指定的格式');
        $retryOptions = $custom + ['output_format' => 'mp3', 'settings' => array_reverse($settings, true),
            'extra_body' => ['seed' => 9007199254740993]];
        check($send($retryOptions, $token, path: $audioPath)['data'] === $generated
            && $send(array_replace($retryOptions, ['output_format' => 'wav']), $token, path: $audioPath)['code'] === 0
            && $send(array_replace($retryOptions, ['extra_body' => ['seed' => 1]]), $token, path: $audioPath)['code'] === 0
            && count($httpCalls) === $beforeOptions + 1 && $imageBalance() === [15.0, 15.0],
            '相同扩展参数可跨写法重试，变更格式或参数必须更换请求号，积分只扣一次');

        $replies[] = [200, 'req_audio_mismatch', '', [
            'model' => $audioModel, 'content' => ['audios' => [['url' => $wavUrl]]], 'output_format' => 'wav',
        ]];
        $charges['req_audio_mismatch'] = $bill('req_audio_mismatch', 'req_audio_mismatch', 'released', 0);
        $mismatch = $send(['request_id' => 'audio-mismatch'] + $withOptions, $token, path: $audioPath)['data'];
        check($mismatch['audio_status'] === 'failed' && $mismatch['audio_url'] === '' && $imageBalance() === [15.0, 15.0],
            '网关返回的格式与请求不一致时不交付音频，按释放账单退回积分');

        // 公开音频接口先查模型和报价，再传图试音，最后仅按 call_id 查询。
        $photoUrl = 'https://assets.test/role.png';
        $audition = [
            'request_id' => 'audio-role-image-001', 'provider' => 'ark', 'model' => $audioModel,
            'prompt' => '根据参考图匹配角色音色，只说一句：欢迎光临。',
            'extra_body' => ['output_format' => 'wav', 'reference_image' => $photoUrl],
        ];
        $beforePhoto = count($httpCalls);
        $wallet = $imageBalance();
        check($send($audition, $token, path: $audioPath)['code'] === 0 && count($httpCalls) === $beforePhoto
            && $wallet === $imageBalance(), '纯文字渠道不能把传图请求降级成付费的文字生成');
        $audioIndex = array_key_last($imageCatalog['models']);
        $imageCatalog['models'][$audioIndex]['providers'][0]['model_metadata']['audio_generation'] = [
            'features' => ['reference_image' => true], 'limits' => ['max_reference_images' => 1],
        ];
        $supported = $send([], $token, 'GET', path: $audioModelsPath)['data']['models'][0];
        check($supported['provider'] === 'ark' && $supported['model'] === $audioModel
            && $supported['reference_image'] === true && $supported['reserved_points'] === '2.50',
            'audioModels 返回按次价格和图片能力');
        foreach ([null, '', [], [$photoUrl]] as $invalidImage) {
            $bad = $audition;
            $bad['extra_body']['reference_image'] = $invalidImage;
            check($send($bad, $token, path: $audioPath)['code'] === 0, '拒绝无效图片字段');
        }
        check($send($audition + ['reference_image' => $photoUrl], $token, path: $audioPath)['code'] === 0
            && count($httpCalls) === $beforePhoto && $wallet === $imageBalance(), '禁止重复图片字段，校验失败不预占');

        $replies[] = [200, 'req_audio_photo', '', [
            'model' => $audioModel, 'content' => ['audios' => [['url' => $wavUrl]]], 'output_format' => 'wav',
        ]];
        $photoPending = $send($audition, $token, path: $audioPath)['data'];
        [, $headers, $payload] = end($httpCalls);
        check($photoPending['request_id'] === $audition['request_id'] && $photoPending['call_id'] > 0
            && $photoPending['audio_url'] === '' && $headers['x-model-hub-provider'] === 'ark'
            && $payload === ['model' => $audioModel, 'prompt' => $audition['prompt'],
                'output_format' => 'wav', 'reference_image' => $photoUrl], 'audioGenerate 传入文字和单张参考图');
        $charges['req_audio_photo'] = $bill('req_audio_photo', 'req_audio_photo', 'settled', 25_000_000);
        $query = ['call_id' => $photoPending['call_id']];
        $photoDone = $send([], $token, 'GET', path: $audioStatusPath, query: $query)['data'];
        $replay = $audition;
        unset($replay['extra_body']['reference_image']);
        $replay['reference_image'] = $photoUrl;
        check($photoDone['status'] === 'settled' && $photoDone['audio_status'] === 'success'
            && $photoDone['audio_url'] === $wavUrl && $photoDone['output_format'] === 'wav'
            && $photoDone['charged_points'] === '2.50'
            && $send($replay, $token, path: $audioPath)['data'] === $photoDone
            && $send([], $sameTenantOtherToken, 'GET', path: $audioStatusPath, query: $query)['code'] === 0,
            'audioStatus 仅向本人按调用单返回结算后的音频，重试兼容两种传参方式');
        $replay['reference_image'] .= '?changed=1';
        check($send($replay, $token, path: $audioPath)['code'] === 0 && count($httpCalls) === $beforePhoto + 1
            && $imageBalance() === [$wallet[0] - 2.5, $wallet[1] - 2.5], '同号不能换图，生成和扣费各一次');

        $db->name('tenant')->where('id', 2)->update(['tactics' => 1]);
        $own = ModelHubCall::findOrEmpty($data['call_id']);
        check(!$own->isEmpty() && ModelHubCall::findOrEmpty((int)$call['id'])->isEmpty(),
            '分表租户读取共享调用表时仍只看到自己的调用单');
        $own->save(['reason' => 'reviewed']);
        check(ModelHubCall::findOrEmpty($data['call_id'])['reason'] === 'reviewed',
            '分表租户能更新共享表中的本租户调用单');

        $seedance = 'doubao-seedance-2-0-260128';
        $imageCatalog['models'][] = ['id' => $seedance, 'providers' => [
            $offer('ark', ['sizes' => ['864x480', '1280x720'], 'min_seconds' => 4, 'max_seconds' => 15]),
        ]];
        $imageCatalog['skus'][] = $sku('video', $seedance, '', [$rate('video_output_tokens', 46_000_000_000)]);
        ModelHubCatalogService::sync();
        $beforeSeedanceQuotes = count($quoteCalls);
        check(ModelHubCatalogService::quote('ark', [
            'capability' => 'video', 'model' => $seedance, 'size' => '1280x720', 'seconds' => 5,
        ]) === ['estimated_amount_nano' => 7_075_214_000, 'sku_id' => 'sku_video', 'price_version' => 7, 'provider' => 'ark']
            && count($quoteCalls) === $beforeSeedanceQuotes,
            'Seedance 使用默认 SKU 与 720P 档位估算 Token，金额与网关纳元报价一致');

        $chat = new ModelHubChatClient('https://hub.test', 'fixture-hub-key');
        $gemini = ['provider' => 'gemini', 'reasoning_effort' => 'medium'];
        $messages = [['role' => 'user', 'content' => '看图创作']];
        foreach ([
            ['gemini-helium', $gemini, 'upstream', 1785, 1785],
            ['gemini-helium', $gemini, '', 1785, null],
            ['gemini-helium', $gemini, 'upstream', 1137, null],
            ['qwen3.8-flash', ['provider' => 'bailian'], 'upstream', 1785, null],
        ] as [$model, $channel, $source, $total, $expected]) {
            $replies[] = [200, 'req_reasoning', $source, [
                'choices' => [['message' => ['content' => '回复'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1128, 'completion_tokens' => 10, 'total_tokens' => $total],
            ]];
            $receipt = $chat->completeMessages($model, $messages, 8192, true, $channel);
            check(($receipt['usage_units'] ?? null) === $expected, '仅 Helium 可按已核实的含推理总用量结算');
            if ($channel === $gemini) {
                [, $headers, $payload] = end($httpCalls);
                check($headers['x-model-hub-provider'] === 'gemini' && $payload['model'] === 'gemini-helium'
                    && $payload['reasoning_effort'] === 'medium' && !isset($payload['thinking']) && !isset($payload['enable_thinking']),
                    'Helium 请求只使用兼容接口的中等推理参数');
            }
        }
        $replies[] = [402, 'req_billing', '', ['error' => ['code' => 'gemini_payment_required']]];
        $receipt = $chat->completeMessages('gemini-helium', $messages, 8192, true, $gemini);
        check($receipt['status'] === 'failed' && $receipt['result']['error_code'] === 'gemini_payment_required',
            'Gemini 计费拒绝保留错误码并明确标记失败');
    } finally {
        $cache->clear();
        if (is_dir($cachePath)) {
            rmdir($cachePath);
        }
    }
    echo "PASS: Model Hub v1 对话、文案和媒体路由、预占结算、回调和下载\n";
}
