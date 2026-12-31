<?php
declare(strict_types=1);

// Exercise the actual PC -> PHP -> Model Hub contract without contacting LAS.
namespace {
    require __DIR__.'/viral-remix-fakes.php';
    function env(string $key, $default) {
        return $key === 'model_hub.base_url' ? 'http://127.0.0.1:18090' : 'test-key';
    }
    function check(bool $ok): void {
        if (!$ok) throw new RuntimeException('Check failed at '.debug_backtrace()[0]['line']);
    }
    function reject(callable $call): void {
        try { $call(); } catch (InvalidArgumentException) { return; }
        throw new RuntimeException('Expected rejection at '.debug_backtrace()[0]['line']);
    }
}
namespace app\common\service {
    final class FileService {
        public static function getFileUrlByStorage($uri, $scope, $engine, $domain, $ttl): string {
            check($engine === 'aliyun' && $ttl === 3600);
            return 'https://cdn.example.test/'.$uri.'?Signature=temporary';
        }
    }
}
namespace app\common\service\model_hub {
    use app\common\model\ai\AiAppTask;

    // The real ledger and its transaction boundaries are covered in viral-remix-las-wallet.php.
    final class RemixLasBilling {
        public static array $reserved = [];
        public static function reserve(AiAppTask $task, array $pricing): void {
            check(!isset(self::$reserved[$task['id']]) && $pricing['reserved_fen'] === 50.0);
            check($task['estimated_user_price'] === 50.0 && $task['estimated_tenant_cost'] === 50.0);
            self::$reserved[$task['id']] = $task['request_summary']['attempt'];
        }
        public static function bind(AiAppTask $task, ?string $receipt): void {
            check($receipt === 'req_123' && self::$reserved[$task['id']] === $task['request_summary']['attempt']);
            $task->save(['result_summary'=>['receipt'=>$receipt], 'update_time'=>time()]);
        }
    }
}
namespace WpOrg\Requests {
    class Requests {
        public static int $submits = 0;
        public static int $version = 1;
        public static string $status = 'running';
        public static array $payload;
        public static function post($url, $headers, $json, $options): object {
            $body = json_decode($json,true);
            check($headers['Authorization'] === 'Bearer test-key' && $headers['X-Model-Hub-Provider'] === 'las');
            check($body['model'] === 'las-video-prompt-reverse-pro' && !$options['follow_redirects']);
            if (str_ends_with($url,'/billing/quote')) {
                check($body['capability'] === 'video_prompt');
                return (object)['status_code'=>200, 'body'=>json_encode(['billing_mode'=>'token_usage', 'estimated_tokens'=>1000,
                    'sku_id'=>'sku_las', 'provider'=>'las', 'price_version'=>self::$version, 'reserved_amount_nano'=>'500000000'])];
            }
            check($url === 'http://127.0.0.1:18090/v1/video-prompts' && str_starts_with($headers['Idempotency-Key'],'las-'));
            check($headers['Idempotency-Key'] === 'las-'.(\app\common\service\model_hub\RemixLasBilling::$reserved[self::$submits+1] ?? ''));
            self::$submits++;
            self::$payload = $body;
            return (object)['status_code'=>202,'body'=>json_encode(['model'=>$body['model'],'id'=>'req_123','status'=>'running'])];
        }
        public static function get($url,$headers,$options): object {
            check($url === 'http://127.0.0.1:18090/v1/video-prompts/req_123');
            $segments = self::$payload['storyboard_segments'];
            $items = count($segments) === 1
                ? [['segment_id'=>$segments[0]['segment_id'],'prompt'=>'整段提示词']]
                : [['segment_id'=>'s6600-11400','prompt'=>'镜头二'], ['segment_id'=>'s0-6600','prompt'=>'镜头一']];
            return (object)['status_code'=>200,'body'=>json_encode(['model'=>self::$payload['model'],'id'=>'req_123',
                'status'=>self::$status, 'data'=>['items'=>$items, 'usage'=>['total_tokens'=>891]]])];
        }
    }
}
namespace {
    use app\common\service\model_hub\RemixStoryboardService as Story;
    use app\common\model\ai\AiAppTask;
    use WpOrg\Requests\Requests as Hub;
    foreach (['ModelHubBillingClient','RemixPromptClient','RemixStoryboardService'] as $name) {
        require __DIR__.'/../app/common/service/model_hub/'.$name.'.php';
    }
    Rows::$files[] = ['id'=>11,'type'=>3,'tenant_id'=>7,'source'=>1,'source_id'=>99,'uri'=>'clip.mp4',
        'storage_scope'=>'platform','storage_engine'=>'aliyun','storage_domain'=>'cdn.example.test'];
    $input = ['duration_ms'=>109667,'prompt_profile'=>'beauty','output_template'=>'按运镜描述',
        'shots'=>[['start'=>0,'end'=>6600],['start'=>6600,'end'=>11400]]];
    foreach ([['duration_ms'=>360001],['prompt_profile'=>'invalid'],
        ['output_template'=>str_repeat('字',8001)],['sheet'=>'data:...'],['source_video_url'=>'https://other.example/a'],
        ['shots'=>[]],['shots'=>array_fill(0,25,['start'=>0,'end'=>1])],
        ['shots'=>[['start'=>0,'end'=>45001]]], ['shots'=>[['start'=>109600,'end'=>109668]]],
        ['shots'=>[['start'=>0,'end'=>2000],['start'=>1900,'end'=>7000]]]] as $change) {
        reject(fn()=>Story::quote(7,99,11,$change+$input));
    }
    reject(fn()=>Story::quote(7,98,11,$input));
    reject(fn()=>Story::quote(8,99,11,$input));
    Rows::$files[0]['storage_engine'] = 'local';
    reject(fn()=>Story::quote(7,99,11,$input));
    Rows::$files[0]['storage_engine'] = 'aliyun';
    foreach ([45001, 360000] as $ms) {
        check(Story::quote(7,99,11,['duration_ms'=>$ms]+$input)['status'] === 'ready');
    }
    $price = Story::quote(7,99,11,$input);
    check($price['reserved_fen'] === 50.0 && Hub::$submits === 0 && $price['status'] === 'ready');
    $body = $input + ['quote_key'=>$price['quote_key'], 'wallet_version'=>1];
    reject(fn()=>Story::describe(7,99,11,['prompt_profile'=>'home_textile']+$body));
    reject(fn()=>Story::describe(7,99,11,['output_template'=>'新格式']+$body));
    Hub::$version++;
    reject(fn()=>Story::describe(7,99,11,$body));
    $body['quote_key'] = Story::quote(7,99,11,$input)['quote_key'];
    $pending = Story::describe(7,99,11,$body);
    check($pending === ['status'=>'pending','task_id'=>1]);
    check(Hub::$payload['storyboard_segments'] === [
        ['segment_id'=>'s0-6600','start_time'=>0,'end_time'=>6.6],
        ['segment_id'=>'s6600-11400','start_time'=>6.6,'end_time'=>11.4]]);
    check(Hub::$payload['prompt_profile'] === 'beauty' && Hub::$payload['output_template'] === '按运镜描述');
    check(Hub::$payload['source_video_url'] === 'https://cdn.example.test/clip.mp4?Signature=temporary');
    check(!str_contains(json_encode(AiAppTask::$rows),'Signature'));
    check(Story::describe(7,99,11,$body) === $pending && Story::status(7,99,11,1) === $pending);
    reject(fn()=>Story::status(7,98,11,1));
    Hub::$status = 'unknown';
    reject(fn()=>Story::status(7,99,11,1));
    check(Story::quote(7,99,11,$input) === $pending);
    Hub::$status = 'completed';
    $done = Story::status(7,99,11,1);
    check($done['status']==='done' && $done['items'][0]['prompt']==='镜头一' && $done['total_tokens']===891);
    check($done['task_id'] === 1 && $done['normalize_available'] === true);
    check(Story::quote(7,99,11,$input) === $done && Hub::$submits === 1);
    $input['prompt_profile']='general';
    $body = $input + ['quote_key'=>Story::quote(7,99,11,$input)['quote_key'], 'wallet_version'=>1];
    Story::describe(7,99,11,$body);
    Hub::$status='failed';
    reject(fn()=>Story::status(7,99,11,2));
    reject(fn()=>Story::describe(7,99,11,$body));
    check(Story::quote(7,99,11,$input)['status']==='ready' && Hub::$submits === 2);
    $body['quote_key'] = Story::quote(7,99,11,$input)['quote_key'];
    $retry = Story::describe(7,99,11,$body);
    check($retry['task_id'] === 3 && AiAppTask::$rows[2]['status'] === 'failed');
    reject(fn()=>Story::status(7,99,11,2));
    check(Story::quote(7,99,11,$input) === $retry);

