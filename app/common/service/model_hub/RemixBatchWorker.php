<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\AdminTerminalEnum;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\smart_edit\VideoEditService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 每批最多同时有三笔异步视频单。尾帧只依赖紧邻的上一段，失败不会中止其他场景。
 * 先持久化真实尾帧和派单凭证，再使用固定的 Model Hub 请求号，支持中途重启。
 */
final class RemixBatchWorker
{
    private const CONCURRENCY = 3;
    private const MAX_SUBMIT_ATTEMPTS = 3;
    private const CLAIM_SECONDS = 360;
    private const MERGE_SECONDS = 1800;

    private function __construct(
        private readonly int $id,
        private readonly int $tenant,
        private readonly int $user,
        private readonly string $requestId,
        private readonly array $plan,
        private array $progress,
        private string $lease
    ) {}

    public static function work(): bool
    {
        $env = RemixBatchService::environment();
        $now = time();
        $table = RemixBatchService::TABLE;
        static $sweepAt = 0;
        if ($now >= $sweepAt) {
            Db::name($table)->where(['environment' => $env, 'status' => 'quoted'])
                ->where('next_tick', '<=', $now)->delete();
            $sweepAt = $now + 300;
        }
        $job = Db::name($table)->where('environment', $env)
            ->whereIn('status', ['queued', 'running', 'merging'])->where('next_tick', '<=', $now)
            ->order('next_tick')->order('id')->find();
        if (!$job) return false;

        $lease = bin2hex(random_bytes(16));
        if (!Db::name($table)->where([
            'id' => $job['id'], 'status' => $job['status'], 'next_tick' => $job['next_tick'], 'lease' => $job['lease'],
        ])->update([
            'lease' => $lease, 'next_tick' => $now + self::CLAIM_SECONDS, 'update_time' => $now,
            'status' => $job['status'] === 'queued' ? 'running' : $job['status'],
        ])) return false;

        $batch = new self(
            (int)$job['id'], (int)$job['tenant_id'], (int)$job['user_id'], $job['request_id'],
            json_decode($job['plan'], true, 512, JSON_THROW_ON_ERROR),
            json_decode($job['progress'], true, 512, JSON_THROW_ON_ERROR), $lease
        );
        $request = request();
        $before = [$request->tenantId ?? null, $request->source ?? null, $request->userId ?? null];
        try {
            $request->tenantId = $batch->tenant;
            $request->source = AdminTerminalEnum::USER;
            $request->userId = $batch->user;
            if ($job['status'] === 'merging') {
                $batch->merge();
            } else {
                $batch->advance();
            }
        } finally {
            [$request->tenantId, $request->source, $request->userId] = $before;
        }
        return true;
    }

    /** 更换令牌使写入总会修改一行。旧进程超时后不得覆盖新进度或继续派单。 */
    private function save(string $status, int $hold = 0): void
    {
        $next = $hold ? bin2hex(random_bytes(16)) : '';
        $delay = $status === 'merging' && !$this->progress['merge_id'] ? 0 : 4;
        $updated = Db::name(RemixBatchService::TABLE)->where(['id' => $this->id, 'lease' => $this->lease])
            ->update([
                'status' => $status, 'progress' => json_encode($this->progress, JSON_THROW_ON_ERROR),
                'lease' => $next, 'next_tick' => time() + ($hold ?: $delay), 'update_time' => time(),
            ]);
        if (!$updated) throw new RuntimeException('分镜任务已由其他进程接管');
        $this->lease = $next;
    }

