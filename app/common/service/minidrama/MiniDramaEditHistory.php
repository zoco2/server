<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaProject;
use app\common\model\smart_edit\SmartEditTask;
use app\common\service\FileService;
use app\common\service\smart_edit\SmartEditImsConfigService;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\smart_edit\VideoEditService;
use InvalidArgumentException;
use RuntimeException;
use think\db\Query;
use think\facade\Db;

/** 成片、状态、费用均以剪辑任务为准。剧本只保留展示备注和本人隐藏的条目。 */
final class MiniDramaEditHistory
{
    private const PAGE = 30;
    private const KEY = 'edit_history';

    public static function list(int $user, array $input): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        if ($user <= 0 || $tenant <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $batch = array_key_exists('project_ids', $input);
        $before = MiniDramaLibrary::id($input['before_id'] ?? null);
        if ($batch) {
            $raw = $input['project_ids'];
            if (!is_string($raw) || isset($input['project_id']) || $before !== null
                || !preg_match('/\A[1-9]\d{0,18}(?:,[1-9]\d{0,18}){0,29}\z/', $raw)) {
                throw new InvalidArgumentException('每次最多查询 30 个项目');
            }
            $ids = array_map(MiniDramaLibrary::id(...), explode(',', $raw));
            $projects = MiniDramaProject::where(['tenant_id' => $tenant, 'user_id' => $user])
                ->whereIn('id', $ids)->whereNull('delete_time')->field('id,form_values_json')->select();
        } else {
            $projects = [MiniDramaScripts::project($user, self::projectId($input))];
        }

        $tags = $legacy = $notes = $hidden = [];
        foreach ($projects as $project) {
            $id = (int)$project['id'];
            $values = (array)$project['form_values_json'];
            $tags['minidrama:' . $id] = $id;
            if ($old = self::legacyTask($values)) {
                $legacy[$old] = $id;
            }
            $notes[$id] = $values[self::KEY] ?? [];
            foreach ($notes[$id] as $taskId => $entry) {
                if (!empty($entry['hidden'])) {
                    $hidden[] = (int)$taskId;
                }
            }
        }
        $empty = ['items' => [], 'next_before_id' => null];
        if (!$tags) {
            return $empty;
        }
        $tasks = self::linkedTasks($tenant, $user, $tags, $legacy, $hidden, $batch, $before);
        $selected = [];
        foreach ($tasks as $task) {
            $id = (int)$task['id'];
            $ref = $task['params_json']['reference_id'] ?? null;
            $projectId = $ref === null ? ($legacy[$id] ?? null) : (is_string($ref) ? ($tags[$ref] ?? null) : null);
            if ($projectId && (!$batch || !isset($selected[$projectId]))) {
                $selected[$batch ? $projectId : $id] = [$projectId, $task];
            }
        }
        if (!$selected) {
            return $empty;
        }
        $more = count($selected) > self::PAGE;
        if ($more) {
            array_pop($selected);
        }
        $storage = SmartEditImsConfigService::getPlatform();
        $groups = self::groups($tenant, $user, array_map(static fn($pair) => (int)$pair[1]['id'], $selected));
        $templates = self::templates($tenant, $user, $selected);
        $items = [];
        foreach ($selected as [$projectId, $task]) {
            $id = (int)$task['id'];
            $items[] = ['project_id' => $projectId] + ($groups[$id] ?? [])
                + self::describe($task, $notes[$projectId][$id] ?? [], $storage, $templates[$id] ?? null);
        }
        return ['items' => $items, 'next_before_id' => $more ? $id : null];
    }

    private static function owned(int $tenant, int $user): Query
    {
        return SmartEditTask::where(['tenant_id' => $tenant, 'user_id' => $user])->whereNull('delete_time');
    }

    private static function legacyTask(array $values): int
    {
        $link = $values['video_merge'] ?? [];
        return (int)($link['legacy_task_id'] ?? $link['task_id'] ?? 0);
    }

