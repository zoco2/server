<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\AiAppTask;
use RuntimeException;
use think\facade\Db;

/** One confirmed Seed batch. Only missing windows may be dispatched after the first answer. */
final class RemixSeedBatch
{
    /** The caller has locked the previous failed attempt for this exact owner/file/input key. */
    public static function resume(AiAppTask $prior, array $input): array
    {
        $previous = $prior['request_summary'];
        $result = $prior['result_summary'];
        if ($prior['status'] !== 'failed' || ($previous['engine'] ?? '') !== 'seed'
            || ($previous['model'] ?? '') !== $input['model']
            || ($previous['duration_ms'] ?? null) !== $input['duration_ms']
            || ($previous['shots'] ?? null) !== $input['shots']
            || empty($result['partial_items'])) return [];

        // Never inherit a raw provider response or a price/receipt from another attempt.
        return ['partial_items' => $result['partial_items'], 'resumed_from' => (int)$prior['id']]
            + array_intersect_key($result, ['role_aliases'=>true, 'subjects'=>true]);
    }

    /** Only a verified, earlier batch of this original can supply identity hints. */
    public static function context(AiAppTask $prior, array $input): array
    {
        $request = $prior['request_summary'];
        $result = $prior['result_summary'];
        $last = array_key_last($request['shots'] ?? []);
        if (($request['engine'] ?? '') !== 'seed' || ($request['model'] ?? '') !== $input['model']
            || ($request['duration_ms'] ?? null) !== $input['duration_ms'] || $last === null
            || $request['shots'][$last]['end'] > $input['shots'][0]['start']) return [];
        $items = $result['items'] ?? [];
        $aliases = $result['role_aliases'] ?? RemixSeedPromptClient::roleAliases(array_column($items, 'prompt'), [], []);
        if ($aliases && !isset($result['subjects'])) {
            foreach ($items as $i => $item) {
                $items[$i]['prompt'] = RemixSeedPromptClient::applyAliases($item['prompt'], $aliases);
            }
        }
        return ['subjects' => $result['subjects'] ?? RemixSeedPromptClient::subjects($items), 'role_aliases' => $aliases];
    }

