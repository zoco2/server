<?php

namespace app\common\job;

use app\common\service\smart_edit\SmartEditFailure;
use app\common\model\smart_edit\SmartEditTask;
use app\common\service\model_hub\RemixBatchMedia;
use app\common\service\smart_edit\SmartEditBillingService;
use app\common\service\smart_edit\SmartEditImsConfigService;
use app\common\service\smart_edit\SmartEditMaterialService;
use app\common\service\smart_edit\SmartEditModelHubClips;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\smart_edit\ImsClient;
use app\common\service\smart_edit\ImsApiException;
use think\facade\Log;

/**
 * 智能剪辑：把已落库的 Timeline 提交到 IMS。
 *
 * 提交改到消费端执行，接口只负责建任务和投递，避免 IMS 接口慢或超时
 * 把用户请求拖死。任务行在投递前已经写好 timeline_json，消费端可直接重放。
 *
 * 消息体带的是任务 ID 数组，单任务就是长度为 1 的数组；
 * 批量场景（分镜混剪等）一次投递多条，逐条提交，互不影响。
 */
class SmartEditSubmitJob extends Job implements RetryOnDnsFailure
{
    /** 单条任务最多尝试 3 次（首次 + 两次重投） */
    public const MAX_ATTEMPTS = 3;

    /** 单条消息最多携带的任务数，避免一次消息过长、执行过久 */
    public const MAX_TASKS_PER_JOB = 50;

    /** 重投间隔（秒） */
    private const RETRY_DELAY = 10;

    /** 提交是串行的 HTTP 请求 */
    protected int $timeout = 60;

    public function handle()
    {
        $taskIds = self::normalizeTaskIds($this->data);
        if ($taskIds === []) {
            throw new \RuntimeException('SmartEditSubmitJob 缺少 task_ids');
        }

        $attempt = (int)($this->data['attempt'] ?? 0);
        $tenantId = (int)($this->tenantId ?? 0);
        Log::channel('mns')->info(sprintf(
            '[smart_edit] submit job start tenant=%d attempt=%d ids=%s pid=%d',
            $tenantId,
            $attempt,
            implode(',', $taskIds),
            getmypid()
        ));

        $failures = [];
        foreach ($taskIds as $taskId) {
            $task = SmartEditTask::findOrEmpty($taskId);
            if ($task->isEmpty()) {
                Log::channel('mns')->warning('[smart_edit] submit job skipped, task not found id=' . $taskId);
                continue;
            }
            // 手动重试会更新预占轮次，旧消息即使看到「提交中」也要跳过。
            if ((string)$task['status'] !== SmartEditTask::STATUS_SUBMITTING
                || (string)$task['provider_job_id'] !== ''
                || SmartEditBillingService::attempt($task) !== (int)($this->data['billing_attempt'] ?? 0)) {
                Log::channel('mns')->info(sprintf(
                    '[smart_edit] submit job skipped id=%d status=%s',
                    $taskId,
                    (string)$task['status']
                ));
                continue;
            }
            // 消息里的租户用于还原上下文；任务自身的 tenant_id 是权威值
            if ($tenantId > 0 && (int)$task['tenant_id'] !== $tenantId) {
                Log::channel('mns')->error(sprintf(
                    '[smart_edit] submit job tenant mismatch id=%d job_tenant=%d task_tenant=%d',
                    $taskId,
                    $tenantId,
                    (int)$task['tenant_id']
                ));
                continue;
            }

            if ((array)$task['timeline_json'] === []) {
                SmartEditBillingService::fail($task, [
                    'status' => SmartEditTask::STATUS_FAILED,
                    'error_code' => 'TIMELINE_MISSING',
                    'error_message' => '任务参数缺失，无法提交',
                    'finish_time' => time(),
                    'update_time' => time(),
                ]);
                continue;
            }
            $stage = 'clip_config';
            $clip = 0;
            $urls = [];
            try {
                if ($this->stageNextClip($task, $stage, $clip, $urls)) {
                    continue;
                }
            } catch (\Throwable $error) {
                SmartEditFailure::report($stage, (string)$task['task_no'], $error, $clip);
                $failures[SmartEditFailure::message($error, SmartEditFailure::CLIP)][] = $taskId;
                continue;
            }
            $uncertain = false;
            SmartEditBillingService::withCurrentTask($task, function ($locked) use (&$failures, $taskId, $urls, &$uncertain) {
                $failure = $this->submitOne($locked, $urls, $uncertain);
                if ($failure !== null && !$uncertain) {
                    $failures[$failure][] = $taskId;
                }
            });
            if ($uncertain) {
                $this->finishFailure([$taskId], $tenantId, $this->data['model_hub_clip_index'] ?? null, SmartEditFailure::SUBMIT);
            }
        }

        foreach ($failures as $message => $taskIds) {
            $this->retryOrFail($taskIds, $attempt, $tenantId, $this->data['model_hub_clip_index'] ?? null, $message);
        }
    }

