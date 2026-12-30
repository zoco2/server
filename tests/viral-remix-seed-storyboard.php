<?php
declare(strict_types=1);

// Exercise Seed quote/submit/status with in-memory tasks and a fake HTTP transport.
namespace {
    require __DIR__.'/viral-remix-fakes.php';
    function env(string $key, $default) {
        return $key === 'model_hub.base_url' ? 'http://127.0.0.1:18090' : 'test-key';
    }
    function check(bool $ok): void {
        if (!$ok) throw new RuntimeException('Check failed at '.debug_backtrace()[0]['line']);
    }
    function reject(callable $call, string $hint = ''): void {
        try { $call(); } catch (InvalidArgumentException $e) {
            if ($hint !== '') check(str_contains($e->getMessage(), $hint));
            return;
        }
        throw new RuntimeException('Expected rejection at '.debug_backtrace()[0]['line']);
    }
}
namespace app\common\service {
    final class FileService {
        public static function getFileUrlByStorage($uri, $scope, $engine, $domain, $ttl): string {
            return 'https://cdn.example.test/'.$uri.'?Signature=temporary';
        }
    }
}
namespace app\common\service\model_hub {
    // The SQLite wallet suite covers actual reservations and multi-batch pricing.
    final class RemixSeedBilling {
        public static function pricing(array $scope, array $plan, bool $submit): array {
            return ['wallet_version'=>1, 'seed_plan'=>$plan['id'], 'reserved_fen'=>1];
        }
        public static function reserve($task, array $pricing): void {}
        public static function finish($task, string $state): int { return $state === 'success' ? 1 : 0; }
    }
}
namespace WpOrg\Requests {
    final class Requests {
        public static int $submits = 0;
        public static string $mode = 'ok';
        public static int $shots = 1;
        public static $onSubmit;
        public static array $sequence = [];
        public static array $windows = [];
        public static array $subjects = [];
        public static function replay(array $sequence): void {
            self::$mode = 'replay';
            self::$sequence = $sequence;
            self::$windows = [];
            self::$subjects = [];
        }
        public static function post($url, $headers, $json, $options): object {
            check($url === 'http://127.0.0.1:18090/v1/chat/completions');
            check($headers['X-Model-Hub-Provider'] === 'ark');
            $body = json_decode($json,true);
            check($body['model'] === 'doubao-seed-2-0-lite-260428');
            ++self::$submits;
            if (self::$mode === 'replay') {
                $payload = json_decode($body['messages'][1]['content'][0]['text'], true);
                self::$subjects[] = $payload['subjects'] ?? [];
                $shots = $payload['shots'];
                self::$windows[] = array_map(static fn($shot) => [
                    $shot['id'], (int)round($shot['start'] * 1000), (int)round($shot['end'] * 1000),
                ], $shots);
                check(self::$sequence !== []);
                $reply = array_shift(self::$sequence);
                if (self::$onSubmit) (self::$onSubmit)();
                if ($reply === 'timeout') throw new \RuntimeException('timeout');
                $tokens = 1000 + count(self::$windows);
                return (object)['status_code'=>200,
                    'headers'=>['x-request-id'=>'req_replay_'.self::$submits, 'x-model-hub-usage-source'=>'upstream'],
                    'body'=>json_encode([
                        'choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($reply)]]],
                        'usage'=>['prompt_tokens'=>900,'completion_tokens'=>$tokens-900,'total_tokens'=>$tokens],
                    ])];
            }
            if (self::$onSubmit) (self::$onSubmit)();
            if (self::$mode === 'timeout') throw new \RuntimeException('timeout');
            if (str_starts_with(self::$mode, 'offline')) {
                $headers = self::$mode === 'offline' ? [] : ['x-request-id'=>'req_offline'];
                return (object)['status_code'=>503, 'headers'=>$headers, 'body'=>'{"error":{"code":"offline_mode"}}'];
            }
            $items = [];
            for ($i = 1; $i <= self::$shots; $i++) $items[] = ['id'=>$i, 'prompt'=>'镜头'.$i];
            return (object)['status_code'=>200,
                'headers'=>['x-request-id'=>'req_seed', 'x-model-hub-usage-source'=>'upstream'],
                'body'=>json_encode([
                    'choices'=>[['finish_reason'=>self::$mode === 'truncated' ? 'length' : 'stop',
                        'message'=>['content'=>match (self::$mode) {
                            'invalid_json' => '{"items":[',
                            'missing_shot' => '{"items":[]}',
                            default => json_encode(['items'=>$items]),
                        }]]],
                    'usage'=>['prompt_tokens'=>820, 'completion_tokens'=>54, 'total_tokens'=>874],
                ])];
        }
    }
}
namespace {
    use app\common\service\model_hub\RemixStoryboardService as Story;
    use app\common\model\ai\AiAppTask;
    use WpOrg\Requests\Requests as Hub;
    foreach (['ModelHubChatClient','RemixSeedPromptClient','RemixSeedBatch','RemixStoryboardService'] as $name) {
        require __DIR__.'/../app/common/service/model_hub/'.$name.'.php';
    }
    Rows::$files[] = ['id'=>11,'type'=>3,'tenant_id'=>7,'source'=>1,'source_id'=>99,'uri'=>'clip.mp4',
        'storage_scope'=>'platform','storage_engine'=>'aliyun','storage_domain'=>'cdn.example.test'];
    $short = ['engine'=>'seed', 'wallet_version'=>1, 'duration_ms'=>45000, 'prompt_profile'=>'detailed',
        'shots'=>[['start'=>0,'end'=>45000]], 'output_template'=>'按时间顺序描述'];
    $long = ['duration_ms'=>110000, 'shots'=>[
        ['start'=>51000,'end'=>62000], ['start'=>62000,'end'=>74000],
        ['start'=>74000,'end'=>78000], ['start'=>78000,'end'=>96000],
    ]] + $short;
    foreach ([['engine'=>'other'], ['prompt_profile'=>'beauty'], ['source_video_url'=>'https://example.test/clip'],
        ['shots'=>[...$long['shots'], ['start'=>96000,'end'=>96001]]],
        ['shots'=>[['start'=>51000,'end'=>62000],['start'=>90000,'end'=>96001]]]] as $change) {
        reject(fn()=>Story::quote(7,99,11,$change+$long));
    }
    reject(fn()=>Story::quote(8,99,11,$short));
    reject(fn()=>Story::quote(7,98,11,$short));
    $price = Story::quote(7,99,11,$short);
    check($price['status'] === 'ready' && $price['engine'] === 'seed' && $price['reserved_fen'] === 1
        && $price['seed_wallet_version'] === 1);
    check(Hub::$submits === 0 && !AiAppTask::$rows);
    $request = $short + ['quote_key'=>$price['quote_key']];
    reject(fn()=>Story::describe(7,99,11,['quote_key'=>'invalid']+$request));
    reject(fn()=>Story::describe(7,99,11,['prompt_profile'=>'concise']+$request));
    Hub::$onSubmit = static function () use ($request) {
        $pending = Story::describe(7,99,11,$request);
        check($pending === ['status'=>'pending','task_id'=>1,'engine'=>'seed']);
        check(Story::status(7,99,11,1) === $pending);
    };
    $done = Story::describe(7,99,11,$request);
    Hub::$onSubmit = null;
    check($done['engine'] === 'seed' && $done['status'] === 'done' && $done['total_tokens'] === 874);
    check($done['task_id'] === 1 && $done['normalize_available'] === true);
    check($done['items'] === [['start'=>0,'end'=>45000,'prompt'=>'镜头1']]);
    check(Story::quote(7,99,11,$short) === $done && Story::describe(7,99,11,$request) === $done);
    check(Story::quote(7,99,11,['output_template'=>'仅 LAS 的要求']+$short) === $done);
    check(Story::status(7,99,11,1) === $done && Hub::$submits === 1);
    reject(fn()=>Story::status(7,98,11,1));
    $task = AiAppTask::$rows[1];
    check($task['result_summary']['model_hub_request_id'] === 'req_seed');
    check($task['result_summary']['usage']['prompt_tokens'] === 820 && $task['actual_user_price'] === 1);
    check(!str_contains(json_encode($task),'Signature'));

