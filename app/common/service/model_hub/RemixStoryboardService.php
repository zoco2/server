<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\FileEnum;
use app\common\model\ai\AiAppTask;
use app\common\service\FileService;
use InvalidArgumentException;
use think\facade\Db;

final class RemixStoryboardService
{
    private static function input(array $body): array
    {
        $duration = $body['duration_ms'] ?? null;
        $shots = $body['shots'] ?? null;
        $profile = $body['prompt_profile'] ?? 'general';
        $template = $body['output_template'] ?? '';
        if (!is_int($duration) || $duration <= 0 || $duration > 360000) {
            throw new InvalidArgumentException('反推原片时长需大于 0 秒且不超过 360 秒。');
        }
        if (!is_array($shots) || !array_is_list($shots) || !$shots || count($shots)>24
            || isset($body['source_video_url']) || isset($body['sheet'])) {
            throw new InvalidArgumentException('请使用已导入的原片，每次提交 1 至 24 个镜头。');
        }
        if (!in_array($profile, ['general','beauty','home_textile'], true)
            || !is_string($template) || mb_strlen($template)>8000) {
            throw new InvalidArgumentException('请选择有效场景，输出要求最多 8000 字。');
        }
        $end = 0;
        $ranges = [];
        foreach ($shots as $shot) {
            if (!is_int($shot['start'] ?? null) || !is_int($shot['end'] ?? null)
                || $shot['start'] < $end || $shot['end'] > $duration || $shot['end'] <= $shot['start']
                || $shot['end'] - $shot['start'] > 45000) {
                throw new InvalidArgumentException('请按时间顺序提交原片内互不重叠的镜头，单镜最长 45 秒。');
            }
            $end = $shot['end'];
            $ranges[] = ['start'=>$shot['start'], 'end'=>$end];
        }
        if ($duration <= 45000 && (count($ranges) !== 1 || $ranges[0]['start'] !== 0 || $end !== $duration)) {
            throw new InvalidArgumentException('45 秒以内的原片请按整段反推。');
        }
        return ['model'=>RemixPromptClient::MODEL, 'shots'=>$ranges,
            'prompt_profile'=>$profile, 'output_template'=>trim($template)];
    }

    private static function owner(int $tenant, int $user, int $file): array
    {
        return ['tenant_id'=>$tenant, 'user_id'=>$user, 'app_code'=>'viral_remix',
            'action_code'=>'remix_describe', 'business_table'=>'tenant_file', 'business_id'=>$file];
    }

    private static function source(array $scope, bool $lock = false): array
    {
        $query = Db::name('tenant_file')->where(['id'=>$scope['business_id'], 'tenant_id'=>$scope['tenant_id'],
            'source_id'=>$scope['user_id'], 'source'=>FileEnum::SOURCE_USER, 'type'=>FileEnum::VIDEO_TYPE])
            ->whereRaw('(delete_time IS NULL OR delete_time = 0)');
        if ($lock) $query->lock(true);
        $file = $query->find();
        if (!$file) throw new InvalidArgumentException('原片不存在或已移除，请重新导入');
        return $file;
    }

    public static function ownedVideo(int $tenant, int $user, int $file, bool $lock = false): array
    {
        return self::source(self::owner($tenant, $user, $file), $lock);
    }