    private function advance(): void
    {
        $parts = &$this->progress['parts'];
        $running = 0;
        foreach ($parts as $i => $part) {
            if ($part['status'] !== 'running') continue;
            $this->sync($i);
            if ($parts[$i]['status'] === 'running') $running++;
        }

        foreach ($parts as $i => $part) {
            if ($part['status'] !== 'waiting') continue;
            $spec = $this->plan['parts'][$i];
            if ($spec['tail']) {
                $previous = $parts[$i - 1];
                if (in_array($previous['status'], ['failed', 'blocked'], true)) {
                    $parts[$i]['status'] = 'blocked';
                    $parts[$i]['error'] = '上一段生成失败，尚未提交此段';
                }
                if ($previous['status'] !== 'success') continue;
            }
            if ($running >= self::CONCURRENCY) continue;

            try {
                $parts[$i]['quote_key'] = $spec['tail'] ? $this->prepareTail($i) : $spec['price']['quote_key'];
            } catch (Throwable $e) {
                $parts[$i]['status'] = 'failed';
                $parts[$i]['error'] = $this->message($e, '无法提取或核价上一段的尾帧，请重试此段');
                continue;
            }
            $parts[$i]['status'] = 'running';
            $parts[$i]['started'] = time();
            $this->sync($i);
            if ($parts[$i]['status'] === 'running') $running++;
        }

        $states = array_column($parts, 'status');
        $this->progress['error'] = '';
        if (array_intersect($states, ['running', 'waiting'])) {
            foreach ($parts as $i => $part) {
                if ($part['error'] === '') continue;
                $this->progress['error'] = '第 ' . ($i + 1) . ' 段，' . $part['error'];
                break;
            }
            $this->save('running');
        } elseif (in_array('failed', $states, true)) {
            $index = array_search('failed', $states, true);
            $this->progress['error'] = '第 ' . ($index + 1) . ' 段，' . $parts[$index]['error'];
            $this->save('failed');
        } else {
            $this->save('merging');
        }
    }

    private function options(int $index): array
    {
        $options = $this->plan['parts'][$index]['options'];
        $tailId = $this->progress['parts'][$index]['tail_id'];
        if ($tailId !== null) {
            $options['reference_file_ids'][] = $tailId;
            return CanvasVideoService::options($options);
        }
        return $options;
    }

    private function prepareTail(int $i): string
    {
        $spec = $this->plan['parts'][$i];
        $previous = $this->progress['parts'][$i - 1]['task_id'];
        $tail = RemixBatchMedia::tail($this->tenant, $this->user, $previous);
        if ($tail < 1) throw new InvalidArgumentException('无法提取已生成视频的尾帧');
        $this->progress['parts'][$i]['tail_id'] = $tail;
        $live = CanvasVideoService::quote($this->user, RemixBatchService::TARGET, $this->options($i), $spec['seconds']);
        if ((float)$live['reserved_points'] > (float)$spec['price']['reserved_points']
            || (float)($live['estimated_points'] ?? $live['reserved_points']) > (float)$spec['price']['estimated_points']) {
            throw new InvalidArgumentException('尾帧加入后报价已上调，请重新确认费用');
        }
        return $live['quote_key'];
    }

    private function sync(int $i): void
    {
        $part = &$this->progress['parts'][$i];
        $target = RemixBatchService::TARGET;
        $submit = !$part['task_id'] && ($part['attempts'] ?? 0) < self::MAX_SUBMIT_ATTEMPTS;
        if ($submit) {
            $part['attempts'] = ($part['attempts'] ?? 0) + 1;
            $this->save('running', self::CLAIM_SECONDS);
        }
        try {
            if (!$part['task_id']) {
                // 中断时即使没写回 task_id，submit 也会先查相同调用号，不重复预占或派单。
                $receipt = [
                    'quote_key' => $part['quote_key'], 'request_id' => 'remix:' . $this->requestId . ':' . $i,
                ];
                $call = $submit
                    ? CanvasVideoService::submit($this->user, $target, $this->options($i), $receipt, remixVideo: true)
                    : CanvasVideoService::findSubmitted($this->user, $target, $this->options($i), $receipt);
                if ($call === null) {
                    throw new InvalidArgumentException('多次提交后仍未建单，请检查模型服务后重试');
                }
            } else {
                $call = ModelHubVideoService::refresh(CanvasVideoService::ownedCall($part['task_id'], $this->user, $target));
            }
            $view = CanvasVideoService::describe($call);
            $part['task_id'] = $view['task_id'];
            $part['error'] = '';
            if ($view['content_available']) {
                $part['status'] = 'success';
            } elseif ($view['status'] === 'refunded') {
                $part['status'] = 'failed';
                $part['error'] = ($view['reason'] ?? '') === 'offline_mode'
                    ? '网关未开放视频生成，已退回该段预占费用'
                    : '生成失败，已退回该段预占费用';
            } elseif ($view['status'] === 'needs_review') {
                $part['error'] = '等待 Model Hub 核对受理和结算状态，请勿重复提交';
            } elseif (time() - ($part['started'] ?? time()) >= 1800) {
                $part['error'] = '已提交超过 30 分钟，正在追踪原任务，请勿重复提交';
            }
        } catch (Throwable $e) {
            if ($e instanceof InvalidArgumentException || str_contains($e->getMessage(), '不足，请')) {
                $part['status'] = 'failed';
            }
            $part['error'] = $this->message($e, $submit
                ? '尚未获得任务编号，将用原请求号核对（第 ' . $part['attempts'] . ' 次）'
                : '暂时无法核对生成状态，正在查询原任务，请勿重复提交');
        }
    }

