<?php
declare(strict_types=1);

// Run directly with PHP CLI. The fake transport deliberately has no network fallback.
namespace WpOrg\Requests {
    final class Requests
    {
        public static array $body;
        public static string $reply;
        public static string $finish = 'stop';
        public static int $requests = 0;
        public static int $timeout = 180;
        public static bool $offline = false;

        public static function post(string $url, array $headers, string $body, array $options): object
        {
            self::$requests++;
            check($url === 'https://hub.test/v1/chat/completions', 'chat endpoint');
            check($headers['X-Model-Hub-Provider'] === 'ark' && $headers['X-Remix-Vision'] === '1', 'vision route');
            check($options['timeout'] === self::$timeout && !$options['follow_redirects'], 'bounded request');
            self::$body = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (self::$offline) {
                return (object)['status_code' => 503, 'headers' => [], 'body' => '{"error":{"code":"offline_mode"}}'];
            }
            return (object)[
                'status_code' => 200,
                'headers' => ['x-model-hub-usage-source' => 'upstream', 'x-request-id' => 'req_test'],
                'body' => json_encode([
                    'choices' => [['finish_reason' => self::$finish, 'message' => ['content' => self::$reply]]],
                    'usage' => ['prompt_tokens' => 301, 'completion_tokens' => 120, 'total_tokens' => 421],
                ], JSON_THROW_ON_ERROR),
            ];
        }
    }
}

namespace {
    use app\common\service\model_hub\RemixSeedPromptClient;
    use WpOrg\Requests\Requests as Hub;

    require dirname(__DIR__) . '/app/common/service/model_hub/ModelHubChatClient.php';
    require dirname(__DIR__) . '/app/common/service/model_hub/RemixSeedPromptClient.php';

    function env(string $key): string
    {
        return $key === 'model_hub.base_url' ? 'https://hub.test' : 'fixture';
    }

    function check(bool $condition, string $label): void
    {
        if (!$condition) throw new RuntimeException($label);
    }

    $url = 'https://bucket.test/original.mp4?signature=test';
    $shots = [['start' => 45200, 'end' => 49700], ['start' => 52100, 'end' => 53000]];
    $client = RemixSeedPromptClient::configured();
    $call = static fn() =>
        $client->submit($url, ['shots' => $shots, 'prompt_profile' => 'detailed', 'output_template' => 'do not forward']);
    $role = ['code' => '人物B', 'time' => 0.7654, 'box' => [50, 80, 500, 880], 'confidence' => 0.94];
    $first = ['id' => 1, 'prompt' => '【人物B】（白衬衫）举起【物品A】（红伞）。', 'brief' => '举起伞。', 'locations' => [
        $role, ['code' => '人物C'] + $role, ['code' => '物品A', 'time' => 4.5] + $role,
        ['code' => '物品A', 'time' => 4.4999] + $role, ['code' => '物品A', 'time' => -1] + $role,
        ['code' => '物品A', 'confidence' => 0.84] + $role, ['code' => '物品A', 'confidence' => '1'] + $role,
        ['code' => '物品A', 'box' => [1, 0, 1001, 22]] + $role,
        ['code' => '物品A', 'box' => [0, 0, 1000, 1000]] + $role,
    ]];
    $second = ['id' => 2, 'prompt' => '切至【场景A】（院子）。', 'brief' => '@角色素材1',
        'locations' => [['code' => '场景A', 'time' => 0, 'confidence' => 1]]];
    $json = static fn(array $items) => json_encode(['items' => $items], JSON_THROW_ON_ERROR);
    Hub::$reply = "```json\n" . $json([$first, $second]) . "\n```";
    $ok = $call();
    check(!array_column($ok['result']['items'], 'brief'), 'legacy second prompt ignored');
    check(Hub::$requests === 1 && $ok['status'] === 'success', 'one call for script and positions');
    $body = Hub::$body;
    check($body['model'] === 'doubao-seed-2-0-lite-260428' && $body['max_tokens'] === 3200
        && $body['thinking']['type'] === 'disabled' && !$body['stream'] && count($body['messages']) === 2, 'Ark contract');
    $format = $body['response_format'];
    $schema = $format['json_schema']['schema'];
    check($schema['required'] === ['shot_1', 'shot_2'], 'each input window has a required output key');
    $shot = $schema['properties']['shot_1'];
    $location = $shot['properties']['locations']['items'];
    check($format['type'] === 'json_schema' && $format['json_schema']['strict'] === true
        && $shot['required'] === ['prompt', 'locations']
        && $location['properties']['box'] === ['type' => 'array', 'items' => ['type' => 'integer']], 'strict shot and box schema');
    foreach ([$schema, $shot, $location] as $object) {
        check($object['type'] === 'object' && $object['additionalProperties'] === false
            && array_keys($object['properties']) === $object['required'], 'closed schema');
    }
    $parts = $body['messages'][1]['content'];
    check($parts[1] === ['type' => 'video_url', 'video_url' => ['url' => $url, 'fps' => 1]], 'one original at 1 fps');
    check(json_decode($parts[0]['text'], true)['shots'] === [
        ['id' => 1, 'start' => 45.2, 'end' => 49.7], ['id' => 2, 'start' => 52.1, 'end' => 53],
    ] && !str_contains($parts[0]['text'], 'do not forward'), 'absolute seconds, no browser template');
    check($ok['result']['items'] === [
        $shots[0] + ['prompt' => $first['prompt'] . "\n@@LOC 人物B t=0.765 box=50,80,500,880"],
        $shots[1] + ['prompt' => $second['prompt'] . "\n@@LOC 场景A t=0 box=0,0,1000,1000"],
    ], 'strict shot-relative positions with source milliseconds');
    check(!isset($ok['result']['reply']) && $ok['usage_units'] === 421, 'no raw response');

