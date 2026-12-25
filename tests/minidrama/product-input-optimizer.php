<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaProductInputOptimizer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = new think\App();
$app->initialize();

function assertTrue(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

// 1. JSON 解析：支持思维链剥离、代码块与裸 JSON
$parsed1 = MiniDramaProductInputOptimizer::parseJsonObject("<think>分析商品图...</think>\n```json\n{\"name\":\"青山冷萃咖啡\",\"brand\":\"青山\",\"specification\":\"250ml/瓶\",\"selling_points\":\"低温冷萃12小时；0糖0脂清爽回甘\",\"description\":\"透明磨砂玻璃瓶装琥珀色咖啡液，适合通勤与办公室冰饮\",\"demo_action\":\"单手拧开金属瓶盖，将咖啡液倒入装满冰块的玻璃杯中\"}\n```");
assertTrue(is_array($parsed1) && ($parsed1['name'] ?? '') === '青山冷萃咖啡', '解析带 think 与代码块的 JSON');

$parsed2 = MiniDramaProductInputOptimizer::parseJsonObject('结果如下：{"selling_points":"卖点A","description":"外观B","demo_action":"动作C"} 完毕');
assertTrue(is_array($parsed2) && ($parsed2['demo_action'] ?? '') === '动作C', '解析包裹在文本中的 JSON');

// 2. 空输入拦截（无图片且无文字时拒绝扣点调用）
request()->tenantId = 1;
$rejected = false;
try {
    MiniDramaProductInputOptimizer::optimize(1, [
        'request_id' => 'test-empty-' . uniqid(),
        'name' => '   ',
        'brand' => '',
        'specification' => '',
        'selling_points' => '',
        'description' => '',
        'demo_action' => '',
        'file_ids' => [],
    ]);
} catch (InvalidArgumentException $e) {
    $rejected = str_contains($e->getMessage(), '上传商品图片或输入商品信息');
}
assertTrue($rejected, '空白且无图片时拦截请求');

// 3. 非本人图片文件越权拦截
$unauthorizedRejected = false;
try {
    MiniDramaProductInputOptimizer::optimize(999999, [
        'request_id' => 'test-unauth-' . uniqid(),
        'file_ids' => [99999999],
    ]);
} catch (InvalidArgumentException $e) {
    $unauthorizedRejected = str_contains($e->getMessage(), '不存在或无权使用');
}
assertTrue($unauthorizedRejected, '拒绝使用非本人商品图片');

// 4. 有草稿时先传用户原文，空白项不再塞入要求描述外观的占位指令。
$draftContent = new ReflectionMethod(MiniDramaProductInputOptimizer::class, 'draftContent');
$fields = [
    'name' => '辣子鸡双人套餐', 'brand' => '', 'specification' => '辣子鸡一份、米饭两份',
    'selling_points' => '麻辣下饭', 'description' => '', 'demo_action' => '',
];
$images = ['https://example.test/product.jpg'];
$content = $draftContent->invoke(null, $fields, $images, [], true);
$payload = json_decode($content[0]['text'], true, 512, JSON_THROW_ON_ERROR);
assertTrue($payload['用户填写的商品资料'] === $fields, '完整保留原始草稿与空白字段');
assertTrue($content[1]['image_url']['url'] === $images[0], '图文混合时图片在草稿之后');
assertTrue(!str_contains($payload['联网核对参考词'], '外观材质'), '检索不引导罗列外观');
assertTrue(str_contains(end($content)['text'], '自然拓展'), '最终要求明确扩写使用体验');

// 5. 只有图片时，预识别结果仅保留商品事实，旧版看图文案不能流入扩写阶段。
$readClues = new ReflectionMethod(MiniDramaProductInputOptimizer::class, 'visionClues');
$clues = $readClues->invoke(null, '{"name":"随行杯","product_features":"单手开盖","visual_appearance":"灰色背景","search_query":"外观材质"}');
$emptyFields = array_fill_keys(array_keys($fields), '');
$fromImage = $draftContent->invoke(null, $emptyFields, $images, $clues, true);
$facts = json_decode($fromImage[0]['text'], true, 512, JSON_THROW_ON_ERROR);
assertTrue($facts['图片辅助线索'] === ['name' => '随行杯', 'product_features' => '单手开盖'], '忽略图像描述与模型生成的检索指令');
assertTrue(!in_array('image_url', array_column($fromImage, 'type'), true), '识别成功后不再重复发送原图');
assertTrue(str_contains($facts['联网核对参考词'], '随行杯'), '使用识别出的商品名核实资料');
$unreadable = $draftContent->invoke(null, $emptyFields, $images, $readClues->invoke(null, 'not-json'), false);
assertTrue($unreadable[1]['image_url']['url'] === $images[0], '预识别失败时仍能使用原图');

// 6. 纯文字、检索不可用时沿用扩写任务。
$offline = $draftContent->invoke(null, $fields, [], [], false);
assertTrue(json_decode($offline[0]['text'], true) === ['用户填写的商品资料' => $fields], '离线时不传检索词和图片');
assertTrue(end($offline) === end($content), '有无检索均要求自然扩写');

echo "MiniDrama product input optimizer checks passed\n";
