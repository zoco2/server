<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\minidrama\MiniDramaProject;
use app\common\model\minidrama\MiniDramaShot;
use app\common\model\smart_edit\SmartEditTask;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\smart_edit\SmartEditBillingService;
use app\common\service\smart_edit\SmartEditImsConfigService;
use app\common\service\smart_edit\SmartEditService;
use InvalidArgumentException;
use think\facade\Db;
use think\facade\Log;

final class MiniDramaVideoMerge
{
    private const PROJECT_KEY = 'video_merge';

    public static function status(int $user, int $projectId): array
    {
        [$state, $fingerprint, , $task] = self::snapshot(MiniDramaScripts::project($user, $projectId));
        if ($task !== null) {
            $detail = SmartEditService::detail((int)$task['tenant_id'], $user, (int)$task['id']);
            $state['job'] = self::describe($detail);
            if ($state['ready']) {
                $state['revision'] = self::fingerprint([$fingerprint, $state['reserved_points'], [(int)$detail['id'], $detail['status']]]);
            }
        }
        return $state;
    }

    public static function submit(int $user, int $projectId, mixed $revision): array
    {
        if (!is_string($revision) || !preg_match('/\A[a-f0-9]{64}\z/', $revision)) {
            throw new InvalidArgumentException('请先确认当前分镜和合并费用');
        }

        $created = Db::transaction(static function () use ($user, $projectId, $revision): ?SmartEditTask {
            // 故事保存、镜头生成的提交也锁定同一项目行。
            $project = MiniDramaScripts::project($user, $projectId, true);
            [$state, $fingerprint, $sources, $task, $aspectRatio] = self::snapshot($project);
            if ($task !== null && ($task['status'] === SmartEditTask::STATUS_SUCCESS
                || in_array($task['status'], SmartEditTask::RUNNING_STATUSES, true))) {
                return null;
            }
            if (!$state['ready']) {
                throw new InvalidArgumentException($state['blocked_reason'] ?: '请等待所有当前分镜生成成功后再合并');
            }
            if (!hash_equals($state['revision'], $revision)) {
                throw new InvalidArgumentException('分镜视频或合并费用已更新，请重新确认');
            }

            $tenant = (int)$project['tenant_id'];
            $points = $state['reserved_points'];
            $task = SmartEditService::createTask($tenant, $user, [
                'title' => (string)$project['name'], 'aspect_ratio' => $aspectRatio, 'unit_points' => $points,
                'reference_id' => 'minidrama:' . $projectId,
            ], [], modelHubVideoIds: array_column($sources, 'video_id'));
            SmartEditBillingService::reserve($tenant, $user, $points, 1, (string)$task['task_no']);

            $values = (array)$project['form_values_json'];
            // 早期合并任务没有 reference_id，第一次替换时保留其唯一可核验的项目关联。
            $prior = $values[self::PROJECT_KEY] ?? [];
            $values[self::PROJECT_KEY] = [
                'task_id' => (int)$task['id'], 'source' => $fingerprint,
                'legacy_task_id' => (int)($prior['legacy_task_id'] ?? $prior['task_id'] ?? 0),
            ];
            // 关联成片任务不会改变用户正在编辑的剧本版本。
            $project->isAutoWriteTimestamp(false)->save(['form_values_json' => $values]);
            return $task;
        });

        if ($created !== null) {
            SmartEditService::dispatch($created);
        }
        return self::status($user, $projectId);
    }

    /** 按当前项目关联的剪辑任务取已入库的原始对象，模板无需保存签名 URL 或调用单。 */
    public static function templateOutput(int $user, int $projectId, int $taskId): array
    {
        [, , , $task] = self::snapshot(MiniDramaScripts::project($user, $projectId));
        if ($task === null || (int)$task['id'] !== $taskId || $task['status'] !== SmartEditTask::STATUS_SUCCESS
            || (string)$task['output_uri'] === '') {
            throw new InvalidArgumentException('请选择来源项目已合并完成的成片');
        }

        $fileId = (int)TenantFile::where([
            'tenant_id' => (int)$task['tenant_id'], 'source' => FileEnum::SOURCE_USER, 'source_id' => $user,
            'type' => FileEnum::VIDEO_TYPE, 'uri' => $task['output_uri'], 'storage_domain' => $task['storage_domain'],
            'storage_engine' => $task['storage_engine'],
        ])->value('id');
        if ($fileId <= 0 || MiniDramaProjectTemplates::mediaUrl($user, FileEnum::VIDEO_TYPE, $fileId, true) === '') {
            throw new InvalidArgumentException('合并成片暂时无法播放，请重新选择');
        }

        return [
            'example_video_file_id' => $fileId, 'example_video_storage' => 'smart_edit',
            'ratio' => (string)($task['params_json']['aspect_ratio'] ?? ''),
        ];
    }

