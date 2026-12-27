<?php
namespace app\common\service;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\file\UserFileCate;
use app\common\service\ai\AiTaskRecordService;
use app\common\service\app\AppRegistryService;
use think\facade\Db;
use InvalidArgumentException;

/** Account-wide library metadata. Generation records and their physical files remain authoritative. */
final class WorkspaceAssetService
{
    private const TABLE = 'user_asset_state';
    private const VIDEO_RESULTS = ['video', 'digital_human', 'image_human', 'pic_lipsync', 'action_transfer',
        'person_replacement', 'smart_clip', 'product_promo_video', 'watermark_removal'];
    private const SOURCES = [
        'image' => 'aigc_image', 'video' => 'aigc_video',
        'digital_human' => 'aigc_digital_human', 'image_human' => 'image_human',
        'action_transfer' => 'aigc_action_transfer', 'person_replacement' => 'aigc_person_replacement',
        'short_drama' => 'aigc_short_drama', 'canvas' => 'aigc_canvas',
        'pic_lipsync' => 'aigc_pic_lipsync', 'smart_clip' => 'smart_clip',
        'music' => 'aigc_music', 'music_cover' => 'aigc_music_cover',
        'product_image' => 'aigc_product_image', 'product_suite' => 'aigc_product_suite',
        'product_multi_angle' => 'aigc_product_multi_angle', 'product_promo_video' => 'aigc_product_promo_video',
        'fashion_lookbook' => 'aigc_fashion_lookbook', 'model_wear' => 'aigc_model_wear',
        'local_redraw' => 'aigc_local_redraw', 'outpaint' => 'aigc_outpaint',
        'photo_restore' => 'aigc_photo_restore', 'image_translate' => 'aigc_image_translate',
        'background_removal' => 'aigc_background_removal', 'one_click_cleanup' => 'aigc_one_click_cleanup',
        'style_transfer' => 'aigc_style_transfer', 'watermark_removal' => 'aigc_watermark_removal',
        'fitting' => 'aigc_fitting',
    ];
    public const LABELS = ['', 'todo', 'in_progress', 'review', 'done'];
    private const TASK_PAGE_SIZE = 100;
    private const DISPLAY_FIELDS = [
        'id', 'task_id', 'title', 'prompt', 'script_text', 'status', 'create_time', 'width', 'height',
        'duration', 'ratio', 'aspect_ratio', 'resolution', 'quality', 'model_name', 'model_id',
        'channel_name', 'channel', 'style', 'asset_type', 'mime_type', 'project_id',
    ];
    private const PARAM_FIELDS = ['params', 'provider_params_json', 'request_snapshot', 'image_params'];

    public static function normalize(array $params): array
    {
        if (array_diff(array_keys($params), ['refs', 'favorite', 'label', 'action'])) throw new InvalidArgumentException('资产操作包含无效字段');
        $refs = $params['refs'] ?? [];
        if (!is_array($refs) || !$refs || count($refs) > 100) throw new InvalidArgumentException('每次请选择1至100项资产');
        foreach ($refs as $ref) {
            if (!is_string($ref) || !preg_match('/^(?:[a-z_]+:(result|task):[1-9][0-9]{0,10}|canvas:task:[1-9][0-9]{0,10}:[1-9][0-9]{0,4})$/D', $ref)) throw new InvalidArgumentException('资产标识无效');
            [$source, $kind] = explode(':', $ref);
            if (!in_array($source, ['upload', 'smart_edit'], true) && !isset(self::SOURCES[$source])) throw new InvalidArgumentException('资产标识无效');
            if ($source === 'canvas' && $kind === 'task' && count(explode(':', $ref)) !== 4) throw new InvalidArgumentException('资产标识无效');
            if (in_array($source, ['fitting', 'smart_edit'], true) && $kind !== 'task') throw new InvalidArgumentException('资产标识无效');
            if (in_array($source, ['short_drama', 'upload'], true) && $kind !== 'result') throw new InvalidArgumentException('资产标识无效');
        }
        $patch = [];
        if (array_key_exists('favorite', $params)) {
            $patch['favorite'] = self::normalizeFavorite($params['favorite']);
        }
        if (array_key_exists('label', $params)) {
            if (!is_string($params['label']) || (!in_array($params['label'], self::LABELS, true) && !preg_match('/^l_[0-9a-f]{16}$/D', $params['label']))) throw new InvalidArgumentException('资产标签无效');
            $patch['label'] = $params['label'];
        }
        $action = $params['action'] ?? '';
        if (!in_array($action, ['', 'trash', 'restore', 'remove'], true)) throw new InvalidArgumentException('资产操作无效');
        if (!$patch && !$action) throw new InvalidArgumentException('请选择资产操作');
        return [array_values(array_unique($refs)), $patch, $action];
    }

    /** Request trim filters and form encoding turn numeric flags into strings. */
    public static function normalizeFavorite(mixed $value): int
    {
        if (!in_array($value, [0, 1, '0', '1', false, true], true)) throw new InvalidArgumentException('收藏状态无效');
        return (int)$value;
    }

    /** 首屏先取可见性标记，避免逐条修复和补查历史收藏、回收站阻塞展示。 */
    public static function flags(int $tenant, int $user): array
    {
        self::identity($tenant, $user);
        $states = Db::name(self::TABLE)->where(['tenant_id' => $tenant, 'user_id' => $user])
            ->field('asset_ref,favorite,label,trashed_at,hidden_at')->select()->toArray();
        return ['states' => $states];
    }

