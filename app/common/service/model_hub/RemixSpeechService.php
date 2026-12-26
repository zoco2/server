<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\FileEnum;
use app\common\model\ai\{AiAppTask, AiConsumptionLog};
use app\common\service\app\aigc_micro_video\MicroVideoMedia;
use app\common\service\point\PointService;
use InvalidArgumentException;
use think\facade\Db;
use Throwable;

/** One confirmed STT call per owned upload. Never replay a pending or uncertain call. */
final class RemixSpeechService
{
    private const APP = 'viral_remix';
    private const ACTION = 'remix_speech';

    private static function file(int $tenant, int $user, int $id, bool $lock = false): array
    {
        $query = Db::name('tenant_file')->where([
            'id' => $id, 'tenant_id' => $tenant, 'source_id' => $user,
            'source' => FileEnum::SOURCE_USER, 'type' => FileEnum::VIDEO_TYPE,
        ])->whereRaw('(delete_time IS NULL OR delete_time = 0)');
        if ($lock) $query->lock(true);
        $file = $query->find();
        if (!$file) throw new InvalidArgumentException('原片不存在或已被移除，请重新导入。');
        return $file;
    }

    private static function inspect(int $tenant, int $user, int $id, string $confirmed = '', bool $lock = false, ?array $pricing = null): array
    {
        $file = self::file($tenant, $user, $id, $lock);
        $scope = [
            'tenant_id' => $tenant, 'user_id' => $user, 'app_code' => self::APP, 'action_code' => self::ACTION,
            'business_table' => 'tenant_file', 'business_id' => $id,
        ];
        $query = AiAppTask::where($scope)->order('id', 'desc');
        if ($lock) $query->lock(true);
        $task = $query->find();
        if ($task && $task['status'] !== 'failed') {
            if ($task['status'] === 'success' && isset($task['result_summary']['sentences'])) {
                return ['response' => ['status' => 'done', 'transcript' => $task['result_summary']['transcript'] ?? null,
                    'sentences' => $task['result_summary']['sentences']]];
            }
            $pending = $task['status'] === 'running' && time() - (int)$task->getData('create_time') < 360;
            if ($pending || $task['status'] !== 'needs_review' || !empty($task['request_summary']['model'])) {
                return ['response' => ['status' => $pending ? 'running' : 'needs_review', 'task_id' => (int)$task['id']]];
            }
            // A legacy STT reservation remains independent of a newly confirmed Ark call.
            $previous = (int)$task['id'];
        }
        $client = RemixArkSpeechClient::configured();
        $quote = $pricing ?? $client->quoteForFile();
        // The tenant covers Model Hub transcription. Never reserve end-user points.
        $quote['user'] = 0.0;
        $token = $client->sign([$scope, $file['uri'], $task['id'] ?? 0, $quote]);
        if ($confirmed !== '' && !hash_equals($token, $confirmed)) {
            throw new InvalidArgumentException('语音报价已变化，请重新确认。');
        }
        $response = ['status' => 'ready', 'points' => $quote['user'], 'quote_key' => $token, 'supports_transcript' => true];
        $response['model'] = RemixArkSpeechClient::MODEL;
        if (isset($previous)) $response['previous_task_id'] = $previous;
        return compact('file', 'scope', 'quote', 'client', 'response');
    }

    public static function quote(int $tenant, int $user, int $id): array
    {
        return self::inspect($tenant, $user, $id)['response'];
    }

    public static function submit(int $tenant, int $user, int $id, string $confirmed): array
    {
        if (!$confirmed) throw new InvalidArgumentException('请先确认语音识别费用。');
        $state = self::inspect($tenant, $user, $id, $confirmed);
        if ($state['response']['status'] !== 'ready') return $state['response'];
        if (!function_exists('curl_init')) throw new InvalidArgumentException('语音识别服务暂不可用。');
        $uri = $state['file']['uri'];
        return MicroVideoMedia::withSpeechAudio($tenant, $user, $uri,
            static function (string $audio, float $seconds) use ($tenant, $user, $id, $confirmed) {
                if (filesize($audio) > 25 * 1024 * 1024) throw new InvalidArgumentException('转写音频超过 25 MB。');
                $pricing = RemixArkSpeechClient::configured()->quoteForFile();
                // Only hold the lock during reservation. Another tab may have submitted while ffmpeg ran.
                $state = Db::transaction(static function () use ($tenant, $user, $id, $confirmed, $pricing) {
                    $current = self::inspect($tenant, $user, $id, $confirmed, true, $pricing);
                    if ($current['response']['status'] === 'ready') {
                        $current['log'] = self::reserve($current['scope'], $current['quote'], $confirmed);
                    }
                    return $current;
                });
                if (!isset($state['log'])) return $state['response'];
                $result = null;
                $requestId = '';
                try {
                    $result = $state['client']->transcribe($audio, $seconds, $requestId);
                } catch (Throwable $error) {
                    \think\facade\Log::error('Remix speech receipt: ' . get_class($error));
                }
                return self::settle($state['log'], $result, $requestId);
            });
    }

