<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaTemplate;
use app\common\model\minidrama\MiniDramaTemplateCategory;
use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use think\db\Query;
use think\db\exception\PDOException;
use think\facade\Db;

final class MiniDramaTemplates
{
    private const GALLERY_PAGE_SIZE = 50;

    public static function list(int $user): array
    {
        $templates = self::readableTemplates($user)->order('update_time', 'desc')->order('id', 'desc')->select();
        $supportsApproval = MiniDramaTemplateApprovals::available();
        $approvals = [];
        if ($supportsApproval) {
            $tenant = self::tenantId($user);
            $ownedIds = [];
            foreach ($templates as $template) {
                if ((int)$template['tenant_id'] === $tenant && (int)$template['user_id'] === $user) {
                    $ownedIds[] = (int)$template['id'];
                }
            }
            $approvals = MiniDramaTemplateApprovals::latest($user, $ownedIds);
        }
        [$categories, $categoriesById] = self::categories($user);
        $items = [];
        foreach ($templates as $template) {
            $category = self::categoryFor($template, $categoriesById);
            $items[] = self::describe($user, $template, $category) + ['approval' => $approvals[(int)$template['id']] ?? null];
        }
        return ['items' => $items, 'categories' => $categories, 'supports_template_approval' => $supportsApproval];
    }

    /** 首页只解析本页封面、示例和时长。编辑器和模板管理仍使用完整列表。 */
    public static function gallery(int $user, array $input): array
    {
        $keyword = trim(self::text($input['keyword'] ?? '', 100, '关键词'));
        $category = self::text($input['category'] ?? '', 80, '模板分类');
        $cursor = self::text($input['cursor'] ?? '', 40, '分页标记');
        $query = self::readableTemplates($user)->leftJoin('minidrama_template_category c',
            'c.id = t.category_id AND c.tenant_id = t.tenant_id AND (t.tenant_id = 0 OR c.user_id = t.user_id)');
        $response = [];
        if ($cursor === '') {
            [$response['categories']] = self::categories($user);
            $response['has_uncategorized'] = (clone $query)->whereNull('c.id')->value('t.id') !== null;
            $recent = self::text($input['recent_ids'] ?? '', 220, '最近使用');
            if ($recent !== '') {
                $ids = array_map(MiniDramaLibrary::id(...), array_slice(explode(',', $recent), 0, 10));
                $response['recent'] = self::readableTemplates($user)->whereIn('id', $ids)->field('id,name')->select()->toArray();
            }
        } else {
            if (!preg_match('/\A([0-9]{1,10}):([1-9][0-9]{0,18})\z/', $cursor, $parts)) {
                throw new InvalidArgumentException('分页标记无效');
            }
            $query->whereRaw('(t.update_time < ? OR (t.update_time = ? AND t.id < ?))',
                [(int)$parts[1], (int)$parts[1], (int)$parts[2]]);
        }
        if ($category === 'uncategorized') {
            $query->whereNull('c.id');
        } elseif ($category === 'hongguo_hot') {
            $query->whereIn('c.name', ['红果短剧热榜', '红果热榜']);
        } elseif ($category !== '') {
            $query->where('c.name', str_starts_with($category, 'category:') ? substr($category, 9) : $category);
        }
        if ($keyword !== '') {
            // 和本地搜索一样按字面匹配，% 和 _ 不是通配符。
            $query->whereRaw("(INSTR(LOWER(t.name), LOWER(?)) > 0 OR INSTR(LOWER(t.description), LOWER(?)) > 0
                OR INSTR(LOWER(COALESCE(c.name, '未分类')), LOWER(?)) > 0)", [$keyword, $keyword, $keyword]);
        }
        $templates = $query->field('t.id,t.name,t.tenant_id,t.user_id,t.form_schema_json,t.shots_json,t.update_time,c.id AS visible_category_id,c.name AS visible_category')
            ->order(['t.update_time' => 'desc', 't.id' => 'desc'])->limit(self::GALLERY_PAGE_SIZE + 1)->select()->all();
        $more = count($templates) > self::GALLERY_PAGE_SIZE;
        if ($more) {
            array_pop($templates);
        }
        $items = StorageConfigService::withStoredFileConfigCache(static function () use ($templates, $user): array {
            $items = [];
            $legacy = MiniDramaLegacyTemplateMedia::galleryUrls($templates);
            $native = MiniDramaProjectTemplates::galleryUrls($user, $templates);
            foreach ($templates as $template) {
                $id = (int)$template['id'];
                $category = $template['visible_category_id'] === null ? null :
                    ['id' => $template['visible_category_id'], 'name' => $template['visible_category']];
                $items[] = self::describe($user, $template, $category, ($native[$id] ?? []) + ($legacy[$id] ?? []));
            }
            return $items;
        });
        $last = end($items);
        return $response + ['items' => $items, 'next_cursor' => $more ? $last['update_time'] . ':' . $last['id'] : null];
    }