    public static function videoUrl(array $file): string
    {
        if (($file['storage_engine'] ?? '') !== 'local') {
            $url = FileService::getFileUrlByStorage((string)$file['uri'], (string)$file['storage_scope'],
                (string)$file['storage_engine'], (string)$file['storage_domain'], 3600);
            $parts = parse_url($url);
            if (($parts['scheme'] ?? '') === 'https' && str_contains($parts['host'] ?? '', '.')
                && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])) return $url;
        }
        throw new InvalidArgumentException('原片尚未上传到云端存储，请重新导入视频后再试。');
    }

    private static function token(array $key, array $pricing, ?AiAppTask $task): string
    {
        return hash('sha256', json_encode([$key, $pricing, $task['request_summary']['attempt'] ?? ''], JSON_THROW_ON_ERROR));
    }

    private static function existing(?AiAppTask $task): ?array
    {
        if (!$task || $task['status'] === 'failed') return null;
        $result = $task['result_summary'];
        if (isset($result['items'])) {
            return ['status'=>'done', 'items'=>$result['items'], 'total_tokens'=>$result['total_tokens'] ?? null];
        }
        if (empty($result['receipt']) && time() - (int)$task->getData('update_time') > 90) {
            throw new InvalidArgumentException('分镜反推状态待核对，请稍后刷新或联系管理员，避免重复提交。');
        }
        return ['status'=>'pending', 'task_id'=>(int)$task['id']];
    }

    public static function quote(int $tenant, int $user, int $file, array $body): array
    {
        return self::prepare($tenant, $user, $file, $body, false);
    }

    public static function describe(int $tenant, int $user, int $file, array $body): array
    {
        return self::prepare($tenant, $user, $file, $body, true);
    }

    private static function prepare(int $tenant, int $user, int $file, array $body, bool $submit): array
    {
        $input = self::input($body);
        $scope = self::owner($tenant, $user, $file);
        $source = self::source($scope);
        $key = $scope + ['idempotency_key'=>sha1(json_encode([$scope, $input], JSON_THROW_ON_ERROR))];
        $prior = AiAppTask::where($key)->find();
        if ($cached = self::existing($prior)) return $cached;
        $url = self::videoUrl($source);
        $hub = RemixPromptClient::configured();
        $pricing = $hub->pricing();
        if (!$submit) {
            return ['status'=>'ready', 'reserved_fen'=>$pricing['reserved_fen'],
                'quote_key'=>self::token($key, $pricing, $prior)];
        }
        $attempt = bin2hex(random_bytes(16));
        $task = Db::transaction(static function () use ($scope, $key, $input, $body, $pricing, $attempt) {
            self::source($scope, true);
            $prior = AiAppTask::where($key)->lock(true)->find();
            if ($cached = self::existing($prior)) return $cached;
            if (!is_string($body['quote_key'] ?? null) || !hash_equals(self::token($key, $pricing, $prior), $body['quote_key'])) {
                throw new InvalidArgumentException('分镜输入或预留金额已变化，请重新确认。');
            }
            $fields = ['status'=>'running', 'progress'=>1, 'update_time'=>time(), 'finish_time'=>0,
                'request_summary'=>$input + ['attempt'=>$attempt, 'reserved_fen'=>$pricing['reserved_fen']],
                'result_summary'=>[]];
            if ($prior) {
                // Preserve the failed receipt for bill review. Late polls must not touch the retry.
                $prior->save(['idempotency_key'=>sha1('closed:'.$prior['task_no'])]);
            }
            return AiAppTask::create($fields + $key + [
                'task_no'=>'RMS'.bin2hex(random_bytes(12)),
                'estimated_tenant_cost'=>0, 'estimated_user_price'=>0, 'create_time'=>time(),
            ]);
        });
        if (is_array($task)) return $task;
        try {
            $reply = $hub->submit('las-'.$attempt, $url, $input);
        } catch (InvalidArgumentException $e) {
            $task->save(['status'=>'failed', 'finish_time'=>time(), 'update_time'=>time()]);
            throw $e;
        } catch (\Throwable) {
            throw new InvalidArgumentException('暂未收到分镜反推回执，请稍后按相同设置查询，避免重复提交。');
        }
        $task->save(['result_summary'=>['receipt'=>$reply['id']], 'update_time'=>time()]);
        return self::result($task, $reply);
    }

    public static function status(int $tenant, int $user, int $file, int $id): array
    {
        $scope = self::owner($tenant, $user, $file);
        self::source($scope);
        $task = AiAppTask::where($scope + ['id'=>$id])->find();
        if (!$task || ($task['request_summary']['model'] ?? '') !== RemixPromptClient::MODEL) {
            throw new InvalidArgumentException('未找到对应的分镜反推任务。');
        }
        $cached = self::existing($task);
        if (!$cached) throw new InvalidArgumentException('分镜反推失败，请检查原片或调整分镜后重试。');
        $receipt = $task['result_summary']['receipt'] ?? '';
        if (!$receipt || $cached['status'] === 'done') return $cached;
        return self::result($task, RemixPromptClient::configured()->poll($receipt));
    }

    private static function result(AiAppTask $task, array $reply): array
    {
        if ($reply['status'] === 'unknown') {
            throw new InvalidArgumentException('分镜反推结果待核对，请稍后刷新，暂勿重复提交。');
        }
        if ($reply['status'] === 'failed') {
            $task->save(['status'=>'failed', 'finish_time'=>time(), 'update_time'=>time()]);
            throw new InvalidArgumentException('分镜反推失败，请检查原片和分镜时间后重试。');
        }
        if ($reply['status'] !== 'completed') return self::existing($task);
        $data = $reply['data'] ?? [];
        $shots = $task['request_summary']['shots'];
        $prompts = array_column($data['items'] ?? [], 'prompt', 'segment_id');
        if (count($prompts) !== count($shots) || count($data['items']) !== count($shots)) {
            throw new InvalidArgumentException('返回的分镜数量不符，请稍后重试。');
        }
        foreach ($shots as $i=>$shot) {
            $prompt = $prompts[RemixPromptClient::segmentId($shot)] ?? '';
            if (!is_string($prompt) || trim($prompt) === '') throw new InvalidArgumentException('返回的分镜提示词不完整，请重试。');
            $shots[$i]['prompt'] = trim($prompt);
        }
        $tokens = $data['usage']['total_tokens'] ?? null;
        $task->save(['status'=>'success', 'progress'=>100, 'update_time'=>time(), 'finish_time'=>time(),
            'result_summary'=>['receipt'=>$reply['id'], 'items'=>$shots, 'total_tokens'=>is_int($tokens) ? $tokens : null]]);
        return self::existing($task);
    }
}