    // A truncated but metered response remains auditable and needs a fresh confirmation.
    $request = $long + ['quote_key'=>Story::quote(7,99,11,$long)['quote_key']];
    Hub::$mode = 'truncated';
    Hub::$shots = 4;
    reject(fn()=>Story::describe(7,99,11,$request), '截断');
    check(AiAppTask::$rows[2]['status'] === 'failed' && AiAppTask::$rows[2]['result_summary']['total_tokens'] === 874);
    reject(fn()=>Story::describe(7,99,11,$request));
    $request['quote_key'] = Story::quote(7,99,11,$long)['quote_key'];
    Hub::$mode = 'ok';
    $done = Story::describe(7,99,11,$request);
    check(count($done['items']) === 4 && $done['items'][3] === ['start'=>78000,'end'=>96000,'prompt'=>'镜头4']);
    reject(fn()=>Story::status(7,99,11,2), '截断');
    check(Story::status(7,99,11,3) === $done && Hub::$submits === 3);

    // A definite local refusal allows another confirmation. A timeout must never resubmit.
    $batch = ['shots'=>[$long['shots'][0]]] + $long;
    Hub::$mode = 'offline';
    $request = $batch + ['quote_key'=>Story::quote(7,99,11,$batch)['quote_key']];
    reject(fn()=>Story::describe(7,99,11,$request));
    check(AiAppTask::$rows[4]['status'] === 'failed');
    $request['quote_key'] = Story::quote(7,99,11,$batch)['quote_key'];
    Hub::$mode = 'timeout';
    reject(fn()=>Story::describe(7,99,11,$request));
    reject(fn()=>Story::quote(7,99,11,$batch));
    reject(fn()=>Story::describe(7,99,11,$request));
    reject(fn()=>Story::status(7,99,11,5));
    check(AiAppTask::$rows[5]['status'] === 'needs_review' && Hub::$submits === 5);

