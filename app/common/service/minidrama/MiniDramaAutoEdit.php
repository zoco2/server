<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaAutoEditPlan;
use app\common\service\smart_edit\SmartEditBillingService;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\smart_edit\SmartEditSubtitleStyle;
use app\common\service\smart_edit\VideoEditService;
use InvalidArgumentException;
use think\facade\Db;

final class MiniDramaAutoEdit
{
    public static function register(int $user, array $input): array
    {
        $projectId = MiniDramaLibrary::id($input['project_id'] ?? null);
        $ids = $input['job_ids'] ?? null;
        $merge = $input['merge'] ?? false;
        $subtitles = $input['subtitles'] ?? false;
        $points = $input['expected_unit_points'] ?? null;
        if (!$projectId || !is_array($ids) || !array_is_list($ids) || !$ids
            || count($ids) > SmartEditService::MAX_CLIPS
            || array_filter($ids, static fn($id) => !is_int($id) || $id <= 0)
            || count(array_unique($ids)) !== count($ids)
            || !is_bool($merge) || !is_bool($subtitles) || (!$subtitles && (!$merge || count($ids) < 2))
            || !is_int($points) || $points < 0) {
            throw new InvalidArgumentException('自动成片参数无效');
        }
        $options = [
            'job_ids' => $ids, 'merge' => $merge, 'subtitles' => $subtitles,
            'style' => $subtitles ? VideoEditService::subtitleStyle($input) : [],
            'expected_unit_points' => $points, 'work_group_id' => $input['work_group_id'] ?? 0,
        ];
        $key = hash('sha256', json_encode([$projectId, $ids], JSON_THROW_ON_ERROR));
        $plan = Db::transaction(static function () use ($user, $projectId, $key, $options) {
            $project = MiniDramaScripts::project($user, $projectId, true);
            $existing = MiniDramaAutoEditPlan::where(['user_id' => $user, 'request_key' => $key])->find();
            if ($existing !== null) {
                return $existing;
            }
            MiniDramaShotVideos::autoEditSources($user, $projectId, $options['job_ids']);
            SmartEditService::lockOutputGroup((int)$project['tenant_id'], $user, $options);
            return MiniDramaAutoEditPlan::create([
                'tenant_id' => (int)$project['tenant_id'], 'user_id' => $user,
                'project_id' => $projectId, 'request_key' => $key, 'options' => $options,
                'status' => 'waiting', 'task_ids' => [],
            ]);
        });
        self::advance($plan);
        return self::describe($plan->refresh());
    }

    public static function status(int $user, int $id): array
    {
        $plan = MiniDramaAutoEditPlan::where(['id' => $id, 'user_id' => $user])->findOrEmpty();
        if ($plan->isEmpty()) {
            throw new InvalidArgumentException('自动成片计划不存在');
        }
        return self::describe($plan);
    }

    public static function cancel(int $user, int $id): array
    {
        MiniDramaAutoEditPlan::where(['id' => $id, 'user_id' => $user, 'status' => 'waiting'])
            ->update(['status' => 'canceled']);
        return self::status($user, $id);
    }

    public static function afterShot(int $user, int $projectId, int $jobId): void
    {
        foreach (MiniDramaAutoEditPlan::where([
            'user_id' => $user, 'project_id' => $projectId, 'status' => 'waiting',
        ])->select() as $plan) {
            if (in_array($jobId, $plan['options']['job_ids'], true)) {
                self::advance($plan);
            }
        }
    }

    private static function advance(MiniDramaAutoEditPlan $plan): void
    {
        try {
            $tasks = Db::transaction(static function () use ($plan) {
                $user = (int)$plan['user_id'];
                $projectId = (int)$plan['project_id'];
                $current = MiniDramaAutoEditPlan::where(['id' => (int)$plan['id'], 'user_id' => $user])->lock(true)->findOrFail();
                if ($current['status'] !== 'waiting') {
                    return [];
                }
                $options = $current['options'];
                $sources = MiniDramaShotVideos::autoEditSources(
                    $user, $projectId, $options['job_ids'], !empty($options['style']['options']['align_dialogue'])
                );
                if (in_array('failed', array_column($sources, 'state'), true)) {
                    $current->save(['status' => 'failed', 'error_message' => '部分分镜生成失败，已停止自动成片']);
                    return [];
                }
                if (in_array('waiting', array_column($sources, 'state'), true)) {
                    return [];
                }

                $points = SmartEditBillingService::unitPoints();
                if ($points > $options['expected_unit_points']) {
                    $current->save(['status' => 'failed', 'error_message' => '剪辑单价已更新，请重新确认']);
                    return [];
                }
                $tenant = (int)$plan['tenant_id'];
                $project = MiniDramaScripts::project($user, $projectId);
                $group = SmartEditService::lockOutputGroup($tenant, $user, $options);
                $batches = $options['merge'] ? [$sources] : array_map(static fn(array $source) => [$source], $sources);
                $tasks = [];
                foreach ($batches as $batch) {
                    $task = SmartEditService::createTask($tenant, $user, [
                        'title' => (string)$project['name'],
                        'aspect_ratio' => MiniDramaVideoMerge::aspectRatio($batch[0]['size']),
                        'unit_points' => $points, 'reference_id' => 'minidrama:' . $projectId,
                        'subtitle_mode' => $options['subtitles'] ? 'AI_ASR' : '',
                        'auto_subtitle_style' => SmartEditSubtitleStyle::withDialogue($options['style'], $batch),
                    ], [], workGroupId: $group, modelHubVideoIds: array_column($batch, 'video_id'));
                    SmartEditBillingService::reserve($tenant, $user, $points, 1, (string)$task['task_no']);
                    $tasks[] = $task;
                }
                $current->save([
                    'status' => 'submitted',
                    'task_ids' => array_map(static fn($task): int => (int)$task['id'], $tasks),
                ]);
                return $tasks;
            });
        } catch (InvalidArgumentException | \RuntimeException $error) {
            if (!$error instanceof InvalidArgumentException && !str_ends_with($error->getMessage(), '不足，请充值')) {
                throw $error;
            }
            MiniDramaAutoEditPlan::where(['id' => (int)$plan['id'], 'user_id' => (int)$plan['user_id'], 'status' => 'waiting'])
                ->update(['status' => 'failed', 'error_message' => $error->getMessage()]);
            return;
        }

        foreach ($tasks as $task) {
            SmartEditService::dispatch($task);
        }
    }

    private static function describe(MiniDramaAutoEditPlan $plan): array
    {
        return [
            'id' => (int)$plan['id'], 'status' => (string)$plan['status'],
            'task_ids' => $plan['task_ids'], 'error_message' => (string)$plan['error_message'],
        ];
    }
}
