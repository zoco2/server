<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\ai\ModelHubCall;
use app\common\model\minidrama\MiniDramaJob;
use app\common\service\model_hub\ModelHubCatalogService;
use app\common\service\model_hub\ModelHubMediaWebhook;
use app\common\service\model_hub\ModelHubRuntimeService;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\model_hub\ModelHubVideoService;
use RuntimeException;
use think\facade\Db;
use Throwable;

/** 复用分镜任务和原调用单。只在提交网关之前允许重取准备权，派单后只查状态。 */
final class MiniDramaVideoQueue
{
    private const LEASE = 300;
    private const MAX_WAIT = 86400;

    public static function resume(MiniDramaJob $job, ModelHubCall $bill, callable $read): ?ModelHubCall
    {
        $user = (int)$job['user_id'];
        $project = (int)$job['project_id'];
        $input = $job['input_json'];
        $link = $input['continuity'];
        $prior = MiniDramaJob::where(['user_id' => $user, 'project_id' => $project, 'action' => 'shot_video',
            'shot_id' => $link['shot_id'], 'id' => $link['job_id']])->where('id', '<', $job['id'])->find();
        $expired = time() - (int)$job->getData('create_time') >= self::MAX_WAIT;
        if (!$expired && $prior && !in_array($prior['status'], ['completed', 'failed'], true)) {
            return null;
        }
        $token = self::claim($job);
        if ($token === null) {
            return null;
        }
        $options = [
            'project_id' => $project, 'shot_id' => (int)$job['shot_id'], 'provider' => $job['provider'],
            'model' => $job['model'], 'size' => $job['size'], 'seconds' => (int)$input['seconds'],
        ];
        try {
            if (!$prior || $expired) {
                throw new RuntimeException('前段未完成或等待超时');
            }
            [$context, $sources, $manifest] = $read($user, $options);
            self::verify($context, $manifest, $input);
            [$webhook] = ModelHubMediaWebhook::config();
            [$prompt, $mode, $urls, $first, $quote] = self::prepare($user, $options, $prior, $context,
                $sources, $link, $bill['result']['billing_quote']);
        } catch (Throwable) {
            return self::cancel($job, $bill, $token);
        }

        // 抽帧、签名、询价均在锁外。派单前复核分镜和素材，防止用户改稿后把新稿接在旧片后面。
        try {
            $ready = Db::transaction(static function () use (
                $user, $options, $read, $input, $job, $bill, $token, $prompt, $mode, $quote
            ) {
                [$context, , $manifest] = $read($user, $options, true);
                self::verify($context, $manifest, $input);
                [$call, $current] = self::locked($job, $bill, $token);
                if (!$current) {
                    return null;
                }
                $data = $current['input_json'];
                $data['prompt'] = $prompt;
                $data['continuity'] = ['phase' => 'sent', 'mode' => $mode,
                    'shot_id' => $data['continuity']['shot_id'], 'job_id' => $data['continuity']['job_id']];
                $current->save(['input_json' => $data]);
                $result = $call['result'];
                unset($result['waiting_for_shot']);
                $result['video_dispatch_at'] = time();
                $result['billing_quote'] = $quote;
                $call->save(['result' => $result]);
                return $call;
            });
        } catch (Throwable) {
            return self::cancel($job, $bill, $token);
        }
        if (!$ready) {
            return null;
        }
        // 不能把提交响应丢失误判成未提交并退款或重复发送。
        return ModelHubVideoService::dispatch($ready, $options['provider'], $options['model'], $prompt, $options['size'],
            $options['seconds'], $webhook, $urls['image'], $urls['video'], $urls['audio'], firstFrameImage: $first);
    }

    private static function verify(array $context, array $manifest, array $input): void
    {
        $link = $input['continuity'];
        // MySQL JSON 可能重排对象键。素材的实际编号顺序由带图例的完整 prompt 另行校验。
        $saved = $input['reference_assets'] ?? [];
        ksort($manifest);
        ksort($saved);
        if ($context['previous_signature'] !== $link['signature'] || $context['signature'] !== $input['shot_signature']
            || $context['prompt'] !== $input['prompt'] || $manifest !== $saved) {
            throw new RuntimeException('待生成的分镜已变化');
        }
    }

