<?php

declare(strict_types=1);

namespace app\common\service\smart_edit;

use app\common\model\smart_edit\SmartEditTask;
use app\common\service\app\smart_clip\SmartClipService;
use app\common\service\minidrama\MiniDramaScripts;
use app\common\service\minidrama\MiniDramaShotVideos;
use app\common\service\open_platform\OpenSafeHttp;
use InvalidArgumentException;
use think\facade\Db;
use think\facade\Log;

final class VideoEditService
{
    private const TEMPLATE_MODE = 'AI_FONT_TEMPLATE';

    public static function submit(int $tenant, int $user, array $input): array
    {
        $videos = $input['videos'] ?? null;
        if (!is_array($videos) || !array_is_list($videos) || $videos === [] || count($videos) > SmartEditService::MAX_CLIPS) {
            throw new InvalidArgumentException('请选择 1 至 ' . SmartEditService::MAX_CLIPS . ' 段视频');
        }
        $subtitleMode = $input['subtitle_mode'] ?? '';
        if (!in_array($subtitleMode, ['', 'AI_ASR', self::TEMPLATE_MODE], true)) {
            throw new InvalidArgumentException('不支持的字幕模式');
        }
        $ratio = $input['aspect_ratio'] ?? SmartEditService::DEFAULT_ASPECT_RATIO;
        if (!is_string($ratio) || !isset(SmartEditService::OUTPUT_SIZES[$ratio])) {
            throw new InvalidArgumentException('不支持的视频比例');
        }
        $title = $input['title'] ?? '视频剪辑';
        if (!is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 100) {
            throw new InvalidArgumentException('请填写 100 字以内的剪辑标题');
        }
        $expectedPoints = $input['expected_unit_points'] ?? null;
        if ($expectedPoints !== null && (!is_int($expectedPoints) || $expectedPoints < 0)) {
            throw new InvalidArgumentException('expected_unit_points 必须是非负整数');
        }

        $referenceId = $input['reference_id'] ?? null;
        if ($referenceId !== null && (!is_string($referenceId) || trim($referenceId) === '' || mb_strlen($referenceId) > 160)) {
            throw new InvalidArgumentException('reference_id 必须是 160 字以内的非空字符串');
        }

        $style = $subtitleMode === 'AI_ASR' ? self::subtitleStyle($input) : [];
        $clips = self::clips($videos);
        if (!empty($style['options']['align_dialogue'])) {
            $style = self::alignShots($tenant, $user, $style, $input['subtitle_job_ids'] ?? null, $referenceId, $clips);
        }
        $template = [];
        if ($subtitleMode === self::TEMPLATE_MODE) {
            $templateId = $input['subtitle_template_id'] ?? null;
            if (!is_string($templateId) || trim($templateId) === '' || strlen($templateId) > 128) {
                throw new InvalidArgumentException('请选择 AI 字体模板');
            }
            $showTitle = $input['subtitle_template_show_title'] ?? true;
            if (!is_bool($showTitle)) {
                throw new InvalidArgumentException('subtitle_template_show_title 必须是布尔值');
            }
            $template = ['font_template' => [
                'id' => trim($templateId), 'state' => 'waiting',
                'show_title' => $showTitle && !str_starts_with(trim($referenceId ?? ''), 'canvas:'),
            ]];
            if (count($clips) === 1 && $clips[0]['in'] === 0.0 && $clips[0]['out'] === 0.0
                && !isset($input['aspect_ratio'])) {
                $duration = SmartClipService::estimateInputDuration(['duration' => $input['video_duration'] ?? 0]);
                $task = SmartEditTask::create([
                    'tenant_id' => $tenant, 'user_id' => $user, 'title' => trim($title),
                    'task_no' => bin2hex(random_bytes(16)), 'edit_type' => 'font_template',
                    'provider' => 'smart_clip', 'status' => SmartEditTask::STATUS_PROCESSING,
                    'params_json' => $template + ['reference_id' => $referenceId, 'source_video_url' => $clips[0]['url']],
                    'duration' => $duration, 'create_time' => time(), 'update_time' => time(),
                ]);
                return self::describe($task->toArray() + ['output_url' => '']);
            }
        }
        $task = SmartEditService::submitSingleTask($tenant, $user, [
            'title' => trim($title),
            'aspect_ratio' => $ratio,
            'subtitle_mode' => $subtitleMode === self::TEMPLATE_MODE ? '' : $subtitleMode,
            'auto_subtitle_style' => $style,
            'reference_id' => $referenceId,
        ] + $template, $clips, [
            'expected_unit_points' => $expectedPoints,
            'work_group_id' => $input['work_group_id'] ?? 0,
        ]);

        $result = self::describe($task);
        if ($template !== [] && $result['status'] === 'success') {
            $result['status'] = 'processing';
            $result['video_url'] = '';
        }
        return $result;
    }

