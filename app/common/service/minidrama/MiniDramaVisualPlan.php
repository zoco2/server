<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;
use think\facade\Db;

/** 项目私有的生图设定。只保存可恢复的文字和绑定，不接收图片地址、任务凭证或报价。 */
final class MiniDramaVisualPlan
{
    /** 单独编辑分镜时，根据保存前后的镜头 ID 重排设定。新镜头不继承已删除镜头的引用。 */
    public static function reorder(array $plan, array $existing, array $shots): array
    {
        $before = array_keys($existing);
        $positions = [];
        foreach ($shots as $index => $shot) {
            if ($shot['id'] !== null) {
                $positions[$shot['id']] = $index;
            }
        }
        foreach (['rows', 'source'] as $key) {
            foreach ($plan[$key] as $i => $row) {
                $indexes = [];
                foreach ($row['shot_indexes'] as $index) {
                    $id = $before[$index] ?? null;
                    if (isset($positions[$id])) {
                        $indexes[] = $positions[$id];
                    }
                }
                sort($indexes);
                $plan[$key][$i]['shot_indexes'] = $indexes;
            }
        }
        return $plan;
    }

    public static function merge(int $user, array &$values, array $input, int $shotCount, array $removedRoles): void
    {
        $explicit = array_key_exists('visual_plan', $input);
        if (!$explicit && !isset($values['visual_plan'])) {
            return;
        }
        $plan = $explicit ? $input['visual_plan'] : $values['visual_plan'];
        unset($values['visual_plan']);
        if ($plan === null || $plan === []) {
            return;
        }
        if (!is_array($plan) || ($plan['version'] ?? null) !== 1 || !is_bool($plan['applied'] ?? null)) {
            throw new InvalidArgumentException('生图设定版本无效，请刷新后重试');
        }
        $files = $values['reference_file_ids'] ?? [];
        if (!$explicit) {
            // 画布等旧入口没有编辑设定，保留原值，但不保留已经解除的绑定。
            $keep = static fn(array $row): bool => !isset($row['reference_id'])
                || ($row['kind'] === 'role' ? !in_array($row['reference_id'], $removedRoles, true)
                    : in_array($row['reference_id'], $files, true));
            foreach (['rows', 'source'] as $key) {
                $plan[$key] = array_values(array_filter($plan[$key], $keep));
            }
            $plan['scenes'] = array_values(array_filter($plan['scenes'],
                static fn(array $scene): bool => in_array($scene['file_id'], $files, true)));
        } else {
            $plan = self::normalize($user, $plan, $values['role_ids'], $files, $shotCount);
        }
        if ($plan['rows'] !== [] || $plan['scenes'] !== []) {
            $values['visual_plan'] = $plan;
        }
    }