    private static function extra(array $log, string $stage): array
    {
        return [
            'app_code' => self::APP, 'app_task_id' => (int)$log['app_task_id'],
            'consumption_id' => (int)$log['id'], 'consume_no' => $log['consume_no'], 'billing_stage' => $stage,
        ];
    }

    private static function reserve(array $scope, array $quote, string $token): int
    {
        $tenant = $scope['tenant_id'];
        $user = $scope['user_id'];
        $no = 'RMSTT' . bin2hex(random_bytes(12));
        $request = ['file_id' => $scope['business_id'], 'model' => RemixArkSpeechClient::MODEL];
        $times = ['create_time' => time(), 'update_time' => time()];
        PointService::assertCanConsumeAmounts($tenant, $user, $quote['tenant'], $quote['user']);
        $task = AiAppTask::create($scope + $times + [
            'task_no' => $no, 'status' => 'running', 'progress' => 10, 'request_summary' => $request,
            'result_summary' => [], 'estimated_tenant_cost' => $quote['tenant'], 'estimated_user_price' => $quote['user'],
            'idempotency_key' => sha1('remix-speech|' . $token),
        ]);
        $log = AiConsumptionLog::create($times + [
            'consume_no' => $no, 'app_task_id' => $task['id'], 'tenant_id' => $tenant, 'user_id' => $user,
            'app_code' => self::APP, 'action_code' => self::ACTION, 'resource_type' => 'model_hub',
            'api_code' => 'transcription', 'protocol' => 'openai', 'provider' => 'ark',
            'quantity' => 1, 'usage_unit' => 'per_call', 'price_snapshot' => $quote, 'request_summary' => $request,
            'response_summary' => [], 'usage_snapshot' => ['calls' => 1], 'run_status' => 'running',
            'billing_status' => 'reserved', 'reserved_tenant_cost' => $quote['tenant'], 'reserved_user_price' => $quote['user'],
            'tenant_point_sn' => $no . '-reserve', 'user_point_sn' => $no . '-reserve',
        ]);
        PointService::reserveBusinessAmountsInCurrentTransaction($tenant, $user, $quote['tenant'], $quote['user'],
            $no . '-reserve', '爆款复刻台词识别预占', self::extra($log->toArray(), 'reserved'));
        return (int)$log['id'];
    }

    private static function settle(int $id, ?array $result, string $requestId): array
    {
        return Db::transaction(static function () use ($id, $result, $requestId) {
            $log = AiConsumptionLog::where('id', $id)->lock(true)->find();
            $task = AiAppTask::where('id', $log['app_task_id'])->lock(true)->find();
            if ($log['billing_status'] !== 'reserved') return $task['result_summary'];
            if ($result === null) {
                $log->save(['run_status' => 'needs_review', 'upstream_request_id' => $requestId, 'error_code' => 'stt_receipt_uncertain',
                    'error_message' => '台词识别结果或时间戳待核对', 'update_time' => time()]);
                $task->save(['status' => 'needs_review', 'update_time' => time()]);
                return ['status' => 'needs_review', 'task_id' => (int)$log['app_task_id']];
            }
            $tenant = (int)$log['tenant_id'];
            $user = (int)$log['user_id'];
            $cost = (float)$log['reserved_tenant_cost'];
            $price = (float)$log['reserved_user_price'];
            $ok = $result['status'] === 'done';
            $status = $ok ? 'success' : 'failed';
            $billing = $ok ? 'settled' : 'refunded';
            $extra = self::extra($log->toArray(), $billing);
            if ($ok) {
                PointService::settleReservedBusinessAmountsInCurrentTransaction($tenant, $user, $cost, $price,
                    $cost, $price, $log['consume_no'], '爆款复刻台词识别结算', $extra);
            } else {
                PointService::releaseReservedBusinessAmountsInCurrentTransaction($tenant, $user, $cost, $price,
                    $log['consume_no'] . '-release', '爆款复刻台词识别失败退回', $extra);
            }
            $fields = ['actual_tenant_cost' => $ok ? $cost : 0, 'actual_user_price' => $ok ? $price : 0,
                'finish_time' => time(), 'update_time' => time()];
            $log->save($fields + ['run_status' => $status, 'billing_status' => $billing, 'upstream_request_id' => $requestId,
                'response_summary' => ['status' => $result['status'], 'sentence_count' => count($result['sentences'] ?? [])]]);
            $task->save($fields + ['status' => $status, 'progress' => 100, 'result_summary' => $result]);
            return $result;
        });
    }
}
