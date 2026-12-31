<?php

declare(strict_types=1);

namespace app\api\controller;

use app\common\service\model_hub\CanvasVideoService;
use app\common\service\model_hub\RemixBatchService;
use app\common\service\model_hub\RemixCutReviewService;
use app\common\service\model_hub\RemixLibraryService;
use app\common\service\model_hub\RemixSemanticService;
use app\common\service\model_hub\RemixShareService;
use app\common\service\model_hub\RemixSpeechService;
use app\common\service\model_hub\RemixStoryboardService;
use app\common\service\model_hub\RemixSubjectService;
use app\common\service\model_hub\ModelHubCatalogService;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\model_hub\ModelHubVideoService;
use InvalidArgumentException;
use think\Response;

final class ViralRemixController extends BaseApiController
{
    // 仅用于关联既有任务、回调和报价凭证，不读写画布文档。
    private const TARGET = ['board_id' => 'tool-viral-remix', 'node_id' => 'remix'];
    private const MIN_MODEL_SECONDS = 30;

    public function videoModels()
    {
        return $this->respond(function () {
            $models = ModelHubVideoClient::configured()->textVideoModels(includeReferenceLimits: true);
            return ['models' => array_values(array_filter($models, static fn(array $model): bool =>
                $model['max_seconds'] >= self::MIN_MODEL_SECONDS
            ))];
        });
    }

    public function videoQuote()
    {
        return $this->respond(function () {
            $input = $this->request->post(false);
            return CanvasVideoService::quote(
                $this->userId, self::TARGET, $this->videoOptions($input, quoting: true), $input['reference_video_seconds'] ?? null
            );
        }, write: true);
    }

    public function videoSubmit()
    {
        return $this->respond(function () {
            $input = $this->request->post(false);
            $call = CanvasVideoService::submit($this->userId, self::TARGET, $this->videoOptions($input), $input, remixVideo: true);
            return CanvasVideoService::describe($call);
        }, write: true);
    }

    public function remixBatchQuote()
    {
        return $this->respond(fn() => RemixBatchService::quote(
            $this->tenant(), $this->userId, $this->request->post(false),
            fn(array $request, bool $tail) => $this->videoOptions($request, quoting: true, pendingTail: $tail)
        ), write: true);
    }

    public function remixBatchSubmit()
    {
        return $this->respond(fn() => RemixBatchService::submit(
            $this->tenant(), $this->userId, $this->request->post(false)
        ), write: true);
    }

    public function remixBatchStatus()
    {
        return $this->respond(fn() => RemixBatchService::status(
            $this->tenant(), $this->userId, $this->request->post('request_id/s', '')
        ), write: true);
    }