    public static function pollTemplates(): void
    {
        $tasks = SmartEditTask::where(static function ($query): void {
            $query->where('status', SmartEditTask::STATUS_SUCCESS)
                ->whereOr(static function ($direct): void {
                    $direct->where('edit_type', 'font_template')->where('status', SmartEditTask::STATUS_PROCESSING);
                });
        })->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(params_json) THEN params_json END, '$.font_template.state')) IN ('waiting', 'submitting', 'submitted')")
            ->where('next_poll_time', '<=', time())
            ->order('next_poll_time', 'asc')->order('id', 'asc')
            ->limit(10)->select();
        foreach ($tasks as $task) {
            $task->save(['next_poll_time' => time() + 30]);
            try {
                self::templateStatus((int)$task['tenant_id'], (int)$task['user_id'], (int)$task['id'], true);
            } catch (\Exception $e) {
                Log::warning('[video_edit] 字体模板轮询失败 task=' . $task['id'] . ' ' . get_class($e));
            }
        }
    }

    public static function status(int $tenant, int $user, int $id): array
    {
        return self::templateStatus($tenant, $user, $id, false);
    }

    private static function templateStatus(int $tenant, int $user, int $id, bool $advance): array
    {
        $task = SmartEditService::detail($tenant, $user, $id);
        $result = self::describe($task);
        $params = $task['params_json'];
        $template = $params['font_template'] ?? null;
        if ($template === null || in_array($result['status'], ['failed', 'canceled'], true)) {
            return $result;
        }
        $sourceUrl = $params['source_video_url'] ?? $result['video_url'];
        $result['video_url'] = '';
        $result['status'] = 'processing';
        $result['stage'] = $sourceUrl === '' ? 'merging' : 'applying_template';
        $clipId = (int)($template['task_id'] ?? 0);
        if ($clipId === 0) {
            $clipId = SmartClipService::taskIdForSource($tenant, $user, SmartClipService::SOURCE_VIDEO_EDIT_FONT_TEMPLATE, $id, $template['id']);
        }
        if ($advance && $sourceUrl !== '' && $clipId === 0 && self::claimTemplate($tenant, $user, $id)) {
            try {
                $clip = SmartClipService::generate($tenant, $user, self::templateClipParams($task, $sourceUrl));
                $clipId = (int)$clip['task_id'];
                self::saveTemplate($tenant, $user, $id, ['state' => 'submitted', 'task_id' => $clipId]);
            } catch (\Throwable $error) {
                Log::warning('[video_edit] 字体模板提交失败 task=' . $id . ' ' . get_class($error));
                self::saveTemplate($tenant, $user, $id, ['state' => 'failed']);
                $template['state'] = 'failed';
            }
        }
        if ($clipId !== 0) {
            $clip = SmartClipService::taskDetail($tenant, $clipId, $user);
            $url = (string)($clip['results'][0]['video_url'] ?? '');
            if ($clip['status'] === 'success' && $url !== '') {
                $result['status'] = 'success';
                $result['video_url'] = $url;
                $result['charged_points'] += (float)($clip['user_charge_points'] ?? 0);
                if ($template['state'] !== 'completed') {
                    self::saveTemplate($tenant, $user, $id, ['state' => 'completed', 'task_id' => $clipId]);
                }
            } elseif (in_array($clip['status'], ['failed', 'canceled'], true)) {
                $result['status'] = 'failed';
                $result['error_message'] = (string)($clip['error'] ?? '字体模板处理失败');
                if ($template['state'] !== 'failed') {
                    self::saveTemplate($tenant, $user, $id, ['state' => 'failed', 'task_id' => $clipId]);
                }
            }
        } elseif ($template['state'] === 'failed' || ($template['started_at'] ?? PHP_INT_MAX) < time() - 300) {
            $result['status'] = 'failed';
            $result['error_message'] = '字体模板提交失败，请检查任务记录';
            if ($template['state'] !== 'failed') {
                self::saveTemplate($tenant, $user, $id, ['state' => 'failed']);
            }
        }
        return $result;
    }

    private static function templateClipParams(array $task, string $sourceUrl): array
    {
        $template = $task['params_json']['font_template'];
        $params = [
            'api' => SmartClipService::API_REALMAN, 'styleId' => $template['id'],
            'videoUrl' => $sourceUrl, 'duration' => (float)$task['duration'],
            'source_app' => SmartClipService::SOURCE_VIDEO_EDIT_FONT_TEMPLATE, 'source_result_id' => (int)$task['id'],
        ];
        // 旧接口入队的画布任务可能还没有 show_title。任务名称只用于归档。
        $canvas = str_starts_with(trim($task['params_json']['reference_id'] ?? ''), 'canvas:');
        if (!$canvas && ($template['show_title'] ?? true)) {
            $params['title'] = $task['title'];
        } else {
            $params['packRules'] = ['headerSwitch' => false, 'subtitleSwitch' => true];
        }
        return $params;
    }

    private static function claimTemplate(int $tenant, int $user, int $id): bool
    {
        return Db::transaction(static function () use ($tenant, $user, $id): bool {
            $row = SmartEditTask::where(['tenant_id' => $tenant, 'user_id' => $user, 'id' => $id])->lock(true)->findOrFail();
            $params = $row['params_json'];
            if (($params['font_template']['state'] ?? '') !== 'waiting') {
                return false;
            }
            $params['font_template']['state'] = 'submitting';
            $params['font_template']['started_at'] = time();
            $row->save(['params_json' => $params]);
            return true;
        });
    }

    private static function saveTemplate(int $tenant, int $user, int $id, array $state): void
    {
        $row = SmartEditService::findOwned($tenant, $user, $id);
        $params = $row['params_json'];
        $params['font_template'] = $state + $params['font_template'];
        $row->save(['params_json' => $params]);
    }

    public static function subtitleStyle(array $input): array
    {
        $y = $input['subtitle_y_percent'] ?? null;
        $size = $input['subtitle_font_size'] ?? null;
        $font = $input['subtitle_font'] ?? null;
        if ($y !== null && ((!is_int($y) && !is_float($y)) || !is_finite($y) || $y < 0 || $y > 100)) {
            throw new InvalidArgumentException('字幕位置必须介于 0 和 100 之间');
        }
        if ($size !== null && (!is_int($size) || $size < 12 || $size > 120)) {
            throw new InvalidArgumentException('字幕字号必须是 12 到 120 之间的整数');
        }
        if ($font !== null && !SmartEditSubtitleStyle::validFont($font)) {
            throw new InvalidArgumentException('不支持的字幕字体');
        }

        $style = ['y_percent' => $y, 'font_size' => $size, 'font' => $font];
        if (array_key_exists('subtitle_options', $input)) {
            if (!SmartEditSubtitleStyle::validOptions($input['subtitle_options'])) {
                throw new InvalidArgumentException('字幕样式无效，请检查颜色、字号和位置');
            }
            $style['options'] = $input['subtitle_options'];
        }
        return $style;
    }

    private static function alignShots(int $tenant, int $user, array $style, mixed $ids, ?string $ref, array $clips): array
    {
        if (!preg_match('/\Aminidrama:([1-9]\d*)\z/', (string)$ref, $match)
            || !is_array($ids) || !array_is_list($ids) || count($ids) !== count($clips)
            || array_filter($ids, static fn($id) => !is_int($id) || $id <= 0)) {
            throw new InvalidArgumentException('请按剪辑顺序选择当前项目的分镜');
        }
        $projectId = (int)$match[1];
        $project = MiniDramaScripts::project($user, $projectId);
        if ((int)$project['tenant_id'] !== $tenant) {
            throw new InvalidArgumentException('剧本不存在');
        }
        $sources = MiniDramaShotVideos::autoEditSources($user, $projectId, $ids, true);
        foreach ($sources as $i => $source) {
            if ($source['state'] !== 'ready') {
                throw new InvalidArgumentException('分镜视频尚未就绪');
            }
            // 裁剪后的音频不再对应整段台词。
            if ($clips[$i]['in'] > 0 || $clips[$i]['out'] > 0) {
                unset($sources[$i]['dialogue']);
            }
        }
        return SmartEditSubtitleStyle::withDialogue($style, $sources);
    }

    private static function clips(array $videos): array
    {
        $clips = [];
        $validated = [];
        foreach ($videos as $input) {
            $video = is_string($input) ? ['url' => $input] : $input;
            $url = is_array($video) ? ($video['url'] ?? null) : null;
            if (!is_string($url) || strlen($url) > 8192 || str_contains($url, '\\') || !filter_var($url, FILTER_VALIDATE_URL)) {
                throw new InvalidArgumentException('请填写有效的公网视频 HTTPS 地址');
            }

            $in = self::seconds($video['in'] ?? 0);
            $out = self::seconds($video['out'] ?? 0);
            if ($out > 0 && $out <= $in) {
                throw new InvalidArgumentException('截取结束时间必须大于开始时间');
            }
            if (!isset($validated[$url])) {
                // 检查地址，下载由 IMS 执行。保留原 URL 中的 OSS 签名。
                OpenSafeHttp::resolve($url);
                $validated[$url] = true;
            }
            $clips[] = ['url' => $url, 'in' => $in, 'out' => $out];
        }

        // Timeline 和任务参数使用 MySQL TEXT，给其余剪辑字段留出空间。
        if (strlen(json_encode($clips, JSON_THROW_ON_ERROR)) > 48000) {
            throw new InvalidArgumentException('视频地址总长度超出限制');
        }
        return $clips;
    }

    private static function seconds(mixed $value): float
    {
        if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
            throw new InvalidArgumentException('截取时间必须是非负秒数');
        }
        return round((float)$value, 4);
    }

    /** 已校验归属的历史快照。模板处理前的中间视频不可作为最终成片返回。 */
    public static function historyStatus(SmartEditTask $task, array $storage, ?array $clip): array
    {
        $row = $task->getData();
        $template = $row['params_json']['font_template'] ?? null;
        $row['output_url'] = $template === null ? SmartEditService::outputUrl($row) : '';
        $result = self::describe($row, $storage);
        if ($template === null || in_array($result['status'], ['failed', 'canceled'], true)) {
            return $result;
        }
        $result['stage'] = !empty($row['params_json']['source_video_url']) || !empty($row['output_uri'])
            ? 'applying_template' : 'merging';
        if (($clip['status'] ?? '') === 'success') {
            $result['status'] = 'success';
            $result['video_url'] = $clip['video_url'];
            $result['charged_points'] += (float)$clip['user_charge_points'];
        } elseif (in_array($clip['status'] ?? $template['state'] ?? '', ['failed', 'canceled'], true)) {
            $result['status'] = 'failed';
            $result['error_message'] = ($clip['error'] ?? '') ?: '字体模板处理失败';
        } else {
            $result['status'] = 'processing';
        }
        return $result;
    }

    private static function describe(array $task, ?array $storage = null): array
    {
        $url = $task['status'] === SmartEditTask::STATUS_SUCCESS ? (string)$task['output_url'] : '';
        if ($url !== '') {
            $config = $storage ?? SmartEditImsConfigService::getPlatform();
            if ($config['private_access'] && $task['storage_domain'] === $config['domain']) {
                try {
                    $url = SmartEditImsConfigService::objectUrl($config, (string)$task['output_uri']);
                } catch (\Exception $error) {
                    Log::warning('[video_edit] 成片签名失败 task=' . $task['id'] . ' ' . $error->getMessage());
                    $url = '';
                }
            }
        }
        return [
            'id' => (int)$task['id'],
            'status' => (string)$task['status'],
            'subtitle_mode' => isset($task['params_json']['font_template'])
                ? self::TEMPLATE_MODE : (($task['params_json']['subtitle_mode'] ?? '') ?: null),
            'reference_id' => $task['params_json']['reference_id'] ?? null,
            'video_url' => $url,
            'unit_points' => (int)($task['params_json']['unit_points'] ?? 0),
            'charged_points' => (float)($task['user_charge_points'] ?? 0),
            'error_code' => (string)($task['error_code'] ?? ''),
            'error_message' => (string)($task['error_message'] ?? ''),
        ];
    }
}
