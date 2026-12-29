<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\ai\ModelHubCall;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaJob;
use app\common\model\minidrama\MiniDramaShot;
use app\common\service\model_hub\ModelHubBillingClient;
use app\common\service\model_hub\ModelHubCatalogService;
use app\common\service\model_hub\ModelHubMediaSettlement;
use app\common\service\model_hub\ModelHubMediaWebhook;
use app\common\service\model_hub\ModelHubRuntimeService;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\model_hub\ModelHubVideoService;
use InvalidArgumentException;
use RuntimeException;
use think\db\Query;
use think\facade\Db;
use WpOrg\Requests\Exception as RequestException;

final class MiniDramaShotVideos
{
    private const ACTION = 'shot_video';
    private const RECORDS_PER_PAGE = 20;
    private const ACTIVE_STATES = ['queued', 'in_progress', 'needs_review'];

    /** 报价、提交和延迟派单共用一份上下文，客户端不提供模型实际使用的提示词或媒体地址。 */
    private static function material(int $user, array $options, bool $lock = false): array
    {
        [$project, $shot] = self::shot($user, $options['project_id'], $options['shot_id'], $lock);
        $sources = MiniDramaVideoReferences::sources($user, $project, $shot);
        $raw = MiniDramaVideoReferences::prompt(self::prompt($shot), $sources);
        $manifest = MiniDramaVideoReferences::manifest($sources);
        $store = $manifest['store:' . ($project['form_values_json']['store_id'] ?? '')] ?? null;
        $context = MiniDramaVideoContinuity::context($user, $project, $options['shot_id'], $raw, $store);
        if (mb_strlen($context['prompt'], 'UTF-8') > 5000) {
            throw new InvalidArgumentException('分镜描述、台词及素材名称合计最多 5000 字，请精简后重试');
        }
        return [$context, $sources, $manifest];
    }

    /** 起草前只做目录估价，不创建项目、不签发可提交的分镜报价。 */
    public static function estimateDraft(array $input): array
    {
        $spec = self::videoSpec($input);
        $quote = ModelHubCatalogService::quote($spec['provider'], self::quoteSpec($spec));
        return ['reserved_points' => self::points(ModelHubBillingClient::points($quote['estimated_amount_nano'], true))];
    }

    public static function quote(int $user, array $input): array
    {
        $options = self::options($input);
        [$context, $sources, $manifest] = self::material($user, $options);
        $counts = MiniDramaVideoReferences::counts($sources);
        $quote = $counts['video'] || $counts['audio']
            ? self::liveQuote($options, MiniDramaVideoReferences::urls($sources))
            : ModelHubCatalogService::quote($options['provider'], self::quoteSpec($options) + [
                'reference_image_count' => $counts['image'],
            ]);
        $link = MiniDramaVideoContinuity::link($user, $input, $options, $context, $counts, $quote);
        return [
            'reserved_points' => self::points(ModelHubBillingClient::points($quote['estimated_amount_nano'], true)),
            'quote_key' => self::quoteKey($user, $options, $context['prompt'], $quote, $manifest, $link),
            'continuity_mode' => $link['modes'][0] ?? 'text',
            'reference_image_count' => $counts['image'],
            'reference_video_count' => $counts['video'],
            'reference_audio_count' => $counts['audio'],
        ] + ($link && !$link['job_id'] ? ['wait_for_shot_id' => $link['shot_id']] : []);
    }