    public static function detail(int $user, int $id): array
    {
        $template = self::available($user, $id);
        [, $categories] = self::categories($user);
        return self::describe($user, $template, self::categoryFor($template, $categories));
    }

    private static function categories(int $user): array
    {
        $categories = [];
        $categoriesById = [];
        $categoryQuery = MiniDramaTemplateCategory::withoutGlobalScope(['tenantId']);
        foreach (MiniDramaTemplateCategory::ordered(self::readable($categoryQuery, $user))->select() as $category) {
            $id = (int)$category['id'];
            $categoriesById[$id] = $category;
            $categories[] = [
                'id' => $id,
                'name' => (string)$category['name'],
                'scope' => self::scope((int)$category['tenant_id'], (int)$category['user_id']),
            ];
        }
        return [$categories, $categoriesById];
    }

    private static function categoryFor(MiniDramaTemplate $template, array $categoriesById): ?MiniDramaTemplateCategory
    {
        $category = $categoriesById[(int)$template->getData('category_id')] ?? null;
        $tenant = (int)$template['tenant_id'];
        if ($category !== null && ((int)$category['tenant_id'] !== $tenant
                || ($tenant !== 0 && (int)$category['user_id'] !== (int)$template['user_id']))) {
            return null;
        }
        return $category;
    }

    public static function available(int $user, int $id): MiniDramaTemplate
    {
        $template = self::readableTemplates($user)->where('id', $id)->findOrEmpty();
        if ($template->isEmpty()) {
            throw new InvalidArgumentException('模板不存在或已停用');
        }
        return $template;
    }