    // The source windows determine output order, independent of JSON key order or legacy item order.
    $named = ['shot_1' => array_diff_key($first, ['id' => true]), 'shot_2' => array_diff_key($second, ['id' => true])];
    foreach ([json_encode(array_reverse($named), JSON_THROW_ON_ERROR), $json([$second, $first])] as $reversed) {
        Hub::$reply = $reversed;
        check($call()['result']['items'] === $ok['result']['items'], 'map by unique shot ID, never by array position');
    }

    // First batch of the 54.367-second regression. Every cardinality uses the same single-call contract.
    $windows = [['start' => 0, 'end' => 2167], ['start' => 2167, 'end' => 4333],
        ['start' => 4333, 'end' => 9600], ['start' => 9600, 'end' => 17733]];
    $fields = $expected = [];
    for ($n = 1; $n <= count($windows); ++$n) {
        $fields['shot_' . $n] = ['prompt' => '镜头' . $n, 'locations' => []];
        $expected[] = $windows[$n - 1] + ['prompt' => '镜头' . $n];
        Hub::$reply = json_encode($fields, JSON_THROW_ON_ERROR);
        $before = Hub::$requests;
        Hub::$timeout = 41;
        $done = $client->submit($url, ['shots' => array_slice($windows, 0, $n)], Hub::$timeout);
        Hub::$timeout = 180;
        $root = Hub::$body['response_format']['json_schema']['schema'];
        $request = json_decode(Hub::$body['messages'][1]['content'][0]['text'], true, 16, JSON_THROW_ON_ERROR);
        check($request['required_keys'] === array_keys($fields) && array_column($request['shots'], 'id') === range(1, $n),
            'requested windows and output keys must agree');
        check($root['required'] === array_keys($fields) && $root['additionalProperties'] === false
            && $root['properties'] === array_fill_keys(array_keys($fields), $shot), "require exactly $n shots");
        check(Hub::$requests === $before + 1 && $done['status'] === 'success' && $done['result']['items'] === $expected,
            "one request for $n exact windows");
    }
    $partial = static function (array $receipt, array $retained, array $missing): void {
        $result = $receipt['result'];
        check($receipt['status'] === 'failed' && $result['error_code'] === 'seed_invalid_result'
            && !isset($result['items']) && !isset($result['reply']), 'never publish incomplete scripts or raw answers');
        check(($result['partial_items'] ?? []) === $retained && $result['missing_ids'] === $missing,
            'retain only unambiguous windows, mark the rest for recovery');
        check($receipt['usage_units'] === 421 && $result['model_hub_request_id'] === 'req_test',
            'preserve metered receipt on partial output');
    };
    foreach ([['shot_1' => $fields['shot_1']], ['items' => [['id' => 1] + $fields['shot_1']]]] as $onlyFirst) {
        Hub::$reply = json_encode($onlyFirst, JSON_THROW_ON_ERROR);
        $before = Hub::$requests;
        $partial($client->submit($url, ['shots' => $windows]), [$expected[0]], [2, 3, 4]);
        check(Hub::$requests === $before + 1, 'client does not dispatch repairs by itself');
    }
    Hub::$reply = json_encode(['shot_4' => $fields['shot_4'], 'shot_2' => $fields['shot_2']], JSON_THROW_ON_ERROR);
    $partial($client->submit($url, ['shots' => $windows]), [$expected[1], $expected[3]], [1, 3]);
    foreach ([null, 'invalid', ['id' => 2] + $named['shot_1'], ['start' => 0] + $named['shot_1']] as $untrusted) {
        Hub::$reply = json_encode(['shot_1' => $untrusted] + $named, JSON_THROW_ON_ERROR);
        $partial($call(), [$ok['result']['items'][1]], [1]);
    }
    // Build the raw wire form because json_encode on a PHP map would hide duplicate keys.
    $conflict = json_encode(['prompt' => '不同的镜头'] + $named['shot_1'], JSON_THROW_ON_ERROR);
    foreach (['shot_1', 'shot_\u0031', '\u0073hot_1'] as $duplicateKey) {
        Hub::$reply = substr(json_encode($named, JSON_THROW_ON_ERROR), 0, -1) . ',"' . $duplicateKey . '":' . $conflict . '}';
        $partial($call(), [$ok['result']['items'][1]], [1]);
    }
    // An escaped JSON example inside a prompt is not another property of the top-level object.
    $quoted = '招牌上写着 {"shot_1": "内容"}，人物离开。';
    Hub::$reply = json_encode(['shot_1' => ['prompt' => $quoted, 'locations' => []]] + $named, JSON_THROW_ON_ERROR);
    $result = $call();
    check($result['status'] === 'success' && $result['result']['items'][0]['prompt'] === $quoted,
        'JSON-like text in strings is not a duplicate key');