    public static function submit(int $user, array $input): array
    {
        $options = self::options($input);
        $requestId = $input['request_id'] ?? null;
        $quoteKey = $input['quote_key'] ?? null;
        if (!is_string($requestId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            throw new InvalidArgumentException('请求号格式无效');
        }
        if (!is_string($quoteKey) || !preg_match('/\A[a-f0-9]{64}\z/', $quoteKey)) {
            throw new InvalidArgumentException('请先获取报价');
        }

        self::shot($user, $options['project_id'], $options['shot_id']);
        $key = 'minidrama-shot-video:' . $requestId;
        $callKey = hash('sha256', (int)request()->tenantId . ':' . $user . ':' . $key);
        $prior = self::jobs($user)->where('request_key', $callKey)->findOrEmpty();
        if (!$prior->isEmpty()) {
            self::checkReplay($prior, $options, $quoteKey);
            return self::refresh($prior);
        }

        [$context, $sources, $manifest] = self::material($user, $options);
        $prompt = $context['prompt'];
        $references = MiniDramaVideoReferences::urls($sources);
        [$webhookId] = ModelHubMediaWebhook::config();
        $quote = self::liveQuote($options, $references);
        $link = MiniDramaVideoContinuity::link($user, $input, $options, $context, MiniDramaVideoReferences::counts($sources), $quote);
        if (!hash_equals(self::quoteKey($user, $options, $prompt, $quote, $manifest, $link), $quoteKey)) {
            throw new InvalidArgumentException('镜头、参考素材或报价已更新，请重新获取报价');
        }

        // 报价在事务外获取。持有剧本和镜头锁时再核对文本，并一起提交任务和预占。
        [$job, $call, $fresh] = Db::transaction(static function () use (
            $user, $input, $options, $key, $callKey, $prompt, $quote, $quoteKey, $manifest, $link
        ): array {
            [$current, , $assets] = self::material($user, $options, true);
            $prior = self::jobs($user)->where('request_key', $callKey)->findOrEmpty();
            if (!$prior->isEmpty()) {
                self::checkReplay($prior, $options, $quoteKey);
                return [$prior, self::call($prior), false];
            }
            if ($current['prompt'] !== $prompt || $assets !== $manifest) {
                throw new InvalidArgumentException('镜头或参考素材已更新，请重新获取报价');
            }
            if (self::jobs($user)->where('shot_id', $options['shot_id'])->whereIn('status', self::ACTIVE_STATES)->find()) {
                throw new InvalidArgumentException('此镜头已有生成中或待核对的任务');
            }

            $dependency = MiniDramaVideoContinuity::bind($user, $input, $options, $current, $link);
            $referenceParams = ['shot_signature' => $current['signature']]
                + ($manifest === [] ? [] : ['reference_assets' => $manifest])
                + ($dependency ? ['continuity' => $dependency] : []);
            [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, $key, [
                'capability' => 'video', 'model' => $options['model'], 'estimated_units' => 1,
                'parameters' => $options + ['prompt' => $prompt] + $referenceParams,
            ], ['minidrama_shot_video' => true, 'video_status' => 'queued']
                + ($dependency ? ['waiting_for_shot' => $dependency['job_id']] : []), static fn() => $quote);
            if (!$fresh) {
                // 并发重放只能对应原任务。任务和调用单由同一事务创建。
                $prior = self::jobs($user)->where('model_hub_call_id', (int)$call['id'])->findOrFail();
                self::checkReplay($prior, $options, $quoteKey);
                return [$prior, $call, false];
            }
            $job = MiniDramaJob::create([
                'user_id' => $user, 'action' => self::ACTION, 'status' => 'queued', 'reason' => '',
                'project_id' => $options['project_id'], 'shot_id' => $options['shot_id'],
                'provider' => $options['provider'], 'model' => $options['model'], 'size' => $options['size'],
                'request_key' => $callKey, 'model_hub_call_id' => (int)$call['id'],
                'input_json' => ['prompt' => $prompt, 'seconds' => $options['seconds'], 'quote_key' => $quoteKey] + $referenceParams,
            ]);
            return [$job, $call, true];
        });

        if (!$fresh || $link) {
            return self::refresh($job);
        }
        $call = ModelHubVideoService::dispatch($call, $options['provider'], $options['model'], $prompt,
            $options['size'], $options['seconds'], $webhookId, $references['image'], $references['video'], $references['audio']);
        return self::finish($job, $call);
    }

    public static function status(int $user, array $input): ?array
    {
        $job = self::ownedJob($user, $input);
        return $job->isEmpty() ? null : self::refresh($job);
    }

    public static function projectRecords(int $user, array $input): array
    {
        $projectId = MiniDramaLibrary::id($input['project_id'] ?? null) ?? throw new InvalidArgumentException('请选择剧本');
        $beforeId = MiniDramaLibrary::id($input['before_id'] ?? null);
        MiniDramaScripts::project($user, $projectId);

        // 按固定递增的任务 ID 分页，回调更新状态时不会改变记录顺序。
        $query = self::jobs($user)->where('project_id', $projectId);
        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }
        $jobs = $query->order('id', 'desc')->limit(self::RECORDS_PER_PAGE + 1)->select()->all();
        $hasMore = count($jobs) > self::RECORDS_PER_PAGE;
        $jobs = array_slice($jobs, 0, self::RECORDS_PER_PAGE);
        if ($jobs === []) {
            return ['items' => [], 'next_before_id' => null];
        }

        $shotIds = $callIds = $jobIds = [];
        foreach ($jobs as $job) {
            $shotIds[] = (int)$job['shot_id'];
            $callIds[] = (int)$job['model_hub_call_id'];
            $jobIds[] = (int)$job['id'];
        }

        // 一页只读已保存的状态和账单。保留已删除分镜的记录，但预览仍校验活跃镜头。
        $shots = MiniDramaShot::where(['user_id' => $user, 'project_id' => $projectId])->whereIn('id', array_unique($shotIds))
            ->column('name,delete_time', 'id');
        $bills = [];
        foreach (ModelHubCall::where(['user_id' => $user, 'capability' => 'video'])->whereIn('id', $callIds)
            ->field('id,status,reserved_points,charged_points,result')->select() as $bill) {
            if (($bill['result']['minidrama_shot_video'] ?? false) === true) {
                $bills[(int)$bill['id']] = $bill;
            }
        }
        $assets = [];
        foreach (self::videoOutputs($user)->whereIn('job_id', $jobIds)->field('id,job_id,target_id,gateway_resource_id')->select() as $asset) {
            $assets[(int)$asset['job_id']] = $asset;
        }

        $items = [];
        foreach ($jobs as $job) {
            $shotId = (int)$job['shot_id'];
            $shot = $shots[$shotId] ?? null;
            $shotDeleted = $shot === null || $shot['delete_time'] !== null;
            $bill = $bills[(int)$job['model_hub_call_id']] ?? null;
            $asset = $assets[(int)$job['id']] ?? null;
            $canPreview = !$shotDeleted && $job['status'] === 'completed' && ($bill['status'] ?? '') === 'settled'
                && (int)($asset['target_id'] ?? 0) === $shotId && ModelHubVideoClient::isVideoId($asset['gateway_resource_id'] ?? null);
            $items[] = self::describe($job, $bill, $canPreview ? $asset : null) + [
                'shot_id' => $shotId, 'shot_name' => (string)($shot['name'] ?? ''), 'shot_deleted' => $shotDeleted,
                'create_time' => (int)$job->getData('create_time'),
            ];
        }
        return ['items' => $items, 'next_before_id' => $hasMore ? (int)end($jobs)['id'] : null];
    }