    public static function save(int $user, array $input): array
    {
        $id = MiniDramaLibrary::id($input['id'] ?? null);
        $name = trim(self::text($input['name'] ?? '', 120, '模板名称'));
        if ($name === '') {
            throw new InvalidArgumentException('请填写模板名称');
        }
        $description = trim(self::text($input['description'] ?? '', 500, '模板说明'));
        $categoryId = MiniDramaLibrary::id($input['category_id'] ?? null);
        $categoryName = trim(self::text($input['category'] ?? '', 60, '模板分类'));
        $changeCategory = array_key_exists('category_id', $input) || array_key_exists('category', $input);
        $sourceId = self::optionalId($input, 'source_project_id', '来源项目');
        $sourceRevision = $input['source_revision'] ?? null;
        $jobId = self::optionalId($input, 'example_video_job_id', '示例分镜任务');
        $mergeId = self::optionalId($input, 'example_video_merge_id', '项目合并任务');
        $imageId = self::optionalId($input, 'cover_file_id', '模板封面');
        $videoId = self::optionalId($input, 'example_video_file_id', '示例成片');
        $changeCover = array_key_exists('cover_file_id', $input);
        $changeVideo = array_key_exists('example_video_file_id', $input) || $jobId !== null || $mergeId !== null;
        $script = array_key_exists('script_template', $input)
            ? self::text($input['script_template'], 20000, '模板正文') : null;
        $rawShots = array_key_exists('shots', $input) ? $input['shots'] : null;
        if (array_key_exists('shots', $input) && !is_array($rawShots)) {
            throw new InvalidArgumentException('模板分镜列表无效');
        }

        if (count(array_filter([$videoId, $jobId, $mergeId])) > 1 || ($sourceId === null && ($jobId !== null || $mergeId !== null))) {
            throw new InvalidArgumentException('请从来源项目选择生成的视频，或上传一条示例成片');
        }
        $owned = self::owned($user);
        $preview = null;
        if ($jobId !== null) {
            if ($id !== null && !$owned->where('id', $id)->find()) {
                throw new InvalidArgumentException('模板不存在');
            }
            MiniDramaProjectTemplates::source($user, $sourceId, $sourceRevision);
            // 从网关读取成片可能较慢，在锁定项目和模板之前完成。
            $preview = MiniDramaShotVideos::templateVideo($user, $sourceId, $jobId);
        }

        [$template, $category, $approval] = Db::transaction(static function () use (
            $user, $id, $name, $description, $categoryId, $categoryName, $changeCategory, $script, $rawShots, $input,
            $sourceId, $sourceRevision, $imageId, $videoId, $mergeId, $changeCover, $changeVideo, $preview
        ): array {
            $source = $sourceId === null ? null : MiniDramaProjectTemplates::source($user, $sourceId, $sourceRevision, true);
            if ($id === null) {
                $template = new MiniDramaTemplate();
                $template->user_id = $user;
                $template->form_schema_json = '{"fields":[]}';
                $template->shots_json = '[]';
            } else {
                $template = self::owned($user)->where('id', $id)->lock(true)->findOrEmpty();
                if ($template->isEmpty()) {
                    throw new InvalidArgumentException('模板不存在');
                }
                MiniDramaCanvasTemplates::checkUpdate($template, $input);
            }

            $metadata = $id === null ? [] : MiniDramaProjectTemplates::ownedMetadata($user, $template);
            if ($source !== null) {
                $bindings = MiniDramaProjectTemplates::bindings($source);
                $metadata = $bindings + $metadata;
                MiniDramaLibrary::requireScriptReferences($user, $bindings['role_ids'], $bindings['product_id']);
                if ($bindings['store_id'] !== null) {
                    MiniDramaStores::requireOwned($user, $bindings['store_id']);
                }
                MiniDramaReferenceMaterials::requireOwned($user, $bindings['reference_file_ids']);
            }
            $native = isset($metadata['source_project_id']);
            $previous = $source === null ? self::storedShots($template) : MiniDramaProjectTemplates::shots($source);
            $shots = $rawShots === null ? ($source === null ? null : array_values($previous))
                : self::normalizeShots($rawShots, $native ? $previous : null);

            if ($shots !== null && $native) {
                MiniDramaProjectTemplates::checkShotBindings($shots, $metadata);
            }
            if ($changeCover) {
                $metadata['cover_file_id'] = self::checkedMediaId($user, FileEnum::IMAGE_TYPE, $imageId, '模板封面');
            }
            if ($changeVideo) {
                $metadata['example_video_file_id'] = self::checkedMediaId($user, FileEnum::VIDEO_TYPE, $videoId, '示例成片');
                unset($metadata['ratio'], $metadata['example_video_storage']);
            }

            $category = $changeCategory
                ? self::resolveCategory($user, $categoryId, $categoryName)
                : self::findCategory($user, $template->getData()['category_id'] ?? null);
            $template->category_id = $category['id'] ?? null;
            if ($shots !== null) {
                // 已有分镜按稳定 key 保留表单绑定、画布和模型默认值等未在这里编辑的属性。
                $merged = array_map(static function (array $shot) use ($previous): array {
                    $prior = $previous[$shot['key']] ?? [];
                    if (array_key_exists('model_options', $shot)) {
                        $options = (array)($prior['model_options'] ?? []);
                        unset($options['provider'], $options['size']);
                        $shot['model_options'] = ($shot['model_options'] ?? []) + $options ?: null;
                    }
                    return array_replace($prior, $shot);
                }, $shots);
                $template->shots_json = json_encode($merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }

            if ($preview !== null) {
                $metadata['example_video_file_id'] = MiniDramaProjectTemplates::archiveVideo($user, $preview);
                $metadata['ratio'] = MiniDramaProjectTemplates::videoRatio($preview['size']);
            }
            if ($mergeId !== null) {
                $metadata = array_replace($metadata, MiniDramaVideoMerge::templateOutput($user, $sourceId, $mergeId));
            }
            if (isset($input['ratio']) && $input['ratio'] !== '' && $preview === null && $mergeId === null) {
                $metadata['ratio'] = MiniDramaCanvasTemplates::ratio($input['ratio']);
            }
            if (MiniDramaCanvasTemplates::requested($input)) {
                $template->canvas_layout_json = MiniDramaCanvasTemplates::encode($user, $input, $metadata, $shots ?? []);
            }
            if ($metadata !== []) {
                $schema = json_decode((string)$template->getData('form_schema_json'), flags: JSON_THROW_ON_ERROR);
                $schema = (object)$schema;
                $schema->native_template = $metadata;
                $template->form_schema_json = json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $template->save([
                'name' => $name,
                'description' => $description,
                'script_template' => $script ?? $source['project']['script_text'] ?? (string)($template['script_template'] ?? ''),
            ]);
            $approval = MiniDramaTemplateApprovals::available() ? MiniDramaTemplateApprovals::latest($user, [(int)$template['id']]) : [];
            // MySQL 会规范化 JSON 键序。以数据库实际内容签发版本，不将预览地址纳入版本。
            $persisted = self::owned($user)->where('id', (int)$template['id'])->findOrFail();
            return [$persisted, $category, $approval[(int)$template['id']] ?? null];
        });
        // 解析角色预览可能需要刷新网关签名，在模板写事务结束后进行。
        return self::describe($user, $template, $category) + ['approval' => $approval];
    }

    private static function optionalId(array $input, string $field, string $label): ?int
    {
        return isset($input[$field])
            ? (MiniDramaLibrary::id($input[$field]) ?? throw new InvalidArgumentException($label . '无效'))
            : null;
    }

    private static function checkedMediaId(int $user, int $type, ?int $id, string $label): ?int
    {
        if ($id !== null && MiniDramaProjectTemplates::mediaFile($user, $type, $id) === null) {
            throw new InvalidArgumentException($label . '不可用，请选择自己的文件');
        }
        return $id;
    }

    private static function readableTemplates(int $user): Query
    {
        return self::readable(MiniDramaTemplate::withoutGlobalScope(['tenantId']), $user)
            ->whereNull('delete_time')->where('enabled', 1);
    }

    private static function readable(Query $query, int $user): Query
    {
        $tenantId = self::tenantId($user);
        // 平台记录跨租户可见；其余只读当前租户共享或当前用户自己的记录。
        return $query->alias('t')->where(static function (Query $scope) use ($tenantId, $user): void {
            $scope->where('t.tenant_id', 0)->whereOr(static function (Query $tenant) use ($tenantId, $user): void {
                $tenant->where('t.tenant_id', $tenantId)->whereIn('t.user_id', [0, $user]);
            });
        });
    }

    private static function scope(int $tenantId, int $owner): string
    {
        if ($tenantId === 0) {
            return 'platform';
        }
        return $owner === 0 ? 'tenant' : 'user';
    }

    private static function tenantId(int $user): int
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        if ($user <= 0 || $tenantId <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return $tenantId;
    }

    public static function deleteOwned(int $user, int $id): void
    {
        $tenant = self::tenantId($user);
        Db::transaction(static function () use ($user, $id, $tenant): void {
            $template = self::owned($user)->where('id', $id)->lock(true)->findOrEmpty();
            if ($template->isEmpty()) {
                throw new InvalidArgumentException('只能删除自己的模板，或该模板已删除');
            }

            $now = time();
            $template->save(['delete_time' => $now]);
            MiniDramaTemplateApprovals::closeForDeletedTemplate($tenant, $user, $id, $now);
        });
    }

    private static function owned(int $user): Query
    {
        self::tenantId($user);
        return MiniDramaTemplate::where('user_id', $user)->whereNull('delete_time');
    }

    private static function ownedCategories(int $user): Query
    {
        return MiniDramaTemplateCategory::where('user_id', $user);
    }

    private static function findCategory(int $user, int|string|null $id): ?MiniDramaTemplateCategory
    {
        if ($id === null) {
            return null;
        }
        $category = self::ownedCategories($user)->where('id', $id)->findOrEmpty();
        return $category->isEmpty() ? null : $category;
    }

    private static function resolveCategory(int $user, ?int $id, string $name): ?MiniDramaTemplateCategory
    {
        if ($id !== null) {
            return self::findCategory($user, $id) ?? throw new InvalidArgumentException('模板分类不存在');
        }
        if ($name === '') {
            return null;
        }

        $category = self::ownedCategories($user)->where('name', $name)->findOrEmpty();
        if ($category->isEmpty()) {
            try {
                $category = MiniDramaTemplateCategory::create(['user_id' => $user, 'name' => $name]);
            } catch (PDOException $error) {
                if ((int)($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0) !== 1062) {
                    throw $error;
                }
                // 若同名分类被另一请求抢先创建，锁读取得对方已提交的记录。
                $category = self::ownedCategories($user)->where('name', $name)->lock(true)->findOrEmpty();
                if ($category->isEmpty()) {
                    throw $error;
                }
            }
        }
        return $category;
    }

    private static function describe(int $user, MiniDramaTemplate $template, MiniDramaTemplateCategory|array|null $category, ?array $galleryMedia = null): array
    {
        $metadata = $template->legacyTemplate();
        $preview = $metadata ? new MiniDramaLegacyTemplateMedia((int)$template['tenant_id'], (int)($metadata['source_owner'] ?? 0)) : null;
        $native = MiniDramaProjectTemplates::ownedMetadata($user, $template);
        $projectBacked = isset($native['source_project_id']);
        $published = MiniDramaPublishedTemplates::metadata($template);
        $media = MiniDramaPublishedTemplates::previewCatalogMedia($template);
        if ($published !== null) {
            $media += MiniDramaPublishedTemplates::previewMedia($published);
        }
        $media += $galleryMedia ?? [];
        $media['cover_url'] ??= array_key_exists('cover_file_id', $native)
            ? MiniDramaProjectTemplates::mediaUrl($user, FileEnum::IMAGE_TYPE, $native['cover_file_id'])
            : ($preview?->url($metadata['cover'] ?? null, FileEnum::IMAGE_TYPE) ?? '');
        $media['example_video_url'] ??= array_key_exists('example_video_file_id', $native)
            ? MiniDramaProjectTemplates::mediaUrl($user, FileEnum::VIDEO_TYPE, $native['example_video_file_id'],
                ($native['example_video_storage'] ?? '') === 'smart_edit')
            : ($preview?->url($metadata['example_video'] ?? null, FileEnum::VIDEO_TYPE) ?? '');
        $card = $media + [
            'id' => (int)$template['id'],
            'name' => (string)$template['name'],
            'scope' => self::scope((int)$template['tenant_id'], (int)$template['user_id']),
            'category_id' => $category === null ? null : (int)$category['id'],
            'category' => $category['name'] ?? '未分类',
            'ratio' => $published['ratio'] ?? $native['ratio'] ?? $metadata['ratio'] ?? '',
            'update_time' => (int)$template->getData('update_time'),
        ];
        if ($galleryMedia !== null) {
            $card['duration_ms'] = array_sum(array_map(static fn(array $shot): int =>
                (int)($shot['duration_ms'] ?? 3000), self::storedShots($template)));
            return $card;
        }
        $detail = $card + [
            'description' => (string)$template['description'],
            'script_template' => (string)$template['script_template'],
            'shots' => self::shotDefaults($template, $projectBacked),
            'has_imported_materials' => $published !== null || $projectBacked || MiniDramaTemplateMaterials::supported($template),
        ] + ($native === [] ? [] : [
            'source_project_id' => $native['source_project_id'] ?? null,
            'role_ids' => $native['role_ids'] ?? [],
            'product_id' => $native['product_id'] ?? null,
            'store_id' => $native['store_id'] ?? null,
            'store' => isset($native['store_id']) ? MiniDramaStores::lookup($user, [$native['store_id']])[$native['store_id']] ?? null : null,
            'reference_materials' => MiniDramaReferenceMaterials::describe($user, $native['reference_file_ids'] ?? []),
            'cover_file_id' => $native['cover_file_id'] ?? null,
            'example_video_file_id' => $native['example_video_file_id'] ?? null,
        ]);
        return $detail + MiniDramaCanvasTemplates::describe($user, $template, $detail);
    }

    public static function shotDefaults(MiniDramaTemplate $template, bool $includeBindings = false): array
    {
        return array_values(array_map(static fn(array $shot): array => [
            'key' => $shot['key'],
            'name' => (string)($shot['name'] ?? ''),
            'prompt_template' => (string)($shot['prompt_template'] ?? ''),
            'dialogue' => (string)($shot['dialogue'] ?? ''),
            'duration_ms' => (int)($shot['duration_ms'] ?? 3000),
            'use_product' => ($shot['use_product'] ?? false) === true,
        ] + ($includeBindings ? [
            'role_ids' => $shot['role_ids'] ?? [],
            'use_store' => ($shot['use_store'] ?? false) === true,
            'reference_file_ids' => $shot['reference_file_ids'] ?? [],
        ] : []) + MiniDramaShots::modelSettings($shot['model'] ?? null, $shot['model_options']['provider'] ?? null,
            $shot['model_options']['size'] ?? null), self::storedShots($template)));
    }

    private static function storedShots(MiniDramaTemplate $template): array
    {
        $stored = json_decode((string)$template->getData('shots_json'), true, flags: JSON_THROW_ON_ERROR);
        $shots = [];
        foreach (is_array($stored) ? $stored : [] as $index => $shot) {
            if (is_array($shot)) {
                $key = is_string($shot['key'] ?? null) ? $shot['key'] : 'shot-' . $index;
                $shots[$key] = ['key' => $key] + $shot;
            }
        }
        return $shots;
    }

    private static function normalizeShots(mixed $input, ?array $previous = null): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw new InvalidArgumentException('模板分镜列表无效');
        }
        $keys = [];
        $items = [];
        foreach ($input as $shot) {
            if (!is_array($shot)) {
                throw new InvalidArgumentException('模板分镜资料无效');
            }
            $key = $shot['key'] ?? bin2hex(random_bytes(12));
            if (!is_string($key) || !preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $key) || isset($keys[$key])) {
                throw new InvalidArgumentException('模板分镜标识无效或重复');
            }
            $keys[$key] = true;
            if ($previous === null) {
                unset($shot['reference_file_ids'], $shot['use_store']);
                $shot['role_ids'] = [];
            } else {
                $prior = $previous[$key] ?? [];
                $shot += [
                    'role_ids' => $prior['role_ids'] ?? [],
                    'use_store' => $prior['use_store'] ?? false,
                    'reference_file_ids' => $prior['reference_file_ids'] ?? [],
                ];
            }
            $items[] = ['id' => null] + $shot + ['role_ids' => []];
        }
        return array_map(static function (array $shot, string $key) use ($previous): array {
            unset($shot['id']);
            if ($previous === null) {
                unset($shot['role_ids']);
            }
            return ['key' => $key] + $shot;
        }, MiniDramaShots::normalizeList($items), array_keys($keys));
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($label . '最多 ' . $limit . ' 字');
        }
        return $value;
    }
}
