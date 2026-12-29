<?php

namespace app\common\service\smart_edit;

use app\common\enum\FileEnum;
use app\common\job\SmartEditSubmitJob;
use app\common\model\file\TenantFile;
use app\common\model\smart_edit\SmartEditGroup;
use app\common\model\smart_edit\SmartEditTask;
use app\common\model\smart_edit\SmartEditTaskItem;
use app\common\service\sticker\StickerService;
use Exception;
use InvalidArgumentException;
use think\facade\Db;
use think\facade\Log;

/**
 * 智能剪辑业务：建任务 → 构建 Timeline → 投递 MNS 提交 IMS → 轮询 → 落地成片。
 *
 * 提交走 MNS job，接口只做参数校验、落库和投递，不在请求里等供应商。
 * 轮询仍由 smart-edit:worker 与详情 / 列表读路径同步完成。
 * 提交时统一预占，整次任务结束后按成功成片数一次结算。
 */
class SmartEditService
{
    public const WORK_REF_PREFIX = 'smart_edit:task:';
    public const MAX_CLIPS = 20;
    public const MAX_POLL_ATTEMPTS = 240;
    public const CLIP_STAGE_TIMEOUT = 900;

    /** 单组内最多贴纸数（对齐竞品） */
    public const MAX_STICKERS_PER_GROUP = 2;

    /** 最多贴纸组数；笛卡尔积成片按 combo 序号循环取组 */
    public const MAX_STICKER_GROUPS = 50;

    /** @deprecated 兼容旧常量名，等同每组上限 */
    public const MAX_STICKERS = 2;

    /** 每组只有 1 段背景音乐 */
    public const MAX_AUDIOS = 1;

    /** 最多背景音乐组数；笛卡尔积成片按 combo 序号循环取组 */
    public const MAX_AUDIO_GROUPS = 50;

    /** 标题文案最大字数 */
    public const MAX_TITLE_TEXT_LENGTH = 30;

    /** 单组内最多叠加的标题条数 */
    public const MAX_TITLES = 10;

    /** 最多标题组数；笛卡尔积成片按 combo 序号循环取组 */
    public const MAX_TITLE_GROUPS = 50;

    /** 最多封面张数；笛卡尔积成片按 combo 序号循环取用 */
    public const MAX_COVERS = 20;

    /** 字幕单条最大字数（受上游单次合成长度约束） */
    public const MAX_SUBTITLE_TEXT_LENGTH = 20;

    /** 单组最多字幕条数 */
    public const MAX_SUBTITLES = 30;

    /** 默认句间间隔（秒） */
    public const DEFAULT_SUBTITLE_GAP = 0.3;

    /** 文字图层可用的对齐方式（标题与字幕共用） */
    public const SUBTITLE_ALIGNMENTS = [
        'TopLeft', 'TopCenter', 'TopRight',
        'Left', 'Center', 'Right',
        'CenterLeft', 'CenterCenter', 'CenterRight',
        'BottomLeft', 'BottomCenter', 'BottomRight',
    ];

    /** 默认比例：竖屏 9:16，与短视频场景一致 */
    public const DEFAULT_ASPECT_RATIO = '9:16';

    /**
     * 输出比例 -> 成片宽高。
     *
     * IMS 要求宽高均 ≥128、≤4096，短边 ≤2160，这里统一取 1080 短边档位。
     */
    public const OUTPUT_SIZES = [
        '9:16' => [1080, 1920],
        '16:9' => [1920, 1080],
        '1:1' => [1080, 1080],
        '4:3' => [1440, 1080],
        '3:4' => [1080, 1440],
    ];

    /**
     * 比例标识 -> [宽, 高]；未传或无法识别时回退默认比例。
     *
     * @param string $ratio 如 "9:16"
     * @return array{0:int,1:int}
     */
    public static function resolveOutputSize(string $ratio): array
    {
        $key = trim($ratio);
        if ($key === '' || !isset(self::OUTPUT_SIZES[$key])) {
            $key = self::DEFAULT_ASPECT_RATIO;
        }
        return self::OUTPUT_SIZES[$key];
    }

    /**
     * 创建并提交任务（同步提交，合成本身异步）。
     */
    public static function generate(int $tenantId, int $userId, array $params): array
    {
        $validated = self::validate($tenantId, $params);
        [$editType, $title, $clips, $coverUri, $aspectRatio, $titleConfig] = $validated;

        $shared = [
            'edit_type' => $editType,
            'title' => $title,
            'cover_uri' => $coverUri,
            'aspect_ratio' => $aspectRatio,
            'title_overlay' => $titleConfig,
            'stickers' => $validated[6],
            'audios' => $validated[7],
        ];
        return self::submitSingleTask($tenantId, $userId, $shared, $clips, $params);
    }

    /** 现有智能剪辑和独立剪辑入口共用单条成片的预占和投递。 */
    public static function submitSingleTask(
        int $tenantId, int $userId, array $shared, array $clips, array $params, array $modelHubVideoIds = []
    ): array
    {
        // 分段复刻跨页面恢复时复用同一拼接任务。并发首提由 task_no 唯一索引兜底，
        // 建单和预占在同一事务内，同一请求不会重复扣费或重复投递。
        $existing = self::existingRemixMerge($tenantId, $userId, $shared);
        if ($existing !== null) {
            return self::formatTask($existing->toArray());
        }
        $shared['unit_points'] = SmartEditBillingService::quote($params);
        $task = Db::transaction(static function () use ($tenantId, $userId, $shared, $clips, $params, $modelHubVideoIds) {
            $workGroupId = self::lockOutputGroup($tenantId, $userId, $params);
            $fileIds = SmartEditMaterialUsage::eligibleFiles($tenantId, $userId, $clips);
            $task = self::createTask($tenantId, $userId, $shared, $clips, workGroupId: $workGroupId,
                modelHubVideoIds: $modelHubVideoIds, materialFileIds: $fileIds);
            SmartEditBillingService::reserve($tenantId, $userId, $shared['unit_points'], 1, (string)$task['task_no']);
            return $task;
        });

        self::dispatch($task);

        return self::formatTask($task->refresh()->toArray());
    }

    /** 复刻后台中断重入时，在下载、渲染和预占前复用原任务。 */
    public static function existingRemixMerge(int $tenant, int $user, array $shared): ?SmartEditTask
    {
        $number = self::remixMergeNumber($tenant, $user, $shared);
        return $number === null ? null : SmartEditTask::where([
            'tenant_id' => $tenant, 'user_id' => $user, 'task_no' => $number,
        ])->find();
    }