    Hub::$reply = $json([['locations' => [$role, ['code' => '物品A'] + $role]] + $first, $second]);
    check($call()['result']['items'][0]['prompt'] === $first['prompt'], 'discard ambiguous crop');
    check(!str_contains(json_encode(Hub::$body), 'brief'), 'only request the detailed script');

    // Reproduce the whole-clip failure and the two malformed multi-shot replies without a live API.
    $one = array_replace($first, ['locations' => [$role]]);
    $single = static fn() => $client->submit($url, ['shots' => [['start' => 0, 'end' => 28067]]]);
    $before = Hub::$requests;
    foreach (['50,80,500,880}', '50, 80, 500, 880]'] as $brokenBox) {
        Hub::$reply = str_replace('[50,80,500,880]', $brokenBox, $json([$one]));
        $restored = $single();
        check($restored['status'] === 'success' && $restored['result']['items'][0]['end'] === 28067
            && $restored['result']['items'][0]['prompt'] === $first['prompt'] . "\n@@LOC 人物B t=0.765 box=50,80,500,880"
            && !isset($restored['result']['reply']), 'restore box delimiters without altering script');
    }
    $earlyClose = static fn(array $next) => $json([$one]) . ',' . json_encode($next, JSON_THROW_ON_ERROR) . ']}';
    Hub::$reply = $earlyClose($second);
    check($call()['result']['items'][1]['prompt'] === $ok['result']['items'][1]['prompt'], 'restore premature wrapper close');
    check(Hub::$requests === $before + 3, 'no paid repair request');

