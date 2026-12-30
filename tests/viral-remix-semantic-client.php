<?php

declare(strict_types=1);

namespace WpOrg\Requests {
    final class Requests
    {
        public static array $reply = [];
        public static string $finish = 'stop';
        public static int $calls = 0;

        public static function post(string $url, array $headers, string $body, array $options): object
        {
            ++self::$calls;
            $request = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            check($url === 'https://hub.test/v1/chat/completions' && $headers['X-Model-Hub-Provider'] === 'ark', 'Model Hub only');
            check($request['model'] === 'doubao-seed-2-0-lite-260428' && !$request['stream']
                && $request['thinking']['type'] === 'disabled', 'Seed Lite');
            check($request['response_format']['json_schema']['strict'] === true, 'strict structured output');
            check(count($request['messages']) === 2 && is_string($request['messages'][1]['content']), 'text only');
            $input = json_decode($request['messages'][1]['content'], true, 512, JSON_THROW_ON_ERROR);
            check(array_column($input['shots'], 'id') === [1,2,3,4] && !str_contains($body, 'LOC '), 'one ordered film, no boxes');
            return (object)[
                'status_code' => 200,
                'headers' => ['x-request-id'=>'req-test', 'x-model-hub-usage-source'=>'upstream'],
                'body' => json_encode([
                    'choices' => [['finish_reason' => self::$finish, 'message' => [
                        'content' => json_encode(self::$reply), 'tool_calls' => ['ignore'],
                    ]]],
                    'usage' => ['prompt_tokens'=>14, 'completion_tokens'=>6, 'total_tokens'=>20],
                ], JSON_THROW_ON_ERROR),
            ];
        }
    }
}

namespace {
    use app\common\service\model_hub\RemixSemanticClient;
    use WpOrg\Requests\Requests;

    require dirname(__DIR__) . '/vendor/autoload.php';
    function env(string $name, $default = null) { return $name === 'model_hub.base_url' ? 'https://hub.test' : 'fixture'; }
    function check(bool $pass, string $message): void { if (!$pass) throw new RuntimeException($message); }

    $shots = [
        ['start'=>0, 'end'=>2000, 'prompt'=>"【人物A】（老者）和【人物B】（书童）在【场景A】分【物品A】（黄皮小土豆）。\n@@LOC 人物A t=1 box=1,2,3,4"],
        ['start'=>2000, 'end'=>5000, 'prompt'=>"【人物A】（书童）看向【人物B】（老者）。他举起裂开的马铃薯，转向县衙。土豆和土豆。\nLOC 人物A t=0.5 box=1,2,3,4\n【台词】\n说话人2：你好"],
        ['start'=>5000, 'end'=>7000, 'prompt'=>'【人物A】和【人物B】说话。'],
        ['start'=>7000, 'end'=>11000, 'prompt'=>'【人物A】（新来的小贩）拿走【商品B】。'],
    ];
    $at = ['shot'=>2, 'confidence'=>0.98];
    $potato = ['anchor'=>'他举起裂开的马铃薯', 'word'=>'马铃薯', 'code'=>'物品A'];
    Requests::$reply = [
        'codes'=>[
            $at + ['from'=>'人物A', 'to'=>'人物B'], $at + ['from'=>'人物B', 'to'=>'人物A'],
            ['shot'=>3,'confidence'=>1,'from'=>'人物A','to'=>'人物B'], // collides with B
            ['shot'=>4,'confidence'=>1,'from'=>'人物A','to'=>'人物C'],
            ['shot'=>4,'confidence'=>1,'from'=>'物品B','to'=>'物品A'],
        ],
        'mentions'=>[
            $at+$potato,
            $at+['anchor'=>'他举起', 'word'=>'他', 'code'=>'人物A'],
            $at+['anchor'=>'转向县衙', 'word'=>'县衙', 'code'=>'场景A'],
            $at+['anchor'=>'土豆','word'=>'土豆','code'=>'物品A'],
            $at+['anchor'=>'他举起','word'=>'伪造文本','code'=>'人物A'],
            $at+['anchor'=>'马铃薯','word'=>'马铃薯','code'=>'物品Z'],
            ['confidence'=>0.3]+$at+$potato,
            ['shot'=>9]+$at+$potato,
        ],
        'speakers'=>[$at+['id'=>2,'code'=>'人物A'], $at+['id'=>1,'code'=>'人物A'], $at+['id'=>2,'code'=>'物品A']],
    ];
    $receipt = RemixSemanticClient::normalize($shots);
    $result = $receipt['result'];
    check(Requests::$calls === 1 && $receipt['status'] === 'success' && $receipt['usage_units'] === 20, 'single receipt');
    check(!isset($result['reply']) && !isset($result['tool_calls']) && $result['model_hub_request_id'] === 'req-test', 'no raw output');
    check(array_column($result['mapping'], 'start') === [2000,7000], 'reject colliding shot');
    [$a,$b] = $result['mapping'];
    check(array_column($a['codes'],'to') === ['人物B','人物A'], 'simultaneous swap');
    check($a['mentions'][0] === $potato && array_column($a['mentions'],'word') === ['马铃薯','他','县衙'], 'grounded anchors only');
    check($a['speakers'] === [['id'=>2,'code'=>'人物A']], 'known speaker');
    check(array_column($b['codes'],'to') === ['人物C','物品A'], 'split reused actor and merge renamed prop');

    Requests::$reply = ['mentions'=>[], 'speakers'=>[], 'codes'=>[$at+['from'=>'人物A','to'=>'物品A']]];
    check(RemixSemanticClient::normalize($shots)['result']['mapping'] === [], 'no category change');
    Requests::$finish = 'length';
    $bad = RemixSemanticClient::normalize($shots);
    check($bad['status'] === 'failed' && $bad['usage_units'] === 20 && !isset($bad['result']['mapping']), 'no partial edits');
    Requests::$finish = 'stop';
    Requests::$reply = ['prompt'=>'伪造全文'];
    check(RemixSemanticClient::normalize($shots)['status'] === 'failed', 'reject arbitrary rewrite');
    $shots[0]['prompt'] = str_repeat('甲', 96001);
    check(RemixSemanticClient::normalize($shots)['status'] === 'failed' && Requests::$calls === 4, 'no slicing or extra calls');
    echo "Remix semantic client OK\n";
}