    public static function run(AiAppTask $task, RemixSeedPromptClient $client, string $url, array $context = []): AiAppTask
    {
        $shots = $task['request_summary']['shots'];
        $saved = $task['result_summary'];
        $subjects = $context['subjects'] ?? $saved['subjects'] ?? [];
        $aliases = ($context['role_aliases'] ?? []) + ($saved['role_aliases'] ?? []);
        $ready = [];
        self::collect($ready, $shots, $saved['partial_items'] ?? []);
        $missing = array_diff_key($shots, $ready);
        $queue = $ready ? self::singles($missing) : [$shots];
        $calls = [];
        $total = null;
        $deadline = hrtime(true) + 180_000_000_000;
        while ($queue) {
            $windows = array_shift($queue);
            $timeout = (int)ceil(($deadline - hrtime(true)) / 1_000_000_000);
            try {
                $reply = $client->submit($url, [
                    'shots' => array_values($windows),
                    'subjects' => RemixSeedPromptClient::subjects($ready, $subjects),
                    'role_aliases' => $aliases,
                ], $timeout);
            } catch (\Throwable) {
                // Acceptance and upstream billing are indeterminate. Stop all subsequent calls.
                $reply = ['status' => 'unknown', 'result' => ['error_code' => 'transport_error']];
            }
            $data = $reply['result'];
            $aliases = $data['role_aliases'] ?? $aliases;
            $state = match ($reply['status']) {
                'success' => 'success',
                'failed' => 'failed',
                default => !empty($data['offline_rejection']) ? 'failed' : 'needs_review',
            };
            $receipt = array_intersect_key($data, array_flip([
                'model_hub_request_id', 'usage', 'finish_reason', 'error_code', 'missing_ids',
            ]));
            $units = $reply['usage_units'] ?? null;
            if (is_int($units)) $total = ($total ?? 0) + $units;
            $calls[] = $receipt + [
                'shot_ids' => array_map(static fn($i) => $i + 1, array_keys($windows)),
                'status' => $state, 'total_tokens' => $units,
            ];
            self::collect($ready, $windows, $data['items'] ?? $data['partial_items'] ?? []);
            $missing = array_diff_key($shots, $ready);
            // A completed, parseable answer proves which shots were omitted. For each such
            // window allow one isolated request, never another pass over the complete batch.
            $incomplete = $state === 'failed' && ($data['finish_reason'] ?? '') === 'stop'
                && ($data['error_code'] ?? '') === 'seed_invalid_result';
            if ($incomplete && count($windows) > 1) $queue = self::singles($missing);
            if ($state !== 'success' && !$incomplete) $queue = [];
            if ($queue && $deadline - hrtime(true) < 8_000_000_000) {
                $queue = [];
                $state = 'failed';
                $receipt['error_code'] = 'seed_recovery_deadline';
            }

            $status = $queue ? 'running' : ($state === 'needs_review' ? $state : ($missing ? 'failed' : 'success'));
            $summary = count($calls) === 1 ? $receipt : [];
            $summary['calls'] = $calls;
            $summary['total_tokens'] = $total;
            if ($aliases) $summary['role_aliases'] = $aliases;
            if (isset($saved['resumed_from'])) $summary['resumed_from'] = $saved['resumed_from'];
            ksort($ready);
            $known = RemixSeedPromptClient::subjects($ready, $subjects);
            if ($known) $summary['subjects'] = $known;
            if ($status === 'success') {
                $summary['items'] = array_values($ready);
            } else {
                $summary['missing_ids'] = array_map(static fn($i) => $i + 1, array_keys($missing));
                if ($ready) $summary['partial_items'] = array_values($ready);
                $summary['error_code'] = $receipt['error_code'] ?? 'seed_invalid_result';
            }
            $task = self::checkpoint($task, $status, $summary, count($ready), count($shots));
        }
        return $task;
    }

    private static function singles(array $missing): array
    {
        $singles = [];
        foreach ($missing as $i => $window) $singles[] = [$i => $window];
        return $singles;
    }

    /** Bind replies to the server's original millisecond ranges, never the order of arrival. */
    private static function collect(array &$ready, array $windows, array $items): void
    {
        foreach ($windows as $i => $window) {
            foreach ($items as $item) {
                if (($item['start'] ?? null) !== $window['start'] || ($item['end'] ?? null) !== $window['end']
                    || !is_string($item['prompt'] ?? null) || trim($item['prompt']) === '') continue;
                $ready[$i] ??= $window + ['prompt' => $item['prompt']];
            }
        }
    }

    /** Do not hold database locks while the gateway is processing video. */
    private static function checkpoint(AiAppTask $task, string $state, array $summary, int $done, int $count): AiAppTask
    {
        return Db::transaction(static function () use ($task, $state, $summary, $done, $count) {
            $current = AiAppTask::where([
                'id' => (int)$task['id'], 'tenant_id' => (int)$task['tenant_id'], 'user_id' => (int)$task['user_id'],
                'app_code' => 'viral_remix', 'action_code' => 'remix_describe',
            ])->lock(true)->find();
            if (!$current || $current['status'] !== 'running'
                || $current['request_summary']['attempt'] !== $task['request_summary']['attempt']) {
                throw new RuntimeException('反推任务已变更，请刷新后查看。');
            }
            $charged = $state === 'running' ? 0 : RemixSeedBilling::finish($current, $state);
            $current->save([
                'status' => $state, 'progress' => $state === 'running' ? max(1, intdiv($done * 100, $count)) : 100,
                'update_time' => time(), 'finish_time' => $state === 'running' ? 0 : time(),
                'actual_user_price' => $charged, 'actual_tenant_cost' => $charged, 'result_summary' => $summary,
            ]);
            return $current;
        });
    }
}