    private static function claim(MiniDramaJob $job): ?string
    {
        return Db::transaction(static function () use ($job) {
            $current = self::lockJob($job);
            $data = $current['input_json'];
            $link = $data['continuity'];
            if ($current['status'] !== 'queued' || ($link['phase'] !== 'waiting'
                && ($link['phase'] !== 'preparing' || $link['until'] > time()))) {
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $data['continuity'] = array_replace($link, [
                'phase' => 'preparing', 'until' => time() + self::LEASE, 'token' => $token,
            ]);
            $current->save(['input_json' => $data]);
            return $token;
        });
    }

    private static function lockJob(MiniDramaJob $job): MiniDramaJob
    {
        return MiniDramaJob::where(['user_id' => $job['user_id'], 'id' => $job['id'], 'action' => 'shot_video',
            'model_hub_call_id' => $job['model_hub_call_id']])->lock(true)->findOrFail();
    }

    private static function locked(MiniDramaJob $job, ModelHubCall $bill, string $token): array
    {
        $call = ModelHubCall::where(['id' => $bill['id'], 'user_id' => $job['user_id'], 'capability' => 'video'])
            ->lock(true)->findOrFail();
        $current = self::lockJob($job);
        if ($call['status'] !== 'running' || empty($call['result']['waiting_for_shot'])
            || isset($call['result']['gateway_video_id']) || $current['status'] !== 'queued'
            || ($current['input_json']['continuity']['token'] ?? null) !== $token) {
            return [null, null];
        }
        return [$call, $current];
    }

    private static function cancel(MiniDramaJob $job, ModelHubCall $bill, string $token): ?ModelHubCall
    {
        return Db::transaction(static function () use ($job, $bill, $token) {
            [$call, $current] = self::locked($job, $bill, $token);
            if (!$current) {
                return null;
            }
            $result = $call['result'];
            unset($result['waiting_for_shot']);
            $result['video_status'] = 'failed';
            $call->result = $result;
            ModelHubRuntimeService::finishReservedCall($call, 0, true, '分镜、素材或报价已变化或不可用，本段未提交，预占已退回');
            return $call;
        });
    }

    private static function prepare(int $user, array $options, MiniDramaJob $prior, array $context,
        array $sources, array $link, array $approved): array
    {
        $client = ModelHubVideoClient::configured();
        $spec = ['capability' => 'video', 'model' => $options['model'], 'size' => $options['size'], 'seconds' => $options['seconds']];
        $base = MiniDramaVideoReferences::urls($sources);
        $modes = MiniDramaVideoContinuity::modes(ModelHubCatalogService::snapshot(), $options,
            MiniDramaVideoReferences::counts($sources), $context['relation'], (int)($prior['input_json']['seconds'] ?? 0));
        $candidates = $prior['status'] === 'completed' && MiniDramaVideoContinuity::matches($prior, $context)
            ? array_intersect($link['modes'], $modes) : [];
        $tail = null;
        foreach ([...$candidates, 'text'] as $mode) {
            // 横竖屏互切时不能强制裁切成首帧，仍可将完整尾帧作为普通图片参考。
            if ($mode === 'first_frame' && !self::sameRatio((string)$prior['size'], $options['size'])) {
                continue;
            }
            $first = null;
            $urls = $base;
            try {
                if ($mode === 'video') {
                    $urls['video'][] = self::videoUrl($user, $prior);
                } elseif ($mode === 'first_frame' || $mode === 'image') {
                    if ($tail === null) {
                        $tail = '';
                        $tail = MiniDramaTailFrame::url($user, $options['project_id'], $link['shot_id'], $link['job_id']);
                    }
                    if ($tail === '') {
                        continue;
                    }
                    if ($mode === 'image') {
                        $urls['image'][] = $tail;
                    } else {
                        $first = $tail;
                    }
                }
                $prompt = $mode === 'text' ? $context['prompt'] : MiniDramaContinuity::plan($context['shots'],
                    $options['shot_id'], $context['values'], $context['raw'], $mode)['prompt'];
                if ($mode !== 'text' && ($prompt === $context['prompt'] || mb_strlen($prompt, 'UTF-8') > 5000)) {
                    continue;
                }
                $quote = $client->quoteVideo($options['provider'], $spec + ($first ? ['first_frame_image' => $first] : []),
                    $urls['image'], $urls['video'], $urls['audio']);
                $expected = $mode === 'video' ? $link['video_quote'] : $approved;
                if (self::samePrice($expected, $quote)) {
                    return [$prompt, $mode, $urls, $first, $quote];
                }
            } catch (Throwable $error) {
                // 仅辅助输入可以降级，用户指定的参考素材绝不删减。
                if ($mode === 'text') {
                    throw $error;
                }
            }
        }
        throw new RuntimeException('视频报价已更新');
    }

    private static function sameRatio(string $before, string $after): bool
    {
        if ($before === $after) {
            return true;
        }
        if (!str_contains($before, 'x') || !str_contains($after, 'x')) {
            return false;
        }
        [$w, $h] = array_map('intval', explode('x', $before));
        [$targetW, $targetH] = array_map('intval', explode('x', $after));
        return $w * $targetH === $h * $targetW;
    }

    private static function samePrice(array $approved, array $quote): bool
    {
        foreach (['provider', 'sku_id', 'price_version', 'estimated_amount_nano'] as $field) {
            if ($approved[$field] !== $quote[$field]) {
                return false;
            }
        }
        return true;
    }

    private static function videoUrl(int $user, MiniDramaJob $prior): string
    {
        [$sources] = MiniDramaShotVideos::mergeSources($user, (int)$prior['project_id'], [(int)$prior['shot_id']]);
        if (($sources[0]['job_id'] ?? null) !== (int)$prior['id']) {
            throw new RuntimeException('前段视频暂不可用');
        }
        $call = ModelHubVideoService::ownedCall((int)$prior['model_hub_call_id'], $user);
        $links = MiniDramaVideoPlayback::directLinks($user, [$call]);
        return $links[(int)$call['id']]['url'] ?? throw new RuntimeException('前段尚未归档');
    }
}