    /** 每条消息至多转存一个缺少直链的分镜。可直接提交时只在内存中传递本次签名。 */
    private function stageNextClip(SmartEditTask $task, string &$stage, int &$clip, array &$urls): bool
    {
        $params = (array)$task['params_json'];
        $index = (int)($params['next_model_hub_clip'] ?? 0);
        $attempt = (int)($this->data['attempt'] ?? 0);
        if (($this->data['model_hub_clip_index'] ?? $index) !== $index
            || ($params['model_hub_submit_attempt'] ?? -1) >= $attempt) {
            return true;
        }
        $ids = $params['model_hub_video_ids'] ?? [];
        if (!$ids) {
            return false;
        }

        $config = SmartEditImsConfigService::requirePlatform();
        SmartEditModelHubClips::checkConfig($task, $config);
        $staged = SmartEditModelHubClips::stagedIndexes($params);
        $pending = array_diff_key($ids, array_flip($staged));
        $urls = SmartEditModelHubClips::directUrls(array_values($pending));
        $missing = array_diff($pending, array_keys($urls));
        if (!$missing) {
            return !$this->claimSubmission($task, $index, $attempt);
        }

        $source = array_key_first($missing);
        $position = $params['model_hub_clip_positions'][$source] ?? $source;
        $clip = $position + 1;
        SmartEditModelHubClips::stage($config, $params['clips'][$position]['uri'], $ids[$source], $stage);
        $stage = 'clip_progress';
        $advanced = false;
        SmartEditBillingService::withCurrentTask($task, static function (SmartEditTask $locked) use ($index, $source, $staged, $attempt, &$advanced) {
            $params = (array)$locked['params_json'];
            if ((int)($params['next_model_hub_clip'] ?? 0) === $index
                && ($params['model_hub_submit_attempt'] ?? -1) < $attempt) {
                $params['model_hub_staged_indexes'] = [...$staged, $source];
                $params['next_model_hub_clip'] = $index + 1;
                $params['model_hub_stage_recoveries'] = 0;
                unset($params['model_hub_submit_attempt']);
                $locked->save([
                    'params_json' => $params, 'update_time' => time(),
                    'next_poll_time' => time() + SmartEditService::CLIP_STAGE_TIMEOUT,
                ]);
                $advanced = true;
            }
        });
        if ($advanced) {
            try {
                self::dispatch([
                    'task_ids' => [(int)$task['id']], 'billing_attempt' => SmartEditBillingService::attempt($task),
                    'model_hub_clip_index' => $index + 1,
                ], 0, '', (int)$task['tenant_id']);
            } catch (\Throwable $error) {
                SmartEditFailure::report('clip_dispatch', (string)$task['task_no'], $error, $clip);
                // 投递层已经对明确的 DNS 失败退避过一次。收不到应答时不能再自行发送一条新消息。
                $this->finishFailure(
                    [(int)$task['id']], (int)$task['tenant_id'], $index + 1,
                    SmartEditFailure::message($error, SmartEditFailure::QUEUE)
                );
            }
        }
        return true;
    }

    /** 在调用 IMS 之前单独提交标记，避免进程被中断后由轮询或同一条消息重放外部请求。 */
    private function claimSubmission(SmartEditTask $task, int $index, int $attempt): bool
    {
        $claimed = false;
        SmartEditBillingService::withCurrentTask($task, static function (SmartEditTask $locked) use ($index, $attempt, &$claimed) {
            $params = (array)$locked['params_json'];
            if ((int)($params['next_model_hub_clip'] ?? 0) !== $index
                || ($params['model_hub_submit_attempt'] ?? -1) >= $attempt) {
                return;
            }
            $params['model_hub_submit_attempt'] = $attempt;
            $locked->save(['params_json' => $params, 'next_poll_time' => 0, 'update_time' => time()]);
            $claimed = true;
        });
        return $claimed;
    }

