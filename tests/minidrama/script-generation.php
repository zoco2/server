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

        public function __construct(string $baseUrl, string $apiKey) {}

        public function completeMessages(string $model, array $messages, int $maxTokens, bool $requireUsage, array $options): array
        {
            self::$messages[] = $messages;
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
}

namespace {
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
    $response = MiniDramaScriptGeneration::generate(7, $input);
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

    echo "MiniDrama script generation checks passed\n";
}