    Hub::$mode = 'offline_with_receipt';
    $batch = ['shots'=>[$long['shots'][1]]] + $long;
    $request = $batch + ['quote_key'=>Story::quote(7,99,11,$batch)['quote_key']];
    reject(fn()=>Story::describe(7,99,11,$request));
    reject(fn()=>Story::quote(7,99,11,$batch));
    check(AiAppTask::$rows[6]['status'] === 'needs_review' && Hub::$submits === 6);
    check(AiAppTask::$rows[6]['result_summary']['model_hub_request_id'] === 'req_offline');
    $clip = ['duration_ms'=>28067, 'shots'=>[['start'=>0,'end'=>28067]]] + $short;
    foreach (['invalid_json'=>'格式有误', 'missing_shot'=>'第 1'] as $mode=>$hint) {
        Hub::$mode = $mode;
        $before = Hub::$submits;
        $request = $clip + ['quote_key'=>Story::quote(7,99,11,$clip)['quote_key']];
        reject(fn()=>Story::describe(7,99,11,$request), $hint);
        reject(fn()=>Story::status(7,99,11,array_key_last(AiAppTask::$rows)), $hint);
        check(Hub::$submits === $before + 1);
    }
    // Reproduce both four-window requests with the observed one-item shape, never real media or text.
    $clip54 = ['duration_ms'=>54367, 'shots'=>[
        ['start'=>0,'end'=>2167], ['start'=>2167,'end'=>4333],
        ['start'=>4333,'end'=>9600], ['start'=>9600,'end'=>17733],
    ]] + $short;
    $clip66 = ['duration_ms'=>66154, 'shots'=>[
        ['start'=>0,'end'=>6000], ['start'=>6000,'end'=>19200],
        ['start'=>19200,'end'=>23000], ['start'=>23000,'end'=>28200],
    ]] + $short;
    $shot = static fn(int $n) => ['prompt'=>'完整描述'.$n,'locations'=>[]];
    $one = ['items'=>[['id'=>1]+$shot(1)]];
    $two = ['shot_1'=>$shot(2)];
    $three = ['shot_1'=>$shot(3)];
    $four = ['shot_1'=>$shot(4)];
    $order = static fn(array $clip) => $clip+['quote_key'=>Story::quote(7,99,11,$clip)['quote_key']];
    $checkComplete = static function (array $done, array $clip): void {
        check($done['status'] === 'done' && $done['engine'] === 'seed' && count($done['items']) === 4);
        foreach ($clip['shots'] as $i=>$window) {
            $n = $i + 1;
            check($done['items'][$i] === $window+['prompt'=>'完整描述'.$n]);
        }
    };