    /** 调用方已校验项目归属。每个分镜仅考察最新任务，包括尚在生成或失败的任务。 */
    public static function autoEditSources(int $user, int $projectId, array $ids, bool $withDialogue = false): array
    {
        $jobs = self::jobs($user)->where('project_id', $projectId)->whereIn('id', $ids)->select()->toArray();
        $byId = array_column($jobs, null, 'id');
        $assets = self::videoOutputs($user)->whereIn('job_id', $ids)->select()->toArray();
        $outputs = array_column($assets, null, 'job_id');
        $sources = [];
        foreach ($ids as $id) {
            $job = $byId[$id] ?? throw new InvalidArgumentException('分镜生成任务不属于当前项目');
            $asset = $outputs[$id] ?? null;
            $videoId = $asset['gateway_resource_id'] ?? null;
            $state = match ($job['status']) {
                'queued', 'in_progress' => 'waiting',
                'completed' => ModelHubVideoClient::isVideoId($videoId)
                    && (int)$asset['target_id'] === (int)$job['shot_id'] ? 'ready' : 'waiting',
                default => 'failed',
            };
            $source = ['state' => $state, 'video_id' => $videoId, 'size' => (string)$job['size']];
            if ($withDialogue && $state === 'ready') {
                $source['dialogue'] = MiniDramaSubtitleDialogue::extract((string)($job['input_json']['prompt'] ?? ''));
            }
            $sources[] = $source;
        }
        return $sources;
    }

