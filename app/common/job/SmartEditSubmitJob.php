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
            try {
                if ($this->stageNextClip($task, $stage)) {
                    continue;
                }
            } catch (\Throwable $error) {
                $clip = (int)($task['params_json']['next_model_hub_clip'] ?? 0) + 1;
                SmartEditFailure::report($stage, (string)$task['task_no'], $error, $clip);
                $failures[SmartEditFailure::message($error, SmartEditFailure::CLIP)][] = $taskId;
                continue;
            }
            SmartEditBillingService::withCurrentTask($task, function ($locked) use (&$failures, $taskId) {
                $failure = $this->submitOne($locked);
                if ($failure !== null) {
                    $failures[$failure][] = $taskId;
                }
            });
        }

        foreach ($failures as $message => $taskIds) {
            $this->retryOrFail($taskIds, $attempt, $tenantId, $this->data['model_hub_clip_index'] ?? null, $message);
        }
    }

    /** 一条消息准备一段素材，成功后继续投递。准备进度随任务存储。 */
    private function stageNextClip(SmartEditTask $task, string &$stage): bool
    {
        $params = (array)$task['params_json'];
        $index = (int)($params['next_model_hub_clip'] ?? 0);
        if (isset($this->data['model_hub_clip_index']) && ($this->data['model_hub_clip_index'] !== $index)) {
            return true;
        }
        if (!isset($params['model_hub_video_ids'][$index])) {
            return false;
        }

        $config = SmartEditImsConfigService::requirePlatform();
        SmartEditModelHubClips::checkConfig($task, $config);
        SmartEditModelHubClips::stage($config, $params['clips'][$index]['uri'], $params['model_hub_video_ids'][$index], $stage);
        $stage = 'clip_progress';
        $advanced = false;
        SmartEditBillingService::withCurrentTask($task, static function (SmartEditTask $locked) use ($index, &$advanced) {
            $params = (array)$locked['params_json'];
            if ((int)($params['next_model_hub_clip'] ?? 0) === $index) {
                $params['next_model_hub_clip'] = $index + 1;
                $params['model_hub_stage_recoveries'] = 0;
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
                SmartEditFailure::report('clip_dispatch', (string)$task['task_no'], $error, $index + 1);
                // 投递层已经对明确的 DNS 失败退避过一次。收不到应答时不能再自行发送一条新消息。
                $this->finishFailure(
                    [(int)$task['id']], (int)$task['tenant_id'], $index + 1,
                    SmartEditFailure::message($error, SmartEditFailure::QUEUE)
                );
            }
        }
        return true;
    }

    /**
     * 提交单条任务。
     *
     * @param SmartEditTask $task 任务
     * @return string|null 失败时返回用户提示，由调用方统一安排重投
     */
    private function submitOne(SmartEditTask $task): ?string
    {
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
                foreach ($params['clips'] as $index => $clip) {
                    $timeline['VideoTracks'][0]['VideoTrackClips'][$index]['MediaURL'] =
                        SmartEditImsConfigService::signedOriginUrl($config, $clip['uri']);
                }
            }
            [$outputWidth, $outputHeight] = SmartEditService::resolveOutputSize((string)($params['aspect_ratio'] ?? ''));
            $output = SmartEditMaterialService::outputTarget($config, (string)$task['task_no']);

            $client = new ImsClient($config['access_key'], $config['secret_key'], $config['region']);
            $jobId = $client->submit($timeline, $output['url'], $outputWidth, $outputHeight);
        } catch (\Throwable $e) {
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