    Hub::replay([$one, $two, $three, $four]);
    $request = $order($clip54);
    $nextId = count(AiAppTask::$rows)+1;
    Hub::$onSubmit = static function () use ($request, $nextId) {
        $pending = ['status'=>'pending','task_id'=>$nextId,'engine'=>'seed'];
        check(Story::describe(7,99,11,$request) === $pending);
        check(Story::quote(7,99,11,$request) === $pending);
        check(Story::status(7,99,11,$nextId) === $pending);
        $summary = AiAppTask::$rows[$nextId]['result_summary'];
        check(count($summary['partial_items'] ?? []) === count(Hub::$windows)-1 && !isset($summary['items']));
    };
    $done = Story::describe(7,99,11,$request);
    Hub::$onSubmit = null;
    $checkComplete($done,$clip54);
    check(Hub::$windows === [
        [[1,0,2167],[2,2167,4333],[3,4333,9600],[4,9600,17733]],
        [[1,2167,4333]], [[1,4333,9600]], [[1,9600,17733]],
    ]);
    $task = AiAppTask::$rows[$nextId];
    check($task['status'] === 'success' && $task['actual_user_price'] === 1 && $task['actual_tenant_cost'] === 1);
    check(count($task['result_summary']['calls']) === 4 && $done['total_tokens'] === 4010);
    check(count(array_unique(array_column($task['result_summary']['calls'],'model_hub_request_id'))) === 4);
    check(!str_contains(json_encode($task),'Signature') && !str_contains(json_encode($task),'"reply"'));
    check(Story::describe(7,99,11,$request) === $done && Story::status(7,99,11,$nextId) === $done);
    reject(fn()=>Story::status(7,98,11,$nextId));
    reject(fn()=>Story::describe(8,99,11,$request));
    check(count(Hub::$windows) === 4 && count(AiAppTask::$rows) === $nextId);

    // A bad fourth reply must not silently publish the partial batch or discard the three good shots.
    Hub::replay([$one, $two, $three, ['shot_1'=>['prompt'=>'  ']+$shot(4)]]);
    $request = $order($clip66);
    reject(fn()=>Story::describe(7,99,11,$request), '第 4');
    $failedId = array_key_last(AiAppTask::$rows);
    $failed = AiAppTask::$rows[$failedId];
    check($failed['status'] === 'failed' && !isset($failed['result_summary']['items']));
    check(count($failed['result_summary']['partial_items']) === 3 && $failed['result_summary']['total_tokens'] === 4010);
    check($failed['result_summary']['missing_ids'] === [4]);
    check(Hub::$windows === [
        [[1,0,6000],[2,6000,19200],[3,19200,23000],[4,23000,28200]],
        [[1,6000,19200]], [[1,19200,23000]], [[1,23000,28200]],
    ]);
    reject(fn()=>Story::status(7,99,11,$failedId), '第 4');
    reject(fn()=>Story::describe(7,99,11,$request));
    $retry = $order($clip66);
    check($retry['quote_key'] !== $request['quote_key'] && count(Hub::$windows) === 4);
    Hub::replay([$four]);
    $done = Story::describe(7,99,11,$retry);
    $checkComplete($done,$clip66);
    check(Hub::$windows === [[[1,23000,28200]]] && $done['total_tokens'] === 1001);
    reject(fn()=>Story::status(7,99,11,$failedId));
    check(Story::quote(7,99,11,$clip66) === $done && count(Hub::$windows) === 1);