    private function videoOptions(array $input, bool $quoting = false, bool $pendingTail = false): array
    {
        $videos = $input['reference_video_file_ids'] ?? [];
        $clipSeconds = null;
        if (array_key_exists('remix_storyboard', $input)) {
            if ($input['remix_storyboard'] !== 1 || !is_array($videos) || count($videos) > 1
                || array_key_exists('remix_frame_count', $input) || !empty($input['reference_audio_file_ids'])
                || isset($input['reference_task_type'])) {
                throw new InvalidArgumentException('每段分镜可参考一条原片片段和多张图片，不支持额外音频或重拍模式');
            }
            // 仅询价时需要片段实测时长。提交沿用核价凭证中的文件编号，预占仍由网关按模型上限计算。
            if (($quoting && $videos !== []) || array_key_exists('reference_video_seconds', $input)) {
                $clipSeconds = $input['reference_video_seconds'] ?? null;
                if ($videos === [] || !is_numeric($clipSeconds) || !is_finite((float)$clipSeconds)
                    || $clipSeconds <= 0 || $clipSeconds > 45) {
                    throw new InvalidArgumentException('分镜参考片段时长无效，每段最多 45 秒');
                }
            }
        } elseif (array_key_exists('remix_frame_count', $input)) {
            $count = $input['remix_frame_count'];
            $images = $input['reference_file_ids'] ?? [];
            if ($videos !== [] || !is_int($count) || $count < 2 || $count > 5
                || !is_array($images) || count($images) < $count || isset($input['reference_video_seconds'])
                || !empty($input['reference_audio_file_ids']) || isset($input['reference_task_type'])) {
                throw new InvalidArgumentException('爆款复刻关键帧参数无效');
            }
        } elseif (!is_array($videos) || count($videos) !== 1) {
            throw new InvalidArgumentException('爆款复刻需要一条原视频');
        }

        if (!isset($input['remix_storyboard']) && ($input['reference_video_seconds'] ?? 0) > 45) {
            throw new InvalidArgumentException('超过 45 秒的原片请使用精准复刻');
        }
        $options = CanvasVideoService::options($input);
        // 旧目录可能仍包含已下线的渠道。无参考视频的分镜也要校验供应商。
        if (!ModelHubCatalogService::supportsVideoProvider($options['provider'])) {
            throw new InvalidArgumentException('所选视频渠道已不可用，请重新选择');
        }
        // 与模型列表共用同一份短期目录。这里限制模型能力，允许生成更短的分段。
        $catalog = ModelHubCatalogService::cached();
        if (($catalog['synced_at'] ?? 0) < time() - 300) {
            $catalog = ModelHubCatalogService::sync(ModelHubVideoClient::configured());
        }
        foreach ($catalog['models'] as $entry) {
            if (($entry['id'] ?? '') !== $options['model']) continue;
            foreach ($entry['providers'] ?? [] as $offer) {
                $limits = $offer['model_metadata']['video']['limits'] ?? [];
                $maxSeconds = (int)($limits['max_seconds'] ?? 0);
                if (($offer['id'] ?? '') === $options['provider'] && $maxSeconds >= self::MIN_MODEL_SECONDS) {
                    // 待生成的上一段没有尾帧素材，先校验真实图数上限，稍后用实际文件复核价格。
                    if ($pendingTail) {
                        ModelHubCatalogService::videoReferenceSku(
                            $catalog, $options['provider'], $options['model'], $options['size'],
                            count($options['reference_file_ids'] ?? []) + 1, count($videos), 0
                        );
                    }
                    if (isset($input['remix_storyboard']) && (int)($options['seconds'] ?? 0) > $maxSeconds) {
                        throw new InvalidArgumentException('当前分镜时长超过所选模型单次上限（' . $maxSeconds . ' 秒）');
                    }
                    if ($clipSeconds !== null) {
                        $combined = (int)($limits['max_combined_video_seconds'] ?? 0);
                        if ($clipSeconds > (int)($limits['max_reference_video_seconds'] ?? 0)
                            || ($combined > 0 && $clipSeconds + $options['seconds'] > $combined)) {
                            throw new InvalidArgumentException('当前分镜参考片段或输入输出总时长超过所选模型限制');
                        }
                    }
                    return $options;
                }
            }
        }
        throw new InvalidArgumentException('爆款复刻仅支持最长成片时长达到 30 秒的模型');
    }

    private function ownedVideo()
    {
        $target = self::TARGET;
        if ((string)$this->request->param('legacy') === '1') {
            $target['board_id'] = 'tool:viral-remix';
        }
        return CanvasVideoService::ownedCall($this->id('task_id'), $this->userId, $target);
    }

    public function importShare()
    {
        return $this->respond(fn() => RemixShareService::import(
            $this->tenant(), $this->userId, $this->request->post(false)['url'] ?? null
        ), write: true);
    }

    public function sourceMaterial()
    {
        return $this->respond(fn() => RemixLibraryService::sourceMaterial(
            $this->tenant(), $this->userId, $this->id('file_id')
        ));
    }

    public function libraryVideo()
    {
        return $this->respond(fn() => $this->libraryEntry(null));
    }