    // Short videos use a single full-length LAS segment, including exactly 45 seconds.
    $short = ['duration_ms'=>45000,'shots'=>[['start'=>0,'end'=>45000]]];
    foreach ([['duration_ms'=>0],['duration_ms'=>-1],['duration_ms'=>45000.5],
        ['shots'=>[['start'=>1,'end'=>45000]]], ['shots'=>[['start'=>0,'end'=>44999]]],
        ['shots'=>[['start'=>0,'end'=>20000],['start'=>20000,'end'=>45000]]]] as $change) {
        reject(fn()=>Story::quote(7,99,11,$change+$short));
    }
    reject(fn()=>Story::quote(7,98,11,$short));
    reject(fn()=>Story::quote(8,99,11,$short));
    foreach ([1, 22001, 45000] as $ms) {
        $short = ['duration_ms'=>$ms,'shots'=>[['start'=>0,'end'=>$ms]]];
        $submits = Hub::$submits;
        $quote = Story::quote(7,99,11,$short);
        check($quote['status'] === 'ready' && $quote['reserved_fen'] === 50.0);
        reject(fn()=>Story::describe(7,99,11,$short + ['quote_key'=>$body['quote_key'], 'wallet_version'=>1]));
        $request = $short + ['quote_key'=>$quote['quote_key'], 'wallet_version'=>1];
        Hub::$status = 'running';
        $pending = Story::describe(7,99,11,$request);
        $id = $pending['task_id'];
        check($pending['status'] === 'pending' && AiAppTask::$rows[$id]['request_summary']['reserved_fen'] === 50.0);
        check(Hub::$payload['storyboard_segments'] === [
            ['segment_id'=>'s0-'.$ms,'start_time'=>0,'end_time'=>$ms / 1000]]);
        check(Story::describe(7,99,11,$request) === $pending && Story::status(7,99,11,$id) === $pending);
        reject(fn()=>Story::status(7,98,11,$id));
        reject(fn()=>Story::status(8,99,11,$id));
        Hub::$status = 'completed';
        $done = Story::status(7,99,11,$id);
        check($done === ['status'=>'done','items'=>[['start'=>0,'end'=>$ms,'prompt'=>'整段提示词']],
            'total_tokens'=>891, 'task_id'=>$id, 'normalize_available'=>true]);
        check(Story::quote(7,99,11,$short) === $done && Story::describe(7,99,11,$request) === $done);
        check(Hub::$submits === $submits + 1);
    }
    echo "LAS storyboard checks passed\n";
}
