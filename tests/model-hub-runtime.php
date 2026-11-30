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

namespace app\common\service\app {
    // 测试应用门禁的位置，开通状态由夹具提供。
    final class AppAccessService
    {
        public static function assertTenantAvailable(int $tenantId, string $appCode): ?\think\Response
        {
            return ($GLOBALS['modelHubLlmUnavailable'] ?? false) && $tenantId === 2 && $appCode === 'aigc_llm'
                ? \json([])
                : null;
        }
    }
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
    $db->execute('CREATE TABLE la_aigc_llm_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, status INTEGER)');
    $db->execute('CREATE TABLE la_aigc_llm_sensitive_word (id INTEGER PRIMARY KEY, tenant_id INTEGER, status INTEGER, word TEXT)');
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
        $topic = ['request_id' => 'frontend-1', 'text' => '  测试  '];
        $db->name('aigc_llm_sensitive_word')->insertAll([
            ['tenant_id' => 1, 'status' => 1, 'word' => '测试'],
            ['tenant_id' => 2, 'status' => 1, 'word' => '测试禁用词'],
        ]);
        check($send($topic, path: $wenanPath)['code'] === 0, '文案接口使用相同登录校验');
        check($send(array_replace($topic, ['text' => str_repeat('字', 2001)]), $token, path: $wenanPath)['code'] === 0,
            '文案接口拒绝超长原文');
        check($send(array_replace($topic, ['text' => '测试禁用词']), $token, path: $wenanPath)['msg'] === '选题包含敏感词',
            '文案接口在调用前检查当前租户敏感词');
        $wordId = $db->name('aigc_llm_sensitive_word')->insertGetId(['tenant_id' => 2, 'status' => 1, 'word' => '补充：']);
        check($send($topic, $token, path: $wenanPath)['msg'] === '选题包含敏感词', '旧版在组装后的消息上检查敏感词');
        $db->name('aigc_llm_sensitive_word')->where('id', $wordId)->delete();
        $GLOBALS['modelHubLlmUnavailable'] = true;
        check($send($topic, $token, path: $wenanPath)['msg'] === '对话应用未开通，暂无法处理文案', '沿用旧版应用开通判断');
        unset($GLOBALS['modelHubLlmUnavailable']);
        $db->name('aigc_llm_config')->insert(['tenant_id' => 2, 'status' => 0]);
        check($send($topic, $token, path: $wenanPath)['msg'] === '对话应用已停用', '沿用旧版对话应用启停状态');
        $db->name('aigc_llm_config')->where('tenant_id', 2)->update(['status' => 1]);
        check(count($httpCalls) === 4 && (float)$db->name('user')->where('id', 2)->value('user_money') === 19.90,
            '未通过原业务校验的请求不派发、不预占');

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
            '原文：测试',
            '请强化后只返回文案正文。',
        ]);
        $wenanCompletion = $completion;
        $wenanCompletion['choices'][0]['message']['content'] = "```text\n<think></think>" . str_repeat('文', 301) . "\n```";
        $invalidWenanCompletion = $completion;
        $invalidWenanCompletion['choices'][0]['message']['content'] = '用户让我完成任务，首先我需要思考。';
        $replies[] = [200, 'req_wenan', 'upstream', $wenanCompletion];
        $replies[] = [200, 'req_wenan_invalid', 'upstream', $invalidWenanCompletion];
        $replies[] = [200, 'req_wenan_unconfirmed', '', $wenanCompletion];
        $wenan = $send($topic, $token, path: $wenanPath)['data'];
        check($wenan['status'] === 'settled' && $wenan['call_id'] !== $data['call_id']
            && $wenan['request_id'] === 'frontend-1' && $wenan['model_hub_request_id'] === 'req_wenan'
            && $wenan['text'] === str_repeat('文', 300)
            && $wenan['reserved_points'] === '10.00' && $wenan['charged_points'] === '0.10'
            && $wenan['actual_units'] === 100, '保留旧版短输入和结果校验，按真实用量独立结算');
        [, $wenanHeaders, $wenanPayload] = $httpCalls[4];
        check($wenanHeaders['x-model-hub-provider'] === 'bailian' && $wenanPayload['model'] === 'qwen3.8-flash'
            && $wenanPayload['stream'] === false && $wenanPayload['max_tokens'] === 1024
            && $wenanPayload['messages'] === [
                ['role' => 'system', 'content' => $legacySystem],
                ['role' => 'user', 'content' => $legacyUser],
            ],
            'Model Hub 收到与旧版逐字一致的系统和用户消息');
        check($send($topic, $token, path: $wenanPath)['data'] === $wenan && count($httpCalls) === 5,
            '同请求号重放返回原文案与账单');
        $invalidTopic = array_replace($topic, ['request_id' => 'wenan-invalid']);
        $invalidWenan = $send($invalidTopic, $token, path: $wenanPath)['data'];
        check($invalidWenan['status'] === 'settled' && $invalidWenan['reason'] === 'invalid_wenan_output'
            && $invalidWenan['actual_units'] === 100 && $invalidWenan['charged_points'] === '0.10'
            && $invalidWenan['model_hub_request_id'] === 'req_wenan_invalid' && !isset($invalidWenan['text']),
            '旧版校验拒绝的模型回复不替换原文，已经发生的真实用量结算一次');
        check($send($invalidTopic, $token, path: $wenanPath)['data'] === $invalidWenan && count($httpCalls) === 6,
            '无效回复重放复用已结算调用');
        $wenanPending = $send(array_replace($topic, ['request_id' => 'wenan-2']), $token, path: $wenanPath)['data'];
        check($wenanPending['status'] === 'needs_review' && $wenanPending['reason'] === 'usage_unconfirmed'
            && !isset($wenanPending['text']) && $wenanPending['model_hub_request_id'] === 'req_wenan_unconfirmed',
            '缺少可信用量时保留请求号和预占，页面不替换原选题');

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