    private static function remixMergeNumber(int $tenant, int $user, array $shared): ?string
    {
        $ref = $shared['reference_id'] ?? '';
        if (!is_string($ref) || !preg_match('/\Aviral-remix:merge:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $ref)) {
            return null;
        }
        return 'SER' . strtoupper(substr(hash('sha256', "$tenant:$user:$ref"), 0, 29));
    }

    /** 在提交或展开的事务内锁定目标分组，旧请求与默认分组不需要成员记录。 */
    public static function lockOutputGroup(int $tenantId, int $userId, array $params): int
    {
        $value = array_key_exists('work_group_id', $params) ? $params['work_group_id'] : 0;
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string)$value)
            || (string)(int)$value !== (string)$value) {
            throw new InvalidArgumentException('成片分组编号无效');
        }
        $id = (int)$value;
        if ($id === 0) {
            return 0;
        }
        $group = Db::name('work_group')->where([
            'id' => $id, 'tenant_id' => $tenantId, 'user_id' => $userId, 'type' => 'video',
        ])->whereNull('delete_time')->field('id')->lock(true)->find();
        if (!$group) {
            throw new InvalidArgumentException('所选视频成片分组不存在或已删除，请重新选择');
        }
        return $id;
    }

    /**
     * 只建任务：解析素材地址 → 构建 Timeline → 落任务行与明细。
     *
     * 不投递 MNS，调用方决定何时提交。单任务与镜头组共用这一条建任务路径。
     *
     * @param int    $tenantId   租户 ID
     * @param int    $userId     用户 ID
     * @param array  $shared     共用配置（edit_type/title/cover_uri/aspect_ratio/title_overlay/stickers/audios）
     * @param array  $clips      片段列表（uri/in/out/mute，独立剪辑可以使用已校验的 url）
     * @param string $batchNo    所属组号，空串表示单任务
     * @param int    $comboIndex 组内组合序号，从 1 起
     * @param int    $workGroupId 当前事务已校验的视频作品分组
     * @param array<int,string> $modelHubVideoIds 以时间线片段位置为键，值只允许来自已校验归属的内部产物
     * @return SmartEditTask
     */
    public static function createTask(
        int $tenantId,
        int $userId,
        array $shared,
        array $clips,
        string $batchNo = '',
        int $comboIndex = 0,
        int $workGroupId = 0,
        array $modelHubVideoIds = [],
        ?array $materialFileIds = null
    ): SmartEditTask {
        $editType = (string)($shared['edit_type'] ?? SmartEditTask::TYPE_MERGE);
        $title = (string)($shared['title'] ?? '多视频合并');
        $coverUri = (string)($shared['cover_uri'] ?? '');
        $aspectRatio = (string)($shared['aspect_ratio'] ?? self::DEFAULT_ASPECT_RATIO);
        $titleConfig = (array)($shared['title_overlay'] ?? []);
        $stickerInputs = (array)($shared['stickers'] ?? []);
        $audioInputs = (array)($shared['audios'] ?? []);

        $config = SmartEditImsConfigService::requirePlatform();
        $taskNo = self::remixMergeNumber($tenantId, $userId, $shared) ?? self::newTaskNo();
        [, $outputHeight] = self::resolveOutputSize($aspectRatio);

        $items = [];
        // 分镜只存内部标识和备用转存键。签名地址由消费者在提交 IMS 前取得。
        $hub = [];
        if ($modelHubVideoIds !== []) {
            ksort($modelHubVideoIds);
            $hub = ['model_hub_video_ids' => array_values($modelHubVideoIds), 'model_hub_clip_bucket' => $config['bucket']];
            foreach ($modelHubVideoIds as $position => $videoId) {
                $clips[$position] = ['uri' => SmartEditModelHubClips::objectKey($tenantId, $userId, $videoId)];
            }
            ksort($clips);
            if (!array_is_list($clips)) {
                throw new InvalidArgumentException('分镜顺序不完整');
            }
            if (count($clips) !== count($modelHubVideoIds)) {
                $hub['model_hub_clip_positions'] = array_keys($modelHubVideoIds);
            }
        }
        foreach ($clips as $position => $clip) {
            $uri = (string)($clip['uri'] ?? '');
            $items[] = [
                'media_url' => $clip['url'] ?? (!isset($modelHubVideoIds[$position])
                    ? SmartEditMaterialService::mediaUrl($config, $tenantId, $uri)
                    : SmartEditImsConfigService::joinUrl($config['domain'], $uri)),
                'in' => (float)($clip['in'] ?? 0),
                'out' => (float)($clip['out'] ?? 0),
                // 消除原声：交给 Timeline 构建给该片段加 Volume=0 效果
                'mute' => !empty($clip['mute']),
                'raw' => $clip,
            ];
        }

        // 封面与正片素材走同一套归属校验与签名，确保 IMS 能拉到。
        $coverUrl = $coverUri === ''
            ? ''
            : SmartEditMaterialService::mediaUrl($config, $tenantId, $coverUri);

        // 贴纸与背景音乐同样要过归属校验，避免任意 URL 被塞进成片。
        // 贴纸先查贴纸表；查不到再回退到素材库校验，兼容「从素材库选图片当贴纸」的用法。
        $stickers = [];
        foreach ($stickerInputs as $input) {
            $uri = (string)$input['uri'];
            $sticker = StickerService::resolveForSmartEdit($uri);
            if ($sticker !== null) {
                $mediaUrl = $sticker['url'] !== ''
                    ? $sticker['url']
                    : SmartEditImsConfigService::objectUrl($config, $sticker['uri']);
            } else {
                $mediaUrl = SmartEditMaterialService::mediaUrl($config, $tenantId, $uri);
            }
            $stickers[] = ['media_url' => $mediaUrl] + array_diff_key($input, ['uri' => true]);
        }
        $audios = [];
        foreach ($audioInputs as $input) {
            $mediaUrl = SmartEditMaterialService::mediaUrl($config, $tenantId, (string)$input['uri']);
            $audios[] = ['media_url' => $mediaUrl] + array_diff_key($input, ['uri' => true]);
        }

        $output = SmartEditMaterialService::outputTarget($config, $taskNo);
        $titleConfig = self::resolveTitleFonts($config, $titleConfig);
        // 字幕的字体走同一条通道：font_key -> FontURL，否则用户选了字体也不会生效
        $subtitleConfig = self::resolveTitleFonts(
            $config,
            (array)($shared['subtitle_groups'][0] ?? [])
        );

        $transitionKeys = $shared['transitions'] ?? [];
        $transitionPlan = SmartEditTimelineBuilder::planTransitions($items, $transitionKeys, $coverUrl !== '');
        $mainTrackDuration = $transitionPlan['duration'];

        // 贴纸是图片，没有自身时长；未指定区间时铺满正片，跨出正片的也裁到正片以内，
        // 否则 IMS 会按贴纸轨的结束点决定成片时长，正片之后留下一段黑屏。
        // 没有贴纸时不推算也不校验，保持正片按素材自身时长出片的旧路径。
        if ($stickers !== []) {
            if ($mainTrackDuration <= 0) {
                throw new Exception('视频片段的截取区间无效，无法计算贴纸时长');
            }
            $stickers = self::alignStickerTimeline($stickers, $mainTrackDuration);
        }

        // 字幕与口播：都从该音色的配音行取逐句时间轴，字幕显示区间 = 这句口播的时长。
        // 成片时长以视频为准，口播/字幕超出部分按比例压到正片以内。
        [$subtitles, $dubbingClips] = self::buildSubtitleLayers(
            $config,
            $tenantId,
            $batchNo,
            $subtitleConfig,
            (string)($shared['voice_key'] ?? ''),
            $mainTrackDuration,
            $outputHeight
        );

        $timeline = self::buildTimeline(
            $editType,
            $items,
            $coverUrl,
            $titleConfig,
            $outputHeight,
            $stickers,
            $audios,
            $subtitles,
            $dubbingClips,
            $transitionPlan,
            ($shared['subtitle_mode'] ?? '') === 'AI_ASR',
            $shared['auto_subtitle_style'] ?? []
        );
        // 每段对白已写入对应的时间线，通用剪辑参数只保存可复用的样式。
        unset($shared['auto_subtitle_style']['alignment_texts']);

        $task = SmartEditTask::create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'task_no' => $taskNo,
            'edit_type' => $editType,
            'title' => $title,
            'batch_no' => $batchNo,
            'combo_index' => $comboIndex,
            'params_json' => [
                // 预占时固定单价，等整次提交结束再记录实扣。
                'unit_points' => (int)($shared['unit_points'] ?? 0),
                'edit_type' => $editType,
                'title' => $title,
                'clips' => $clips,
                'material_file_ids' => $materialFileIds,
                'cover_uri' => $coverUri,
                'aspect_ratio' => $aspectRatio,
                'transitions' => $transitionKeys,
                'title_text' => implode(' / ', array_column($titleConfig, 'text')),
                'title_overlay' => $titleConfig,
                'title_group_index' => (int)($shared['title_group_index'] ?? 0),
                'sticker_group_index' => (int)($shared['sticker_group_index'] ?? 0),
                'audio_group_index' => (int)($shared['audio_group_index'] ?? 0),
                'stickers' => $stickerInputs,
                'audios' => $audioInputs,
                'batch_no' => $batchNo,
                'combo_index' => $comboIndex,
            ] + array_intersect_key($shared, [
                'subtitle_mode' => true, 'auto_subtitle_style' => true, 'reference_id' => true, 'font_template' => true,
                'remix_media' => true,
            ]) + $hub,
            'timeline_json' => $timeline,
            'provider' => 'aliyun_ims',
            'region' => $config['region'],
            'provider_job_id' => '',
            'output_target' => $output['uri'],
            'output_uri' => '',
            'cover_uri' => $coverUri,
            'storage_scope' => 'tenant',
            'storage_engine' => 'aliyun',
            'storage_domain' => $config['domain'],
            // out=0 表示「用完整时长」，本地无法得知真实时长，这里只累加可确定的区间；
            // 成片成功后 markSuccess() 会用 IMS 返回的成片时长回填。
            'input_duration' => array_sum(array_map(
                static fn(array $item) => max(0, (float)$item['out'] - (float)$item['in']),
                $items
            )),
            'status' => SmartEditTask::STATUS_SUBMITTING,
            'next_poll_time' => $modelHubVideoIds === [] ? 0 : time() + self::CLIP_STAGE_TIMEOUT,
            'create_time' => time(),
            'update_time' => time(),
        ]);

        $rows = [];
        if ($coverUri !== '') {
            // sort 用 0，视频整体后移，保证明细顺序与成片顺序一致（封面在最前）。
            $rows[] = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_id' => (int)$task['id'],
                'item_type' => SmartEditTaskItem::TYPE_COVER,
                'sort' => 0,
                'source_uri' => $coverUri,
                'storage_scope' => 'tenant',
                'storage_engine' => 'aliyun',
                'storage_domain' => $config['domain'],
                'in_sec' => 0,
                'out_sec' => 0,
                'duration' => SmartEditTimelineBuilder::COVER_SECONDS,
                'raw_meta' => json_encode(['media_url' => $coverUrl], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'create_time' => time(),
            ];
        }
        $sortBase = $rows === [] ? 0 : 1;
        foreach ($clips as $index => $clip) {
            $external = isset($clip['url']);
            $rows[] = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_id' => (int)$task['id'],
                'item_type' => SmartEditTaskItem::TYPE_VIDEO,
                'sort' => $sortBase + $index,
                // 外部签名 URL 完整保存在 raw_meta，source_uri 的列长度留给存储对象键。
                'source_uri' => (string)($clip['uri'] ?? ''),
                'storage_scope' => $external ? 'external' : 'tenant',
                'storage_engine' => $external ? '' : 'aliyun',
                'storage_domain' => $external ? '' : $config['domain'],
                'in_sec' => (float)($clip['in'] ?? 0),
                'out_sec' => (float)($clip['out'] ?? 0),
                'duration' => max(0, (float)($clip['out'] ?? 0) - (float)($clip['in'] ?? 0)),
                'raw_meta' => json_encode(['media_url' => $items[$index]['media_url']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'create_time' => time(),
            ];
        }
        // 贴纸与音频也落明细，任务详情能直接回显用户当时用了什么素材。
        $extraSort = $sortBase + count($clips);
        foreach ($stickers as $index => $sticker) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_id' => (int)$task['id'],
                'item_type' => SmartEditTaskItem::TYPE_STICKER,
                'sort' => $extraSort + $index,
                'source_uri' => (string)($stickerInputs[$index]['uri'] ?? ''),
                'storage_scope' => 'tenant',
                'storage_engine' => 'aliyun',
                'storage_domain' => $config['domain'],
                'in_sec' => (float)($sticker['TimelineIn'] ?? 0),
                'out_sec' => (float)($sticker['TimelineOut'] ?? 0),
                'duration' => max(0, (float)($sticker['TimelineOut'] ?? 0) - (float)($sticker['TimelineIn'] ?? 0)),
                'raw_meta' => json_encode($sticker, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'create_time' => time(),
            ];
        }
        $extraSort += count($stickers);
        foreach ($audios as $index => $audio) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_id' => (int)$task['id'],
                'item_type' => SmartEditTaskItem::TYPE_AUDIO,
                'sort' => $extraSort + $index,
                'source_uri' => (string)($audioInputs[$index]['uri'] ?? ''),
                'storage_scope' => 'tenant',
                'storage_engine' => 'aliyun',
                'storage_domain' => $config['domain'],
                'in_sec' => (float)($audio['In'] ?? 0),
                'out_sec' => (float)($audio['Out'] ?? 0),
                'duration' => max(0, (float)($audio['Out'] ?? 0) - (float)($audio['In'] ?? 0)),
                'raw_meta' => json_encode($audio, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'create_time' => time(),
            ];
        }

        // 字幕与配音也落明细：任务详情要能回显「这句字幕配了多长的口播」
        $extraSort += count($audios);
        foreach ($subtitles as $index => $subtitle) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_id' => (int)$task['id'],
                'item_type' => SmartEditTaskItem::TYPE_SUBTITLE,
                'sort' => $extraSort + $index,
                'source_uri' => '',
                'storage_scope' => 'tenant',
                'storage_engine' => 'aliyun',
                'storage_domain' => $config['domain'],
                'in_sec' => (float)($subtitle['TimelineIn'] ?? 0),
                'out_sec' => (float)($subtitle['TimelineOut'] ?? 0),
                'duration' => max(0, (float)($subtitle['TimelineOut'] ?? 0) - (float)($subtitle['TimelineIn'] ?? 0)),
                'raw_meta' => json_encode(['text' => (string)($subtitle['Content'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'create_time' => time(),
            ];
        }
        $extraSort += count($subtitles);
        foreach ($dubbingClips as $index => $dubbing) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_id' => (int)$task['id'],
                'item_type' => SmartEditTaskItem::TYPE_DUBBING,
                'sort' => $extraSort + $index,
                'source_uri' => (string)($shared['voice_key'] ?? ''),
                'storage_scope' => 'tenant',
                'storage_engine' => 'aliyun',
                'storage_domain' => $config['domain'],
                'in_sec' => (float)($dubbing['timeline_in'] ?? 0),
                'out_sec' => (float)($dubbing['timeline_out'] ?? 0),
                'duration' => max(0, (float)($dubbing['timeline_out'] ?? 0) - (float)($dubbing['timeline_in'] ?? 0)),
                'raw_meta' => json_encode(['media_url' => (string)($dubbing['media_url'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'create_time' => time(),
            ];
        }
        if ($rows !== []) {
            // 走查询构造器的批量插入：不触发模型事件，tenant_id/user_id/create_time 已在行内显式写入。
            SmartEditTaskItem::insertAll($rows);
        }
        if ($workGroupId > 0) {
            $now = time();
            Db::name('work_item')->insert([
                'tenant_id' => $tenantId, 'user_id' => $userId, 'type' => 'video', 'group_id' => $workGroupId,
                'source_ref' => self::WORK_REF_PREFIX . $task['id'], 'title' => $title,
                'create_time' => $now, 'update_time' => $now,
            ]);
        }

        return $task;
    }

    /**
     * 刷新一个任务（worker 或用户打开列表时调用）。
     */
    public static function refresh(int $taskId): ?array
    {
        $task = SmartEditTask::findOrEmpty($taskId);
        if ($task->isEmpty() || !in_array((string)$task['status'], SmartEditTask::RUNNING_STATUSES, true)) {
            return null;
        }
        if ((string)$task['provider_job_id'] === '') {
            return null;
        }
        $attempts = (int)$task['poll_attempts'];
        if ($attempts >= self::MAX_POLL_ATTEMPTS) {
            SmartEditBillingService::fail($task, [
                'status' => SmartEditTask::STATUS_FAILED,
                'error_code' => 'POLL_TIMEOUT',
                'error_message' => '剪辑任务长时间未完成，请稍后在结果中确认或重新提交',
                'finish_time' => time(),
                'update_time' => time(),
            ]);
            return null;
        }

        try {
            $config = SmartEditImsConfigService::requirePlatform();
            // 用提交时记录的地域，避免中途改配置导致查不到旧任务
            $region = (string)$task['region'] ?: $config['region'];
            $client = new ImsClient($config['access_key'], $config['secret_key'], $region);
            $job = $client->getJob((string)$task['provider_job_id']);
        } catch (\Throwable $e) {
            // 查询失败只记录并延后重试，不直接判失败
            SmartEditFailure::report('ims_poll', (string)$task['task_no'], $e);
            $job = [];
        }

        $status = strtolower((string)($job['status'] ?? ''));
        if (in_array($status, ['success', 'produced', 'finished'], true)) {
            SmartEditBillingService::finish($task, static fn($locked) => self::markSuccess($locked, $job));
            return null;
        }
        if (in_array($status, ['failed', 'producefailed', 'error'], true)) {
            SmartEditBillingService::fail($task, [
                'status' => SmartEditTask::STATUS_FAILED,
                'error_code' => $job['code'] !== '' ? $job['code'] : 'PRODUCE_FAILED',
                'error_message' => $job['message'] !== '' ? $job['message'] : '剪辑失败',
                'poll_attempts' => $attempts + 1,
                'finish_time' => time(),
                'update_time' => time(),
            ]);
            return null;
        }

        SmartEditBillingService::withCurrentTask($task, static function (SmartEditTask $locked) use ($attempts) {
            if ((int)$locked['poll_attempts'] <= $attempts) {
                $locked->save([
                    'poll_attempts' => $attempts + 1,
                    'next_poll_time' => time() + self::backoff($attempts + 1),
                    'update_time' => time(),
                ]);
            }
        });
        return null;
    }

    /**
     * 重新提交一个失败的任务（沿用已落库的 Timeline）。
     */
    public static function retry(SmartEditTask $task): void
    {
        $config = SmartEditImsConfigService::requirePlatform();
        $output = SmartEditMaterialService::outputTarget($config, (string)$task['task_no']);
        if ((array)$task['timeline_json'] === []) {
            throw new Exception('任务参数缺失，无法重试');
        }
        if ((string)$task['status'] !== SmartEditTask::STATUS_FAILED) {
            throw new Exception('只有失败的任务可以重试');
        }
        $changed = SmartEditBillingService::withCurrentTask($task, static function (SmartEditTask $task, ?SmartEditGroup $group) use ($output) {
            $params = (array)$task['params_json'];
            if (isset($params['material_file_ids'])) {
                SmartEditMaterialUsage::eligibleFiles((int)$task['tenant_id'], (int)$task['user_id'], (array)$params['clips']);
            }
            $params['billing_attempt'] = SmartEditBillingService::attempt($task) + 1;
            $stagedClips = !empty($params['model_hub_video_ids']);
            if ($stagedClips) {
                unset($params['model_hub_staged_indexes'], $params['model_hub_submit_attempt']);
                $params['next_model_hub_clip'] = 0;
                $params['model_hub_stage_recoveries'] = 0;
            }
            // 整组尚未结算时沿用原预占，组结束后的重试才重新预占。
            if (empty($group['config_json']['reserved_points'])) {
                SmartEditBillingService::reserve((int)$task['tenant_id'], (int)$task['user_id'],
                    (int)($params['unit_points'] ?? 0), 1, $task['task_no'] . '-' . $params['billing_attempt']);
            }
            $task->save([
                'params_json' => $params,
                'status' => SmartEditTask::STATUS_SUBMITTING,
                'provider_job_id' => '',
                'error_code' => '',
                'error_message' => '',
                'poll_attempts' => 0,
                'next_poll_time' => $stagedClips ? time() + self::CLIP_STAGE_TIMEOUT : 0,
                'output_target' => $output['uri'],
                'finish_time' => 0,
                'update_time' => time(),
            ]);
        }, true);
        if (!$changed) {
            throw new Exception('任务状态已变更，请刷新');
        }
        self::dispatch($task->refresh());
    }

    private static function shouldSubmitRemixInline(int $tenantId, int $userId, array $params): bool
    {
        if ($tenantId !== (int)request()->tenantId) {
            return false;
        }
        // 本机独立复刻 Worker 可显式启用无队列模式，线上与其它剪辑任务仍走 MNS。
        if (config('mns.remix_inline') !== true) {
            return PHP_SAPI === 'cli' && getenv('REMIX_WORKER_INLINE') === '1'
                && !empty($params['remix_media']) && self::remixMergeNumber($tenantId, $userId, $params) !== null
                && env('mns.remix_inline', false) === true && config('mns.endpoint') === ''
                && rtrim((string)env('model_hub.base_url', ''), '/') === 'http://127.0.0.1:18090';
        }
        $ref = (string)($params['reference_id'] ?? '');
        return self::remixMergeNumber($tenantId, $userId, $params) !== null
            || (($params['subtitle_mode'] ?? '') === 'AI_ASR'
                && preg_match('/\Aviral-remix:result:(?:merge-)?[1-9]\d*\z/', $ref));
    }

    /** 调用方已提交建任务与预占的事务。 */
    public static function dispatch(SmartEditTask $task): void
    {
        $tenantId = (int)$task['tenant_id'];
        $params = (array)$task['params_json'];
        $clipIndex = empty($params['model_hub_video_ids']) ? null : (int)($params['next_model_hub_clip'] ?? 0);
        try {
            $payload = [
                'task_ids' => [(int)$task['id']], 'billing_attempt' => SmartEditBillingService::attempt($task),
            ] + ($clipIndex === null ? [] : ['model_hub_clip_index' => $clipIndex]);
            if ($clipIndex === null && self::shouldSubmitRemixInline($tenantId, (int)$task['user_id'], $params)) {
                // 在投递前选定唯一提交路径。本机没有队列消费者，提交失败直接结算退款，等待用户重试。
                (new SmartEditSubmitJob($payload + ['attempt' => SmartEditSubmitJob::MAX_ATTEMPTS - 1]))->handle();
                return;
            }
            SmartEditSubmitJob::dispatch($payload, 0, '', $tenantId);
            Log::channel('mns')->info('[smart_edit] submit dispatched task=' . $task['task_no'] . ' id=' . (int)$task['id']);
        } catch (\Throwable $e) {
            SmartEditFailure::report('dispatch', (string)$task['task_no'], $e);
            $failure = self::failPayload(SmartEditFailure::message($e, SmartEditFailure::QUEUE));
            if ($clipIndex === null) {
                SmartEditBillingService::fail($task, $failure);
            } else {
                SmartEditBillingService::failSubmission(
                    $tenantId, [(int)$task['id']], SmartEditBillingService::attempt($task), $failure, $clipIndex
                );
            }
        }
    }

    /** 仅恢复尚有分镜待转存的任务。全部转存后 IMS 可能已受理，不能凭单号为空重发。 */
    public static function recoverDueClips(): void
    {
        $json = 'CASE WHEN JSON_VALID(params_json) THEN params_json END';
        $sqlite = Db::connect()->getConfig('type') === 'sqlite';
        $length = $sqlite ? 'JSON_ARRAY_LENGTH' : 'JSON_LENGTH';
        $tasks = SmartEditTask::where('status', SmartEditTask::STATUS_SUBMITTING)
            ->where('provider_job_id', '')->where('next_poll_time', '>', 0)->where('next_poll_time', '<=', time())
            ->whereRaw($sqlite ? "JSON_TYPE($json, '$.model_hub_video_ids') = 'array'"
                : "JSON_TYPE(JSON_EXTRACT($json, '$.model_hub_video_ids')) = 'ARRAY'")
            ->whereRaw("COALESCE(JSON_EXTRACT($json, '$.next_model_hub_clip'), 0) < $length($json, '$.model_hub_video_ids')")
            ->order('next_poll_time', 'asc')->limit(5)->select();
        foreach ($tasks as $task) {
            try {
                self::recoverClipSubmission($task);
            } catch (\Throwable $error) {
                SmartEditFailure::report('clip_recovery', (string)$task['task_no'], $error);
            }
        }
    }

    /** 已提交的素材准备在进程异常退出后仍可由剪辑轮询进程恢复。 */
    public static function recoverClipSubmission(SmartEditTask $task): void
    {
        $requeue = null;
        $cutoff = time();
        // withCurrentTask 在行锁内校验状态、单号及预占轮次，再核对扫描时的分镜和恢复轮次。
        SmartEditBillingService::withCurrentTask($task, static function (SmartEditTask $current) use (&$requeue, $cutoff, $task) {
            $due = (int)$current['next_poll_time'];
            $params = (array)$current['params_json'];
            $index = $params['next_model_hub_clip'] ?? 0;
            $ids = $params['model_hub_video_ids'] ?? [];
            if ($current['status'] !== SmartEditTask::STATUS_SUBMITTING || $current['provider_job_id'] !== ''
                || isset($params['model_hub_submit_attempt']) || $due <= 0 || $due > $cutoff || $due !== (int)$task['next_poll_time']
                || !is_int($index) || !is_array($ids) || !array_is_list($ids) || !is_string($ids[$index] ?? null)
                || $ids[$index] === '' || $index !== ($task['params_json']['next_model_hub_clip'] ?? 0)
                || ($params['model_hub_stage_recoveries'] ?? 0) !== ($task['params_json']['model_hub_stage_recoveries'] ?? 0)) {
                return;
            }
            $recoveries = (int)($params['model_hub_stage_recoveries'] ?? 0);
            if ($recoveries >= 2) {
                SmartEditBillingService::fail($current, self::failPayload(SmartEditFailure::TIMEOUT));
                return;
            }
            $params['model_hub_stage_recoveries'] = $recoveries + 1;
            $current->save(['next_poll_time' => $cutoff + self::CLIP_STAGE_TIMEOUT, 'params_json' => $params]);
            $requeue = $current;
        });
        if ($requeue !== null) {
            self::dispatch($requeue);
        }
    }

    public static function cancel(int $tenantId, int $userId, int $taskId): void
    {
        $task = self::findOwned($tenantId, $userId, $taskId);
        if (!in_array((string)$task['status'], SmartEditTask::RUNNING_STATUSES, true)) {
            throw new Exception('该任务已结束，无法取消');
        }
        self::cancelTask($task);
    }

    public static function delete(int $tenantId, int $userId, int $taskId): void
    {
        self::cancelTask(self::findOwned($tenantId, $userId, $taskId), true);
    }

    private static function cancelTask(SmartEditTask $task, bool $delete = false): void
    {
        // 删除在途成片时先标记取消，已经结束的成片直接软删除。
        if (!SmartEditBillingService::finish($task, static fn(SmartEditTask $locked) => $locked->save([
            'status' => SmartEditTask::STATUS_CANCELED, 'finish_time' => time(), 'update_time' => time(),
        ]), $delete)) {
            throw new Exception('任务状态已变更，请刷新');
        }
    }

    public static function findOwned(int $tenantId, int $userId, int $taskId): SmartEditTask
    {
        $task = SmartEditTask::where('id', $taskId)->where('tenant_id', $tenantId)->where('user_id', $userId)->findOrEmpty();
        if ($task->isEmpty()) {
            throw new Exception('任务不存在');
        }
        return $task;
    }

    public static function detail(int $tenantId, int $userId, int $taskId): array
    {
        $task = self::findOwned($tenantId, $userId, $taskId);
        self::refreshIfStale($task);
        return self::formatTask($task->refresh()->toArray());
    }

    /**
     * 列表数据统一补全播放地址与素材明细。
     */
    public static function decorateRows(array $rows): array
    {
        $taskIds = array_values(array_filter(array_column($rows, 'id')));
        $itemMap = [];
        if ($taskIds !== []) {
            $items = SmartEditTaskItem::whereIn('task_id', $taskIds)->order(['task_id' => 'asc', 'sort' => 'asc'])->select();
            foreach ($items as $item) {
                $data = $item->toArray();
                if ($data['storage_scope'] === 'external') {
                    $metadata = json_decode((string)$data['raw_meta'], true);
                    $data['source_url'] = (string)($metadata['media_url'] ?? '');
                } else {
                    $domain = (string)($data['storage_domain'] ?? '');
                    $data['source_url'] = $domain === '' ? '' : SmartEditImsConfigService::joinUrl($domain, (string)$data['source_uri']);
                }
                $itemMap[(int)$data['task_id']][] = $data;
            }
        }
        foreach ($rows as &$row) {
            $row['error_message'] = SmartEditFailure::publicMessage($row);
            $row['output_url'] = self::outputUrl($row);
            $coverUri = (string)($row['cover_uri'] ?? '');
            $coverDomain = (string)($row['storage_domain'] ?? '');
            $row['cover_url'] = ($coverUri === '' || $coverDomain === '')
                ? ''
                : SmartEditImsConfigService::joinUrl($coverDomain, $coverUri);
            $row['status_text'] = self::statusText((string)($row['status'] ?? ''));
            $row['items'] = $itemMap[(int)$row['id']] ?? [];
            // 直链分镜没有备用桶对象，不把转存键当作预览链接返回。
            $params = $row['params_json'] ?? [];
            if (!empty($params['model_hub_video_ids'])) {
                $staged = SmartEditModelHubClips::stagedIndexes($params);
                $offset = empty($params['cover_uri']) ? 0 : 1;
                foreach (array_keys($params['model_hub_video_ids']) as $index) {
                    $position = ($params['model_hub_clip_positions'][$index] ?? $index) + $offset;
                    if (!in_array($index, $staged, true) && isset($row['items'][$position])) {
                        $row['items'][$position]['source_url'] = '';
                        $row['items'][$position]['raw_meta'] = '{}';
                    }
                }
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * 状态码 -> 中文文案。列表与详情共用，避免两边不一致。
     *
     * @param string $status 状态码
     */
    public static function statusText(string $status): string
    {
        return match ($status) {
            SmartEditTask::STATUS_PENDING => '等待提交',
            SmartEditTask::STATUS_SUBMITTING => '提交中',
            SmartEditTask::STATUS_PROCESSING => '剪辑中',
            SmartEditTask::STATUS_SUCCESS => '已完成',
            SmartEditTask::STATUS_FAILED => '失败',
            SmartEditTask::STATUS_CANCELED => '已取消',
            default => $status,
        };
    }

    public static function outputUrl(array $row): string
    {
        $uri = (string)($row['output_uri'] ?? '');
        if ($uri === '') {
            return '';
        }
        // 用任务创建时落库的域名拼地址，不走任何其他存储配置，
        // 也避免之后改配置导致历史成片链接失效。
        $domain = (string)($row['storage_domain'] ?? '');
        if ($domain === '') {
            return '';
        }
        return SmartEditImsConfigService::joinUrl($domain, $uri);
    }

    public static function formatTask(array $row): array
    {
        $row['error_message'] = SmartEditFailure::publicMessage($row);
        $row['output_url'] = self::outputUrl($row);
        // 封面同样按任务落库的域名拼，未设置时为空串。
        $coverUri = (string)($row['cover_uri'] ?? '');
        $domain = (string)($row['storage_domain'] ?? '');
        $row['cover_url'] = ($coverUri === '' || $domain === '')
            ? ''
            : SmartEditImsConfigService::joinUrl($domain, $coverUri);
        $row['status_text'] = self::statusText((string)($row['status'] ?? ''));
        return $row;
    }

    // ------------------------------------------------------------------

    private static function validate(int $tenantId, array $params): array
    {
        $editType = trim((string)($params['edit_type'] ?? SmartEditTask::TYPE_MERGE));
        if ($editType !== SmartEditTask::TYPE_MERGE) {
            throw new Exception('暂不支持的剪辑类型：' . $editType);
        }
        $clips = $params['clips'] ?? [];
        if (!is_array($clips) || count($clips) < 2) {
            throw new Exception('至少选择 2 段视频才能合并');
        }
        if (count($clips) > self::MAX_CLIPS) {
            throw new Exception('一次最多合并 ' . self::MAX_CLIPS . ' 段视频');
        }
        $normalized = [];
        foreach (array_values($clips) as $clip) {
            if (!is_array($clip) || trim((string)($clip['uri'] ?? '')) === '') {
                throw new Exception('素材地址不能为空');
            }
            $in = (float)($clip['in'] ?? 0);
            $out = (float)($clip['out'] ?? 0);
            if ($in < 0 || $out < 0) {
                throw new Exception('截取区间不能为负数');
            }
            if ($out > 0 && $out <= $in) {
                throw new Exception('截取结束时间必须大于开始时间');
            }
            $normalized[] = [
                'uri' => (string)$clip['uri'],
                'in' => $in,
                'out' => $out,
                // 消除原声：前端取消勾选「保留原声」时传 mute=true
                'mute' => !empty($clip['mute']),
            ];
        }
        $title = trim((string)($params['title'] ?? ''));
        if ($title === '') {
            $title = '多视频合并';
        }
        // 封面可选：只接受素材库中的图片，且与正片一样要过归属校验。
        $coverUri = trim((string)($params['cover_uri'] ?? ''));
        // 输出比例：未传则用默认值；传了但不在支持列表里直接报错，避免静默产出非预期尺寸。
        $aspectRatio = trim((string)($params['aspect_ratio'] ?? ''));
        if ($aspectRatio === '') {
            $aspectRatio = self::DEFAULT_ASPECT_RATIO;
        } elseif (!isset(self::OUTPUT_SIZES[$aspectRatio])) {
            throw new Exception('不支持的视频比例：' . $aspectRatio);
        }
        // 标题组：文案与排版全部由前端决定，这里只校验取值范围。
        $titleConfig = self::normalizeTitles($params);
        $stickers = self::normalizeStickers($params['stickers'] ?? []);
        $audios = self::normalizeAudios($params['audios'] ?? $params['audios_tracks'] ?? []);
        return [$editType, mb_substr($title, 0, 100), $normalized, $coverUri, $aspectRatio, $titleConfig, $stickers, $audios];
    }

    /**
     * 镜头组共用配置归一化：只处理整组共用的部分，片段由调用方按组合传入。
     *
     * 与 validate() 共用同一套子方法，保证组和单任务对同名字段的理解一致。
     *
     * @param array $params   前端参数
     * @return array{edit_type: string, title: string, cover_uri: string, aspect_ratio: string, title_overlay: array, title_groups: array, stickers: array, sticker_groups: array, audios: array, audio_groups: array, subtitle_groups: array, subtitle_gap: float, voice_speed: float|null, voice_volume: float|null, voices: array}
     */
    public static function normalizeSharedForGroup(array $params): array
    {
        $editType = trim((string)($params['edit_type'] ?? SmartEditTask::TYPE_MERGE));
        if ($editType !== SmartEditTask::TYPE_MERGE) {
            throw new Exception('暂不支持的剪辑类型：' . $editType);
        }
        $title = trim((string)($params['title'] ?? ''));
        if ($title === '') {
            $title = '镜头组';
        }
        $coverUris = self::normalizeCoverUris($params);
        $aspectRatio = trim((string)($params['aspect_ratio'] ?? ''));
        if ($aspectRatio === '') {
            $aspectRatio = self::DEFAULT_ASPECT_RATIO;
        } elseif (!isset(self::OUTPUT_SIZES[$aspectRatio])) {
            throw new Exception('不支持的视频比例：' . $aspectRatio);
        }

        $titleGroups = self::normalizeTitleGroups($params);
        $stickerGroups = self::normalizeStickerGroups($params);
        $audioGroups = self::normalizeAudioGroups($params);
        $subtitles = self::normalizeSubtitles($params);
        $voices = SmartEditVoiceService::normalizeKeys($params['voices'] ?? []);
        return [
            'edit_type' => $editType,
            'title' => mb_substr($title, 0, 100),
            // 默认落第一张，展开时再按 combo 循环替换
            'cover_uri' => $coverUris[0] ?? '',
            'cover_uris' => $coverUris,
            'aspect_ratio' => $aspectRatio,
            // 默认落第一组，展开时再按 combo 循环替换
            'title_overlay' => $titleGroups[0] ?? [],
            'title_groups' => $titleGroups,
            'stickers' => $stickerGroups[0] ?? [],
            'sticker_groups' => $stickerGroups,
            'audios' => $audioGroups[0] ?? [],
            'audio_groups' => $audioGroups,
            // 全局字幕只有一组；subtitle_groups 保留一层是为了以后支持分镜字幕
            'subtitle_groups' => $subtitles === [] ? [] : [$subtitles],
            'subtitle_gap' => self::normalizeSubtitleGap($params),
            // 配音音频参数：语速缺省时用平台配置的默认语速，音量缺省按原声
            'voice_speed' => self::normalizeVoiceSpeed($params),
            'voice_volume' => self::normalizeVoiceVolume($params),
            // 配音演员：每个音色一套口播，成片按 combo 轮换
            'voices' => $voices,
        ];
    }

    /**
     * 封面归一化：支持多张，成片按 combo 序号循环取用。
     *
     * 兼容旧参数 cover_uri（单张）；新前端传 cover_uris（数组）。
     * 空串与重复项直接跳过，顺序即轮换顺序。
     *
     * @param array $params 前端参数
     * @return array<int, string>
     */
    public static function normalizeCoverUris(array $params): array
    {
        $raw = $params['cover_uris'] ?? null;
        if (!is_array($raw) || $raw === []) {
            $single = trim((string)($params['cover_uri'] ?? ''));
            return $single === '' ? [] : [$single];
        }
        $uris = [];
        foreach ($raw as $item) {
            $uri = trim((string)$item);
            if ($uri === '' || in_array($uri, $uris, true)) {
                continue;
            }
            $uris[] = $uri;
        }
        if (count($uris) > self::MAX_COVERS) {
            throw new Exception('一次最多添加 ' . self::MAX_COVERS . ' 张封面');
        }
        return $uris;
    }

    /**
     * 全局字幕归一化。
     *
     * 与标题的区别：字幕不允许自己填时间，显示区间完全由 TTS 口播的逐句时长决定。
     * 空文案直接跳过；一条都没有时返回空数组，表示这批成片不带字幕/配音。
     *
     * @param array $params 前端参数（subtitle_groups[0] 或 subtitle_overlay）
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeSubtitles(array $params): array
    {
        $raw = $params['subtitle_groups'][0] ?? $params['subtitle_overlay'] ?? null;
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        // 单条对象（{"text": "..."}）也接受
        if (isset($raw['text'])) {
            $raw = [$raw];
        }

        $rows = [];
        foreach (array_values($raw) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = self::normalizeSubtitleItem($item, $index + 1);
            if ($row !== []) {
                $rows[] = $row;
            }
        }
        if (count($rows) > self::MAX_SUBTITLES) {
            throw new Exception('最多添加 ' . self::MAX_SUBTITLES . ' 条字幕');
        }
        return $rows;
    }

    /**
     * 单条字幕归一化。文案为空则跳过（返回 []）。
     *
     * 样式字段与标题共用一套校验，但不接受 timeline_in / timeline_out / duration：
     * 时间来自口播，前端传了也不采信，避免字幕和声音错位。
     *
     * @param array $config 单条字幕配置
     * @param int   $index  1-based，用于报错定位
     * @return array<string, mixed>
     */
    private static function normalizeSubtitleItem(array $config, int $index = 1): array
    {
        $text = trim((string)($config['text'] ?? ''));
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) > self::MAX_SUBTITLE_TEXT_LENGTH) {
            throw new Exception('字幕' . $index . '文案不能超过 ' . self::MAX_SUBTITLE_TEXT_LENGTH . ' 个字');
        }
        $result = ['text' => $text];
        $effect = $config['effect'] ?? 'none';
        if (!is_string($effect) || !in_array($effect, ['none', 'type', 'pop', 'fadein', 'zoomin', 'shake'], true)) {
            throw new Exception('字幕' . $index . '特效不受支持');
        }
        if ($effect !== 'none') {
            $result['effect'] = $effect;
        }

        $fontSize = self::numberOrNull($config['font_size'] ?? null);
        if ($fontSize !== null) {
            if ($fontSize < 8 || $fontSize > 400) {
                throw new Exception('字幕' . $index . '字号需在 8 ~ 400 之间');
            }
            $result['font_size'] = (int)round($fontSize);
        }

        $color = trim((string)($config['font_color'] ?? $config['color'] ?? ''));
        if ($color !== '') {
            if (!preg_match('/^#([0-9a-fA-F]{6})$/', $color)) {
                throw new Exception('字幕' . $index . '颜色需为 #RRGGBB 格式');
            }
            $result['font_color'] = $color;
        }

        $y = self::numberOrNull($config['y'] ?? null);
        if ($y !== null) {
            if ($y < 0) {
                throw new Exception('字幕' . $index . '纵向位置不能为负数');
            }
            $result['y'] = $y;
        }

        $alignment = trim((string)($config['alignment'] ?? ''));
        if ($alignment !== '') {
            if (!in_array($alignment, self::SUBTITLE_ALIGNMENTS, true)) {
                throw new Exception('字幕' . $index . '不支持的对齐方式：' . $alignment);
            }
            $result['alignment'] = $alignment;
        }

        // 背景色：字幕背景条，空值表示不加背景
        $backColor = trim((string)($config['back_color'] ?? $config['background'] ?? ''));
        if ($backColor !== '') {
            if (!preg_match('/^#([0-9a-fA-F]{6})$/', $backColor)) {
                throw new Exception('字幕' . $index . '背景需为 #RRGGBB 格式');
            }
            $result['back_color'] = $backColor;
        }

        $backOpacity = self::numberOrNull($config['back_opacity'] ?? null);
        if ($backOpacity !== null) {
            $result['back_opacity'] = max(0.0, min(1.0, $backOpacity));
        }

        // 字体走与标题同一条通道：font_key 由 SmartEditFontService 解析成 FontURL
        $fontKey = trim((string)($config['font_key'] ?? ''));
        if ($fontKey !== '') {
            if (!SmartEditFontService::has($fontKey)) {
                throw new Exception('字幕' . $index . '字体不存在');
            }
            $result['font_key'] = $fontKey;
        } else {
            $font = trim((string)($config['font'] ?? ''));
            if ($font !== '') {
                $result['font'] = mb_substr($font, 0, 80);
            }
        }

        return $result;
    }

    /**
     * 句间间隔：0 ~ 5 秒，缺省 0.3 秒。
     */
    private static function normalizeSubtitleGap(array $params): float
    {
        $value = self::numberOrNull($params['subtitle_gap'] ?? null);
        if ($value === null) {
            return self::DEFAULT_SUBTITLE_GAP;
        }
        return round(max(0.0, min(5.0, $value)), 3);
    }

    /**
     * 配音语速倍数：0.5 ~ 2，缺省 null。
     *
     * null 表示前端没传，合成时使用平台配置的默认语速，
     * 避免改版前的调用方行为发生变化。
     */
    private static function normalizeVoiceSpeed(array $params): ?float
    {
        $value = self::numberOrNull($params['voice_speed'] ?? null);
        if ($value === null) {
            return null;
        }
        return round(max(0.5, min(2.0, $value)), 2);
    }

    /**
     * 配音音量倍数：0 ~ 3，缺省 null（按 1 倍原声）。
     *
     * 上游 loudness_rate 最低只能压到 0.5 倍，具体折算在 VolcTtsClient 里处理。
     */
    private static function normalizeVoiceVolume(array $params): ?float
    {
        $value = self::numberOrNull($params['voice_volume'] ?? null);
        if ($value === null) {
            return null;
        }
        return round(max(0.0, min(3.0, $value)), 2);
    }

    /**
     * 按组合序号循环取标题组 / 贴纸组 / 背景音乐组，写回供建任务使用。
     *
     * combo_index 从 1 起：C1→G0，C2→G1，…，用完再从头。
     * 三类组各自独立循环，互不影响。
     *
     * @param array $shared     normalizeSharedForGroup 的结果
     * @param int   $comboIndex 组合序号（从 1 起）
     */
    public static function sharedForCombo(array $shared, int $comboIndex): array
    {
        if (isset($shared['transition_policy'])) {
            $shared['transitions'] = SmartEditTimelineBuilder::transitionsForCombo($shared['transition_policy'], $comboIndex);
        }

        // 封面：多张时按 combo 序号循环取用，与标题组各自独立
        $coverUris = $shared['cover_uris'] ?? null;
        if (is_array($coverUris) && $coverUris !== []) {
            $count = count($coverUris);
            $index = $comboIndex > 0 ? ($comboIndex - 1) % $count : 0;
            $shared['cover_uri'] = (string)($coverUris[$index] ?? '');
            $shared['cover_index'] = $index;
        }

        $titleGroups = $shared['title_groups'] ?? null;
        if (is_array($titleGroups) && $titleGroups !== []) {
            $count = count($titleGroups);
            $index = $comboIndex > 0 ? ($comboIndex - 1) % $count : 0;
            $picked = $titleGroups[$index] ?? [];
            $shared['title_overlay'] = is_array($picked) ? $picked : [];
            $shared['title_group_index'] = $index;
        }

        $stickerGroups = $shared['sticker_groups'] ?? null;
        if (is_array($stickerGroups) && $stickerGroups !== []) {
            $count = count($stickerGroups);
            $index = $comboIndex > 0 ? ($comboIndex - 1) % $count : 0;
            $picked = $stickerGroups[$index] ?? [];
            $shared['stickers'] = is_array($picked) ? $picked : [];
            $shared['sticker_group_index'] = $index;
        }

        // 背景音乐：空组也参与循环，代表这一批成片不带背景音乐
        $audioGroups = $shared['audio_groups'] ?? null;
        if (is_array($audioGroups) && $audioGroups !== []) {
            $count = count($audioGroups);
            $index = $comboIndex > 0 ? ($comboIndex - 1) % $count : 0;
            $picked = $audioGroups[$index] ?? [];
            $shared['audios'] = is_array($picked) ? $picked : [];
            $shared['audio_group_index'] = $index;
        }

        // 配音：每个音色一套整组共用的口播，成片按 combo 轮换。
        // 字幕是全局一套，不参与轮换；时间轴在展开时从配音行读取。
        $voices = $shared['voices'] ?? null;
        if (is_array($voices) && $voices !== []) {
            $count = count($voices);
            $index = $comboIndex > 0 ? ($comboIndex - 1) % $count : 0;
            $shared['voice_key'] = (string)($voices[$index] ?? '');
            $shared['voice_index'] = $index;
        }

        return $shared;
    }

    /**
     * 建组前的素材预检：封面 / 贴纸 / 背景音乐必须归属当前租户且能被 IMS 拉到。
     *
     * 这些素材整组共用，先在这里校验一次，避免上千条任务逐条失败。
     *
     * @param int   $tenantId 租户 ID
     * @param array $shared   normalizeSharedForGroup() 的结果
     */
    public static function assertSharedResolvable(int $tenantId, array $shared): void
    {
        $config = SmartEditImsConfigService::requirePlatform();

        // 多封面：每一张都要能被 IMS 拉到，避免部分组合在展开后才失败
        $coverUris = $shared['cover_uris'] ?? null;
        if (is_array($coverUris) && $coverUris !== []) {
            foreach ($coverUris as $cover) {
                $uri = (string)$cover;
                if ($uri !== '') {
                    SmartEditMaterialService::mediaUrl($config, $tenantId, $uri);
                }
            }
        } else {
            $coverUri = (string)($shared['cover_uri'] ?? '');
            if ($coverUri !== '') {
                SmartEditMaterialService::mediaUrl($config, $tenantId, $coverUri);
            }
        }

        $stickerList = [];
        $stickerGroups = $shared['sticker_groups'] ?? null;
        if (is_array($stickerGroups) && $stickerGroups !== []) {
            foreach ($stickerGroups as $group) {
                if (is_array($group)) {
                    foreach ($group as $sticker) {
                        $stickerList[] = $sticker;
                    }
                }
            }
        } else {
            $stickerList = (array)($shared['stickers'] ?? []);
        }
        foreach ($stickerList as $sticker) {
            if (!is_array($sticker)) {
                continue;
            }
            $uri = (string)($sticker['uri'] ?? '');
            if ($uri === '') {
                continue;
            }
            if (StickerService::resolveForSmartEdit($uri) === null) {
                SmartEditMaterialService::mediaUrl($config, $tenantId, $uri);
            }
        }

        // 背景音乐：多组时把每组里的每一段都校验到，避免轮换到的组到消费端才失败
        $audioList = [];
        $audioGroups = $shared['audio_groups'] ?? null;
        if (is_array($audioGroups) && $audioGroups !== []) {
            foreach ($audioGroups as $group) {
                if (is_array($group)) {
                    foreach ($group as $audio) {
                        $audioList[] = $audio;
                    }
                }
            }
        } else {
            $audioList = (array)($shared['audios'] ?? []);
        }
        foreach ($audioList as $audio) {
            if (!is_array($audio)) {
                continue;
            }
            $uri = (string)($audio['uri'] ?? '');
            if ($uri !== '') {
                SmartEditMaterialService::mediaUrl($config, $tenantId, $uri);
            }
        }
    }

    /**
     * 多组标题归一化。
     *
     * - title_groups: [[{text,...}, ...], ...] 多组，成片按 combo 循环取组
     * - 仅 title_overlay / title_text：视为单组（兼容旧协议）
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function normalizeTitleGroups(array $params): array
    {
        $raw = $params['title_groups'] ?? null;
        if (is_array($raw) && $raw !== [] && array_is_list($raw)) {
            if (count($raw) > self::MAX_TITLE_GROUPS) {
                throw new Exception('一次最多添加 ' . self::MAX_TITLE_GROUPS . ' 组标题');
            }
            $groups = [];
            foreach ($raw as $index => $group) {
                if (!is_array($group)) {
                    continue;
                }
                $titles = self::normalizeTitles(['title_overlay' => $group]);
                if ($titles !== []) {
                    $groups[] = $titles;
                }
            }
            return $groups;
        }

        $single = self::normalizeTitles($params);
        return $single === [] ? [] : [$single];
    }

    /**
     * 单组内多条标题归一化（叠到同一条成片）。
     *
     * 兼容三种入参：
     * - title_overlay: [{text, ...}, ...] 标题列表
     * - title_overlay: {text, ...} 单条（旧协议）
     * - title_text：补成单条
     *
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeTitles(array $params): array
    {
        $raw = $params['title_overlay'] ?? null;
        $items = [];
        if (is_array($raw) && $raw !== []) {
            if (array_is_list($raw) && isset($raw[0]) && is_array($raw[0])) {
                $items = $raw;
            } elseif (isset($raw['text']) || isset($raw['font_key']) || isset($raw['font_size'])) {
                $items = [$raw];
            }
        } elseif (trim((string)($params['title_text'] ?? '')) !== '') {
            $items = [['text' => (string)$params['title_text']]];
        }

        if (count($items) > self::MAX_TITLES) {
            throw new Exception('一组最多添加 ' . self::MAX_TITLES . ' 条标题');
        }

        $result = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $normalized = self::normalizeTitleItem($item, $index + 1);
            if ($normalized !== []) {
                $result[] = $normalized;
            }
        }
        return $result;
    }

    /**
     * 单条标题归一化。文案为空则跳过（返回 []）。
     *
     * @param array $config 单条标题配置
     * @param int   $index  1-based，用于报错定位
     * @return array<string, mixed>
     */
    private static function normalizeTitleItem(array $config, int $index = 1): array
    {
        $text = trim((string)($config['text'] ?? ''));
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) > self::MAX_TITLE_TEXT_LENGTH) {
            throw new Exception('标题' . $index . '文案不能超过 ' . self::MAX_TITLE_TEXT_LENGTH . ' 个字');
        }
        $result = ['text' => $text];

        $start = self::numberOrNull($config['timeline_in'] ?? $config['start'] ?? null);
        $end = self::numberOrNull($config['timeline_out'] ?? $config['end'] ?? null);
        if ($start !== null || $end !== null) {
            $start = max(0, (float)($start ?? 0));
            $end = $end === null ? $start + SmartEditTimelineBuilder::TITLE_SECONDS : (float)$end;
            if ($end <= $start) {
                throw new Exception('标题' . $index . '结束时间必须大于开始时间');
            }
            $result['timeline_in'] = $start;
            $result['timeline_out'] = $end;
        } elseif (isset($config['duration']) && self::numberOrNull($config['duration']) !== null) {
            $result['timeline_in'] = 0;
            $result['timeline_out'] = max(0.1, (float)$config['duration']);
        }

        $fontSize = self::numberOrNull($config['font_size'] ?? null);
        if ($fontSize !== null) {
            if ($fontSize < 8 || $fontSize > 400) {
                throw new Exception('标题' . $index . '字号需在 8 ~ 400 之间');
            }
            $result['font_size'] = (int)round($fontSize);
        }

        $color = trim((string)($config['font_color'] ?? $config['color'] ?? ''));
        if ($color !== '') {
            if (!preg_match('/^#([0-9a-fA-F]{6})$/', $color)) {
                throw new Exception('标题' . $index . '颜色需为 #RRGGBB 格式');
            }
            $result['font_color'] = $color;
        }

        $y = self::numberOrNull($config['y'] ?? null);
        if ($y !== null) {
            if ($y < 0) {
                throw new Exception('标题' . $index . '高度不能为负数');
            }
            $result['y'] = $y;
        }

        $alignment = trim((string)($config['alignment'] ?? ''));
        if ($alignment !== '') {
            if (!in_array($alignment, self::SUBTITLE_ALIGNMENTS, true)) {
                throw new Exception('标题' . $index . '不支持的对齐方式：' . $alignment);
            }
            $result['alignment'] = $alignment;
        }

        $fontKey = trim((string)($config['font_key'] ?? ''));
        if ($fontKey !== '') {
            if (!SmartEditFontService::has($fontKey)) {
                throw new Exception('标题' . $index . '不支持的字体：' . $fontKey);
            }
            $result['font_key'] = $fontKey;
        }
        $font = trim((string)($config['font'] ?? ''));
        if ($font !== '' && $fontKey === '') {
            $result['font'] = mb_substr($font, 0, 80);
        }
        $fontUrl = trim((string)($config['font_url'] ?? $config['fontUrl'] ?? ''));
        if ($fontUrl !== '' && $fontKey === '') {
            if (!preg_match('#^https?://#i', $fontUrl)) {
                throw new Exception('标题' . $index . '字体地址必须是完整的 http(s) 地址');
            }
            $result['font_url'] = $fontUrl;
        }

        return $result;
    }

    /** 转成数字；非数字或空值统一返回 null，便于区分「没传」和 0。 */
    private static function numberOrNull($value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        return (float)$value;
    }

    /**
     * 标题组：逐条把 font_key 解析成 FontURL。
     *
     * @param array $config  阿里云配置
     * @param array $titles  归一化后的标题列表
     * @return array<int, array<string, mixed>>
     */
    private static function resolveTitleFonts(array $config, array $titles): array
    {
        $result = [];
        foreach ($titles as $title) {
            if (!is_array($title)) {
                continue;
            }
            $result[] = self::resolveTitleFont($config, $title);
        }
        return $result;
    }

    /**
     * 把单条标题的字体 code 解析成 IMS 能直接拉取的 FontURL。
     *
     * @param array $config 阿里云配置
     * @param array $title  归一化后的单条标题
     */
    private static function resolveTitleFont(array $config, array $title): array
    {
        $key = (string)($title['font_key'] ?? '');
        if ($key === '') {
            return $title;
        }
        unset($title['font_key']);

        $fontUrl = SmartEditFontService::prepare($config, $key);
        if ($fontUrl !== '') {
            $title['font_url'] = $fontUrl;
            return $title;
        }
        $alias = SmartEditFontService::aliasOf($key);
        if ($alias !== '') {
            $title['font'] = $alias;
        }
        return $title;
    }

    /**
     * 多组贴纸归一化。
     *
     * - sticker_groups: [[{uri,...}, ...], ...] 多组，成片按 combo 循环取组
     * - 仅 stickers：视为单组（兼容旧协议）
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function normalizeStickerGroups(array $params): array
    {
        $raw = $params['sticker_groups'] ?? null;
        if (is_array($raw) && $raw !== [] && array_is_list($raw)) {
            if (count($raw) > self::MAX_STICKER_GROUPS) {
                throw new Exception('一次最多添加 ' . self::MAX_STICKER_GROUPS . ' 组贴纸');
            }
            $groups = [];
            foreach ($raw as $group) {
                if (!is_array($group)) {
                    continue;
                }
                $stickers = self::normalizeStickers($group);
                if ($stickers !== []) {
                    $groups[] = $stickers;
                }
            }
            return $groups;
        }

        $single = self::normalizeStickers($params['stickers'] ?? []);
        return $single === [] ? [] : [$single];
    }

    /**
     * 多组背景音乐归一化。
     *
     * - audio_groups: [[{uri,...}, ...], ...] 多组，成片按 combo 循环取组
     * - 空数组：表示该组成片不带背景音乐，循环时同样占一个位置
     * - 仅 audios：视为单组
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function normalizeAudioGroups(array $params): array
    {
        $raw = $params['audio_groups'] ?? null;
        if (is_array($raw) && $raw !== [] && array_is_list($raw)) {
            if (count($raw) > self::MAX_AUDIO_GROUPS) {
                throw new Exception('一次最多添加 ' . self::MAX_AUDIO_GROUPS . ' 组背景音乐');
            }
            $groups = [];
            foreach ($raw as $group) {
                // 与标题 / 贴纸不同，空组要保留：它代表这批成片静音
                $groups[] = self::normalizeAudios(is_array($group) ? $group : []);
            }
            return $groups;
        }

        $single = self::normalizeAudios($params['audios'] ?? $params['audios_tracks'] ?? []);
        return $single === [] ? [] : [$single];
    }

    /**
     * 贴纸片段归一化。
     *
     * 只负责「取值是否合法」，不替前端决定位置：
     * X/Y/Width/Height/Opacity 传什么就用什么，缺省则交给 IMS 默认值。
     * 时间轴区间可省略，省略即铺满整段成片。
     */
    private static function normalizeStickers($raw): array
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        if (count($raw) > self::MAX_STICKERS_PER_GROUP) {
            throw new Exception('一组最多添加 ' . self::MAX_STICKERS_PER_GROUP . ' 个贴纸');
        }
        // 归一化后的键名直接用 IMS 字段名，再拼到 Timeline 时不必二次映射。
        // 前端可以传小写（x/y/width）也可以直接传 IMS 风格的大写（X/Y/Width），
        // 两种写法都要认，否则位置参数会被静默丢掉。
        $map = [
            'x' => 'X',
            'y' => 'Y',
            'width' => 'Width',
            'height' => 'Height',
            'opacity' => 'Opacity',
            'timeline_in' => 'TimelineIn',
            'timeline_out' => 'TimelineOut',
        ];
        $rows = [];
        foreach (array_values($raw) as $item) {
            if (!is_array($item)) {
                throw new Exception('贴纸参数格式错误');
            }
            $uri = trim((string)($item['uri'] ?? ''));
            if ($uri === '') {
                throw new Exception('贴纸素材不能为空');
            }
            $row = ['uri' => $uri];
            foreach ($map as $key => $field) {
                // 小写键与 IMS 风格大写键都接受，先看小写再看大写
                $value = $item[$key] ?? $item[$field] ?? null;
                if ($value === '' || $value === null) {
                    continue;
                }
                if (!is_numeric($value)) {
                    throw new Exception('贴纸参数 ' . $key . ' 必须是数字');
                }
                $row[$field] = (float)$value;
            }
            // 贴纸必须有明确区间，否则 IMS 找不到可渲染区间会直接忽略这个片段。
            // 但时长不在这里猜：结束时间留空时由 alignStickerTimeline() 铺满正片，
            // 写死一个固定秒数会把成片按贴纸轨的结束点拉长，正片之后就是黑屏。
            if (!isset($row['TimelineIn'])) {
                $row['TimelineIn'] = 0;
            }
            if (isset($row['TimelineOut']) && $row['TimelineOut'] <= $row['TimelineIn']) {
                throw new Exception('贴纸结束时间必须大于开始时间');
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * 把贴纸区间对齐到正片时长。
     *
     * 贴纸是图片，没有自身时长，IMS 必须拿到明确的 TimelineOut 与 Duration 才会渲染；
     * 而 IMS 的成片时长取各轨最晚结束点，贴纸一旦越过正片，多出来的部分就是黑屏。
     * 所以未指定结束时间时铺满正片，指定了也裁到正片以内。
     *
     * @param array $stickers     normalizeStickers 的结果
     * @param float $mainDuration 正片（含封面）总时长，必须 > 0
     */
    private static function alignStickerTimeline(array $stickers, float $mainDuration): array
    {
        foreach ($stickers as $index => $sticker) {
            $timelineIn = round((float)($sticker['TimelineIn'] ?? 0), 4);
            $timelineOut = isset($sticker['TimelineOut'])
                ? round((float)$sticker['TimelineOut'], 4)
                : $mainDuration;
            $timelineOut = min($timelineOut, $mainDuration);
            if ($timelineOut <= $timelineIn) {
                throw new Exception('贴纸开始时间超出视频总时长');
            }
            $stickers[$index]['TimelineIn'] = $timelineIn;
            $stickers[$index]['TimelineOut'] = $timelineOut;
        }
        return $stickers;
    }

    /**
     * 背景音乐片段归一化。
     *
     * 音量统一折算成 0~1 的 gain；传 >1 的值按百分比理解（如 60 -> 0.6），
     * 这样前端用滑块（0~100）或小数都能直接对接。
     */
    private static function normalizeAudios($raw): array
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        if (count($raw) > self::MAX_AUDIOS) {
            throw new Exception('每组只能添加 1 段背景音乐');
        }
        $map = [
            'in' => 'In',
            'out' => 'Out',
            'timeline_in' => 'TimelineIn',
            'timeline_out' => 'TimelineOut',
        ];
        $rows = [];
        foreach (array_values($raw) as $item) {
            if (!is_array($item)) {
                throw new Exception('背景音乐参数格式错误');
            }
            $uri = trim((string)($item['uri'] ?? ''));
            if ($uri === '') {
                throw new Exception('背景音乐素材不能为空');
            }
            $row = ['uri' => $uri];
            foreach ($map as $key => $field) {
                if (!array_key_exists($key, $item) || $item[$key] === '' || $item[$key] === null) {
                    continue;
                }
                if (!is_numeric($item[$key])) {
                    throw new Exception('背景音乐参数 ' . $key . ' 必须是数字');
                }
                $row[$field] = (float)$item[$key];
            }
            if (isset($row['In'], $row['Out']) && $row['Out'] <= $row['In']) {
                throw new Exception('背景音乐截取结束时间必须大于开始时间');
            }
            if (isset($row['TimelineIn'], $row['TimelineOut']) && $row['TimelineOut'] <= $row['TimelineIn']) {
                throw new Exception('背景音乐结束时间必须大于开始时间');
            }
            $volume = $item['volume'] ?? $item['gain'] ?? null;
            if ($volume !== null && $volume !== '') {
                if (!is_numeric($volume)) {
                    throw new Exception('背景音乐音量必须是数字');
                }
                $gain = (float)$volume;
                // 大于 1 视为百分制，前端用 0~100 的滑块时不必自己折算。
                if ($gain > 1) {
                    $gain /= 100;
                }
                $row['gain'] = max(0.0, min(1.0, $gain));
            }
            if (array_key_exists('loop', $item)) {
                $row['loop'] = (bool)$item['loop'];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private static function buildTimeline(
        string $editType,
        array $items,
        string $coverUrl = '',
        array $title = [],
        int $outputHeight = 0,
        array $stickers = [],
        array $audios = [],
        array $subtitles = [],
        array $dubbingClips = [],
        array $transitionPlan = [],
        bool $autoSubtitles = false,
        array $autoSubtitleStyle = []
    ): array {
        return match ($editType) {
            SmartEditTask::TYPE_MERGE => SmartEditTimelineBuilder::buildMerge(
                $items,
                $coverUrl,
                $title,
                $outputHeight,
                $stickers,
                $audios,
                $subtitles,
                $dubbingClips,
                $transitionPlan,
                $autoSubtitles,
                $autoSubtitleStyle
            ),
            default => throw new Exception('暂不支持的剪辑类型：' . $editType),
        };
    }

    /**
     * 组装字幕与口播。
     *
     * 字幕的显示区间不来自前端，而是取自该音色配音的逐句时长；
     * 口播同样按逐句片段排到音频轨上，句间间隔靠 TimelineIn 自然形成。
     *
     * 成片时长以视频为准：口播超出正片时按比例压缩时间轴并截断，
     * 口播短于正片时播完即静音，画面照常走完。
     *
     * @param array  $config           IMS 配置
     * @param int    $tenantId         租户 ID
     * @param string $batchNo          组号；空串表示单任务，不查配音表
     * @param array  $subtitleConfig   字幕样式与文案
     * @param string $voiceKey         本次 combo 轮换到的音色 key
     * @param float  $mainDuration     正片（含封面）总时长
     * @param int    $outputHeight     成片高度
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private static function buildSubtitleLayers(
        array $config,
        int $tenantId,
        string $batchNo,
        array $subtitleConfig,
        string $voiceKey,
        float $mainDuration,
        int $outputHeight
    ): array {
        if ($subtitleConfig === []) {
            return [[], []];
        }

        // 口播行：只有组任务才有；单任务没有配音，字幕退化成等分铺满（见下）
        $dubbing = null;
        if ($batchNo !== '' && $voiceKey !== '') {
            foreach (SmartEditDubbingService::successes($tenantId, $batchNo) as $row) {
                if ((string)$row['voice_key'] === $voiceKey) {
                    $dubbing = $row;
                    break;
                }
            }
        }

        $lines = (array)($dubbing['lines'] ?? []);
        if ($lines === []) {
            // 没有配音时字幕没有天然时间轴：按正片时长均分，保证仍能出片
            return [self::fallbackSubtitles($subtitleConfig, $mainDuration, $outputHeight), []];
        }

        // 口播比正片长时整体压缩到正片以内，字幕跟着一起压，避免超出片尾被截掉
        $audioTotal = 0.0;
        foreach ($lines as $line) {
            $audioTotal = max($audioTotal, (float)($line['timeline_out'] ?? 0));
        }
        $ratio = ($mainDuration > 0 && $audioTotal > $mainDuration) ? $mainDuration / $audioTotal : 1.0;

        // 字幕条数与配音行一一对应；多出来的字幕没有配音，直接不显示
        $subtitles = [];
        $dubbingClips = [];
        $count = min(count($lines), count($subtitleConfig));

        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $style = $subtitleConfig[$i];
            $audioUri = (string)($line['audio_uri'] ?? '');
            $in = round((float)($line['timeline_in'] ?? 0) * $ratio, 4);
            $out = round((float)($line['timeline_out'] ?? 0) * $ratio, 4);
            if ($out <= $in) {
                continue;
            }
            // 口播超出正片的部分直接截掉，不让音频轨把成片拉长
            $out = $mainDuration > 0 ? min($out, $mainDuration) : $out;
            if ($out <= $in) {
                continue;
            }

            $subtitles[] = self::subtitleClip($style, $in, $out, $outputHeight);
            if ($audioUri !== '') {
                $dubbingClips[] = [
                    'media_url' => SmartEditImsConfigService::objectUrl($config, $audioUri),
                    'timeline_in' => $in,
                    'timeline_out' => $out,
                ];
            }
        }

        return [$subtitles, $dubbingClips];
    }

    /**
     * 没有配音时的字幕兜底：把手头字数按比例分到正片时长上。
     *
     * 只用于单任务或配音缺失的情况，保证字幕不会整段消失。
     *
     * @return array<int, array<string, mixed>>
     */
    private static function fallbackSubtitles(array $subtitleConfig, float $mainDuration, int $outputHeight): array
    {
        if ($mainDuration <= 0 || $subtitleConfig === []) {
            return [];
        }
        // 按字数加权，长句停留久一点
        $weights = [];
        $totalWeight = 0;
        foreach ($subtitleConfig as $item) {
            $weight = max(1, mb_strlen((string)($item['text'] ?? '')));
            $weights[] = $weight;
            $totalWeight += $weight;
        }

        $clips = [];
        $cursor = 0.0;
        foreach ($subtitleConfig as $index => $item) {
            $seconds = $mainDuration * $weights[$index] / $totalWeight;
            $in = round($cursor, 4);
            $out = round(min($mainDuration, $cursor + $seconds), 4);
            $cursor += $seconds;
            if ($out <= $in) {
                continue;
            }
            $clips[] = self::subtitleClip($item, $in, $out, $outputHeight);
        }
        return $clips;
    }

    /**
     * 单条字幕的 IMS 片段。
     *
     * 坐标 / 字体一律照标题那条已验证生效的路径写，不再自己另起一套：
     * - X 固定 0，横向由 Alignment 决定锚点
     * - Y 走 titleY()，前端传 0~1 占比时按成片高度换算成像素
     * - Font / FontURL 与标题同源，都由 resolveTitleFonts 解析好再传进来
     *
     * 背景条：只给 BackColour 不会出现底框，官方要求同时设置 BorderStyle=3
     * （1=边框+阴影，3=不透明底框，默认是 1）。
     */
    private static function subtitleClip(array $item, float $timelineIn, float $timelineOut, int $outputHeight): array
    {
        $clip = [
            'Type' => 'Text',
            'Content' => (string)($item['text'] ?? ''),
            'TimelineIn' => $timelineIn,
            'TimelineOut' => $timelineOut,
            'X' => 0,
            'Y' => SmartEditTimelineBuilder::titleY($item['y'] ?? null, $outputHeight),
            'FontSize' => (int)($item['font_size'] ?? SmartEditTimelineBuilder::SUBTITLE_FONT_SIZE),
            'FontColor' => (string)($item['font_color'] ?? '#FFFFFF'),
            // 与标题保持一致：TopCenter 以「上边界中点」为锚点，X=0 时文字整体居中
            'Alignment' => (string)($item['alignment'] ?? 'TopCenter'),
        ];
        $effect = $item['effect'] ?? 'none';
        $entrance = match ($effect) {
            'type' => 'typewriter1_in',
            'pop' => 'spring_in',
            'fadein' => 'fade_in',
            'zoomin' => 'zoomout_in',
            default => null,
        };
        if ($entrance !== null) {
            $clip['AaiMotionInEffect'] = $entrance;
            $clip['AaiMotionIn'] = round(min(0.5, $timelineOut - $timelineIn), 4);
        } elseif ($effect === 'shake') {
            $clip['AaiMotionLoopEffect'] = 'shake_display';
        }
        $font = trim((string)($item['font'] ?? ''));
        if ($font !== '') {
            $clip['Font'] = $font;
        }
        $fontUrl = trim((string)($item['font_url'] ?? ''));
        if ($fontUrl !== '') {
            // 官方文档正文写 FontURL、示例写 FontUrl，两个都带上以兼容不同版本
            $clip['FontURL'] = $fontUrl;
            $clip['FontUrl'] = $fontUrl;
        }
        $backColor = trim((string)($item['back_color'] ?? ''));
        if ($backColor !== '') {
            // BackColour 只接受 6 位十六进制；必须配合 BorderStyle=3 才是不透明底框
            $clip['BackColour'] = self::normalizeHexColor($backColor);
            $clip['BorderStyle'] = 3;
            // 底框模式下描边要置 0，否则描边会盖住底框
            $clip['Outline'] = 0;
        }
        return $clip;
    }

    /**
     * 统一成 #RRGGBB；带 alpha 或非法值时退回黑色。
     */
    private static function normalizeHexColor(string $color): string
    {
        $clean = ltrim(trim($color), '#');
        if (preg_match('/^[0-9a-fA-F]{6}$/', $clean)) {
            return '#' . strtoupper($clean);
        }
        // 8 位的 #RRGGBBAA 只保留前 6 位
        if (preg_match('/^[0-9a-fA-F]{8}$/', $clean)) {
            return '#' . strtoupper(substr($clean, 0, 6));
        }
        return '#000000';
    }

    private static function markSuccess(SmartEditTask $task, array $job): void
    {
        SmartEditMaterialUsage::recordSuccess($task);
        $uri = (string)$task['output_target'];
        $duration = (float)$job['duration'];
        $inputDuration = (float)$task['input_duration'];
        // 有片段没填 out（用完整时长）时，提交阶段的 input_duration 会偏小甚至为 0；
        // 合并是顺序拼接，成片时长就是素材总时长，这里用成片时长回填，供后续计费使用。
        if ($duration > 0 && $duration > $inputDuration) {
            $inputDuration = $duration;
        }
        $task->save([
            'status' => SmartEditTask::STATUS_SUCCESS,
            'output_uri' => $uri,
            'duration' => $duration > 0 ? $duration : $inputDuration,
            'input_duration' => $inputDuration,
            'error_code' => '',
            'error_message' => '',
            'poll_attempts' => (int)$task['poll_attempts'] + 1,
            'finish_time' => time(),
            'update_time' => time(),
        ]);

        // 成片直接写在配置的 Bucket 上，这里补一条文件记录，和普通上传保持一致。
        $exists = TenantFile::where([
            'tenant_id' => (int)$task['tenant_id'],
            'uri' => $uri,
        ])->findOrEmpty();
        if ($exists->isEmpty()) {
            TenantFile::create([
                'tenant_id' => (int)$task['tenant_id'],
                'cid' => 0,
                'type' => FileEnum::VIDEO_TYPE,
                'name' => basename($uri),
                'uri' => $uri,
                'storage_scope' => (string)$task['storage_scope'],
                'storage_engine' => (string)$task['storage_engine'],
                'storage_domain' => (string)$task['storage_domain'],
                'source' => FileEnum::SOURCE_USER,
                'source_id' => (int)$task['user_id'],
                'create_time' => time(),
            ]);
        }
    }

    private static function refreshIfStale(SmartEditTask $task): void
    {
        if (!in_array((string)$task['status'], SmartEditTask::RUNNING_STATUSES, true)) {
            return;
        }
        if ((string)$task['provider_job_id'] === '') {
            return;
        }
        if ((int)$task['next_poll_time'] > time()) {
            return;
        }
        try {
            self::refresh((int)$task['id']);
        } catch (\Throwable $e) {
            SmartEditFailure::report('task_refresh', (string)$task['task_no'], $e);
        }
    }

    private static function backoff(int $attempt): int
    {
        return (int)min(60, max(5, 5 * (int)ceil($attempt / 10)));
    }

    private static function failPayload(string $message): array
    {
        return [
            'status' => SmartEditTask::STATUS_FAILED,
            'error_code' => 'SUBMIT_FAILED',
            'error_message' => $message,
            'finish_time' => time(),
            'update_time' => time(),
        ];
    }

    private static function newTaskNo(): string
    {
        return 'SE' . date('YmdHis') . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    }
}