    public function saveVideo()
    {
        return $this->respond(function () {
            $group = filter_var($this->request->post('work_group_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($group === false) throw new InvalidArgumentException('请选择成片库视频分组');
            return $this->libraryEntry($group);
        }, write: true);
    }

    private function libraryEntry(?int $group): array
    {
        $kind = $this->request->param('kind');
        if (!in_array($kind, ['source', 'result', 'merge'], true)) {
            throw new InvalidArgumentException('请指定要保存的原视频或复刻成片');
        }
        $id = $this->id($kind === 'source' ? 'file_id' : 'task_id');
        $videoId = '';
        if ($kind === 'result') {
            $call = $this->ownedVideo();
            if (!CanvasVideoService::describe($call)['content_available']) {
                throw new InvalidArgumentException('复刻成片尚未生成');
            }
            $videoId = (string)$call['result']['gateway_video_id'];
        }
        return RemixLibraryService::video($this->tenant(), $this->userId, $kind, $id, $group, $videoId);
    }

    public function videoStatus()
    {
        return $this->respond(function () {
            $call = $this->ownedVideo();
            $call = ModelHubVideoService::refresh($call);
            $task = CanvasVideoService::describe($call);
            if ($task['content_available']) {
                $videoId = (string)$call['result']['gateway_video_id'];
                try {
                    $link = ModelHubVideoClient::configured()->playbackUrls([$videoId])[$videoId] ?? null;
                    $task['playback_url'] = $link['url'] ?? null;
                } catch (\Exception $e) {
                    \think\facade\Log::warning('Viral remix playback URL unavailable: ' . get_class($e));
                }
            }
            return $task;
        });
    }

    public function videoContent()
    {
        return $this->respond(function () {
            $call = $this->ownedVideo();
            if (!CanvasVideoService::describe($call)['content_available']) {
                return $this->fail('视频尚未完成')->code(409);
            }
            $path = tempnam(sys_get_temp_dir(), 'remix-video-');
            if ($path === false) {
                throw new \RuntimeException('无法创建视频临时文件');
            }
            register_shutdown_function(static function () use ($path): void {
                if (is_file($path)) {
                    unlink($path);
                }
            });
            try {
                $type = ModelHubVideoClient::configured()->downloadForMerge((string)$call['result']['gateway_video_id'], $path);
            } catch (\Throwable $e) {
                unlink($path);
                throw $e;
            }
            return new \app\common\service\open_platform\OpenStreamResponse(static function () use ($path): void {
                readfile($path);
            }, [
                'Content-Type' => $type,
                'Content-Length' => (string)filesize($path),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    public function remixCutReview()
    {
        return $this->respond(fn() => RemixCutReviewService::review(
            $this->tenant(), $this->userId, $this->request->post(false)
        ), write: true);
    }

    public function remixStoryQuote()
    {
        return $this->respond(fn() => RemixStoryboardService::quote(
            $this->tenant(), $this->userId, $this->id('file_id'),
            $this->request->post(false)
        ), write: true);
    }

    public function remixStoryDescribe()
    {
        return $this->respond(fn() => RemixStoryboardService::describe(
            $this->tenant(), $this->userId, $this->id('file_id'),
            $this->request->post(false)
        ), write: true);
    }

    public function remixStoryStatus()
    {
        return $this->respond(fn() => RemixStoryboardService::status(
            $this->tenant(), $this->userId, $this->id('file_id'), $this->id('task_id')
        ), write: true);
    }

    public function remixStoryNormalize()
    {
        return $this->respond(fn() => RemixSemanticService::normalize(
            $this->tenant(), $this->userId, $this->request->post(false)
        ), write: true);
    }

    public function remixSubjectLocate()
    {
        return $this->respond(fn() => RemixSubjectService::locate(
            $this->tenant(), $this->userId, $this->request->post(false)
        ), write: true);
    }

    public function remixSpeechQuote()
    {
        return $this->respond(fn() => RemixSpeechService::quote(
            $this->tenant(), $this->userId, $this->id('file_id')
        ), write: true);
    }

    public function remixSpeech()
    {
        return $this->respond(fn() => RemixSpeechService::submit(
            $this->tenant(), $this->userId, $this->id('file_id'),
            $this->request->post('quote_key/s', '')
        ), write: true);
    }

    private function tenant(): int
    {
        return (int)($this->userInfo['tenant_id'] ?? 0);
    }

    private function id(string $field): int
    {
        $id = filter_var($this->request->param($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('爆款复刻参数无效');
        }
        return $id;
    }

    private function respond(callable $action, bool $write = false)
    {
        try {
            if ($this->userId <= 0 || $this->tenant() <= 0 || (int)$this->request->tenantId !== $this->tenant()
                || $this->id('owner_id') !== $this->userId || $this->id('tenant_id') !== $this->tenant()) {
                throw new InvalidArgumentException('账号与租户不匹配，请重新登录');
            }
            if ($write ? !$this->request->isPost() : !$this->request->isGet()) {
                throw new InvalidArgumentException('请求方式错误');
            }
            if ($this->request->param('board_id') !== null || $this->request->param('node_id') !== null) {
                throw new InvalidArgumentException('爆款复刻无需画布或节点编号');
            }
            $result = $action();
            return $result instanceof Response ? $result : $this->data($result);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('Viral remix: ' . get_class($e));
            return $this->fail('爆款复刻服务暂不可用，请稍后重试');
        }
    }
}
