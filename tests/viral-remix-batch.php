<?php
declare(strict_types=1);

// Real controller and Workerman tick, in-memory SQLite, no network or billing.
// php -d extension=pdo_sqlite tests/viral-remix-batch.php
namespace app\common\service\smart_edit {
    final class SmartEditService {
        public const OUTPUT_SIZES = ['9:16' => [720, 1280]];
        public const MAX_CLIPS = 20;
        public static array $job = [];
        public static function detail(int $tenant, int $user, int $id): array {
            check([$tenant, $user, $id] === [7,22,71]);
            return self::$job + [
                'params_json'=>['reference_id'=>self::$job['reference_id']], 'output_url'=>self::$job['video_url'],
            ];
        }
    }
    final class SmartEditImsConfigService {
        public static function requirePlatform(): array { return []; }
        public static function getPlatform(): array { return ['private_access'=>false]; }
    }
    final class SmartEditBillingService {
        public static function unitPoints(): int { return 5; }
    }
}
namespace app\common\service\model_hub {
    use app\common\service\smart_edit\SmartEditService;
    use InvalidArgumentException;
    final class RemixLibraryService {
        public static function sourceMaterial(int $tenant, int $user, int $file): void {
            if ([$tenant,$user,$file] !== [7,22,301]) throw new InvalidArgumentException('文件不存在');
        }
    }
    final class ModelHubCatalogService {
        public static function supportsVideoProvider(string $provider): bool { return $provider === 'provider'; }
        public static function cached(): array {
            return ['synced_at'=>time(),'models'=>[['id'=>'model','providers'=>[
                ['id'=>'provider','model_metadata'=>['video'=>['limits'=>['max_seconds'=>45]]]],
            ]]]];
        }
        public static function videoReferenceSku($catalog, $provider, $model, $size, $count): array {
            if ($count > 2) throw new InvalidArgumentException('图数超出上限');
            return [];
        }
    }
    final class CanvasVideoService {
        public static array $tasks = [], $receipts = [];
        public static bool $raise = false, $interrupt = false, $outage = false;
        public static int $attempts = 0;
        public static function options(array $input): array { return $input; }
        public static function quote($uid, $target, array $options, $seconds): array {
            check($uid === 22 && $target['board_id'] === 'tool-viral-remix');
            return ['reserved_points'=>self::$raise ? '4.00' : '2.00','estimated_points'=>'1.50',
                'quote_key'=>hash('sha256', json_encode($options))];
        }
        public static function submit($uid, $target, array $options, array $receipt, bool $remixVideo = false): array {
            check($remixVideo);
            ++self::$attempts;
            if (self::$outage) throw new \RuntimeException('network unavailable');
            check(request()->tenantId === 7 && request()->userId === $uid && $uid === 22);
            check($receipt['quote_key'] === self::quote($uid,$target,$options,null)['quote_key']);
            $key = $receipt['request_id'];
            if (isset(self::$receipts[$key])) return self::$tasks[self::$receipts[$key]];
            $id = self::$receipts[$key] = 10 + count(self::$receipts);
            self::$tasks[$id] = ['task_id'=>$id,'status'=>'running','content_available'=>false,
                'result'=>['seconds'=>15],'options'=>$options];
            if (self::$interrupt) {
                self::$interrupt = false;
                throw new \RuntimeException('connection lost after commit');
            }
            return self::$tasks[$id];
        }
        public static function findSubmitted($uid, $target, $options, $receipt): ?array {
            return self::$tasks[self::$receipts[$receipt['request_id']] ?? 0] ?? null;
        }
        public static function ownedCall($id, $uid, $target): array {
            if (!isset(self::$tasks[$id]) || $uid !== 22) throw new InvalidArgumentException('不可用');
            return self::$tasks[$id];
        }
        public static function describe(array $task): array { return $task; }
        public static function finish(int $id, bool $success = true): void {
            self::$tasks[$id]['status'] = $success ? 'settled' : 'refunded';
            self::$tasks[$id]['content_available'] = $success;
        }
    }
    final class ModelHubVideoService {
        public static function refresh(array $task): array { return $task; }
    }
    final class RemixBatchMedia {
        public static array $tails = [], $merges = [];
        public static function tail($tenant, $user, $prev): int {
            check(CanvasVideoService::$tasks[$prev]['content_available']);
            self::$tails[] = $prev;
            return 1000 + $prev;
        }
        public static function merge($tenant, $user, $parts, $file, $audio, $ratio, $points, $ref, $captions, $style): array {
            check([$tenant,$user,$file,$audio,$ratio,$points,$captions] === [7,22,301,'original','9:16',5,true]);
            check($style === ['y_percent'=>65,'font_size'=>48,'font'=>'KaiTi',
                'options'=>['font_color'=>'#FFDA39','outline'=>3,'align_dialogue'=>false]]);
            self::$merges[] = $parts;
            return SmartEditService::$job = ['reference_id'=>$ref,'id'=>71,'status'=>'processing','video_url'=>''];
        }
    }
}
namespace {
    use app\Request;
    use app\api\controller\ViralRemixController;
    use app\common\service\model_hub\CanvasVideoService as Hub;
    use app\common\service\model_hub\RemixBatchWorker as Worker;
    use app\common\service\model_hub\RemixBatchMedia as Media;
    use app\common\service\smart_edit\SmartEditService as Edit;
    use think\facade\Config;
    use think\facade\Db;