    public static function mergeSources(int $user, int $projectId, array $shotIds): array
    {
        $latest = self::jobs($user)->where('project_id', $projectId)->whereIn('shot_id', $shotIds)
            ->fieldRaw('shot_id, MAX(id) AS job_id')->group('shot_id')->select()->column('job_id', 'shot_id');
        $jobs = [];
        $bills = [];
        $assets = [];
        if ($latest !== []) {
            foreach (self::jobs($user)->whereIn('id', array_values($latest))->select() as $job) {
                $jobs[(int)$job['shot_id']] = $job;
            }
            $callIds = array_map(static fn(MiniDramaJob $job): int => (int)$job['model_hub_call_id'], $jobs);
            foreach (ModelHubCall::where(['user_id' => $user, 'capability' => 'video'])->whereIn('id', $callIds)->select() as $call) {
                if (($call['result']['minidrama_shot_video'] ?? false) === true) {
                    $bills[(int)$call['id']] = $call;
                }
            }
            foreach (self::videoOutputs($user)->whereIn('job_id', array_values($latest))->select() as $asset) {
                $assets[(int)$asset['job_id']] = $asset;
            }
        }

        $sources = [];
        $pending = 0;
        foreach ($shotIds as $shotId) {
            $job = $jobs[$shotId] ?? null;
            if ($job === null) {
                continue;
            }
            $jobId = (int)$job['id'];
            $bill = $bills[(int)$job['model_hub_call_id']] ?? null;
            $asset = $assets[$jobId] ?? null;
            $videoId = $asset['gateway_resource_id'] ?? null;
            if ($job['status'] === 'completed' && ($bill['status'] ?? '') === 'settled'
                && (int)($asset['target_id'] ?? 0) === $shotId && ModelHubVideoClient::isVideoId($videoId)) {
                $sources[] = [
                    'shot_id' => $shotId, 'job_id' => $jobId, 'asset_id' => (int)$asset['id'],
                    'video_id' => $videoId, 'size' => (string)$job['size'],
                ];
            } elseif (in_array($job['status'], ['queued', 'in_progress'], true) || ($bill['status'] ?? '') === 'running') {
                $pending++;
            }
        }
        return [$sources, $pending];
    }

    /** 业务归属和结算都校验之后才通过网关读取已登记的产物。 */
    public static function content(int $user, array $input, ?string $videoHash = null): ?array
    {
        if (MiniDramaLibrary::id($input['job_id'] ?? null) === null) {
            throw new InvalidArgumentException('请选择生成任务');
        }
        $job = self::ownedJob($user, $input);
        $asset = self::output($job)->findOrEmpty();
        $videoId = $asset['gateway_resource_id'] ?? null;
        if ($job['status'] !== 'completed' || !ModelHubVideoClient::isVideoId($videoId)
            || ($videoHash !== null && !hash_equals($videoHash, hash('sha256', $videoId)))) {
            return null;
        }
        return ModelHubVideoClient::configured()->openContent($videoId);
    }

    public static function templateVideo(int $user, int $projectId, int $jobId): array
    {
        $job = self::jobs($user)->where(['project_id' => $projectId, 'id' => $jobId])->findOrEmpty();
        if ($job->isEmpty() || $job['status'] !== 'completed') {
            throw new InvalidArgumentException('请选择来源项目中已完成的视频');
        }

        self::shot($user, $projectId, (int)$job['shot_id']);
        $asset = self::output($job)->findOrEmpty();
        if (self::call($job)['status'] !== 'settled' || $asset->isEmpty()
            || !ModelHubVideoClient::isVideoId($asset['gateway_resource_id'])) {
            throw new InvalidArgumentException('请选择已结算且可以播放的视频');
        }

        try {
            return ModelHubVideoClient::configured()->content((string)$asset['gateway_resource_id'])
                + ['size' => (string)$job['size']];
        } catch (RequestException $error) {
            throw new RuntimeException('暂时无法从 Model Hub 读取模板成片', previous: $error);
        }
    }

    /** WEBHOOK 已验签，并依据调用单恢复租户。原镜头被删时仍结算该次调用。 */
    public static function notify(int $callId, int $user, array $event): int
    {
        $job = self::jobs($user)->where('model_hub_call_id', $callId)->findOrEmpty();
        if ($job->isEmpty()) {
            return 404;
        }
        $call = ModelHubVideoService::applyNotification(self::call($job), $event);
        self::finish($job, $call);
        try {
            MiniDramaAutoEdit::afterShot($user, (int)$job['project_id'], (int)$job['id']);
        } catch (\Throwable $error) {
            \think\facade\Log::error('[minidrama] 自动成片暂未提交，等待回调重试：' . $error->getMessage());
            return 503;
        }
        return ModelHubMediaSettlement::pending($call) ? 503 : 204;
    }

    private static function options(array $input): array
    {
        [$projectId, $shotId] = self::shotIds($input);
        return ['project_id' => $projectId, 'shot_id' => $shotId] + self::videoSpec($input);
    }

