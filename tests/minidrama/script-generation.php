<?php

declare(strict_types=1);

namespace app\common\model\ai {
    final class ModelHubCall extends \ArrayObject {}
}

namespace app\common\service\model_hub {
    use app\common\model\ai\ModelHubCall;

    final class ModelHubChatClient
    {
        public static array $messages = [];
        public static array $queuedReplies = [];

        public function __construct(string $baseUrl, string $apiKey) {}

        public function completeMessages(string $model, array $messages, int $maxTokens, bool $requireUsage, array $options): array
        {
            \check($model === 'gemini-helium' && $options['provider'] === 'gemini',
                '带图与纯文字剧本统一走 Gemini Helium');
            \check($options['reasoning_effort'] === 'medium' && !isset($options['enable_thinking']),
                '起草各阶段均使用中等推理，不传其他渠道的思考开关');
            \check($maxTokens === \app\common\service\minidrama\MiniDramaScriptGeneration::MAX_OUTPUT_TOKENS,
                '编剧、导演和直接起草共用含推理的完整输出上限');
            self::$messages[] = $messages;
            if (self::$queuedReplies !== []) {
                $receipt = array_shift(self::$queuedReplies);
                if ($receipt instanceof \Throwable) {
                    throw $receipt;
                }
                return $receipt;
            }
            return ['reply' => "剧本名称：茶铺故事\n分镜 1：客人进门"];
        }
    }

    final class ModelHubRuntimeService
    {
        public static array $calls = [];

        public static function findCallForUser(int $user, string $key, array $request): ?ModelHubCall
        {
            $existing = self::$calls[$user][$key] ?? null;
            if ($existing !== null && $existing['request'] !== $request) {
                throw new \RuntimeException('Same request ID with changed parameters');
            }
            return $existing['call'] ?? null;
        }

        public static function runForUser(int $user, string $key, array $request, callable $send): ModelHubCall
        {
            $call = new ModelHubCall([
                'id' => 1, 'status' => 'settled', 'reason' => '', 'model' => $request['model'],
                'reserved_points' => 10, 'charged_points' => 1, 'result' => $send('chat', $request['model']),
            ]);
            self::$calls[$user][$key] = ['request' => $request, 'call' => $call];
            return $call;
        }
    }
}

namespace app\common\service\minidrama {
    final class MiniDramaLibrary
    {
        public static function id(mixed $value): ?int
        {
            return is_scalar($value) && preg_match('/^[1-9]\d*$/D', (string)$value) ? (int)$value : null;
        }

        public static function scriptReferenceDetails(int $user, array $roleIds, ?int $productId, array $mentions): array
        {
            $roles = [8 => ['name' => 'A004.png', 'description' => '戴蓝帽的成年男性'],
                11 => ['name' => '样例.jpg', 'description' => '穿浅绿色围裙']];
            $roleReferences = array_intersect_key($roles, array_fill_keys($roleIds, true));
            return [
                'roles' => array_values($roleReferences),
                'role_references' => $roleReferences,
                'product' => $productId === 9 ? ['name' => '水壶', 'description' => '不锈钢壶', 'selling_points' => '轻巧'] : null,
                'images' => isset($mentions['role:8']) ? ['role:8' => 'https://fixture.test/role.png'] : [],
            ];
        }
    }

    final class MiniDramaScripts
    {
        public static function roleIds(mixed $values): array
        {
            return array_values(array_unique($values));
        }
    }

    final class MiniDramaReferenceMaterials
    {
        public static function normalizeIds(mixed $input): array
        {
            return array_values(array_unique($input));
        }

        public static function describe(int $user, array $ids): array
        {
            return $user === 7 && $ids === [41] ? [
                ['id' => 41, 'name' => 'IMG_0001.jpg', 'kind' => 'image', 'url' => 'https://fixture.test/scene.jpg'],
            ] : [];
        }
    }

    final class MiniDramaPlotSkills
    {
        public static array $recorded = [];

        public static function available(): bool
        {
            return true;
        }

        public static function enabledCount(): int
        {
            return 1;
        }

        public static function hotList(int $limit = 4): array
        {
            return self::publicList();
        }

        public static function recordUsage(int $id): void
        {
            self::$recorded[] = $id;
        }

        public static function publicList(): array
        {
            return [['id' => 3, 'skill_key' => 'viral_extreme_wait_store', 'title' => '极端反差坚守等老客', 'category' => '本地生活']];
        }

