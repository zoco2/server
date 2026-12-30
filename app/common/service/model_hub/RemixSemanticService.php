<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\AiAppTask;
use InvalidArgumentException;
use think\facade\Db;

/** One platform-funded text pass for an ordered set of completed storyboard batches. */
final class RemixSemanticService
{
    private const MAX_BATCHES = 128;
    private const MAX_SHOTS = 360;
    private const FALLBACK = ['status' => 'fallback', 'mapping' => [], 'points' => 0];

    public static function normalize(int $tenant, int $user, array $body): array
    {
        $file = $body['file_id'] ?? null;
        $ids = $body['task_ids'] ?? null;
        if (array_diff(array_keys($body), ['tenant_id', 'owner_id', 'file_id', 'task_ids'])
            || !is_int($file) || $file < 1 || !is_array($ids) || !array_is_list($ids)
            || !$ids || count($ids) > self::MAX_BATCHES) {
            throw new InvalidArgumentException('请提交原片及已完成的反推任务编号。');
        }
        $seen = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || isset($seen[$id])) {
                throw new InvalidArgumentException('请按原片顺序提交不重复的反推任务编号。');
            }
            $seen[$id] = true;
        }

        $scope = [
            'tenant_id' => $tenant, 'user_id' => $user, 'app_code' => 'viral_remix',
            'business_table' => 'tenant_file', 'business_id' => $file,
        ];
        $owner = $scope + ['action_code' => 'remix_story_normalize'];
        $owner['idempotency_key'] = hash('sha256', json_encode([$owner, $ids], JSON_THROW_ON_ERROR));
        $claim = Db::transaction(static function () use ($tenant, $user, $file, $scope, $owner, $ids) {
            // Serialise even the first claim, before a row for this group exists.
            $source = RemixStoryboardService::ownedVideo($tenant, $user, $file, true);
            $uri = trim((string)($source['uri'] ?? ''));
            if ($uri === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $uri)
                || ($source['storage_engine'] ?? 'local') === 'local') {
                return self::FALLBACK;
            }
            $items = self::items($scope, $ids);
            $task = AiAppTask::where($owner)->lock(true)->find();
            $now = time();
            $refused = $task && $task['status'] === 'failed' && ($task['result_summary']['offline_rejection'] ?? false) === true;
            if ($task && !$refused) {
                if ($task['status'] === 'running'
                    && $now - (int)$task->getData('update_time') < RemixSemanticClient::TIMEOUT_SECONDS + 15) {
                    return ['status' => 'pending', 'mapping' => [], 'points' => 0];
                }
                return self::response($task['status'], $task['result_summary']);
            }
            $running = [
                'status' => 'running', 'progress' => 1, 'result_summary' => [], 'update_time' => $now, 'finish_time' => 0,
            ];
            if ($task) {
                // A confirmed local rejection was never dispatched. Claim the same row on a later request.
                if (!$task->save($running)) return self::FALLBACK;
            } else {
                $task = AiAppTask::create($owner + $running + [
                    'task_no' => 'RMSEM' . bin2hex(random_bytes(12)), 'create_time' => $now,
                    'request_summary' => ['model' => RemixSeedPromptClient::MODEL, 'task_ids' => $ids],
                    'estimated_user_price' => 0, 'estimated_tenant_cost' => 0,
                ]);
            }
            return ['id' => (int)$task['id'], 'items' => $items];
        });
        if (isset($claim['status'])) return $claim;

        // No locks during inference. Keep only the validated mapping and metering evidence.
        $status = 'needs_review';
        $result = [];
        try {
            $receipt = RemixSemanticClient::normalize($claim['items']);
            $data = $receipt['result'];
            $result = array_intersect_key($data, array_flip(['model_hub_request_id', 'finish_reason', 'error_code']));
            $result['usage_units'] = $receipt['usage_units'] ?? null;
            if ($receipt['status'] === 'success' && is_array($data['mapping'] ?? null) && array_is_list($data['mapping'])) {
                $status = 'success';
                $result['mapping'] = $data['mapping'];
            } elseif (!empty($data['offline_rejection']) && ($data['error_code'] ?? '') === 'offline_mode'
                && ($data['model_hub_request_id'] ?? null) === '' && $result['usage_units'] === null) {
                $result['offline_rejection'] = true;
                $status = 'failed';
            } elseif ($receipt['status'] !== 'unknown') {
                $status = 'failed';
            }
        } catch (\Throwable $error) {
            // A timeout may have incurred usage. Never resubmit this group.
            $result['error_type'] = get_class($error);
        }
        return Db::transaction(static function () use ($owner, $claim, $status, $result) {
            $task = AiAppTask::where($owner + ['id' => $claim['id']])->lock(true)->find();
            if (!$task || $task['status'] !== 'running') return self::FALLBACK;
            $saved = $task->save([
                'status' => $status, 'progress' => 100, 'result_summary' => $result,
                'actual_user_price' => 0, 'actual_tenant_cost' => 0, 'finish_time' => time(), 'update_time' => time(),
            ]);
            return $saved ? self::response($status, $result) : self::FALLBACK;
        });
    }

    private static function response(string $status, array $result): array
    {
        return $status === 'success' && is_array($result['mapping'] ?? null)
            ? ['status' => 'done', 'mapping' => $result['mapping'], 'points' => 0]
            : self::FALLBACK;
    }

    /** Collect only the original prompts. Locked segments can leave gaps in the timeline. */
    private static function items(array $scope, array $ids): array
    {
        $tasks = AiAppTask::where($scope + ['action_code' => 'remix_describe', 'status' => 'success'])
            ->whereIn('id', $ids)->select();
        $byId = [];
        foreach ($tasks as $task) $byId[(int)$task['id']] = $task;
        $items = [];
        $engine = $duration = null;
        $last = 0;
        foreach ($ids as $id) {
            $task = $byId[$id] ?? null;
            if (!$task) throw new InvalidArgumentException('未找到已完成的原片反推任务。');
            $request = $task['request_summary'];
            $engine ??= $request['engine'] ?? 'las';
            $seed = $engine === 'seed';
            $duration ??= $seed ? ($request['duration_ms'] ?? null) : 360000;
            $shots = $request['shots'] ?? null;
            $batch = $task['result_summary']['items'] ?? null;
            if (!in_array($engine, ['seed', 'las'], true) || ($request['engine'] ?? 'las') !== $engine
                || ($request['model'] ?? null) !== ($seed ? RemixSeedPromptClient::MODEL : RemixPromptClient::MODEL)
                || !is_int($duration) || $duration < 1 || $duration > 360000
                || ($seed && ($request['duration_ms'] ?? null) !== $duration)
                || !is_array($shots) || !array_is_list($shots) || !$shots
                || count($shots) > ($seed ? RemixSeedPromptClient::MAX_SHOTS : 24)
                || !is_array($batch) || !array_is_list($batch) || count($batch) !== count($shots)
                || count($items) + count($batch) > self::MAX_SHOTS) {
                throw new InvalidArgumentException('请提交同一原片、同一引擎的完整反推结果。');
            }
            foreach ($batch as $i => $item) {
                $start = $item['start'] ?? null;
                $end = $item['end'] ?? null;
                $prompt = $item['prompt'] ?? null;
                if (!is_int($start) || !is_int($end) || $start < $last || $end <= $start || $end > $duration
                    || $end - $start > 45000 || $start !== ($shots[$i]['start'] ?? null)
                    || $end !== ($shots[$i]['end'] ?? null) || !is_string($prompt) || trim($prompt) === '') {
                    throw new InvalidArgumentException('反推镜头不完整或时间重叠，请按原片顺序提交。');
                }
                $items[] = compact('start', 'end', 'prompt');
                $last = $end;
            }
        }
        return $items;
    }
}