    public static function read(int $tenant, int $user): array
    {
        self::identity($tenant, $user);
        self::synchronizeDeleted($tenant, $user);
        $states = self::flags($tenant, $user)['states'];
        $supplemental = [];
        // Read saved references independently of the source's recent-results limit.
        foreach ($states as $state) {
            if ($state['hidden_at'] || (!$state['trashed_at'] && !$state['favorite'] && !$state['label'])) continue;
            $asset = self::owned($tenant, $user, $state['asset_ref'], (bool)$state['trashed_at']);
            if ($asset) $supplemental[] = $asset;
        }
        return ['states' => $states, 'supplemental' => $supplemental, 'labels' => WorkspaceAssetLabelService::read($tenant,$user)];
    }

    /** 按来源独立分页。只读已落库的任务和结果，不触发各应用的轮询、对账或任务详情查询。 */
    public static function taskPages(int $tenant, int $user, array $sources, int $page): array
    {
        self::identity($tenant, $user);
        if ($page < 1 || $page > 10000 || !$sources || count($sources) > count(self::SOURCES)) {
            throw new InvalidArgumentException('作品分页参数无效');
        }
        foreach ($sources as $source) {
            if (!isset(self::SOURCES[$source]) || in_array($source, ['canvas', 'short_drama', 'fitting', 'music', 'music_cover'], true)) {
                throw new InvalidArgumentException('作品来源无效');
            }
        }
        // 与应用列表相同的租户开通和用户会员校验，整批共享开通列表与会员状态。
        $requested = array_intersect_key(self::SOURCES, array_flip($sources));
        $enabled = WorkspaceCapabilities::allowed($tenant, $user, $requested);
        $pages = [];
        foreach ($requested as $source => $app) {
            if (!isset($enabled[$source])) {
                // 客户端会固定请求部分基础工具，未开通的来源不应触发整页重试。
                $pages[$source] = ['lists' => [], 'has_more' => false];
                continue;
            }
            try {
                $pages[$source] = self::taskPage($tenant, $user, $source, $page);
            } catch (\Throwable $e) {
                // 独立应用的表可能尚未升级，缺失的页由客户端标记为加载失败。
                \think\facade\Log::warning('Workspace task page ' . $source . ': ' . $e->getMessage());
            }
        }
        return ['pages' => $pages];
    }

    /** 作品库只组合已授权的固定来源。应用编码和数据表前缀来自服务端白名单。 */
    public static function resultSources(int $tenant, int $user): array
    {
        $sources = [];
        foreach (WorkspaceCapabilities::allowed($tenant, $user, self::SOURCES) as $source => $app) {
            $sources[$source] = [
                'app' => $app,
                'kind' => match (true) {
                    in_array($source, ['short_drama', 'canvas'], true) => 'mixed',
                    in_array($source, ['music', 'music_cover'], true) => 'audio',
                    in_array($source, self::VIDEO_RESULTS, true) => 'video',
                    default => 'image',
                },
            ];
        }
        return $sources;
    }

    private static function taskPage(int $tenant, int $user, string $source, int $page): array
    {
        $prefix = self::SOURCES[$source];
        $scope = ['tenant_id' => $tenant, 'user_id' => $user, 'delete_time' => 0];
        $query = Db::name($prefix . '_task')->where($scope);
        $fields = array_merge(self::DISPLAY_FIELDS, self::PARAM_FIELDS, [
            'tenant_id', 'market_product_id',
            'error', 'error_msg', 'fail_reason', 'user_prompt', 'image_prompt', 'video_prompt',
            'reference_images', 'reference_assets', 'model_json', 'model', 'model_code', 'provider_model',
            'image_uri', 'storage_scope', 'storage_engine', 'storage_domain',
        ]);
        $tasks = $query->field(array_values(array_intersect($fields, $query->getTableFields())))
            ->order('id', 'desc')->limit(($page - 1) * self::TASK_PAGE_SIZE, self::TASK_PAGE_SIZE + 1)
            ->select()->toArray();
        $more = count($tasks) > self::TASK_PAGE_SIZE;
        if ($more) array_pop($tasks);
        if (!$tasks) return ['lists' => [], 'has_more' => false];

        $query = Db::name($prefix . '_result')->where($scope);
        $fields = array_merge(self::DISPLAY_FIELDS, [
            'image_uri', 'video_uri', 'cover_uri', 'storage_scope', 'storage_engine', 'storage_domain',
        ]);
        $results = $query->field(array_values(array_intersect($fields, $query->getTableFields())))
            ->whereIn('task_id', array_column($tasks, 'id'))->order('id', 'asc')->select()->toArray();
        $byTask = [];
        foreach ($results as $row) {
            $id = (int)$row['task_id'];
            // 图片任务可能重复写入同一张图，沿用任务列表的首条结果标识。
            if ($source === 'image' && !empty($row['image_uri'])) {
                $byTask[$id][$row['image_uri']] ??= $row;
            } else {
                $byTask[$id][] = $row;
            }
        }
        $lists = [];
        foreach ($tasks as $task) {
            $id = (int)$task['id'];
            $rows = $byTask[$id] ?? [];
            if (!$rows && $task['status'] !== 'failed') continue;
            if ($source === 'image' || $source === 'video') {
                $task['model_name'] = AiTaskRecordService::modelDisplayName($task, $prefix);
            }
            $details = self::taskDisplayDetails($task);
            foreach ($rows ?: [$task] as $row) {
                $kind = $rows ? 'result' : 'task';
                $asset = self::presentRecord($source, $kind, $row, $task);
                $asset['raw'] += $details;
                $asset['raw']['status'] ??= $task['status'];
                if ($source === 'image_human' && !$asset['raw']['image_url']) {
                    $asset['raw']['image_url'] = self::url($task, 'image_uri');
                }
                $asset['raw'] = array_filter($asset['raw'], static fn($v) => $v !== '' && $v !== null && $v !== []);
                $lists[] = $asset;
            }
        }
        return ['lists' => $lists, 'has_more' => $more];
    }