    $root = dirname(__DIR__);
    $loader = require $root.'/vendor/autoload.php';
    $loader->setPsr4('app\\', [$root.'/app']);
    require $root.'/vendor/topthink/framework/src/helper.php';
    $app = new think\App($root);
    Config::set(['default'=>'test','connections'=>['test'=>[
        'type'=>'sqlite','database'=>':memory:','prefix'=>'la_','fields_strict'=>true,'trigger_sql'=>false,
    ]]], 'database');
    Config::set(['environment'=>'development'], 'mns');
    Config::set(['default'=>'file','stores'=>['file'=>[
        'type'=>'File','path'=>sys_get_temp_dir().'/remix-batch-'.bin2hex(random_bytes(6)),
    ]]], 'cache');
    Config::set(['default'=>'test','channels'=>['test'=>['type'=>'File','close'=>true]]], 'log');
    $schema = file_get_contents($root.'/upgrade/20261229_viral_remix_batch.sql');
    preg_match_all('/^\s*\x60(\w+)\x60\s+(\w+)/m', $schema, $cols, PREG_SET_ORDER);
    $fields = [];
    foreach ($cols as [, $name, $type]) {
        $fields[] = $name.' '.match ($name) {
            'id'=>'INTEGER PRIMARY KEY', 'lease'=>"TEXT DEFAULT ''",
            default=>str_contains($type, 'int') ? 'INTEGER' : 'TEXT',
        };
    }
    Db::execute('CREATE TABLE la_viral_remix_batch ('.implode(',', $fields).
        ', UNIQUE(environment,tenant_id,user_id,request_id), UNIQUE(quote_key))');
    function check(bool $ok): void {
        if (!$ok) throw new RuntimeException('Check failed: '.json_encode(array_column(debug_backtrace(), 'line')));
    }
    function api(string $method, array $input, bool $reject = false, int $uid = 22): array {
        global $app;
        $r = (new Request())->withServer(['REQUEST_METHOD'=>'POST'])->withPost($input + ['tenant_id'=>7, 'owner_id'=>$uid]);
        $r->userInfo = ['tenant_id'=>7,'user_id'=>$uid];
        $r->tenantId = 7;
        $r->userId = $uid;
        $app->instance('request', $r);
        $action = 'remixBatch'.$method;
        $result = (new ViralRemixController($app))->$action()->getData();
        if ($result['code'] !== (int)!$reject) throw new RuntimeException($method.' '.$result['msg'].' '.debug_backtrace()[0]['line']);
        return $result['data'] ?? [];
    }
    function tick(string $id): array {
        Db::name('viral_remix_batch')->where('request_id', $id)->update(['next_tick'=>0]);
        request()->tenantId = 88;
        request()->userId = 999;
        check(Worker::work());
        check(request()->tenantId === 88 && request()->userId === 999);
        return api('Status', ['request_id'=>$id]);
    }