    private static function videoSpec(array $input): array
    {
        $provider = $input['provider'] ?? null;
        $model = $input['model'] ?? null;
        $size = $input['size'] ?? null;
        $seconds = $input['seconds'] ?? null;
        if (!ModelHubVideoClient::isRoute($provider, $model) || !ModelHubVideoClient::isSize($size)) {
            throw new InvalidArgumentException('请选择生成模型和分辨率');
        }
        if ((!is_int($seconds) && !is_string($seconds)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$seconds)
            || (int)$seconds > 4294967295) {
            throw new InvalidArgumentException('请选择有效的生成时长（正整数秒）');
        }
        return ['provider' => $provider, 'model' => $model, 'size' => $size, 'seconds' => (int)$seconds];
    }

    private static function shotIds(array $input): array
    {
        return [
            MiniDramaLibrary::id($input['project_id'] ?? null) ?? throw new InvalidArgumentException('请选择剧本'),
            MiniDramaLibrary::id($input['shot_id'] ?? null) ?? throw new InvalidArgumentException('请选择已保存的镜头'),
        ];
    }

    private static function shot(int $user, int $projectId, int $shotId, bool $lock = false): array
    {
        $project = MiniDramaScripts::project($user, $projectId, $lock);
        $query = MiniDramaShot::where(['id' => $shotId, 'project_id' => $projectId, 'user_id' => $user])->whereNull('delete_time');
        $shot = ($lock ? $query->lock(true) : $query)->findOrEmpty();
        if ($shot->isEmpty()) {
            throw new InvalidArgumentException('镜头不存在');
        }
        return [$project, $shot];
    }

    private static function prompt(MiniDramaShot $shot): string
    {
        $visual = trim((string)$shot['prompt_template']);
        if ($visual === '') {
            throw new InvalidArgumentException('请先保存镜头的画面描述');
        }
        $dialogue = trim((string)$shot['dialogue']);
        $prompt = $dialogue === '' ? $visual : $visual . "\n台词：" . $dialogue;
        if (mb_strlen($prompt, 'UTF-8') > 5000) {
            throw new InvalidArgumentException('画面描述和台词合计最多 5000 字');
        }
        return $prompt;
    }

    private static function quoteSpec(array $options): array
    {
        return [
            'capability' => 'video', 'model' => $options['model'], 'size' => $options['size'], 'seconds' => $options['seconds'],
        ];
    }

    private static function liveQuote(array $options, array $references): array
    {
        return ModelHubVideoClient::configured()->quoteVideo($options['provider'], self::quoteSpec($options),
            $references['image'], $references['video'], $references['audio']);
    }