    private static function taskDisplayDetails(array $task): array
    {
        $details = array_intersect_key($task, array_flip([
            'error', 'error_msg', 'fail_reason', 'user_prompt', 'image_prompt', 'video_prompt',
        ]));
        foreach (['reference_images', 'reference_assets'] as $field) {
            if (empty($task[$field])) continue;
            $refs = json_decode((string)$task[$field], true);
            if (!is_array($refs)) continue;
            foreach ($refs as $ref) {
                if (is_string($ref)) $details[$field][] = $ref;
                if (is_array($ref)) $details[$field][] = array_intersect_key($ref, array_flip([
                    'url', 'uri', 'image_url', 'video_url', 'audio_url', 'file_url', 'type', 'title', 'name',
                ]));
            }
        }
        return $details;
    }

    public static function recentWorks(int $tenant, int $user): array
    {
        self::identity($tenant, $user);
        $limit = 4;
        $scope = ['tenant_id' => $tenant, 'user_id' => $user];
        $hidden = Db::name(self::TABLE)->where($scope)
            ->whereRaw('(trashed_at > 0 OR hidden_at > 0)');
        $excluded = array_fill_keys((clone $hidden)->column('asset_ref'), true);
        $hiddenSql = $hidden->field('asset_ref')->buildSql();
        $installed = array_fill_keys(array_column(AppRegistryService::frontendEntries($tenant, 'pc'), 'app_code'), true);
        $always = ['image', 'video', 'digital_human', 'image_human', 'pic_lipsync', 'canvas'];
        $tables = array_fill_keys(Db::connect()->getTables(), true);
        $branches = [];
        $sources = [];

        foreach (self::SOURCES as $source => $prefix) {
            if (in_array($source, ['fitting', 'music', 'music_cover'], true)
                || (!isset($installed[$prefix]) && !in_array($source, $always, true))) {
                continue;
            }
            $mixed = in_array($source, ['canvas', 'short_drama'], true);
            $table = Db::name($prefix . ($mixed ? '_asset' : '_result'))->getTable();
            $task = Db::name($prefix . '_task')->getTable();
            if (!isset($tables[$table]) || (!$mixed && !isset($tables[$task]))
                || !preg_match('/\A[a-zA-Z0-9_]+\z/', $table) || !preg_match('/\A[a-zA-Z0-9_]+\z/', $task)) {
                continue;
            }
            $field = $mixed ? 'uri' : (in_array($source, self::VIDEO_RESULTS, true) ? 'video_uri' : 'image_uri');
            $join = '';
            $filter = "AND r.`{$field}` <> ''";
            if ($mixed) {
                $filter .= " AND r.status IN ('ready', 'success', 'completed')";
                if ($source === 'short_drama') {
                    $filter .= " AND r.asset_type IN ('subject_image', 'three_view', 'scene_image', 'shot_image',
                        'shot_video', 'bgm_audio', 'final_video', 'reference_image')";
                }
            } else {
                $join = "JOIN `{$task}` AS t ON t.id = r.task_id AND t.tenant_id = r.tenant_id AND t.user_id = r.user_id";
                $filter .= " AND t.delete_time = 0 AND t.status IN ('success', 'completed', 'ready')";
            }
            $sourceIndex = count($sources);
            $sources[] = $source;
            // Fixed source allowlist, validated table identifiers, and integer scope values.
            $branches[] = "(SELECT r.id, r.create_time, {$sourceIndex} AS source_index
                FROM `{$table}` AS r {$join}
                WHERE r.tenant_id = {$tenant} AND r.user_id = {$user} AND r.delete_time = 0
                AND CONCAT('{$source}:result:', r.id) NOT IN {$hiddenSql}
                {$filter} ORDER BY r.create_time DESC, r.id DESC LIMIT {$limit})";
        }

        $candidates = [];
        if ($branches) {
            $sql = implode(' UNION ALL ', $branches);
            foreach (Db::query("SELECT * FROM ({$sql}) AS recent ORDER BY create_time DESC, id DESC") as $row) {
                $row['ref'] = $sources[(int)$row['source_index']] . ':result:' . (int)$row['id'];
                $candidates[] = $row;
            }
        }
        $special = WorkspaceSmartEditAssetService::recentWorks($tenant, $user, $limit);
        if (isset($tables[Db::name('aigc_canvas_run')->getTable()])) {
            array_push($special, ...WorkspaceCanvasAssetService::recentWorkRuns($tenant, $user, 20));
        }
        foreach ($special as $asset) {
            if (!isset($excluded[$asset['ref']])) {
                $candidates[] = ['ref' => $asset['ref'], 'id' => $asset['raw']['id'],
                    'create_time' => $asset['raw']['create_time'], 'asset' => $asset];
            }
        }
        usort($candidates, static fn($a, $b) =>
            [(int)$b['create_time'], (int)$b['id'], $b['ref']] <=> [(int)$a['create_time'], (int)$a['id'], $a['ref']]);
        $lists = [];
        foreach ($candidates as $candidate) {
            $ref = $candidate['ref'];
            if (isset($excluded[$ref]) || isset($lists[$ref])) continue;
            $asset = $candidate['asset'] ?? self::owned($tenant, $user, $ref);
            if (!$asset) continue;
            $lists[$ref] = $asset;
            if (count($lists) === $limit) break;
        }
        return ['lists' => array_values($lists), 'count' => count($lists)];
    }

    public static function update(int $tenant, int $user, array $params): array
    {
        self::identity($tenant, $user);
        [$refs, $patch, $action] = self::normalize($params);
        return Db::transaction(function () use ($tenant, $user, $refs, $patch, $action) {
            if (isset($patch['label']) && $patch['label'] !== '') {
                $labels=WorkspaceAssetLabelService::read($tenant,$user,true);
                if (!in_array($patch['label'],array_column($labels,'value'),true)) throw new InvalidArgumentException('标签不存在或无权操作');
            }
            $output = [];
            foreach ($refs as $ref) {
                if (!self::owned($tenant, $user, $ref, true)) throw new InvalidArgumentException('资产不存在或无权操作');
                $scope = ['tenant_id' => $tenant, 'user_id' => $user, 'asset_ref' => $ref];
                // Insert-ignore + row lock also serializes first writes from different devices.
                Db::name(self::TABLE)->extra('IGNORE')->insert($scope + ['create_time' => time(), 'update_time' => time()]);
                $row = Db::name(self::TABLE)->where($scope)->lock(true)->find();
                if ($row['hidden_at']) throw new InvalidArgumentException('资产已从资产库移除');
                if (!$row['trashed_at'] && !self::owned($tenant, $user, $ref)) throw new InvalidArgumentException('资产不存在或无权操作');
                $data = $patch + ['update_time' => time()];
                if ($action === 'trash') $data['trashed_at'] = (int)$row['trashed_at'] ?: time();
                if ($action === 'restore') $data['trashed_at'] = 0;
                if ($action === 'remove') {
                    if (!$row['trashed_at']) throw new InvalidArgumentException('请先将资产移到最近删除');
                    $data['hidden_at'] = time();
                }
                if ($action === 'trash') self::syncDeletion($tenant, $user, $ref, (int)$data['trashed_at']);
                if ($action === 'restore') self::syncDeletion($tenant, $user, $ref, (int)$row['trashed_at'], true);
                Db::name(self::TABLE)->where($scope)->update($data);
                $output[] = array_intersect_key(array_replace($row, $data), array_flip(['asset_ref','favorite','label','trashed_at','hidden_at']));
            }
            return ['states' => $output];
        });
    }

    /**
     * @param int $tenant
     * @param int $user
     * @param int $page
     * @param mixed $cid 不传查全部，0 为未分组，大于 0 为该分组及其子分组
     * @return array
     */
    /**
     * 限定「库里可见」的上传记录。
     *
     * 图片 10、视频 20、音频 40 全部可见；文件 30 只有历史遗留的 webm 算素材，
     * 其余 zip/pdf 一类不进素材库。
     *
     * @param \think\db\Query $query
     */
    private static function scopeVisibleUploads($query): void
    {
        $query->whereRaw(
            '(type IN (10, 20, 40) OR (type = 30 AND LOWER(uri) LIKE ?))',
            ['%.webm']
        );
    }

    public static function uploads(int $tenant, int $user, int $page, $cid = null, bool $includeFinished = false): array
    {
        self::identity($tenant, $user);
        $query = TenantFile::where(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user]);
        $query->whereIn('upload_origin', $includeFinished ? ['local', 'finished'] : ['local']);
        self::scopeVisibleUploads($query);
        self::scopeUploadFolder($query, $user, $cid);
        $rows = $query->order('id', 'desc')->page(max(1, $page), 100)->select()->toArray();
        return ['lists' => array_map(fn($row) => self::presentUpload($row), $rows), 'has_more' => count($rows) === 100];
    }

    private static function scopeUploadFolder($query, int $user, mixed $cid): void
    {
        if ($cid !== null && $cid !== '') {
            if (filter_var($cid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                throw new InvalidArgumentException('分组参数无效');
            }
            $cid = (int)$cid;
            if ($cid === 0) {
                $query->where('cid', 0);
            } else {
                if (!UserFileCate::where(['user_id' => $user, 'id' => $cid])->find()) {
                    throw new InvalidArgumentException('分组不存在或无权操作');
                }
                $query->whereIn('cid', UserFileCate::branchIds($user, $cid));
            }
        }
    }

    /** 素材库、回收站和选择器共用分页。只为本页素材生成访问地址。 */
    public static function materialPage(int $tenant, int $user, array $params): array
    {
        self::identity($tenant, $user);
        $page = filter_var($params['page_no'] ?? 1, FILTER_VALIDATE_INT);
        $size = filter_var($params['page_size'] ?? 20, FILTER_VALIDATE_INT);
        $type = filter_var($params['type'] ?? null, FILTER_VALIDATE_INT);
        $view = $params['view'] ?? 'library';
        $sort = $params['sort'] ?? 'recent';
        $label = $params['label'] ?? '';
        $keyword = $params['keyword'] ?? '';
        $usage = $params['usage'] ?? '';
        $favorite = in_array($params['favorite'] ?? '', [1, '1'], true);
        if ($page < 1 || $size < 1 || $size > 100 || !in_array($type, [10, 20, 30, 40], true)
            || !in_array($view, ['library', 'trash', 'picker'], true) || !in_array($sort, ['recent', 'name'], true)
            || !in_array($usage, ['', 'used', 'unused', 'frequent'], true) || !is_string($label) || !is_string($keyword)) {
            throw new InvalidArgumentException('素材分页或筛选参数无效');
        }
        $keyword = trim($keyword);
        $owner = ['tenant_id' => $tenant, 'user_id' => $user];
        // 每个账号的 asset_ref 唯一。仅关联上传素材的状态，不读取其他应用的补齐记录。
        $states = Db::name(self::TABLE)->where($owner)
            ->field('asset_ref,hidden_at,trashed_at,label,favorite')->buildSql();
        // 先由模型解析租户分表，避免统计和翻页重复应用分表后缀。
        $fields = 'id,cid,type,name,uri,create_time,storage_scope,storage_engine,storage_domain';
        $files = TenantFile::withTrashed()->field($fields . ',delete_time')
            ->where(['source' => FileEnum::SOURCE_USER, 'source_id' => $user, 'upload_origin' => 'local']);
        self::scopeVisibleUploads($files);
        $query = Db::table([$files->buildSql() => 'f'])
            ->leftJoin([$states => 's'], "s.asset_ref = CONCAT('upload:result:', id)")
            ->whereRaw('COALESCE(s.hidden_at, 0) = 0');

        // 兼容仅记录了 trashed_at、未同步文件软删除时间的历史素材。
        $active = 'delete_time IS NULL AND COALESCE(s.trashed_at, 0) = 0';
        $deleted = 's.trashed_at > 0';
        $result = [];
        $count = null;
        if ($view === 'library') {
            $counts = [10 => 0, 20 => 0, 30 => 0, 40 => 0];
            $trashCount = 0;
            $summary = (clone $query)->fieldRaw("type, SUM(CASE WHEN {$active} THEN 1 ELSE 0 END) AS available,
                SUM(CASE WHEN {$deleted} THEN 1 ELSE 0 END) AS trashed")->group('type')->select();
            foreach ($summary as $row) {
                $counts[(int)$row['type']] = (int)$row['available'];
                if ((int)$row['type'] === $type) $trashCount = (int)$row['trashed'];
            }
            $result = ['type_counts' => $counts, 'trash_count' => $trashCount];
            if (($params['cid'] ?? '') === '' && $keyword === '' && $label === '' && !$favorite && $usage === '') {
                $count = $counts[$type];
            }
        }

        $query->whereRaw($view === 'trash' ? $deleted : $active);
        // 选择视频时也可选历史 webm，普通文件不进入选择器。
        $query->whereIn('type', $view === 'picker' && $type === 20 ? [20, 30] : [$type]);
        if ($view === 'picker') $query->where('uri', '<>', '');
        self::scopeUploadFolder($query, $user, $params['cid'] ?? null);
        if ($keyword !== '') {
            $literal = strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("name LIKE ? ESCAPE '!'", ['%' . $literal . '%']);
        }
        if ($label !== '') $query->where('s.label', $label);
        if ($favorite) $query->where('s.favorite', 1);
        if ($usage !== '') {
            $used = Db::name('material_usage')->where($owner)->field('asset_ref');
            if ($usage === 'frequent') $used->group('asset_ref')->having('COUNT(*) >= 10');
            $operator = $usage === 'unused' ? 'NOT IN' : 'IN';
            $query->whereRaw("CONCAT('upload:result:', id) {$operator} " . $used->buildSql());
        }
        $count ??= (clone $query)->count();
        $page = min($page, max(1, (int)ceil($count / $size)));
        $order = $sort === 'name' ? ['name' => 'asc', 'id' => 'desc'] : ['create_time' => 'desc', 'id' => 'desc'];
        $rows = $query->field($fields . ',s.label,s.favorite')
            ->order($order)->page($page, $size)->select()->toArray();
        return $result + [
            'lists' => array_map(static fn($row) => self::presentUpload($row) + [
                'label' => (string)$row['label'], 'favorite' => (int)$row['favorite'],
            ], $rows),
            'count' => $count, 'page_no' => $page, 'page_size' => $size, 'has_more' => $page * $size < $count,
            'labels' => WorkspaceAssetLabelService::read($tenant, $user),
        ];
    }

    public static function storeFinishedUpload(int $tenant, int $user, string $kind, mixed $group, callable $upload): array
    {
        $groupId = self::finishedGroupId($group);
        if ($groupId === 0) {
            return $upload();
        }
        $scope = self::finishedScope($tenant, $user, $kind);
        return Db::transaction(static function () use ($scope, $groupId, $upload) {
            if (!Db::name('work_group')->where($scope)->where('id', $groupId)
                ->whereNull('delete_time')->lock(true)->find()) {
                throw new InvalidArgumentException('所选成片组不存在或不可用');
            }
            $file = $upload();
            $now = time();
            Db::name('work_item')->insert($scope + [
                'group_id' => $groupId,
                'source_ref' => 'upload:result:' . $file['id'],
                'title' => $file['name'],
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return $file;
        });
    }

    public static function finishedUploads(int $tenant, int $user, mixed $kind, mixed $group, int $page, int $size): array
    {
        $scope = self::finishedScope($tenant, $user, $kind);
        $groupId = self::finishedGroupId($group);
        $query = TenantFile::where([
            'tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user, 'upload_origin' => 'finished',
        ]);
        if ($kind === 'image') {
            $query->where('type', FileEnum::IMAGE_TYPE);
        } else {
            $query->whereRaw('(type = 20 OR (type = 30 AND LOWER(uri) LIKE ?))', ['%.webm']);
        }
        if ($groupId > 0) {
            if (!Db::name('work_group')->where($scope)->where('id', $groupId)->whereNull('delete_time')->find()) {
                return ['lists' => [], 'count' => 0];
            }
            $members = Db::name('work_item')->where($scope)->where('group_id', $groupId)
                ->whereNull('delete_time')->field('source_ref')->buildSql();
            $query->whereRaw("CONCAT('upload:result:', id) IN " . $members);
        } else {
            $excluded = DefaultWorkGroup::excludedItems($scope)->field('source_ref')->buildSql();
            $query->whereRaw("CONCAT('upload:result:', id) NOT IN " . $excluded);
        }
        $count = (clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $size)->select()->toArray();
        return ['lists' => array_map(fn($row) => self::presentUpload($row), $rows), 'count' => $count];
    }

    public static function visibleGroupVideo(int $tenant, int $user, string $ref): ?array
    {
        self::normalize(['refs' => [$ref], 'favorite' => 0]);
        [$source, $kind] = explode(':', $ref);
        if (!in_array($source, ['upload', 'smart_edit', 'canvas', 'short_drama'], true)
            && ($kind !== 'result' || !in_array($source, self::VIDEO_RESULTS, true))) {
            return null;
        }
        $asset = self::visibleAsset($tenant, $user, $ref);
        if (!$asset) return null;
        $raw = $asset['raw'];
        if ($source === 'upload') {
            $video = $raw['type'] === FileEnum::VIDEO_TYPE
                || ($raw['type'] === FileEnum::FILE_TYPE && str_ends_with(strtolower($raw['uri']), '.webm'));
            return !empty($raw['finished_upload']) && $video ? $asset : null;
        }
        if ($source === 'smart_edit') return $asset;
        return self::asGeneratedVideo($asset);
    }

    private static function asGeneratedVideo(array $asset): ?array
    {
        $type = $asset['raw']['asset_type'] ?? '';
        if ($asset['source'] === 'canvas' || $asset['source'] === 'short_drama') {
            $video = $asset['source'] === 'canvas' ? str_contains($type, 'video')
                : in_array($type, ['shot_video', 'final_video', 'canvas_video'], true);
            if (!$video) return null;
            $asset['raw']['video_url'] = $asset['raw']['url'] ?? '';
        }
        return empty($asset['raw']['video_url']) ? null : $asset;
    }

    // Keep the original endpoint for existing clients. Uploads and smart edits have separate readers.
    public static function groupedAvatarVideos(int $tenant, int $user, mixed $group, int $page, int $size): array
    {
        $scope = self::finishedScope($tenant, $user, 'video');
        $groupId = self::finishedGroupId($group);
        if ($groupId === 0 || !Db::name('work_group')->where($scope)->where('id', $groupId)->whereNull('delete_time')->find()) {
            return ['lists' => [], 'count' => 0];
        }

        $owner = ['tenant_id' => $tenant, 'user_id' => $user];
        $db = Db::connect();
        $tables = array_fill_keys($db->getTables(), true);
        $prefix = (string)$db->getConfig('prefix');
        $conditions = [];
        foreach (self::VIDEO_RESULTS as $source) {
            $table = self::SOURCES[$source];
            if (!isset($tables[$prefix . $table . '_task'], $tables[$prefix . $table . '_result'])) {
                continue;
            }
            $tasks = Db::name($table . '_task')->where($owner)->where('delete_time', 0)->field('id')->buildSql();
            $results = Db::name($table . '_result')->where($owner)->where('delete_time', 0)
                ->where('video_uri', '<>', '')->whereRaw('task_id IN ' . $tasks)
                ->fieldRaw("CONCAT('{$source}:result:', id)")->buildSql();
            $conditions[] = 'source_ref IN ' . $results;
        }
        foreach (['canvas', 'short_drama'] as $source) {
            $table = self::SOURCES[$source] . '_asset';
            if (!isset($tables[$prefix . $table])) continue;
            $query = Db::name($table)->where($owner)->where('delete_time', 0)->where('uri', '<>', '');
            if ($source === 'canvas') {
                $query->whereLike('asset_type', '%video%');
            } else {
                $query->whereIn('asset_type', ['shot_video', 'final_video', 'canvas_video']);
            }
            $conditions[] = 'source_ref IN ' . $query->fieldRaw("CONCAT('{$source}:result:', id)")->buildSql();
        }
        if (isset($tables[$prefix . 'aigc_canvas_run'])) {
            $runs = Db::name('aigc_canvas_run')->where($owner)
                ->where(['delete_time' => 0, 'status' => 'success', 'run_type' => 'video'])
                ->whereRaw("source_ref LIKE CONCAT('canvas:task:', id, ':%')")->field('id')->buildSql();
            $conditions[] = 'EXISTS ' . $runs;
        }
        if (!$conditions) {
            return ['lists' => [], 'count' => 0];
        }
        $hidden = Db::name(self::TABLE)->where($owner)
            ->whereRaw('(trashed_at > 0 OR hidden_at > 0)')->field('asset_ref')->buildSql();
        $members = Db::name('work_item')->where($scope)->where('group_id', $groupId)->whereNull('delete_time')
            ->whereRaw('(' . implode(' OR ', $conditions) . ')')->whereRaw('source_ref NOT IN ' . $hidden);
        $count = (clone $members)->count();
        $refs = $members->order('id', 'desc')->page($page, $size)->column('source_ref');
        $lists = [];
        foreach ($refs as $ref) {
            $asset = self::owned($tenant, $user, $ref);
            if ($asset !== null && ($video = self::asGeneratedVideo($asset)) !== null) {
                $lists[] = $video;
            }
        }
        return ['lists' => $lists, 'count' => $count];
    }

    private static function finishedScope(int $tenant, int $user, mixed $kind): array
    {
        self::identity($tenant, $user);
        if (!in_array($kind, ['image', 'video'], true)) {
            throw new InvalidArgumentException('成片类型无效');
        }
        return ['tenant_id' => $tenant, 'user_id' => $user, 'type' => $kind === 'image' ? 'finished_image' : 'video'];
    }

    private static function finishedGroupId(mixed $group): int
    {
        $id = filter_var($group, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false) {
            throw new InvalidArgumentException('成片组无效');
        }
        return $id;
    }

    private static function identity(int $tenant, int $user): void
    {
        if ($tenant <= 0 || $user <= 0) throw new InvalidArgumentException('请先登录');
    }

    public static function sourceForApp(string $app): ?string
    {
        $source = array_search($app, self::SOURCES, true);
        return $source === false ? null : $source;
    }

    /** 一次检查整页作品。与 isFileVisible 相同，任一同源记录被删除或隐藏时不显示该文件。 */
    public static function visibleFinishedImages(int $tenant, int $user, array $ids): array
    {
        if (!$ids) return [];
        self::identity($tenant, $user);
        $match = 'a.tenant_id=f.tenant_id AND a.source=f.source AND a.source_id=f.source_id AND a.uri=f.uri'
            . ' AND a.storage_scope <=> f.storage_scope AND a.storage_engine <=> f.storage_engine'
            . ' AND a.storage_domain <=> f.storage_domain';
        $rows = Db::name('tenant_file')->alias('f')
            ->join('tenant_file a', $match)
            ->leftJoin(self::TABLE . ' s', "s.tenant_id=a.tenant_id AND s.user_id=a.source_id AND s.asset_ref=CONCAT('upload:result:',a.id)")
            ->where(['f.tenant_id' => $tenant, 'f.source_id' => $user, 'f.source' => FileEnum::SOURCE_USER,
                'f.type' => FileEnum::IMAGE_TYPE, 'f.upload_origin' => 'finished'])
            ->whereIn('f.id', $ids)->whereNull('f.delete_time')
            ->field('f.id,f.uri,f.storage_scope,f.storage_engine,f.storage_domain,a.delete_time,s.trashed_at,s.hidden_at')
            ->select();
        $visible = $blocked = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if ($row['delete_time'] || $row['trashed_at'] || $row['hidden_at']) $blocked[$id] = true;
            $visible[$id] = $row;
        }
        return array_diff_key($visible, $blocked);
    }

    public static function isFileVisible(int $tenant, int $user, array $file): bool
    {
        $query = Db::name('tenant_file')->where(['tenant_id'=>$tenant,'source_id'=>$user,'source'=>FileEnum::SOURCE_USER,'uri'=>$file['uri']]);
        foreach (['storage_scope','storage_engine','storage_domain'] as $field) $query->where($field,$file[$field] ?? '');
        $rows = $query->field('id,delete_time')->select()->toArray();
        if (!$rows) return true; // Legacy managed outputs may have no upload record.
        foreach ($rows as $row) if ((int)$row['delete_time'] > 0) return false;
        $refs = array_map(static fn($row)=>'upload:result:'.$row['id'],$rows);
        return !Db::name(self::TABLE)->where(['tenant_id'=>$tenant,'user_id'=>$user])->whereIn('asset_ref',$refs)
            ->where(function($q) { $q->where('trashed_at','>',0)->whereOr('hidden_at','>',0); })->count();
    }

    public static function isVisible(int $tenant, int $user, string $ref): bool
    {
        return self::visibleAsset($tenant, $user, $ref) !== null;
    }

    public static function visibleAsset(int $tenant, int $user, string $ref): ?array
    {
        $state = Db::name(self::TABLE)->where(['tenant_id'=>$tenant,'user_id'=>$user,'asset_ref'=>$ref])->find();
        if (($state['trashed_at'] ?? 0) || ($state['hidden_at'] ?? 0)) {
            return null;
        }
        return self::owned($tenant, $user, $ref);
    }

    /** Repair legacy library-only tombstones; never delete files or cancel live jobs. */
    public static function synchronizeDeleted(int $tenant, int $user): void
    {
        self::identity($tenant, $user);
        Db::transaction(function() use ($tenant, $user) {
            $rows = Db::name(self::TABLE)->where(['tenant_id'=>$tenant,'user_id'=>$user])->where('trashed_at','>',0)->order('id')->lock(true)->select()->toArray();
            foreach ($rows as $row) self::syncDeletion($tenant, $user, $row['asset_ref'], (int)$row['trashed_at']);
        });
    }

    private static function syncDeletion(int $tenant, int $user, string $ref, int $stamp, bool $restore = false): void
    {
        if (!$stamp) return;
        [$source, $kind, $id] = explode(':', $ref);
        if ($source === 'canvas' && $kind === 'task') return;
        if ($source === 'smart_edit') {
            if ($kind === 'task') WorkspaceSmartEditAssetService::syncDeletion($tenant, $user, (int)$id, $stamp, $restore);
            return;
        }
        $owner = ['tenant_id'=>$tenant,'user_id'=>$user];
        if ($source === 'upload') {
            $file = Db::name('tenant_file')->where(['tenant_id'=>$tenant,'source_id'=>$user,'id'=>(int)$id,'source'=>FileEnum::SOURCE_USER])->whereIn('upload_origin', ['local', 'finished']);
            if ($restore) $file->where('delete_time',$stamp);
            else $file->where(function($query) { $query->whereNull('delete_time')->whereOr('delete_time',0); });
            $file->update(['delete_time'=>$restore ? null : $stamp]);
            return;
        }
        $prefix = self::SOURCES[$source];
        $table = in_array($source, ['short_drama', 'canvas'], true) ? $prefix.'_asset' : $prefix.'_'.$kind;
        $record = Db::name($table)->where($owner)->where('id',(int)$id)->lock(true)->find();
        if (!$record) return;
        $taskId = $kind === 'task' ? (int)$id : (int)($record['task_id'] ?? 0);
        $task = !in_array($source, ['short_drama', 'canvas'], true) && $taskId ? Db::name($prefix.'_task')->where($owner)->where('id',$taskId)->lock(true)->find() : null;
        if ($kind === 'task' && !$restore && in_array($task['status'] ?? '', ['pending','running','queued','waiting_tasks'], true)) throw new InvalidArgumentException('任务仍在执行，请完成后再删除作品');
        Db::name($table)->where($owner)->where('id',(int)$id)->where('delete_time',$restore ? $stamp : 0)->update(['delete_time'=>$restore ? 0 : $stamp]);
        if (!$task || in_array($source, ['short_drama', 'canvas'], true)) return;
        if ($kind === 'task' && $source === 'fitting') {
            $ids = $task['image_task_ids'] ?? [];
            if (is_string($ids)) $ids = json_decode($ids,true) ?: [];
            $ids = array_unique(array_filter(array_map('intval',array_merge((array)$ids,[$task['image_task_id'] ?? 0]))));
            foreach ($ids as $child) self::syncDeletion($tenant,$user,'image:task:'.$child,$stamp,$restore);
            return;
        }
        if ($kind === 'task') {
            $results = Db::name($prefix.'_result')->where($owner)->where('task_id',$taskId)->where('delete_time',$restore ? $stamp : 0)->select()->toArray();
            foreach ($results as $result) {
                if ($restore) {
                    $state = Db::name(self::TABLE)->where($owner+['asset_ref'=>$source.':result:'.$result['id']])->find();
                    if (($state['trashed_at'] ?? 0) || ($state['hidden_at'] ?? 0)) continue;
                }
                Db::name($prefix.'_result')->where($owner)->where('id',$result['id'])->update(['delete_time'=>$restore ? 0 : $stamp]);
            }
        } elseif (!$restore) {
            if (!in_array($task['status'], ['pending','running','queued','waiting_tasks'], true) && !Db::name($prefix.'_result')->where($owner)->where('task_id',$taskId)->where('delete_time',0)->count())
                Db::name($prefix.'_task')->where($owner)->where('id',$taskId)->where('delete_time',0)->update(['delete_time'=>$stamp]);
        } elseif ((int)$task['delete_time'] > 0) {
            $explicit = Db::name(self::TABLE)->where($owner+['asset_ref'=>$source.':task:'.$taskId])->find();
            if (($explicit['trashed_at'] ?? 0) || ($explicit['hidden_at'] ?? 0)) return;
            $ids = Db::name($prefix.'_result')->where($owner)->where('task_id',$taskId)->column('id');
            $refs = array_map(static fn($id)=>$source.':result:'.$id, $ids);
            if ($refs && Db::name(self::TABLE)->where($owner)->whereIn('asset_ref',$refs)->where('trashed_at',(int)$task['delete_time'])->count())
                Db::name($prefix.'_task')->where($owner)->where('id',$taskId)->update(['delete_time'=>0]);
        }
    }

    private static function owned(int $tenant, int $user, string $ref, bool $includeDeleted = false): ?array
    {
        [$source, $kind, $id] = explode(':', $ref);
        if ($source === 'smart_edit') return WorkspaceSmartEditAssetService::owned($tenant, $user, $ref, $includeDeleted);
        if ($source === 'canvas' && $kind === 'task') return WorkspaceCanvasAssetService::owned($tenant, $user, $ref);
        if ($source === 'upload') {
            $file = ($includeDeleted ? TenantFile::withTrashed() : TenantFile::where([]))->where(['id' => (int)$id, 'tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user])->whereIn('upload_origin', ['local', 'finished']);
            self::scopeVisibleUploads($file);
            $file = $file->find();
            return $file ? self::presentUpload($file->toArray()) : null;
        }
        $prefix = self::SOURCES[$source] ?? null;
        if (!$prefix) return null;
        $table = in_array($source, ['short_drama', 'canvas'], true) ? $prefix . '_asset' : $prefix . '_' . $kind;
        $scope = ['tenant_id' => $tenant, 'user_id' => $user];
        if (!$includeDeleted) $scope['delete_time'] = 0;
        $record = Db::name($table)->where($scope)->where('id', (int)$id)->find();
        if (!$record) return null;
        $task = [];
        if ($kind === 'result' && !in_array($source, ['short_drama', 'canvas'], true)) {
            $task = Db::name($prefix . '_task')->where($scope)->where('id', (int)$record['task_id'])->find();
            if (!$task) return null;
        }
        return self::presentRecord($source, $kind, $record, $task);
    }

    private static function presentRecord(string $source, string $kind, array $record, array $task): array
    {
        $id = (int)$record['id'];
        $ref = $source . ':' . $kind . ':' . $id;
        // Only presentation fields may leave this service, never provider payloads or credentials.
        $metadata = array_replace($task, $record);
        $raw = array_intersect_key($metadata, array_flip(self::DISPLAY_FIELDS));
        $displayFields = array_flip(['ratio','aspect_ratio','resolution','quality','model_name','model_label','model_id','image_model_id','channel_name','channel_code','model','width','height']);
        foreach (self::PARAM_FIELDS as $field) {
            $value = $metadata[$field] ?? [];
            if (is_string($value)) $value = json_decode($value, true) ?: [];
            if (is_array($value)) $raw[$field] = array_intersect_key(array_replace(is_array($value['params'] ?? null) ? $value['params'] : [], $value), $displayFields);
        }
        $raw['result_id'] = $kind === 'result' ? (int)$id : 0;
        $raw['task_id'] = $kind === 'task' ? (int)$id : ($record['task_id'] ?? 0);
        foreach (['image', 'video', 'audio', 'cover'] as $type) {
            $raw[$type . '_url'] = self::url($record, $type . '_uri');
        }
        if (in_array($source, ['short_drama', 'canvas'], true)) {
            $raw['url'] = self::url($record, 'uri');
            $meta = json_decode($record['meta_json'] ?? '{}', true) ?: [];
            $raw['meta'] = array_intersect_key($meta, array_flip(['title','message','visible_prompt','model','ratio','source','source_app_code','media_source','node_type','source_subject_id']));
        }
        return ['source' => $source, 'ref' => $ref, 'raw' => $raw];
    }

    private static function presentUpload(array $row): array
    {
        return ['source' => 'upload', 'ref' => 'upload:result:' . $row['id'], 'raw' => [
            'id' => (int)$row['id'], 'cid' => (int)($row['cid'] ?? 0), 'title' => $row['name'], 'type' => (int)$row['type'],
            'url' => self::url($row, 'uri'), 'uri' => (string)($row['uri'] ?? ''), 'create_time' => $row['create_time'],
            'finished_upload' => ($row['upload_origin'] ?? '') === 'finished',
        ]];
    }

    private static function url(array $row, string $field): string
    {
        if (empty($row[$field])) return '';
        return FileService::getFileUrlByStorage($row[$field], $row['storage_scope'] ?? '', $row['storage_engine'] ?? '', $row['storage_domain'] ?? '');
    }
}