    private static function normalize(int $user, array $plan, array $roles, array $files, int $shotCount): array
    {
        $applied = $plan['applied'];
        $result = [
            'version' => 1,
            'applied' => $applied,
            'style' => self::text($plan, 'style', 2000),
            'ratio' => self::text($plan, 'ratio', 32),
            'rows' => [], 'source' => [], 'scenes' => [],
        ];
        $rows = self::items($plan['rows'] ?? null);
        $source = $applied ? [] : self::items($plan['source'] ?? []);
        // 确认前允许从资料库挑选新角色，但不提前改变项目的正式选角。
        if (!$applied) {
            $choices = array_filter($rows, static fn(array $row): bool => ($row['kind'] ?? null) === 'role');
            $extra = array_values(array_diff(MiniDramaScripts::roleIds(array_column($choices, 'reference_id')), $roles));
            MiniDramaLibrary::requireScriptReferences($user, $extra, null);
            $roles = [...$roles, ...$extra];
        }
        $pending = [];
        foreach ($rows as $row) {
            $fileId = MiniDramaLibrary::id($row['file_id'] ?? null);
            if ($fileId !== null) {
                $pending[] = $fileId;
            }
        }
        $images = [];
        foreach (MiniDramaReferenceMaterials::mentionDetails($user, array_unique([...$files, ...$pending])) as $file) {
            if ($file['kind'] === 'image') {
                $images[] = $file['id'];
            }
        }
        if (array_diff($pending, $images)) {
            throw new InvalidArgumentException('待关联的图片不存在或不可用');
        }
        $scenes = array_intersect($files, $images);
        $seen = [];
        foreach (self::items($plan['scenes'] ?? [], 30) as $scene) {
            $id = MiniDramaLibrary::id($scene['file_id'] ?? null);
            if (!in_array($id, $scenes, true) || isset($seen[$id])) {
                throw new InvalidArgumentException('场景说明必须对应项目中的一张图片');
            }
            $seen[$id] = true;
            $result['scenes'][] = ['file_id' => $id, 'note' => self::text($scene, 'note', 300)];
        }

        $taskIds = [];
        $covers = [];
        foreach ($rows as $row) {
            $item = self::binding($row, $roles, $scenes, $shotCount);
            $fileId = MiniDramaLibrary::id($row['file_id'] ?? null);
            $assetId = MiniDramaLibrary::id($row['asset_id'] ?? null);
            if (($applied && !isset($item['reference_id'])) || ($fileId && isset($item['reference_id']))) {
                throw new InvalidArgumentException('请核对生图设定与项目素材的关联');
            }
            $item['prompt'] = self::text($row, 'prompt', 2000);
            // 旧稿没有此字段。显式空串表示角色无台词，不发起自动试音。
            if ($item['kind'] === 'role' && array_key_exists('voice_direction', $row)) {
                $item['voice_direction'] = trim(self::text($row, 'voice_direction', 300));
            }
            if ($fileId) {
                $item['file_id'] = $fileId;
            }
            if ($assetId) {
                if ($item['kind'] !== 'role' || !isset($item['reference_id'])) {
                    throw new InvalidArgumentException('角色图片与设定不匹配');
                }
                $id = $item['reference_id'];
                if (isset($covers[$id]) && $covers[$id] !== $assetId) {
                    throw new InvalidArgumentException('同一角色的图片不一致');
                }
                $covers[$id] = $assetId;
                $item['asset_id'] = $assetId;
            }
            foreach (['generated', 'review'] as $flag) {
                if (array_key_exists($flag, $row) && !is_bool($row[$flag])) {
                    throw new InvalidArgumentException('生图状态无效');
                }
                if (!empty($row[$flag])) {
                    $item[$flag] = true;
                }
            }
            $task = MiniDramaLibrary::id($row['image_task_id'] ?? null);
            if ($task !== null) {
                if ($applied || $fileId || isset($item['reference_id']) || isset($taskIds[$task])) {
                    throw new InvalidArgumentException('生图任务和待生成素材不匹配');
                }
                $taskIds[$task] = true;
                $item['image_task_id'] = (string)$task;
                $item['review'] = true;
            }
            $voice = $row['voice_state'] ?? null;
            if ($voice !== null) {
                if ($applied || $item['kind'] !== 'role' || !in_array($voice, ['planned', 'pending', 'incomplete'], true)
                    || ($voice === 'planned' && !$task) || ($voice === 'pending' && !$assetId)
                    || ($voice !== 'planned' && (empty($item['generated']) || (!$fileId && !$assetId)))) {
                    throw new InvalidArgumentException('配音任务和角色不匹配');
                }
                $item['voice_state'] = $voice;
                $item['review'] = true;
            }
            $result['rows'][] = $item;
        }
        if ($taskIds) {
            $tenantId = \function_exists('request') ? (int)(\request()->tenantId ?? 0) : 0;
            $requestedIds = array_keys($taskIds);
            $hubIds = Db::name('model_hub_call')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $user)
                ->where('capability', 'image')
                ->whereIn('id', $requestedIds)
                ->column('id');
            $remainingIds = array_values(array_diff($requestedIds, array_map('intval', $hubIds)));
            if ($remainingIds !== [] && Db::name('aigc_image_task')->where('tenant_id', $tenantId)
                ->where('user_id', $user)->whereIn('id', $remainingIds)
                ->where(static fn($q) => $q->whereNull('delete_time')->whereOr('delete_time', 0))
                ->count() !== count($remainingIds)) {
                throw new InvalidArgumentException('生图任务不可用');
            }
        }
        if ($covers) {
            MiniDramaLibrary::requireRoleCovers($user, $covers);
        }
        foreach ($source as $row) {
            $result['source'][] = self::binding($row, $roles, $scenes, $shotCount);
        }
        if (strlen(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 1_048_576) {
            throw new InvalidArgumentException('生图设定过长，请精简后保存');
        }
        return $result;
    }

    private static function binding(array $row, array $roles, array $scenes, int $shotCount): array
    {
        $kind = $row['kind'] ?? null;
        if (!in_array($kind, ['role', 'scene'], true)) {
            throw new InvalidArgumentException('生图设定类型无效');
        }
        $indexes = $row['shot_indexes'] ?? [];
        if (!is_array($indexes) || !array_is_list($indexes) || count($indexes) > $shotCount) {
            throw new InvalidArgumentException('生图设定分镜无效');
        }
        foreach ($indexes as $index) {
            if (!is_int($index) || $index < 0 || $index >= $shotCount) {
                throw new InvalidArgumentException('生图设定分镜不在当前剧本内');
            }
        }
        $item = ['kind' => $kind, 'name' => self::text($row, 'name', 120),
            'shot_indexes' => array_values(array_unique($indexes))];
        $id = MiniDramaLibrary::id($row['reference_id'] ?? null);
        if ($id !== null) {
            if (!in_array($id, $kind === 'role' ? $roles : $scenes, true)) {
                throw new InvalidArgumentException('请先关联生图设定中的角色或场景');
            }
            $item['reference_id'] = $id;
        }
        return $item;
    }

    private static function items(mixed $input, int $limit = 128): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > $limit
            || count(array_filter($input, 'is_array')) !== count($input)) {
            throw new InvalidArgumentException('生图设定列表无效或超出数量上限');
        }
        return $input;
    }

    private static function text(array $input, string $key, int $max): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $max) {
            throw new InvalidArgumentException("请检查生图设定，单项最多 {$max} 字");
        }
        return $value;
    }
}