    // Holes are identified by slot, not by how many entries are already present.
    $sparse = ['duration_ms'=>65000]+$clip54;
    Hub::replay([
        ['shot_4'=>$shot(4), 'shot_2'=>$shot(2), 'shot_3'=>['prompt'=>'']+$shot(3)],
        ['shot_1'=>$shot(1)], $three,
    ]);
    $done = Story::describe(7,99,11,$order($sparse));
    $checkComplete($done,$sparse);
    check(count(Hub::$windows) === 3 && array_slice(Hub::$windows,1) === [[[1,0,2167]], [[1,4333,9600]]]);
    check($done['total_tokens'] === 3006);

    // The new contract normally completes all four windows in just one call.
    $full = ['duration_ms'=>67000]+$clip66;
    Hub::replay([['shot_4'=>$shot(4),'shot_1'=>$shot(1),'shot_3'=>$shot(3),'shot_2'=>$shot(2)]]);
    $done = Story::describe(7,99,11,$order($full));
    $checkComplete($done,$full);
    check(count(Hub::$windows) === 1 && $done['total_tokens'] === 1001);

    // An unknown submission during recovery must not trigger another paid provider request.
    $other = ['duration_ms'=>68000]+$clip66;
    Hub::replay([$one,'timeout']);
    $request = $order($other);
    reject(fn()=>Story::describe(7,99,11,$request));
    $unknownId = array_key_last(AiAppTask::$rows);
    $unknown = AiAppTask::$rows[$unknownId];
    check($unknown['status'] === 'needs_review' && count($unknown['result_summary']['partial_items']) === 1);
    reject(fn()=>Story::status(7,99,11,$unknownId));
    reject(fn()=>Story::quote(7,99,11,$other));
    reject(fn()=>Story::describe(7,99,11,$request));
    check(count(Hub::$windows) === 2 && Hub::$windows[1] === [[1,6000,19200]]);

    // Two time windows from one video. The non-human role must never take the man's slot.
    $part = static fn(int $start) => ['duration_ms'=>54000, 'shots'=>[['start'=>$start, 'end'=>$start+9000]]] + $short;
    $animal = ['code'=>'动物A', 'time'=>1, 'box'=>[12,10,500,490], 'confidence'=>0.95];
    Hub::replay([
        ['shot_1'=>['prompt'=>'【人手A】伸出。【动物A】（白色长毛，带小角）奔向【人物A】（黑衣男子）。', 'locations'=>[$animal]]],
        ['shot_1'=>['prompt'=>'【生物A】（白色长毛）走向灶台。', 'locations'=>[['code'=>'生物A']+$animal]]],
        ['shot_1'=>['prompt'=>'【人物A】在河边。','locations'=>[]]],
    ]);
    $first = Story::describe(7,99,11,$order($part(0)));
    check($first['role_aliases'] === ['A'=>'人物B'] && str_starts_with($first['items'][0]['prompt'], '一只手伸出。'));
    check(str_contains($first['items'][0]['prompt'], '【人物B】（白色长毛，带小角）奔向【人物A】'));
    check(str_contains($first['items'][0]['prompt'], '@@LOC 人物B t=1'));
    $next = Story::describe(7,99,11,$order($part(9000))+['previous_seed_task_id'=>$first['task_id']]);
    check(Hub::$subjects[0] === [] && Hub::$subjects[1] === ['人物B'=>'白色长毛，带小角','人物A'=>'黑衣男子']);
    check(str_starts_with($next['items'][0]['prompt'], '【人物B】'));
    check(str_contains($next['items'][0]['prompt'], '@@LOC 人物B t=1'));
    Story::describe(7,99,11,$order($part(18000))+['previous_seed_task_id'=>$next['task_id']]);
    check(Hub::$subjects[2] === Hub::$subjects[1]);
    Hub::replay([['shot_1'=>$shot(1)]]);
    Story::describe(7,99,11,$order($part(27000))+['previous_seed_task_id'=>1]);
    check(Hub::$subjects === [[]]); // Even the same owner's file cannot supply hints for a different duration.
    $saved = AiAppTask::$rows[$first['task_id']]['result_summary'];
    $saved['items'][0]['brief'] = '旧版提示词';
    AiAppTask::$rows[$first['task_id']]['result_summary'] = $saved;
    check(Story::quote(7,99,11,$part(0)) === $first);
    echo "PASS Seed storyboard, missing-shot recovery, partial retries, usage, replay and timeout protection\n";
}