    private static function quoteKey(int $user, array $options, string $prompt, array $quote, array $manifest, array $link): string
    {
        $parts = [
            (int)request()->tenantId, $user, $options, $prompt, $quote['estimated_amount_nano'], $quote['sku_id'], $quote['price_version'],
        ];
        if ($manifest !== []) {
            $parts[] = $manifest;
        }
        if ($link) {
            $parts[] = $link;
        }
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    private static function checkReplay(MiniDramaJob $job, array $options, string $quoteKey): void
    {
        if ((int)$job['project_id'] !== $options['project_id'] || (int)$job['shot_id'] !== $options['shot_id']
            || $job['provider'] !== $options['provider'] || $job['model'] !== $options['model'] || $job['size'] !== $options['size']
            || (int)($job['input_json']['seconds'] ?? 0) !== $options['seconds']
            || ($job['input_json']['quote_key'] ?? '') !== $quoteKey) {
            throw new InvalidArgumentException('该请求号已用于其他镜头或生成参数');
        }
    }

    private static function ownedJob(int $user, array $input): MiniDramaJob
    {
        [$projectId, $shotId] = self::shotIds($input);
        self::shot($user, $projectId, $shotId);
        $jobId = MiniDramaLibrary::id($input['job_id'] ?? null);
        $query = self::jobs($user)->where(['project_id' => $projectId, 'shot_id' => $shotId]);
        $job = ($jobId === null ? $query->order('id', 'desc') : $query->where('id', $jobId))->findOrEmpty();
        if ($jobId !== null && $job->isEmpty()) {
            throw new InvalidArgumentException('镜头生成任务不存在');
        }
        return $job;
    }

    private static function jobs(int $user): Query
    {
        return MiniDramaJob::where(['user_id' => $user, 'action' => self::ACTION]);
    }

    private static function call(MiniDramaJob $job): ModelHubCall
    {
        $call = ModelHubVideoService::ownedCall((int)$job['model_hub_call_id'], (int)$job['user_id']);
        if ($call->isEmpty() || ($call['result']['minidrama_shot_video'] ?? false) !== true) {
            throw new RuntimeException('镜头生成任务缺少 Model Hub 调用单');
        }
        return $call;
    }

    private static function refresh(MiniDramaJob $job): array
    {
        $call = self::call($job);
        if (!empty($call['result']['waiting_for_shot'])) {
            $next = MiniDramaVideoQueue::resume($job, $call, self::material(...));
            if (!$next) {
                return self::describe($job, $call, null);
            }
            return self::finish($job, $next);
        }
        return self::finish($job, ModelHubVideoService::refresh($call));
    }

    private static function output(MiniDramaJob $job): Query
    {
        return self::videoOutputs((int)$job['user_id'])->where(['target_id' => (int)$job['shot_id'], 'job_id' => (int)$job['id']]);
    }

    private static function videoOutputs(int $user): Query
    {
        return MiniDramaAsset::where(['user_id' => $user, 'target_kind' => 'shot', 'media_kind' => 'video', 'output_no' => 1])
            ->whereNull('delete_time');
    }

    private static function finish(MiniDramaJob $job, ModelHubCall $call): array
    {
        // 回调与浏览器轮询可能并发。锁住当前账单和任务后再登记唯一产物。
        [$description, $archiveCall] = Db::transaction(static function () use ($job, $call): array {
            $user = (int)$job['user_id'];
            $bill = ModelHubCall::where(['id' => (int)$call['id'], 'user_id' => $user])->lock(true)->findOrFail();
            $current = self::jobs($user)->where('id', (int)$job['id'])->lock(true)->findOrFail();
            $videoId = $bill['result']['gateway_video_id'] ?? null;
            $status = (string)($bill['result']['video_status'] ?? 'queued');
            if ($bill['status'] === 'needs_review') {
                $status = 'needs_review';
            }
            $asset = $archiveCall = null;
            if ($status === 'completed' && $bill['status'] === 'settled' && ModelHubVideoClient::isVideoId($videoId)) {
                $asset = self::output($current)->findOrEmpty();
                if ($asset->isEmpty()) {
                    $asset = MiniDramaAsset::create([
                        'user_id' => $user, 'target_kind' => 'shot', 'target_id' => (int)$current['shot_id'],
                        'media_kind' => 'video', 'job_id' => (int)$current['id'], 'gateway_resource_id' => $videoId,
                    ]);
                    $archiveCall = $bill;
                    // 首条成片可直接使用，已有选择以及已删除镜头保持原状态。
                    MiniDramaShot::where(['id' => (int)$current['shot_id'], 'user_id' => $user, 'project_id' => (int)$current['project_id']])
                        ->whereNull('delete_time')->whereNull('selected_video_asset_id')->update(['selected_video_asset_id' => (int)$asset['id']]);
                }
            }
            $current->save(['status' => $status, 'reason' => (string)$bill['reason'], 'gateway_task_id' => $videoId]);
            return [self::describe($current, $bill, $asset), $archiveCall];
        });
        if ($archiveCall !== null) {
            MiniDramaVideoPlayback::directLinks((int)$job['user_id'], [$archiveCall]);
        }
        // 回调和轮询均可唤醒下一段，先提交父任务事务及产物，耗时的抽帧在锁外进行。
        if (in_array($description['status'], ['completed', 'failed'], true)) {
            self::wakeFollowing($job);
        }
        return $description;
    }

    private static function wakeFollowing(MiniDramaJob $parent): void
    {
        $jobs = self::jobs((int)$parent['user_id'])->where('project_id', $parent['project_id'])
            ->where('id', '>', $parent['id'])->where('status', 'queued')->select();
        foreach ($jobs as $child) {
            $link = $child['input_json']['continuity'] ?? [];
            if (($link['job_id'] ?? null) === (int)$parent['id'] && ($link['phase'] ?? '') !== 'sent') {
                self::refresh($child);
            }
        }
    }

    private static function describe(MiniDramaJob $job, ?ModelHubCall $bill, ?MiniDramaAsset $asset): array
    {
        return [
            'job_id' => (int)$job['id'], 'status' => (string)$job['status'], 'provider' => (string)$job['provider'],
            'model' => (string)$job['model'], 'size' => (string)$job['size'], 'seconds' => (int)($job['input_json']['seconds'] ?? 0),
            'reserved_points' => self::points((float)($bill['reserved_points'] ?? 0)),
            'charged_points' => self::points((float)($bill['charged_points'] ?? 0)),
            'reason' => (string)$job['reason'], 'asset' => $asset === null ? null : ['id' => (int)$asset['id']],
        ];
    }

    private static function points(float $points): string
    {
        return number_format($points, 2, '.', '');
    }
}