    $plan = ['source_file_id'=>301, 'ratio'=>'9:16', 'audio_mode'=>'original','captions'=>true];
    foreach ([false,true,false,false,false] as $i=>$tail) {
        $plan['parts'][] = ['start'=>$i*15,'end'=>($i+1)*15,'tail'=>$tail,
            'request'=>['provider'=>'provider','model'=>'model','prompt'=>'片段'.$i,
                'size'=>'720x1280','seconds'=>15,'remix_storyboard'=>1,'reference_file_ids'=>[100]]];
    }
    $request = ['request_id'=>'00000000-1234-1234-1234-000000000001'];
    foreach ([['source_file_id'=>302],['ratio'=>'bad'],['audio_mode'=>'mute'],['captions'=>1],['parts'=>[]],
        ['owner_id'=>23],['board_id'=>'canvas']] as $bad) api('Quote', $bad+$plan, true);
    foreach ([['start'=>9],['end'=>99],['tail'=>1],['request'=>['provider'=>'disabled']+$plan['parts'][1]['request']],
        ['task_id'=>99]] as $change) {
        $bad = $plan;
        $bad['parts'][1] = $change + $bad['parts'][1];
        api('Quote', $bad, true);
    }
    $bad = $plan;
    $bad['parts'][0]['tail'] = true;
    api('Quote', $bad, true);
    $bad = $plan;
    $bad['parts'][1]['request']['reference_file_ids'][] = 111;
    api('Quote', $bad, true);
    check(isset(api('Quote', $plan)['quote_key']));
    $plan += ['subtitle_mode'=>'AI_ASR','subtitle_font'=>'KaiTi','subtitle_font_size'=>48,'subtitle_y_percent'=>65,
        'subtitle_options'=>['font_color'=>'#FFDA39','outline'=>3,'align_dialogue'=>false]];
    foreach ([['captions'=>false], ['subtitle_mode'=>'AI_FONT_TEMPLATE'], ['subtitle_font'=>'unknown'],
        ['subtitle_font_size'=>121], ['subtitle_y_percent'=>-1], ['subtitle_options'=>['align_dialogue'=>true]],
        ['subtitle_options'=>['font_color'=>'not a color']]] as $bad) api('Quote', $bad+$plan, true);
    $quote = api('Quote', $plan);
    check($quote['reserved_points'] === '15.00' && $quote['estimated_points'] === '12.50' && $quote['merge_points'] === 5);
    check(!Worker::work() && !Hub::$tasks);
    $order = $plan + $request + ['quote_key'=>$quote['quote_key']];
    api('Submit', ['audio_mode'=>'generated']+$order, true);
    api('Submit', ['subtitle_font_size'=>49]+$order, true);
    api('Submit', ['subtitle_options'=>['outline'=>4]]+$order, true);
    api('Submit', $order, true, 23);
    $id = $request['request_id'];
    check(api('Status', $request)['status'] === 'not_found');
    check(api('Submit', $order)['status'] === 'queued');
    check(api('Submit', $order)['status'] === 'queued');
    check(api('Status', $request, false, 23)['status'] === 'not_found');
    Config::set(['environment'=>'production'], 'mns');
    check(!Worker::work());
    Config::set(['environment'=>'development'], 'mns');
    Hub::$interrupt = true;
    $result = tick($id);
    check(count(Hub::$tasks) === 3 && !Media::$tails && $result['status'] === 'running');
    check(array_column($result['parts'], 'status') === ['running','waiting','running','running','waiting']);
    check(!Worker::work());
    check(tick($id)['parts'][0]['task_id'] === 10 && count(Hub::$tasks) === 3);
    Hub::finish(10);
    $result = tick($id);
    check(Media::$tails === [10] && $result['parts'][1]['tail_id'] === 1010);
    check(Hub::$tasks[13]['options']['reference_file_ids'] === [100,1010]);
    check(!isset($result['parts'][1]['quote_key']));
    foreach ([11,12,13] as $task) Hub::finish($task);
    check(tick($id)['parts'][4]['task_id'] === 14 && !Media::$merges);
    Hub::finish(14);
    check(tick($id)['status'] === 'merging');
    check(tick($id)['merge_id'] === 71);
    check(array_column(Media::$merges[0], 'task_id') === [10,13,11,12,14]);
    Edit::$job['status'] = 'success';
    Edit::$job['video_url'] = 'https://example.test/1.mp4';
    check(tick($id)['video_url'] === 'https://example.test/1.mp4');
    Edit::$job['video_url'] = 'https://example.test/2.mp4';
    check(api('Submit', $order)['video_url'] === 'https://example.test/2.mp4');
    check(count(Media::$merges) === 1 && count(Hub::$tasks) === 5 && !Worker::work());