    private static function linkedTasks(int $tenant, int $user, array $tags, array $legacy, array $hidden,
        bool $batch, ?int $before): iterable
    {
        $query = self::owned($tenant, $user);
        if ($hidden) {
            $query->whereNotIn('id', $hidden);
        }
        // 老数据中可能有无效 JSON。MySQL 以二进制精确匹配，不允许大小写或尾空格误命中。
        $ref = "JSON_EXTRACT(CASE WHEN JSON_VALID(params_json) THEN params_json END, '$.reference_id')";
        if (Db::connect()->getConfig('type') !== 'sqlite') {
            $ref = "BINARY JSON_UNQUOTE($ref)";
        }
        if ($batch) {
            // 摘要先按项目取最大 ID，再批量取正文。即使某一个项目积累了大量任务也不会遮掉其他项目。
            $marks = implode(',', array_fill(0, count($tags), '?'));
            $latest = (clone $query)->whereRaw("$ref IN ($marks)", array_keys($tags))
                ->fieldRaw("$ref AS project_tag, MAX(id) AS latest_id")->group('project_tag')->select();
            $ids = array_keys($legacy);
            foreach ($latest as $row) {
                $ids[] = (int)$row['latest_id'];
            }
            if (!$ids) {
                return [];
            }
            $query->whereIn('id', $ids);
        } else {
            if ($before !== null) {
                $query->where('id', '<', $before);
            }
            $query->whereRaw("($ref = ? OR (id = ? AND $ref IS NULL))", [array_key_first($tags), array_key_first($legacy) ?? 0])
                ->limit(self::PAGE + 1);
        }
        return $query->order('id', 'desc')->select();
    }