    private function merge(): void
    {
        $state = &$this->progress;
        $reference = 'viral-remix:merge:' . $this->requestId;
        if (!$state['merge_id']) {
            $state['merge_started'] ??= time();
            $this->save('merging', self::MERGE_SECONDS);
        }
        try {
            if ($state['merge_id']) {
                $edit = VideoEditService::status($this->tenant, $this->user, $state['merge_id']);
            } else {
                $clips = [];
                foreach ($this->plan['parts'] as $i => $spec) {
                    $clips[] = [
                        'task_id' => $state['parts'][$i]['task_id'], 'start' => $spec['start'], 'end' => $spec['end'],
                        'duration' => $spec['duration'],
                    ];
                }
                $edit = RemixBatchMedia::merge(
                    $this->tenant, $this->user, $clips, $this->plan['source_file_id'],
                    $this->plan['audio_mode'], $this->plan['ratio'], $this->plan['merge_points'],
                    $reference, $this->plan['captions'], $this->plan['subtitle_style'] ?? []
                );
                $state['audio_mode'] = $edit['audio_mode'] ?? $this->plan['audio_mode'];
                $state['audio_note'] = $edit['audio_note'] ?? '';
            }
            if ($edit['reference_id'] !== $reference || $edit['id'] < 1
                || ($state['merge_id'] && $state['merge_id'] !== $edit['id'])) {
                throw new InvalidArgumentException('无法核对拼接任务，请查看成片记录');
            }
            $state['merge_id'] = $edit['id'];
            $state['error'] = '';
            $status = match ($edit['status']) {
                'success' => 'success', 'failed', 'canceled' => 'failed', default => 'merging',
            };
            if ($status === 'failed') $state['error'] = '成片拼接失败，已保留成功分镜，可单独重试合成';
            if ($status === 'merging' && time() - ($state['merge_started'] ?? time()) >= 1800) {
                $state['error'] = '成片合成已超过 30 分钟，请联系管理员核对剪辑队列和 IMS 任务';
            }
        } catch (Throwable $e) {
            $state['error'] = $this->message($e, '成片拼接暂不可用，已保留成功分镜');
            // 提交可能已成功，原 ID 已有记录时只走幂等核对，避免用户另起任务重复付费。
            $existing = !($e instanceof InvalidArgumentException) && ($state['merge_id'] ||
                SmartEditService::existingRemixMerge($this->tenant, $this->user, ['reference_id' => $reference]));
            $status = $existing ? 'merging' : 'failed';
        }
        $this->save($status);
    }

    private function message(Throwable $e, string $fallback): string
    {
        Log::warning('[viral-remix-batch] id=' . $this->id . ' ' . get_class($e));
        if ($e instanceof InvalidArgumentException) return mb_substr($e->getMessage(), 0, 160);
        if (str_contains($e->getMessage(), '不足，请')) return '可用额度不足，请检查余额后重试';
        if (str_contains($e->getMessage(), '单价已更新')) return '剪辑单价已更新，请重新确认费用';
        return $fallback;
    }
}
