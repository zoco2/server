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
        $engine = $body['engine'] ?? 'las';
        if (!in_array($engine, ['las', 'seed'], true)) {
            throw new InvalidArgumentException('请选择有效的反推方式。');
        }
        $seed = $engine === 'seed';
        $duration = $body['duration_ms'] ?? null;
        $shots = $body['shots'] ?? null;
        $profile = $body['prompt_profile'] ?? ($seed ? 'detailed' : 'general');
        $template = $body['output_template'] ?? '';
        if (!is_int($duration) || $duration <= 0 || $duration > 360000) {
            throw new InvalidArgumentException('反推原片时长需大于 0 秒且不超过 360 秒。');
        }
        $limit = $seed ? RemixSeedPromptClient::MAX_SHOTS : 24;
        if (!is_array($shots) || !array_is_list($shots) || !$shots || count($shots)>$limit
            || isset($body['source_video_url']) || isset($body['sheet'])) {
            throw new InvalidArgumentException("请使用已导入的原片，每次提交 1 至 {$limit} 个镜头。");
        }
        if (!in_array($profile, $seed ? ['detailed'] : ['general','beauty','home_textile'], true)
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
        if ($seed) {
            if ($end - $ranges[0]['start'] > 45000) {
                throw new InvalidArgumentException('每批反推的镜头范围不能超过 45 秒。');
            }
            // Seed uses a fixed server-side template. Edits to LAS-only settings must not trigger a new call.
            return ['engine'=>'seed', 'model'=>RemixSeedPromptClient::MODEL, 'duration_ms'=>$duration,
                'shots'=>$ranges, 'prompt_profile'=>$profile];
        }
        // Keep the exact input shape and field order for existing LAS idempotency keys.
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

    private static function batchKey(array $scope, array $input): string
    {
        return sha1(json_encode([$scope, $input], JSON_THROW_ON_ERROR));
    }

    /** Bind the quote to the complete ordered plan without changing historical batch cache keys. */
    private static function seedPlan(array $scope, array $input, array $body): array
    {
        $batches = $body['seed_batches'] ?? [$input['shots']];
        if (!is_array($batches) || !array_is_list($batches) || !$batches || count($batches) > 360) {
            throw new InvalidArgumentException('请重新确认轻量版分镜计划。');
        }
        $keys = [];
        $end = 0;
        $index = null;
        foreach ($batches as $i => $shots) {
            $batch = self::input(['shots'=>$shots] + $input);
            $ranges = $batch['shots'];
            if ($ranges[0]['start'] < $end) {
                throw new InvalidArgumentException('请按时间顺序提交互不重叠的分镜批次。');
            }
            $end = $ranges[array_key_last($ranges)]['end'];
            if ($ranges === $input['shots']) $index = $i;
            $keys[] = self::batchKey($scope, $batch);
        }
        if ($index === null) throw new InvalidArgumentException('当前批次与轻量版分镜计划不匹配。');
        return ['id'=>hash('sha256', implode('', $keys)), 'earlier'=>array_slice($keys, 0, $index)];
    }

    private static function existing(?AiAppTask $task, bool $reconcile = false): ?array
    {
        if (!$task || $task['status'] === 'failed') return null;
        $result = $task['result_summary'];
        $seed = ($task['request_summary']['engine'] ?? '') === 'seed';
        $extra = $seed ? ['engine'=>'seed'] : [];
        if (isset($result['items'])) {
            $items = $result['items'];
            if ($seed) {
                $extra['charged_fen'] = (float)($task['actual_user_price'] ?? 0);
                if (!empty($result['role_aliases'])) $extra['role_aliases'] = $result['role_aliases'];
                // Old tasks may contain a second script. Only return the original detailed one.
                $items = array_map(static fn($item) => array_intersect_key($item, ['start'=>1,'end'=>1,'prompt'=>1]), $items);
            } elseif (!empty($task['request_summary']['model_hub_call_id'])) {
                $extra = RemixLasBilling::receipt($task, $reconcile);
            }
            $tokens = $extra['total_tokens'] ?? $result['total_tokens'] ?? null;
            // A manually approved amount cannot turn a partial LAS count into the full usage.
            if (!$seed && ($result['usage_complete'] ?? true) === false) {
                $tokens = null;
                $extra['usage_complete'] = false;
            }
            return ['status'=>'done', 'items'=>$items, 'total_tokens'=>$tokens,
                'task_id'=>(int)$task['id'], 'normalize_available'=>true] + $extra;
        }
        if ($task['status'] === 'needs_review'
            || (empty($result['receipt']) && time() - (int)$task->getData('update_time') > ($seed ? 210 : 90))) {
            throw new InvalidArgumentException('分镜反推状态待核对，请稍后刷新或联系管理员，避免重复提交。');
        }
        return ['status'=>'pending', 'task_id'=>(int)$task['id']] + $extra;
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
        $key = $scope + ['idempotency_key'=>self::batchKey($scope, $input)];
        $prior = AiAppTask::where($key)->find();
        if ($cached = self::existing($prior)) return $cached;
        $seed = ($input['engine'] ?? '') === 'seed';
        if ($seed && (trim((string)($source['uri'] ?? '')) === ''
            || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', trim($source['uri'])))) {
            throw new InvalidArgumentException('请使用已导入的原片。');
        }
        $url = self::videoUrl($source);
        $hub = $seed ? RemixSeedPromptClient::configured() : RemixPromptClient::configured();
        $plan = $seed ? self::seedPlan($scope, $input, $body) : null;
        $pricing = $seed ? RemixSeedBilling::pricing($scope, $plan, false) : $hub->pricing(count($input['shots']));
        if (!$submit) {
            return ['status'=>'ready', 'reserved_fen'=>$pricing['reserved_fen'],
                'quote_key'=>self::token($key, $pricing, $prior)]
                + ($seed ? ['engine'=>'seed', 'seed_wallet_version'=>$pricing['wallet_version']] : []);
        }
        // Older tabs advertised platform-funded analysis. Require explicit reconfirmation.
        if (($body['wallet_version'] ?? null) !== $pricing['wallet_version']) {
            if ($seed) throw new InvalidArgumentException('轻量版提示词每次反推扣 1 算力，请刷新页面并确认最新报价。');
            throw new InvalidArgumentException('LAS 已改为从个人算力预占，请刷新页面并确认最新报价。');
        }
        $context = [];
        $previous = $body['previous_seed_task_id'] ?? null;
        if ($seed && is_int($previous) && $previous > 0 && $input['shots'][0]['start'] > 0) {
            $earlier = AiAppTask::where($scope + ['id'=>$previous, 'status'=>'success'])->find();
            if ($earlier) $context = RemixSeedBatch::context($earlier, $input);
        }
        $attempt = bin2hex(random_bytes(16));
        $task = Db::transaction(static function () use ($scope, $key, $input, $body, $pricing, $attempt, $seed, $plan) {
            self::source($scope, true);
            $prior = AiAppTask::where($key)->lock(true)->find();
            if ($cached = self::existing($prior)) return $cached;
            if ($seed) $pricing = RemixSeedBilling::pricing($scope, $plan, true);
            if (!is_string($body['quote_key'] ?? null) || !hash_equals(self::token($key, $pricing, $prior), $body['quote_key'])) {
                throw new InvalidArgumentException('分镜输入或预留金额已变化，请重新确认。');
            }
            $fields = ['status'=>'running', 'progress'=>1, 'update_time'=>time(), 'finish_time'=>0,
                'request_summary'=>$input + ['attempt'=>$attempt, 'reserved_fen'=>$pricing['reserved_fen']],
                'result_summary'=>[]];
            if ($prior) {
                if ($seed) $fields['result_summary'] = RemixSeedBatch::resume($prior, $input);
                // Preserve the failed receipt for bill review. Late polls must not touch the retry.
                $prior->save(['idempotency_key'=>sha1('closed:'.$prior['task_no'])]);
            }
            $task = AiAppTask::create($fields + $key + [
                'task_no'=>'RMS'.bin2hex(random_bytes(12)),
                'estimated_tenant_cost'=>$pricing['reserved_fen'], 'estimated_user_price'=>$pricing['reserved_fen'],
                'create_time'=>time(),
            ]);
            if (!$seed) RemixLasBilling::reserve($task, $pricing);
            elseif ($pricing['reserved_fen'] > 0) RemixSeedBilling::reserve($task, $pricing);
            return $task;
        });
        if (is_array($task)) return $task;
        if ($seed) {
            $task = RemixSeedBatch::run($task, $hub, $url, $context);
            return self::existing($task) ?? throw new InvalidArgumentException(self::seedError($task['result_summary']));
        }
        try {
            $reply = $hub->submit('las-'.$attempt, $url, $input);
        } catch (InvalidArgumentException $e) {
            RemixLasBilling::bind($task, null);
            throw $e;
        } catch (\Throwable) {
            throw new InvalidArgumentException('暂未收到 LAS 回执，已保留预占并安排后台核对，请勿重复提交。');
        }
        RemixLasBilling::bind($task, $reply['id']);
        return self::result($task, $reply);
    }

    public static function status(int $tenant, int $user, int $file, int $id): array
    {
        $scope = self::owner($tenant, $user, $file);
        self::source($scope);
        $task = AiAppTask::where($scope + ['id'=>$id])->find();
        $seed = ($task['request_summary']['engine'] ?? '') === 'seed';
        if (!$task || ($task['request_summary']['model'] ?? '') !== ($seed ? RemixSeedPromptClient::MODEL : RemixPromptClient::MODEL)) {
            throw new InvalidArgumentException('未找到对应的分镜反推任务。');
        }
        $cached = self::existing($task);
        if (!$cached) {
            throw new InvalidArgumentException($seed
                ? self::seedError($task['result_summary'])
                : '分镜反推失败，请检查原片或调整分镜后重试。');
        }
        $receipt = $task['result_summary']['receipt'] ?? '';
        if ($seed || !$receipt || $cached['status'] === 'done') return $cached;
        return self::result($task, RemixPromptClient::configured()->poll($receipt));
    }

    private static function seedError(array $summary): string
    {
        $code = $summary['error_code'] ?? '';
        $kept = count($summary['partial_items'] ?? []);
        $missing = implode('、', $summary['missing_ids'] ?? []);
        if ($kept && $missing !== '') {
            return "本批已保存 {$kept} 个镜头，第 {$missing} 个镜头尚未完成。重新确认报价后只补缺失镜头。";
        }
        return match ($code) {
            'seed_truncated' => 'Seed 输出达到长度上限，分镜脚本被截断。请缩短原片或分批反推。',
            'seed_invalid_json' => 'Seed 返回的脚本格式有误，无法解析，请重新反推。',
            'seed_invalid_result' => $missing === '' ? 'Seed 未返回完整的分镜提示词，请重新反推。'
                : "Seed 未返回本批第 {$missing} 个镜头的有效提示词，请重新反推。",
            'seed_recovery_deadline' => '分镜补全时间不足，请重新反推。',
            'offline_mode' => '反推服务暂未开启，请联系管理员。',
            default => '反推失败，请检查原片或稍后重试。',
        };
    }

    private static function result(AiAppTask $task, array $reply): array
    {
        if ($reply['status'] === 'unknown') {
            if (!empty($task['request_summary']['model_hub_call_id']) && RemixLasBilling::markUnknown($task)) {
                throw new InvalidArgumentException('本次反推账单已核对，未取得分镜脚本，可重新报价后重试。');
            }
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
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $tokens = $usage['total_tokens'] ?? null;
        $summary = ['receipt'=>$reply['id'], 'items'=>$shots,
            'total_tokens'=>is_int($tokens) && $tokens >= 0 ? $tokens : null];
        if (array_key_exists('complete', $usage) && $usage['complete'] !== true) {
            $summary['usage_complete'] = false;
            $summary['total_tokens'] = null;
        }
        $task->save(['status'=>'success', 'progress'=>100, 'update_time'=>time(), 'finish_time'=>time(),
            'result_summary'=>$summary]);
        return self::existing($task, true);
    }
}
