<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\service\model_hub\ModelHubRuntimeService;
use app\common\service\model_hub\ModelHubAudioClient;
use InvalidArgumentException;
use think\facade\Db;

final class MiniDramaGenerationProgress
{
    public static function mergeScript(array &$values, array $input): void
    {
        // 旧客户端编辑分镜后，不能把旧起草结果自动套用到新的分镜。
        unset($values['pending_script']);
        $pending = $input['pending_script'] ?? null;
        if ($pending === null) {
            return;
        }
        $prompt = $pending['prompt'] ?? null;
        if (!is_array($pending) || !is_string($prompt) || trim($prompt) === ''
            || mb_strlen($prompt, 'UTF-8') > 6000 || !isset($values['draft_config'])) {
            throw new InvalidArgumentException('起草任务资料无效');
        }
        $entry = [
            'id' => MiniDramaScriptGeneration::requestId($pending['id'] ?? null),
            'prompt' => trim($prompt),
        ];
        if (array_key_exists('plot_mode', $pending) && $pending['plot_mode'] !== null && $pending['plot_mode'] !== '') {
            if ($pending['plot_mode'] !== 'smart') {
                throw new InvalidArgumentException('起草任务的爆款剧情模式无效');
            }
            $entry['plot_mode'] = 'smart';
        } elseif (array_key_exists('skill_id', $pending) && $pending['skill_id'] !== null && $pending['skill_id'] !== '') {
            $skillId = MiniDramaLibrary::id($pending['skill_id']);
            if ($skillId === null) {
                throw new InvalidArgumentException('起草任务的爆款剧情无效');
            }
            $entry['skill_id'] = $skillId;
        }
        $values['pending_script'] = $entry;
    }

    public static function script(int $user, array $input): array
    {
        $project = self::project($user, $input);
        $pending = $project['pending_script'] ?? null;
        if (!$pending || $pending['id'] !== ($input['request_id'] ?? null)) {
            throw new InvalidArgumentException('当前起草任务已变更，请重新打开项目');
        }
        $plotMode = $pending['plot_mode'] ?? ($project['draft_config']['plot_mode'] ?? null);
        $skillId = $plotMode === 'smart' ? null : ($pending['skill_id'] ?? ($project['draft_config']['skill_id'] ?? null));
        return MiniDramaScriptGeneration::generate($user, [
            'request_id' => $pending['id'], 'prompt' => $pending['prompt'],
            'role_ids' => $project['role_ids'], 'product_id' => $project['product_id'],
            'store_id' => $project['store_id'],
        ] + ($plotMode === 'smart' ? ['plot_mode' => 'smart'] : ($skillId !== null ? ['skill_id' => $skillId] : [])), true);
    }

    public static function voice(int $user, array $input): array
    {
        $project = self::project($user, $input);
        $roleId = MiniDramaLibrary::id($input['role_id'] ?? null);
        $assetId = MiniDramaLibrary::id($input['asset_id'] ?? null);
        foreach ($project['visual_plan']['rows'] ?? [] as $row) {
            if (!$roleId || !$assetId || $row['kind'] !== 'role' || ($row['reference_id'] ?? null) !== $roleId
                || ($row['asset_id'] ?? null) !== $assetId || empty($row['generated'])
                || !in_array($row['voice_state'] ?? '', ['pending', 'incomplete'], true)) {
                continue;
            }
            MiniDramaLibrary::requireRoleCovers($user, [$roleId => $assetId]);
            $requestId = "drama-voice-$roleId-$assetId";
            $call = ModelHubRuntimeService::findReceiptForUser($user, 'audio-generation:' . $requestId,
                ModelHubAudioClient::CAPABILITY);
            return ['call_id' => $call && ($call['result']['request_id'] ?? null) === $requestId
                ? (int)$call['id'] : null];
        }
        throw new InvalidArgumentException('角色或配音任务已变更，请重新打开项目');
    }

    private static function project(int $user, array $input): array
    {
        $id = MiniDramaLibrary::id($input['project_id'] ?? null) ?? throw new InvalidArgumentException('请选择剧本');
        return MiniDramaScripts::describe(MiniDramaScripts::project($user, $id));
    }

    public static function saveVisuals(int $user, array $input): array
    {
        $id = MiniDramaLibrary::id($input['project_id'] ?? null) ?? throw new InvalidArgumentException('请选择剧本');
        return Db::transaction(static function () use ($user, $id, $input): array {
            $project = MiniDramaScripts::project($user, $id, true);
            $shots = MiniDramaShots::currentForEdit($user, MiniDramaScripts::describe($project), $input['revision'] ?? null);
            $values = (array)$project['form_values_json'];
            $original = $values['visual_plan'] ?? [];
            if (($original['applied'] ?? true) || ($input['visual_plan']['applied'] ?? true) || isset($values['pending_script'])) {
                throw new InvalidArgumentException('当前项目没有可更新的待关联素材');
            }
            MiniDramaVisualPlan::merge($user, $values, ['visual_plan' => $input['visual_plan']], count($shots), []);
            $plan = $values['visual_plan'] ?? [];
            if (self::subjects($original) != self::subjects($plan)) {
                throw new InvalidArgumentException('分镜设定发生变化，请重新打开项目');
            }
            if ($original != $plan) {
                $project->save(['form_values_json' => $values]);
            }
            return ['revision' => MiniDramaShots::list($user, $id)['revision']];
        });
    }

    private static function subjects(array $plan): array
    {
        $plan['rows'] = array_map(static fn(array $row): array => [
            $row['kind'], $row['name'], $row['prompt'], $row['shot_indexes'], $row['voice_direction'] ?? null,
        ], $plan['rows'] ?? []);
        return $plan;
    }
}