    private static function groups(int $tenant, int $user, array $ids): array
    {
        $prefix = SmartEditService::WORK_REF_PREFIX;
        $refs = array_map(static fn(int $id): string => $prefix . $id, $ids);
        $rows = Db::name('work_item')->alias('w')->join('work_group g', 'g.id = w.group_id')
            ->where(['w.tenant_id' => $tenant, 'w.user_id' => $user, 'w.type' => 'video',
                'g.tenant_id' => $tenant, 'g.user_id' => $user, 'g.type' => 'video'])
            ->whereNull('w.delete_time')->whereNull('g.delete_time')->whereIn('w.source_ref', $refs)
            ->field('w.source_ref,g.id,g.name')->select();
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int)substr($row['source_ref'], strlen($prefix))] = [
                'work_group_id' => (int)$row['id'], 'work_group_name' => (string)$row['name'],
            ];
        }
        return $groups;
    }

    /** 批量读取字体模板的后续任务。历史查询不进入实时轮询，也不触发新的模板提交。 */
    private static function templates(int $tenant, int $user, array $selected): array
    {
        $links = [];
        foreach ($selected as [, $task]) {
            $clipId = (int)($task['params_json']['font_template']['task_id'] ?? 0);
            if ($clipId > 0) {
                $links[$clipId] = (int)$task['id'];
            }
        }
        if (!$links) {
            return [];
        }
        $owner = ['tenant_id' => $tenant, 'user_id' => $user, 'delete_time' => 0];
        $tasks = Db::name('smart_clip_task')->where($owner)->whereIn('id', array_keys($links))
            ->field('id,source_result_id,status,user_charge_points,error')->select();
        $results = Db::name('smart_clip_result')->where($owner)->whereIn('task_id', array_keys($links))
            ->field('task_id,video_uri,storage_scope,storage_engine,storage_domain')->order('id')->select();
        $items = [];
        foreach ($tasks as $clip) {
            $id = $links[$clip['id']];
            if ((int)$clip['source_result_id'] === $id) {
                $items[$id] = $clip + ['video_url' => ''];
            }
        }
        foreach ($results as $file) {
            $id = $links[$file['task_id']];
            if (($items[$id]['status'] ?? '') !== 'success' || $items[$id]['video_url'] !== '' || !$file['video_uri']) {
                continue;
            }
            try {
                $items[$id]['video_url'] = FileService::getFileUrlByStorage((string)$file['video_uri'],
                    (string)$file['storage_scope'], (string)$file['storage_engine'], (string)$file['storage_domain']);
            } catch (RuntimeException $error) {
                if (!in_array($error->getMessage(), ['PRIVATE_MEDIA_URL_INVALID', 'PRIVATE_MEDIA_URL_UNAVAILABLE'], true)) {
                    throw $error;
                }
            }
        }
        return $items;
    }

    private static function describe(SmartEditTask $task, array $notes, array $storage, ?array $template): array
    {
        $params = $task['params_json'];
        $seconds = (float)$task['duration'];
        $job = VideoEditService::historyStatus($task, $storage, $template);
        return $job + [
            'clip_count' => self::clipCount($task), 'clip_names' => $notes['clip_names'] ?? [],
            'total_seconds' => $seconds > 0 ? $seconds : ($notes['total_seconds'] ?? (float)$task['input_duration']),
            'aspect_ratio' => (string)($params['aspect_ratio'] ?? ''), 'create_time' => (int)$task->getData('create_time'),
        ] + self::subtitles($task) + array_intersect_key($notes, ['work_group_name' => true]);
    }

    private static function clipCount(SmartEditTask $task): int
    {
        $params = $task['params_json'];
        return max(1, count((array)($params['clips'] ?? [])), count((array)($params['model_hub_video_ids'] ?? [])));
    }

    private static function subtitles(SmartEditTask $task): array
    {
        $params = $task['params_json'];
        if (($params['subtitle_mode'] ?? '') !== 'AI_ASR') {
            return [];
        }
        $style = $params['auto_subtitle_style'] ?? [];
        // 旧剪辑任务只在渲染时间线中保留字幕效果。还原界面使用的 1080 基准字号。
        $height = SmartEditService::OUTPUT_SIZES[$params['aspect_ratio'] ?? ''][1] ?? 1080;
        foreach ($task['timeline_json']['VideoTracks'][0]['VideoTrackClips'][0]['Effects'] ?? [] as $effect) {
            if (($effect['Type'] ?? '') === 'AI_ASR') {
                $style['y_percent'] ??= round(($effect['Y'] ?? 0.84) * 100);
                $style['font_size'] ??= (int)round(($effect['FontSize'] ?? 0) * 1080 / $height);
                $style['font'] ??= $effect['Font'] ?? null;
                break;
            }
        }
        return array_filter([
            'subtitle_y_percent' => $style['y_percent'] ?? null,
            'subtitle_font_size' => $style['font_size'] ?? null,
            'subtitle_font' => $style['font'] ?? null,
        ], static fn($value) => $value !== null);
    }

    public static function hide(int $user, array $input): array
    {
        $taskId = MiniDramaLibrary::id($input['task_id'] ?? null) ?? throw new InvalidArgumentException('请选择剪辑任务');
        self::update($user, self::projectId($input), [$taskId => ['hidden' => true]], true);
        return ['id' => $taskId];
    }

    public static function saveNotes(int $user, array $input): array
    {
        $items = $input['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || !$items || count($items) > self::PAGE) {
            throw new InvalidArgumentException('请选择 1 至 30 条剪辑记录');
        }
        $notes = [];
        foreach ($items as $item) {
            $id = MiniDramaLibrary::id($item['id'] ?? null);
            $names = $item['clip_names'] ?? null;
            if (!$id || isset($notes[$id]) || !is_array($names) || !array_is_list($names) || count($names) > SmartEditService::MAX_CLIPS) {
                throw new InvalidArgumentException('剪辑备注无效');
            }
            $notes[$id] = ['clip_names' => array_map(static fn($name) => self::label($name, 120), $names)];
            if (isset($item['total_seconds'])) {
                $duration = $item['total_seconds'];
                if ((!is_int($duration) && !is_float($duration)) || !is_finite($duration) || $duration < 0 || $duration > 86400) {
                    throw new InvalidArgumentException('剪辑时长无效');
                }
                $notes[$id]['total_seconds'] = $duration;
            }
            if (isset($item['work_group_name'])) {
                $notes[$id]['work_group_name'] = self::label($item['work_group_name'], 100);
            }
        }
        return ['ids' => self::update($user, self::projectId($input), $notes, false)];
    }

    private static function projectId(array $input): int
    {
        return MiniDramaLibrary::id($input['project_id'] ?? null) ?? throw new InvalidArgumentException('请选择剧本');
    }

    private static function label(mixed $name, int $max): string
    {
        if (!is_string($name) || mb_strlen($name, 'UTF-8') > $max) {
            throw new InvalidArgumentException('剪辑名称无效或过长');
        }
        return trim($name);
    }

    private static function update(int $user, int $projectId, array $notes, bool $hide): array
    {
        return Db::transaction(static function () use ($user, $projectId, $notes, $hide): array {
            $project = MiniDramaScripts::project($user, $projectId, true);
            $values = (array)$project['form_values_json'];
            $tasks = self::owned((int)$project['tenant_id'], $user)->whereIn('id', array_keys($notes))->select();
            $ids = [];
            foreach ($tasks as $task) {
                $id = (int)$task['id'];
                $ref = $task['params_json']['reference_id'] ?? null;
                if ($ref !== 'minidrama:' . $projectId && !($ref === null && $id === self::legacyTask($values))) {
                    continue;
                }
                $entry = $notes[$id];
                if (!$hide && (!empty($values[self::KEY][$id]['hidden'])
                    || count($entry['clip_names']) > self::clipCount($task))) {
                    continue;
                }
                $values[self::KEY][$id] = $entry;
                $ids[] = $id;
            }
            if (!$ids && $hide) {
                throw new InvalidArgumentException('剪辑记录不存在');
            }
            if ($ids) {
                $project->isAutoWriteTimestamp(false)->save(['form_values_json' => $values]);
            }
            return $ids;
        });
    }
}