    foreach (['bad JSON', substr($json([$one]), 0, -2), $json([$one]) . ' trailing text',
        str_replace('[50,80,500,880]', '50,80,500]', $json([$one]))] as $bad) {
        Hub::$reply = $bad;
        $failed = $single();
        check($failed['status'] === 'failed' && $failed['result']['error_code'] === 'seed_invalid_json'
            && !isset($failed['result']['reply']) && !isset($failed['result']['items']), 'do not invent missing data');
    }
    foreach ([$earlyClose($one), $json([$first, $first])] as $duplicate) {
        Hub::$reply = $duplicate;
        $partial($call(), [], [1, 2]);
    }
    Hub::$reply = $json([$first, $second, ['prompt' => '冲突结果'] + $first]);
    $partial($call(), [$ok['result']['items'][1]], [1]);
    Hub::$reply = $json([$first]);
    $partial($call(), [$ok['result']['items'][0]], [2]);
    foreach (['  ', [], null, false, "raw\n@@LOC 人物B t=0.1 box=1,1,2,2", "＠＠ＬＯＣ 人物B t=1"] as $unsafe) {
        $legacy = $json([$first, ['prompt' => $unsafe] + $second]);
        $keyed = json_encode(['shot_2' => ['prompt' => $unsafe] + $named['shot_2']] + $named, JSON_THROW_ON_ERROR);
        foreach ([$legacy, $keyed] as $bad) {
            Hub::$reply = $bad;
            $partial($call(), [$ok['result']['items'][0]], [2]);
        }
    }
    foreach ([0, -1, 3, '2', '02', true, 1.2, null, []] as $id) {
        Hub::$reply = $json([$first, ['id' => $id] + $second]);
        $failed = $call();
        check($failed['status'] === 'failed' && !isset($failed['result']['items'])
            && in_array(2, $failed['result']['missing_ids'], true), 'reject untrusted legacy IDs');
    }
    foreach ([$json([$first, $second, ['id' => 3] + $first]),
        json_encode($named + ['shot_3' => $named['shot_1']], JSON_THROW_ON_ERROR),
        json_encode($named + ['items' => [$first, $second]], JSON_THROW_ON_ERROR),
        json_encode($named + ['other' => 'unexpected'], JSON_THROW_ON_ERROR)] as $bad) {
        Hub::$reply = $bad;
        $failed = $call();
        check($failed['status'] === 'failed' && $failed['result']['error_code'] === 'seed_invalid_result'
            && !isset($failed['result']['items']), 'do not publish unexpected fields or extra windows');
    }
    Hub::$reply = $json([$first, $second]);
    Hub::$finish = 'length';
    $before = Hub::$requests;
    $cut = $call();
    check(Hub::$requests === $before + 1 && $cut['status'] === 'failed'
        && $cut['result']['error_code'] === 'seed_truncated' && $cut['result']['model_hub_request_id'] === 'req_test'
        && $cut['result']['usage']['completion_tokens'] === 120 && $cut['usage_units'] === 421, 'no retry, retain receipt');
    Hub::$reply = '';
    $empty = $call();
    check($empty['result']['error_code'] === 'seed_truncated' && $empty['usage_units'] === 421, 'empty truncated answer');
    Hub::$offline = true;
    check($call()['result']['offline_rejection'] === true, 'preserve explicit offline rejection');
    $before = Hub::$requests;
    foreach ([[], array_fill(0, 5, $shots[0])] as $badBatch) {
        try {
            $client->submit($url, ['shots' => $badBatch]);
            throw new RuntimeException('accepted invalid batch');
        } catch (InvalidArgumentException) {}
    }
    check($before === Hub::$requests, 'reject invalid batch before dispatch');
    echo "PASS Seed exact shot schema, partial recovery, shot alignment, crop filtering, truncation and receipts\n";
}