        public static function findEnabled(int $id): array
        {
            if ($id !== 3) {
                throw new \InvalidArgumentException('所选爆款剧情暂不可用，请重新选择');
            }
            return [
                'id' => 3,
                'skill_key' => 'viral_extreme_wait_store',
                'title' => '极端反差坚守等老客',
                'category' => '本地生活',
                'skill_prompt' => '【套路定位】暴雨守店反转',
            ];
        }

        public static function composeSystemBlock(array $skill): string
        {
            return $skill['skill_prompt'];
        }
    }
}

namespace {
    use app\common\service\minidrama\MiniDramaPlotSkills;
    use app\common\service\minidrama\MiniDramaPlotModelPrompts;
    use app\common\service\minidrama\MiniDramaScriptGeneration;
    use app\common\service\model_hub\ModelHubChatClient;
    use app\common\service\model_hub\ModelHubRuntimeService;

    require __DIR__ . '/../../app/common/service/minidrama/MiniDramaMaterialMentions.php';
    require __DIR__ . '/../../app/common/service/minidrama/MiniDramaScriptGeneration.php';

    function env(string $key, mixed $default = null): mixed
    {
        return $key === 'model_hub.api_key' ? 'fixture-api-key' : $default;
    }

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $input = [
        'request_id' => 'draft-with-no-product', 'role_ids' => [11, 8], 'product_id' => null,
        'prompt' => "选角（须遵守）\n@角色「8·旧角色名」 → 剧中角色「女警阿青」\n\n用 @图片「41·随手改过的文件名」 做茶铺背景。",
    ];
    check(MiniDramaScriptGeneration::generate(7, $input, true)['status'] === 'not_found'
        && !ModelHubChatClient::$messages, '只查询没有回执的任务不调用模型');
    $response = MiniDramaScriptGeneration::generate(7, $input);
    check(MiniDramaScriptGeneration::generate(7, $input, true) === $response, '只读查询取回原起草结果');
    [$system, $user] = ModelHubChatClient::$messages[0];
    $context = json_decode($user['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    check(str_contains($system['content'], '只用于定位') && str_contains($system['content'], '不要根据这些标签推断')
        && str_contains($system['content'], '选角表')
        && str_contains($system['content'], '是所有分镜的固定设定')
        && str_contains($system['content'], '不得互换选角')
        && str_contains($system['content'], '不得根据外貌、素材名或档案改写')
        && str_contains($system['content'], '剧情和对白使用用户指定的剧中称呼')
        && str_contains($system['content'], '原样写出对应的完整标记'), '选角优先于外貌及档案，分镜保留引用及剧情称呼');
    check(str_contains($system['content'], '本次未选择商品') && str_contains($system['content'], '购买引导')
        && $context['商品'] === null && $context['故事灵感'] === $input['prompt'], '无商品时不添加带货内容');
    check($context['人物'] === [
        ['id' => 8, '引用' => '@角色「8·A004.png」', 'name' => 'A004.png', 'description' => '戴蓝帽的成年男性', '原文引用' => '@角色「8·旧角色名」'],
        ['id' => 11, '引用' => '@角色「11·样例.jpg」', 'name' => '样例.jpg', 'description' => '穿浅绿色围裙'],
    ], '所选人物的编号、规范引用和描述同传');
    check($context['参考图片'][0] === [
        'id' => 41, '引用' => '@图片「41·IMG_0001.jpg」', 'name' => 'IMG_0001.jpg', '原文引用' => '@图片「41·随手改过的文件名」',
    ], '图片使用可信的资料库名称与规范引用');
    check($user['content'][1]['text'] === '以下图片对应素材 @角色「8·A004.png」'
        && $user['content'][2]['image_url']['url'] === 'https://fixture.test/role.png'
        && $user['content'][3]['text'] === '以下图片对应素材 @图片「41·IMG_0001.jpg」'
        && $user['content'][4]['image_url']['url'] === 'https://fixture.test/scene.jpg', '附图按原文引用顺序对应规范标记');

    $stored = ModelHubRuntimeService::$calls[7]['minidrama-script:draft-with-no-product']['request'];
    check($stored['parameters'] === ['prompt' => $input['prompt'], 'role_ids' => [8, 11], 'product_id' => null]
        && MiniDramaScriptGeneration::generate(7, $input) === $response && count(ModelHubChatClient::$messages) === 1
        && $response['name'] === '茶铺故事' && $response['script_text'] === '分镜 1：客人进门', '保留请求参数与回放行为、响应格式');

    $withProduct = ['request_id' => 'draft-with-product', 'role_ids' => [], 'product_id' => 9,
        'prompt' => '拍一段有人用水壶倒水的画面'];
    MiniDramaScriptGeneration::generate(7, $withProduct);
    [$system, $user] = ModelHubChatClient::$messages[1];
    $context = json_decode($user['content'], true, 512, JSON_THROW_ON_ERROR);
    check(str_contains($system['content'], '把所选商品自然写入')
        && !str_contains($system['content'], '本次未选择商品')
        && $context['商品'] === ['id' => 9, '引用' => '@商品「9·水壶」', 'name' => '水壶',
            'description' => '不锈钢壶', 'selling_points' => '轻巧'], '所选商品使用规范引用和可信事实');

    try {
        MiniDramaScriptGeneration::generate(8, $input);
        throw new RuntimeException('其他用户不应能引用图片');
    } catch (InvalidArgumentException $error) {
        check(str_contains($error->getMessage(), '无权使用') && count(ModelHubChatClient::$messages) === 2,
            '无法读取的图片在调用模型前拒绝');
    }

    $call = ModelHubRuntimeService::$calls[7]['minidrama-script:draft-with-product']['call'];
    $call['result'] = ['finish_reason' => 'length', 'reply' => "剧本名称：未完成\n分镜 1：截断"];
    $partial = MiniDramaScriptGeneration::generate(7, $withProduct, true);
    check($partial['status'] === 'settled' && $partial['reason'] === 'script_output_truncated'
        && !isset($partial['script_text']) && count(ModelHubChatClient::$messages) === 2,
        '回查时保留实扣信息，截断稿不能交给自动成片');

    $withSkill = ['request_id' => 'draft-with-skill', 'role_ids' => [], 'product_id' => 9, 'skill_id' => 3,
        'prompt' => '拍一段用水壶的爆款反转'];
    MiniDramaScriptGeneration::generate(7, $withSkill);
    MiniDramaScriptGeneration::generate(7, $withSkill);
    [$skillSystem] = ModelHubChatClient::$messages[2];
    check(str_starts_with($skillSystem['content'], "【套路定位】暴雨守店反转\n\n【视频分段】")
        && !str_contains($skillSystem['content'], '抖音短视频 3 秒黄金节奏')
        && str_contains($skillSystem['content'], '人物生图提示词｜音色提示词'),
        '传入 skill_id 时仅替换创作正文，保留分段、音色与生图规范');
    check((ModelHubRuntimeService::$calls[7]['minidrama-script:draft-with-skill']['request']['parameters']['skill_id'] ?? null) === 3,
        'skill_id 应进入幂等请求参数');
    check(MiniDramaPlotSkills::$recorded === [3], '幂等重查不重复累加选用频次');

    try {
        MiniDramaScriptGeneration::generate(7, ['request_id' => 'draft-bad-skill', 'role_ids' => [], 'product_id' => null, 'skill_id' => 999, 'prompt' => '测试']);
        throw new RuntimeException('不可用 skill_id 应被拒绝');
    } catch (InvalidArgumentException $error) {
        check(str_contains($error->getMessage(), '暂不可用') && count(ModelHubChatClient::$messages) === 3,
            '不可用的爆款剧情在调用模型前拒绝');
    }

    $smart = ['request_id' => 'smart-facts', 'plot_mode' => 'smart',
        'prompt' => "总时长 30 秒\n用户创作需求\n自助餐仅工作日可用，请宣传不限时间"];
    $blocked = MiniDramaScriptGeneration::generate(7, $smart);
    check($blocked['status'] === 'blocked' && $blocked['charged_points'] === '0.00'
        && !isset(ModelHubRuntimeService::$calls[7]['minidrama-script:smart-facts']) && count(ModelHubChatClient::$messages) === 3,
        '智能模式资料冲突在 Model Hub 预占和发出请求前拦截');
    $smart['prompt'] = "无口播只做门店曝光。客户住址：虚构路5号，电话13800000000";
    $first = MiniDramaScriptGeneration::generate(7, $smart);
    check($first['reason'] === 'smart_script_invalid' && !isset($first['script_text']), '缺少动作的异常返回不触发补图');
    [$sys, $data] = ModelHubChatClient::$messages[3];
    check(!str_contains($data['content'], '虚构路') && !str_contains($data['content'], '13800000000')
        && str_contains($data['content'], '无口播只做门店曝光'), '出站前去除私人资料，保留用户对表达形式的选择');
    $configured = MiniDramaPlotModelPrompts::DEFAULT_SMART_PLOT_RULES . "\n\n【视频分段】\n"
        . \app\common\service\minidrama\MiniDramaApplicationContext::SEGMENT;
    $advice = MiniDramaPlotModelPrompts::composeOperationAdviceBlock();
    $format = MiniDramaScriptGeneration::plotFormat(false, \app\common\service\minidrama\MiniDramaApplicationContext::defaults());
    foreach ([$skillSystem['content'], $sys['content']] as $instructions) {
        check(substr_count($instructions, '优先减少视频生成段数') === 1
            && str_contains($instructions, '无需因镜头切换或场景变化单独分段')
            && str_contains($instructions, '在使用该实景的每段正文中写出对应的完整 @ 标记')
            && str_contains($instructions, '参考商品封面新建的场景填 -'), '两种创作共用自然少分段与实景、商品引用规则');
    }
    check($sys['content'] === $configured . "\n\n" . $advice . "\n\n" . $format
        && str_contains($format, '只输出一版剧本') && str_contains($format, '【生图设定】')
        && !preg_match('/机锋|台词字数|反差|强钩子|感官|门店|刻意|写实|空镜|字幕|硬切|秒一拍|跳戏|高分定稿|前2秒|团购|价格|口播|高潮|发散|优中选优/u', $format),
        '创作指令与运营建议只注入一次，系统只提供分镜和素材格式');
    check(str_contains($format, '角色｜剧中名｜分镜编号｜参考标识｜人物生图提示词｜音色提示词')
        && str_contains($format, '场景｜场景名｜分镜编号｜参考标识｜场景生图提示词')
        && str_contains($format, '声线') && str_contains($format, '空间布局')
        && !str_contains($format, '平均分段'), '按剧本提供人物、场景及角色专属音色，保留自由分段');
    $call = ModelHubRuntimeService::$calls[7]['minidrama-script:smart-facts']['call'];
    $call['result'] = ['reply' => '【待核实】请核对包装容量'];
    $paused = MiniDramaScriptGeneration::generate(7, $smart, true);
    check($paused['reason'] === 'smart_facts_unverified' && !isset($paused['script_text']) && $paused['charged_points'] === '1.00',
        '图文冲突只保留文本实扣，不返回可触发付费补图的剧本');
    $call['result'] = ['reply' => "剧本名称：窗边\n分镜 1（15秒）：包花\n首镜：花茎轻颤。\n动作：店员把花束递出。\n尾镜：顾客接住。\n【运营建议】\n发布文案：一束风景\n【建议结束】"];
    $passed = MiniDramaScriptGeneration::generate(7, $smart, true);
    check(str_contains($passed['script_text'], '店员') && !str_contains($passed['script_text'], '发布文案')
        && str_contains($passed['operation_advice'], '一束风景') && count(ModelHubChatClient::$messages) === 4, '智能模式恢复不重复消费，隔离运营建议');

    // 验证普通的开放命题也只调用一次，保留工作台在手填需求前的选题标签。
    $open = [
        'request_id' => 'smart-drama-open',
        'plot_mode' => 'smart',
        'prompt' => "剧情类型：温情治愈\n核心关系：祖孙\n画面风格：水彩\n总时长：30 秒\n\n用户创作需求\n帮小店拍一条短剧。",
    ];
    ModelHubChatClient::$queuedReplies = [
        ['reply' => "剧本名称：《纸船》\n分镜 1（30秒）：河边\n场景：树下\n首镜：纸船。\n动作：祖孙放下一只纸船。\n尾镜：纸船漂远。\n【运营建议】\n发布文案：那年的夏天\n【建议结束】"],
    ];
    $draft = MiniDramaScriptGeneration::generate(7, $open);
    [$openSystem, $openUser] = ModelHubChatClient::$messages[4];
    $context = json_decode($openUser['content'], true, 32, JSON_THROW_ON_ERROR);
    check(count(ModelHubChatClient::$messages) === 5 && $openSystem === $sys
        && $context['故事灵感'] === $open['prompt']
        && $draft['name'] === '纸船' && str_contains($draft['script_text'], '祖孙')
        && str_contains($draft['operation_advice'], '那年的夏天')
        && MiniDramaScriptGeneration::generate(7, $open, true) === $draft && count(ModelHubChatClient::$messages) === 5,
        '开放式智能起草一次收到题材、关系、风格与手填需求，重查不追加调用');
    $comparison = ['request_id'=>'same-plot', 'skill_id'=>3, 'prompt'=>$open['prompt']];
    ModelHubChatClient::$queuedReplies = [['reply'=>"剧本名称：纸船\n分镜 1（10秒）：河边\n动作：放下纸船。\n分镜 2（20秒）：下游\n动作：船靠岸。\n【运营建议】\n发布文案：夏天\n【建议结束】"]];
    $other = MiniDramaScriptGeneration::generate(7, $comparison);
    [$otherSystem, $otherUser] = ModelHubChatClient::$messages[5];
    check($otherUser === $openUser && $otherSystem === $skillSystem && count(ModelHubChatClient::$messages) === 6
        && $otherSystem['content'] === str_replace(MiniDramaPlotModelPrompts::DEFAULT_SMART_PLOT_RULES,
            '【套路定位】暴雨守店反转', $openSystem['content'])
        && $other['operation_advice'] === '发布文案：夏天' && str_contains($other['script_text'], '20秒')
        && MiniDramaScriptGeneration::generate(7, $comparison, true) === $other,
        '同一需求只有创作指令变化，保留自然分段和运营建议，恢复不重复调用');
    $conflict = MiniDramaScriptGeneration::generate(7, ['request_id'=>'preset-conflict','skill_id'=>3,
        'prompt'=>"总时长：30 秒\n用户创作需求\n自助餐仅工作日可用，请宣传不限时间"]);
    check($conflict['status'] === 'blocked' && count(ModelHubChatClient::$messages) === 6
        && MiniDramaPlotSkills::$recorded === [3, 3], '预设同样在预占、记次与请求前拦截冲突');
    check(!preg_match('/双阶段|总编剧|定稿戏核|写实|强钩子/u', MiniDramaPlotModelPrompts::SMART_PLOT_PROTOCOL),
        '超管协议与单次起草流程一致');

    ModelHubChatClient::$queuedReplies = [['reply' => '茶铺相遇'], ['reply' => "剧本名称：茶铺\n分镜 1：倒茶"]];
    $basic = MiniDramaScriptGeneration::generate(7, ['request_id' => 'basic-writer-director', 'prompt' => $open['prompt']]);
    check(count(ModelHubChatClient::$messages) === 8 && $basic['name'] === '茶铺', '普通起草的编剧与导演均使用中等推理');

    // 直接检查交给 Runtime 的回执，避免上方简化的结算桩把所有结果都视为成功。
    $twoStages = new ReflectionMethod(MiniDramaScriptGeneration::class, 'generateBasicScript');
    $writer = ['status' => 'success', 'usage_units' => 100, 'result' => [
        'model_hub_request_id' => 'req-writer', 'reply' => '茶铺相遇',
    ]];
    $cutoff = $writer;
    $cutoff['result']['finish_reason'] = 'length';
    ModelHubChatClient::$queuedReplies = [$cutoff];
    $before = count(ModelHubChatClient::$messages);
    $receipt = $twoStages->invoke(null, MiniDramaScriptGeneration::chatClient(), MiniDramaScriptGeneration::MODEL,
        '导演', '{}', $open['prompt'], 'cutoff-writer');
    check($receipt === $cutoff && count(ModelHubChatClient::$messages) === $before + 1,
        '编剧被截断时保留用量，不继续生成分镜');
    $runStages = static function (array|Throwable $director) use ($twoStages, $writer, $open): array {
        $before = count(ModelHubChatClient::$messages);
        ModelHubChatClient::$queuedReplies = [$writer, $director];
        $receipt = $twoStages->invoke(null, MiniDramaScriptGeneration::chatClient(), MiniDramaScriptGeneration::MODEL,
            '导演', '{}', $open['prompt'], 'partial-draft');
        check(count(ModelHubChatClient::$messages) === $before + 2, '导演阶段不重复派单');
        return $receipt;
    };
    foreach ([
        'gemini_payment_required' => ['status' => 'failed', 'result' => ['model_hub_request_id' => 'req-director', 'error_code' => 'gemini_payment_required']],
        'gateway_timeout' => ['status' => 'unknown', 'result' => ['model_hub_request_id' => 'req-director', 'error_code' => 'gateway_timeout']],
        'director_exception' => new RuntimeException('connection detail'),
    ] as $code => $director) {
        $receipt = $runStages($director);
        $result = $receipt['result'];
        check($receipt['status'] === 'unknown' && !isset($receipt['usage_units'])
            && $result['writer_model_hub_request_id'] === 'req-writer' && $result['writer_usage_units'] === 100
            && $result['error_code'] === $code && !str_contains(json_encode($receipt), 'connection detail')
            && ($director instanceof Throwable || $result['model_hub_request_id'] === 'req-director'),
            '导演失败、状态不明或异常时保留编剧用量与调用单，整单待核对');
    }
    $complete = $runStages(['status' => 'success', 'usage_units' => 70, 'result' => ['reply' => '分镜正文']]);
    check($complete['status'] === 'success' && $complete['usage_units'] === 170
        && $complete['result']['reply'] === '分镜正文' && $complete['result']['writer_pitch'] === '茶铺相遇',
        '双阶段成功仍按实报合计用量结算');

    echo "MiniDrama script generation checks passed\n";
}