    private static function snapshot(MiniDramaProject $project): array
    {
        $id = (int)$project['id'];
        $tenant = (int)$project['tenant_id'];
        $user = (int)$project['user_id'];
        $shotIds = array_map('intval', MiniDramaShot::where(['user_id' => $user, 'project_id' => $id])
            ->whereNull('delete_time')->order('sort_no', 'asc')->order('id', 'asc')->column('id'));
        $total = count($shotIds);
        [$sources, $pending] = $total > 0 ? MiniDramaShotVideos::mergeSources($user, $id, $shotIds) : [[], 0];
        $finished = count($sources);
        $points = SmartEditBillingService::unitPoints();
        $aspectRatio = self::aspectRatio($sources[0]['size'] ?? '');
        $fingerprint = $finished === $total && $total > 0
            ? self::fingerprint([$tenant, $user, $id, $sources, $aspectRatio]) : '';

        $link = (array)($project['form_values_json'][self::PROJECT_KEY] ?? []);
        $task = null;
        if (!empty($link['task_id'])) {
            $stored = SmartEditTask::where(['tenant_id' => $tenant, 'user_id' => $user, 'id' => (int)$link['task_id']])->findOrEmpty();
            if (!$stored->isEmpty() && (($fingerprint !== '' && ($link['source'] ?? '') === $fingerprint)
                || in_array($stored['status'], SmartEditTask::RUNNING_STATUSES, true))) {
                $task = $stored;
            }
        }

        $blocked = '';
        if ($total > SmartEditService::MAX_CLIPS) {
            $blocked = '一次最多合并 ' . SmartEditService::MAX_CLIPS . ' 个分镜';
        } elseif ($finished === $total && $total >= 2) {
            try {
                SmartEditImsConfigService::requirePlatform();
            } catch (\Exception $error) {
                $blocked = $error->getMessage();
            }
        }
        $ready = $total >= 2 && $finished === $total && $blocked === '';
        $priorAttempt = $task === null ? null : [(int)$task['id'], (string)$task['status']];
        return [[
            'ready' => $ready,
            'total_shots' => $total,
            'completed_shots' => $finished,
            'pending_shots' => $pending,
            'reserved_points' => $points,
            'blocked_reason' => $blocked,
            'revision' => $ready ? self::fingerprint([$fingerprint, $points, $priorAttempt]) : '',
            'job' => null,
        ], $fingerprint, $sources, $task, $aspectRatio];
    }

    private static function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** 取首镜头最接近的智能剪辑输出比例。 */
    public static function aspectRatio(string $size): string
    {
        if (!ModelHubVideoClient::isSize($size)) {
            return SmartEditService::DEFAULT_ASPECT_RATIO;
        }
        [$width, $height] = explode('x', $size, 2);
        $distance = [];
        foreach (SmartEditService::OUTPUT_SIZES as $ratio => [$outWidth, $outHeight]) {
            $distance[$ratio] = abs(log(($width / $height) / ($outWidth / $outHeight)));
        }
        asort($distance);
        return array_key_first($distance);
    }

    private static function describe(array $task): array
    {
        $status = match ($task['status']) {
            SmartEditTask::STATUS_PENDING, SmartEditTask::STATUS_SUBMITTING => 'queued',
            SmartEditTask::STATUS_PROCESSING => 'in_progress',
            SmartEditTask::STATUS_SUCCESS => 'completed',
            default => 'failed',
        };
        $video = '';
        $reason = $status === 'failed' ? '视频合并失败，请重试' : '';
        if ($status === 'completed') {
            $video = $task['output_url'];
            $config = SmartEditImsConfigService::getPlatform();
            if ($video !== '' && !empty($config['private_access']) && $task['storage_domain'] === $config['domain']) {
                try {
                    $video = SmartEditImsConfigService::objectUrl($config, $task['output_uri']);
                } catch (\Throwable $error) {
                    Log::warning('[minidrama] 合并视频签名失败 task=' . $task['id'] . ' ' . $error->getMessage());
                    $video = '';
                    $reason = '合并视频暂时无法播放';
                }
            }
        }
        return ['id' => (int)$task['id'], 'status' => $status, 'video_url' => $video, 'reason' => $reason];
    }
}
