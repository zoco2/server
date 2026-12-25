<?php
declare(strict_types=1);

use app\common\service\model_hub\RemixArkSpeechClient as Ark;
use app\common\service\power\MarketPriceRuleService;
require __DIR__ . '/../app/common/service/model_hub/ModelHubBillingClient.php';
require __DIR__ . '/../app/common/service/model_hub/RemixArkSpeechClient.php';
require __DIR__ . '/../app/common/service/power/MarketPriceRuleService.php';

$catalog = [
    'models'=>[['id'=>Ark::MODEL,'providers'=>[['id'=>'ark','capabilities'=>['transcription']]]]],
    'skus'=>[['id'=>'test','version'=>1,'enabled'=>true,'model'=>Ark::MODEL,'variant'=>'',
        'capability'=>'transcription','rates'=>[['metric'=>'requests','price_nano'=>'360000000']]]],
];
if (Ark::price($catalog)['user'] !== 36.0) throw new RuntimeException('Incorrect price');
// AiConsumptionLog runs this hook recursively. A gateway ID must never trigger a local SKU lookup.
foreach (['1817feaaf61c', '42', 'abc123'] as $gatewayId) {
    $catalog['skus'][0]['id'] = $gatewayId;
    $quote = Ark::price($catalog);
    $quote['user'] = 0.0;
    $saved = MarketPriceRuleService::captureSnapshot(1, $quote, ['user_id' => 1]);
    if ($saved !== $quote || ($saved['snapshot']['model_hub_sku_id'] ?? null) !== $gatewayId) {
        throw new RuntimeException('Transcription must preserve the Model Hub SKU independently of local pricing');
    }
}
$catalog['skus'][0]['enabled'] = false;
try {
    Ark::price($catalog);
    throw new RuntimeException('Disabled SKU accepted');
} catch (InvalidArgumentException $expected) {}
if (Ark::decode('{"text":"原文"}','json',22)['transcript'] !== '原文'
    || Ark::decode('{}','json',22) !== null) throw new RuntimeException('JSON receipt');
$srt = "1\r\n00:00:01,200 --> 00:00:03,000\r\n第一句\r\n\r\n2\r\n00:00:04,000 --> 00:00:06,000\r\n第二句";
$result = Ark::decode($srt,'srt',60);
if ($result['transcript'] !== "第一句\n第二句" || $result['sentences'] != [['start'=>1.2,'end'=>3],['start'=>4,'end'=>6]])
    throw new RuntimeException('SRT timing');
foreach ([str_replace('04,000','02,000',$srt), str_replace('06,000','66,000',$srt)] as $invalid) {
    $plain = Ark::decode($invalid,'srt',60);
    if ($plain['sentences'] || $plain['transcript'] !== $result['transcript']) throw new RuntimeException('Invalid cut');
}
echo "PASS Ark catalog and transcript fixtures\n";