    $partial = $plan;
    $partial['parts'] = array_slice($partial['parts'],0,3);
    $partial['parts'][2]['task_id'] = 999;
    unset($partial['parts'][2]['request']);
    api('Quote', $partial, true);
    $partial['parts'][2]['task_id'] = '11';
    $quote = api('Quote', $partial);
    check($quote['reserved_points'] === '9.00' && $quote['parts'][2]['reserved_points'] === '0.00');
    $id = substr($id,0,-1).'2';
    api('Submit', ['quote_key'=>$quote['quote_key'],'request_id'=>$id]+$partial);
    tick($id);
    Hub::finish(15,false);
    $result = tick($id);
    check($result['status'] === 'failed' && array_column($result['parts'],'status') === ['failed','blocked','success']);
    check(count(Hub::$tasks) === 6 && count(Media::$merges) === 1);

    $partial['parts'][0]['task_id'] = 10;
    unset($partial['parts'][0]['request']);
    $id = substr($id,0,-1).'3';
    $quote = api('Quote', $partial);
    api('Submit', ['quote_key'=>$quote['quote_key'],'request_id'=>$id]+$partial);
    Hub::$raise = true;
    $result = tick($id);
    check($result['status'] === 'failed' && str_contains($result['error'], '报价'));
    check(count(Hub::$tasks) === 6 && count(Media::$merges) === 1);
    Hub::$raise = false;
    Hub::$outage = true;
    $attempts = Hub::$attempts;
    $id = substr($id,0,-1).'4';
    $quote = api('Quote', $partial);
    api('Submit', ['quote_key'=>$quote['quote_key'],'request_id'=>$id]+$partial);
    Db::name('viral_remix_batch')->where('request_id', $id)->update(['next_tick'=>time()-180]);
    check(str_contains(api('Status', ['request_id'=>$id])['error'], '延迟'));
    for ($n = 1; $n <= 3; $n++) {
        $state = tick($id);
        check($state['status'] === 'running' && str_contains($state['error'], '原请求号'));
    }
    $state = tick($id);
    check($state['status'] === 'failed' && str_contains($state['error'], '未建单'));
    check(Hub::$attempts === $attempts + 3);
    Hub::$outage = false;
    $id = substr($id,0,-1).'5';
    $quote = api('Quote', $partial);
    api('Submit', ['quote_key'=>$quote['quote_key'],'request_id'=>$id]+$partial);
    $task = tick($id)['parts'][1]['task_id'];
    $attempts = Hub::$attempts;
    Hub::$tasks[$task]['status'] = 'needs_review';
    check(str_contains(tick($id)['error'], '核对'));
    Hub::finish($task);
    check(tick($id)['status'] === 'merging' && Hub::$attempts === $attempts);
    // 正式队列的独立段和依赖尾帧段都使用同一复刻派单入口。
    Config::set(['environment'=>'production'], 'mns');
    $id = substr($id,0,-1).'6';
    $prod = $plan;
    $prod['parts'] = array_slice($plan['parts'], 0, 2);
    $quote = api('Quote', $prod);
    api('Submit', ['quote_key'=>$quote['quote_key'],'request_id'=>$id]+$prod);
    $first = tick($id);
    check(array_column($first['parts'], 'status') === ['running','waiting']);
    Hub::finish($first['parts'][0]['task_id']);
    $second = tick($id);
    check(array_column($second['parts'], 'status') === ['success','running'] && Hub::$attempts === $attempts + 2);
    Hub::finish($second['parts'][1]['task_id']);
    check(tick($id)['status'] === 'merging');
    echo "PASS remix batch quote, ownership, replay, parallel limits, dependency, billing checks and merge\n";
}
