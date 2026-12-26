<?php
declare(strict_types=1);

namespace { require __DIR__ . '/viral-remix-fakes.php'; }
namespace app\common\service\model_hub {
    class RemixArkSpeechClient {
        public const MODEL = 'doubao-seed-2-1-lite-260915';
        public static function configured(): self { return new self; }
        public function sign(array $data): string { return hash_hmac('sha256', json_encode($data), 'test'); }
        public static float $points = 2.5;
        public function quoteForFile(): array {
            return ['tenant'=>self::$points, 'user'=>self::$points, 'snapshot'=>['model_hub_sku_id'=>'1817feaaf61c', 'version'=>1]];
        }
    }
}
namespace app\common\service\point {
    class PointService {
        public static array $events = [];
        public static function assertCanConsumeAmounts(...$args): void {}
        public static function reserveBusinessAmountsInCurrentTransaction(...$args): void { self::$events[] = ['reserve', $args[2], $args[3]]; }
        public static function releaseReservedBusinessAmountsInCurrentTransaction(...$args): void { self::$events[] = ['refund', $args[2], $args[3]]; }
        public static function settleReservedBusinessAmountsInCurrentTransaction(...$args): void { self::$events[] = ['settle', $args[4], $args[5]]; }
    }
}
namespace {
    use app\common\service\model_hub\RemixSpeechService as Speech;
    use app\common\service\model_hub\RemixArkSpeechClient as Pricing;
    use app\common\service\point\PointService;
    require dirname(__DIR__) . '/app/common/service/model_hub/RemixSpeechService.php';

    $checks = 0;
    function check(bool $ok, string $message): void {
        global $checks;
        $checks++;
        if (!$ok) throw new RuntimeException($message);
    }
    function rejects(callable $fn, string $message): void {
        try { $fn(); } catch (InvalidArgumentException|RuntimeException $e) { check(true, $message); return; }
        throw new RuntimeException($message);
    }
    function phase(string $name, ...$args) {
        return (new ReflectionMethod(Speech::class, $name))->invoke(null, ...$args);
    }
    function reserve(int $file, string $token): int {
        $state = phase('inspect', 5, 9, $file, $token, true);
        return phase('reserve', $state['scope'], $state['quote'], $token);
    }
    foreach ([1,2,3] as $id) Rows::$files[] = ['id'=>$id, 'tenant_id'=>5, 'source_id'=>9,
        'source'=>1, 'type'=>3, 'uri'=>'uploads/test'.$id.'.mp4'];

    $quote = Speech::quote(5, 9, 1);
    check($quote['points'] === 0.0 && !PointService::$events, 'Quote is free');
    check($quote['supports_transcript'] === true, 'Confirm transcript support before charging');
    $key = $quote['quote_key'];
    rejects(fn() => Speech::quote(6, 9, 1), 'Wrong tenant');
    rejects(fn() => Speech::quote(5, 10, 1), 'Wrong user');
    rejects(fn() => Speech::submit(5, 9, 1, ''), 'Missing confirmation');
    rejects(fn() => Speech::submit(5, 9, 2, $key), 'Other file');
    Pricing::$points = 3.25;
    rejects(fn() => Speech::submit(5, 9, 1, $key), 'Price changed');
    $key = Speech::quote(5, 9, 1)['quote_key'];
    $cid = reserve(1, $key);
    check(Speech::submit(5, 9, 1, $key)['status'] === 'running', 'Duplicates see the running call');
    $reject = ['status'=>'failed'];
    phase('settle', $cid, $reject, 'test-1');
    phase('settle', $cid, $reject, 'test-1');
    check(PointService::$events === [['reserve',3.25,0.0],['refund',3.25,0.0]], 'Exactly one refund');
    rejects(fn() => Speech::submit(5, 9, 1, $key), 'Reconfirm after refund');

    $key = Speech::quote(5, 9, 1)['quote_key'];
    $cid = reserve(1, $key);
    $timing = ['status'=>'done','transcript'=>'测试','sentences'=>[['start'=>0,'end'=>2]]];
    phase('settle', $cid, $timing, 'test-2');
    check(Speech::submit(5, 9, 1, $key) === $timing, 'Cached on submit');
    check(Speech::quote(5, 9, 1) === $timing, 'Cached on refresh');
    check(array_slice(PointService::$events, 2) === [['reserve',3.25,0.0],['settle',3.25,0.0]], 'Exactly one successful call');
    $plain = ['status'=>'done','transcript'=>'保留原始文案。','sentences'=>[]];
    $key = Speech::quote(5, 9, 2)['quote_key'];
    $cid = reserve(2, $key);
    $lost = null;
    phase('settle', $cid, $lost, '');
    check(Speech::submit(5, 9, 2, $key)['status'] === 'needs_review', 'Unknown receipt cannot be replayed');
    check(count(PointService::$events) === 5, 'Uncertain result neither recharged nor released');
    check(Speech::quote(5,9,2)['task_id'] > 0, 'Provide a review reference');
    $key = Speech::quote(5, 9, 3)['quote_key'];
    $cid = reserve(3, $key);
    phase('settle', $cid, $plain, 'text-only');
    check(Speech::quote(5,9,3) === $plain, 'Text-only response survives cache lookup');
    check(Speech::submit(5,9,3,$key) === $plain, 'Text-only success never resubmits');
    check(array_slice(PointService::$events, 5) === [['reserve',3.25,0.0],['settle',3.25,0.0]], 'One charge for text-only receipt');
    $old = \app\common\model\ai\AiAppTask::$rows[3];
    $old['request_summary'] = ['file_id'=>2,'ignore_timestamps'=>0];
    $new = Speech::quote(5,9,2);
    check($new['previous_task_id'] === 3 && $new['model'] === Pricing::MODEL && $new['status'] === 'ready', 'Legacy reservation requires separate confirmation');
    check(count(PointService::$events) === 7, 'Legacy reservation unchanged');
    echo "PASS $checks remix speech checks\n";
}
