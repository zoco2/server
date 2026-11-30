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
            return ($GLOBALS['modelHubPost'])($url, $headers, $body, $options);
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\model\ai\ModelHubCall;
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
    $cache->set($cacheKey, ['user_id' => 2, 'tenant_id' => 2, 'expire_time' => time() + 3600], 3600);
    $send = static function (
        array $body, string $token = '', string $method = 'POST', int $tenantId = 2, string $path = 'v1.model_hub/chatTest'
    ) use ($app): array {
        $request = new \app\Request();
        $request->tenantId = $tenantId;
        $request->setMethod($method)->setPathinfo('api/' . $path);
        $request->withHeader(['content-type' => 'application/json', 'token' => $token]);
        $request->withInput(json_encode($body, JSON_THROW_ON_ERROR));
        $GLOBALS['modelHubRequest'] = $request;
        $app->instance('request', $request);

        $response = (new \app\common\http\middleware\OpenGatewayMiddleware())->handle(
            $request,
            static function ($request) use ($app, $path) {
                // 多应用路由收到的是去掉 /api 前缀的相对路径。
                $request->setPathinfo($path);
                return $app->route->dispatch($request);
            }
        );
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    };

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
    $GLOBALS['modelHubPost'] = static function (string $url, array $headers, string $body, array $options) use (&$replies, &$httpCalls): Response {
        $httpCalls[] = [$url, array_change_key_case($headers), json_decode($body, true, 512, JSON_THROW_ON_ERROR), $options];
        [$status, $id, $source, $body] = array_shift($replies);
        $response = new Response();
        $response->status_code = $status;
        $response->success = $status === 200;
        $response->headers['x-request-id'] = $id;
        if ($source !== '') {
            $response->headers['x-model-hub-usage-source'] = $source;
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

        $db->name('tenant')->where('id', 2)->update(['tactics' => 1]);
        $own = ModelHubCall::findOrEmpty($data['call_id']);
        check(!$own->isEmpty() && ModelHubCall::findOrEmpty((int)$call['id'])->isEmpty(),
            '分表租户读取共享调用表时仍只看到自己的调用单');
        $own->save(['reason' => 'reviewed']);
        check(ModelHubCall::findOrEmpty($data['call_id'])['reason'] === 'reviewed',
            '分表租户能更新共享表中的本租户调用单');
    } finally {
        $cache->delete($cacheKey);
        if (is_dir($cachePath)) {
            rmdir($cachePath);
        }
    }
    echo "PASS: Model Hub v1 对话与文案路由、请求格式、实报用量结算和失败处理\n";
}