    /**
     * 提交单条任务。
     *
     * @param SmartEditTask $task 任务
     * @return string|null 失败时返回用户提示，由调用方统一安排重投
     */
    private function submitOne(SmartEditTask $task, array $urls, bool &$uncertain): ?string
    {
        $sending = false;
        $timeline = (array)$task['timeline_json'];
        try {
            $config = SmartEditImsConfigService::requirePlatform();
            $params = (array)$task['params_json'];
            // 签名从提交时开始计时，避免排队或重试时素材链接过期。
            if (isset($params['remix_media'])) {
                $key = RemixBatchMedia::movieKey((int)$task['tenant_id'], (int)$task['user_id'], $params['reference_id']);
                if ($params['remix_media']['bucket'] !== $config['bucket'] || $task['region'] !== $config['region']
                    || $task['storage_domain'] !== $config['domain'] || $params['remix_media']['uri'] !== $key) {
                    throw new \RuntimeException('复刻视频存储已更新，请重新合并');
                }
                $timeline['VideoTracks'][0]['VideoTrackClips'][0]['MediaURL'] =
                    SmartEditImsConfigService::signedOriginUrl($config, $key);
            }
            if (!empty($params['model_hub_video_ids'])) {
                SmartEditModelHubClips::checkConfig($task, $config);
                if (($params['model_hub_submit_attempt'] ?? null) !== (int)($this->data['attempt'] ?? 0)
                    || (isset($this->data['model_hub_clip_index'])
                        && $this->data['model_hub_clip_index'] !== (int)($params['next_model_hub_clip'] ?? 0))) {
                    return null;
                }
                $offset = empty($params['cover_uri']) ? 0 : 1;
                foreach ($params['model_hub_video_ids'] as $index => $id) {
                    $position = $params['model_hub_clip_positions'][$index] ?? $index;
                    $timeline['VideoTracks'][0]['VideoTrackClips'][$position + $offset]['MediaURL'] =
                        $urls[$id] ?? SmartEditImsConfigService::signedOriginUrl($config, $params['clips'][$position]['uri']);
                }
            }
            [$outputWidth, $outputHeight] = SmartEditService::resolveOutputSize((string)($params['aspect_ratio'] ?? ''));
            $output = SmartEditMaterialService::outputTarget($config, (string)$task['task_no']);

            $client = new ImsClient($config['access_key'], $config['secret_key'], $config['region']);
            $sending = !empty($params['model_hub_video_ids']);
            $jobId = $client->submit($timeline, $output['url'], $outputWidth, $outputHeight);
        } catch (\Throwable $e) {
            // 已发出却未收到有效回执时，无法确认 IMS 是否已受理，不能改走转存或再次提交。
            $uncertain = $sending && !($e instanceof ImsApiException);
            SmartEditFailure::report('ims_submit', (string)$task['task_no'], $e);
            return SmartEditFailure::message($e, SmartEditFailure::SUBMIT);
        }

        $task->save([
            'provider_job_id' => $jobId,
            'region' => $config['region'],
            'output_target' => $output['uri'],
            'status' => SmartEditTask::STATUS_PROCESSING,
            'error_code' => '',
            'error_message' => '',
            'next_poll_time' => time() + 5,
            'update_time' => time(),
        ]);
        Log::channel('mns')->info(sprintf(
            '[smart_edit] submitted task=%s id=%d ims_job=%s',
            (string)$task['task_no'],
            (int)$task['id'],
            $jobId
        ));
        return null;
    }

    /**
     * 只把失败的任务重新投递，次数用尽才落失败。
     *
     * 消费端不会调用 Job::failed()，所以重试不能依赖 MNS 重投；
     * 这里按消息里带的 attempt 计数显式重投，避免任务永久停在 submitting。
     *
     * @param array<int, int> $taskIds  失败的任务 ID
     * @param int             $attempt  已尝试次数
     * @param int             $tenantId 租户 ID
     */
    private function retryOrFail(array $taskIds, int $attempt, int $tenantId, ?int $clipIndex, string $message): void
    {
        $nextAttempt = $attempt + 1;
        Log::channel('mns')->error(sprintf(
            '[smart_edit] submit failed ids=%s attempt=%d/%d',
            implode(',', $taskIds),
            $nextAttempt,
            self::MAX_ATTEMPTS
        ));

        // 队列重投仍属于同一轮预占，耗尽重投机会才标记失败。
        if ($nextAttempt < self::MAX_ATTEMPTS && $tenantId > 0) {
            try {
                self::dispatch(
                    ['task_ids' => array_values($taskIds), 'attempt' => $nextAttempt,
                        'billing_attempt' => (int)($this->data['billing_attempt'] ?? 0)]
                        + ($clipIndex === null ? [] : ['model_hub_clip_index' => $clipIndex]),
                    self::RETRY_DELAY,
                    '',
                    $tenantId
                );
                return;
            } catch (\Throwable $dispatchError) {
                SmartEditFailure::report('retry_dispatch', implode(',', $taskIds), $dispatchError);
                $message = SmartEditFailure::message($dispatchError, SmartEditFailure::QUEUE);
            }
        }
        $this->finishFailure($taskIds, $tenantId, $clipIndex, $message);
    }

    private function finishFailure(array $taskIds, int $tenantId, ?int $clipIndex, string $message): void
    {
        SmartEditBillingService::failSubmission($tenantId, $taskIds, (int)($this->data['billing_attempt'] ?? 0), [
            'status' => SmartEditTask::STATUS_FAILED, 'error_code' => 'SUBMIT_FAILED',
            'error_message' => $message, 'finish_time' => time(), 'update_time' => time(),
        ], $clipIndex);
    }

    /**
     * 归一化任务 ID：支持 task_ids 数组，也接受旧的单个 task_id 消息。
     *
     * @param array<string, mixed> $data 任务数据
     * @return array<int, int> 去重后的任务 ID，顺序保持入参顺序
     */
    public static function normalizeTaskIds(array $data): array
    {
        $raw = $data['task_ids'] ?? null;
        if ($raw === null && isset($data['task_id'])) {
            $raw = [$data['task_id']];
        }
        if (!is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $id) {
            $id = (int)$id;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return array_slice($ids, 0, self::MAX_TASKS_PER_JOB);
    }
}
