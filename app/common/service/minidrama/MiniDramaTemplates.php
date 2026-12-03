<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaTemplate;
use app\common\model\minidrama\MiniDramaTemplateCategory;
use app\common\service\app\aigc_micro_video\MicroVideoWorkbenchRecords;
use InvalidArgumentException;
use think\db\Query;
use think\db\exception\PDOException;
use think\facade\Db;

final class MiniDramaTemplates
{
    public static function list(int $user): array
    {
        $templates = self::readableTemplates($user)->order('update_time', 'desc')->order('id', 'desc')->select();
        $categories = [];
        $categoriesById = [];
        $categoryQuery = MiniDramaTemplateCategory::withoutGlobalScope(['tenantId']);
        foreach (self::readable($categoryQuery, $user)->order('name')->select() as $category) {
            $id = (int)$category['id'];
            $categoriesById[$id] = $category;
            $categories[] = [
                'id' => $id,
                'name' => (string)$category['name'],
                'scope' => self::scope((int)$category['tenant_id'], (int)$category['user_id']),
            ];
        }
        $items = [];
        foreach ($templates as $template) {
            $category = $categoriesById[(int)$template->getData('category_id')] ?? null;
            // 分类必须和模板属于同一个平台、租户或用户。
            if ($category !== null && ((int)$category['tenant_id'] !== (int)$template['tenant_id']
                    || (int)$category['user_id'] !== (int)$template['user_id'])) {
                $category = null;
            }
            $items[] = self::describe($template, $category);
        }
        return ['items' => $items, 'categories' => $categories];
    }

    public static function available(int $user, int $id): MiniDramaTemplate
    {
        $template = self::readableTemplates($user)->where('id', $id)->findOrEmpty();
        if ($template->isEmpty()) {
            throw new InvalidArgumentException('模板不存在或已停用');
        }
        return $template;
    }

    public static function platformImportInventory(int $tenant): array
    {
        if ($tenant <= 0) {
            throw new InvalidArgumentException('请填写旧模板的租户 ID');
        }
        $scope = ['tenant_id' => $tenant, 'kind' => 'template', 'status' => 1, 'delete_time' => 0];
        return [
            'eligible_ids' => array_map('intval', MicroVideoWorkbenchRecords::table()
                ->where($scope + ['visibility' => 'tenant'])->order('id', 'asc')->column('id')),
            'private_excluded' => MicroVideoWorkbenchRecords::table()->where($scope + ['visibility' => 'private'])->count(),
        ];
    }

    /** Administrators approve platform publication per legacy template revision. */
    public static function importLegacy(int $tenant, int $sourceId, bool $apply, ?array $approval = null, bool $platform = false): array
    {
        if ($tenant <= 0 || $sourceId <= 0) {
            throw new InvalidArgumentException('请填写旧模板的租户 ID 和模板 ID');
        }
        $resumeId = $approval['resume_template_id'] ?? null;
        if (array_key_exists('resume_template_id', $approval ?? []) && (!$platform || !is_int($resumeId) || $resumeId <= 0)) {
            throw new InvalidArgumentException('恢复 ID 必须是有效的平台模板 ID');
        }
        return Db::transaction(static function () use ($tenant, $sourceId, $apply, $approval, $platform, $resumeId): array {
            $source = MicroVideoWorkbenchRecords::table()->where([
                'tenant_id' => $tenant, 'id' => $sourceId, 'kind' => 'template', 'status' => 1, 'delete_time' => 0,
            ])->lock($apply)->find();
            if (!$source) {
                throw new InvalidArgumentException('当前租户下找不到启用的旧模板');
            }
            if ($platform && $source['visibility'] !== 'tenant') {
                throw new InvalidArgumentException('私有模板不能导入平台');
            }
            $sourceOwner = (int)$source['user_id'];
            $owner = match ($source['visibility']) {
                'tenant' => 0,
                'private' => $sourceOwner > 0 ? $sourceOwner : throw new InvalidArgumentException('旧个人模板缺少所有者'),
                default => throw new InvalidArgumentException('旧模板可见范围无效'),
            };
            $destination = $platform ? 0 : $tenant;
            $body = MicroVideoWorkbenchRecords::publicBody(json_decode($source['body_json'], true, flags: JSON_THROW_ON_ERROR));
            $name = trim(self::text($source['title'], 120, '模板名称'));
            if ($name === '') {
                throw new InvalidArgumentException('请填写模板名称');
            }
            $description = self::text($body['description'] ?? '', 500, '模板说明');
            $script = self::text($body['script'] ?? '', 20000, '模板正文');
            $categories = array_column(MicroVideoWorkbenchRecords::categories()['lists'], 'name', 'code');
            $categoryCode = (string)($body['category'] ?? '');
            $categoryName = self::text($categories[$categoryCode] ?? $categoryCode, 60, '模板分类');
            $shots = self::legacyShots($body, $name);
            $media = new MiniDramaLegacyTemplateMedia($tenant, $sourceOwner);
            $mediaBlockers = [];
            $locate = static function (mixed $value, int $type, string $label, bool $required = false) use
                ($platform, $media, &$mediaBlockers): ?array {
                if (($value === null || $value === '') && (!$required || !$platform)) {
                    return null;
                }
                try {
                    if (!is_string($value) || trim($value) === '') {
                        throw new InvalidArgumentException('缺少素材地址');
                    }
                    $locator = $media->locator($value, $type);
                    if ($locator === null) {
                        throw new InvalidArgumentException('未找到素材');
                    }
                    return $locator;
                } catch (InvalidArgumentException $error) {
                    if (!$platform) {
                        throw $error;
                    }
                    $mediaBlockers[] = $label . '无法解析：' . $error->getMessage();
                    return null;
                }
            };
            $coverValue = ($body['cover_image'] ?? null) ?: ($body['cover_url'] ?? null);
            $exampleValue = $body['example_video'] ?? null;
            $cover = $locate($coverValue, FileEnum::IMAGE_TYPE, '封面');
            $example = $locate($exampleValue, FileEnum::VIDEO_TYPE, '示例视频');
            $legacyImages = array_values((array)($body['images'] ?? []));
            $images = array_map(static fn(mixed $image, int $index): ?array => $locate(
                is_array($image) ? (($image['uri'] ?? null) ?: ($image['url'] ?? null)) : $image,
                FileEnum::IMAGE_TYPE, '参考图 ' . ($index + 1), true
            ), $legacyImages, array_keys($legacyImages));
            $shotImageIndices = array_map(static fn(array $shot): array =>
                array_values((array)($shot['image_indices'] ?? [])), array_values((array)($body['segments'] ?? [])));
            $sourceImageNames = array_map(static fn(mixed $image): string => is_string($image['name'] ?? null) ? $image['name'] : '', $legacyImages);
            $ratio = is_string($body['ratio'] ?? null) && preg_match('/\A\d{1,2}:\d{1,2}\z/', $body['ratio'])
                ? $body['ratio'] : '';

            // Serialize repeat imports with the legacy row lock. Match the source ID, never the title.
            $query = Db::name('minidrama_template')->where('tenant_id', $destination)
                ->whereRaw("JSON_EXTRACT(form_schema_json, '$.legacy_template.source_id') = CAST(? AS DECIMAL(20,0))", [$sourceId]);
            if ($platform) {
                $query->whereRaw("JSON_EXTRACT(form_schema_json, '$.legacy_template.source_tenant_id') = CAST(? AS DECIMAL(20,0))", [$tenant]);
            }
            $imported = $query->order('id', 'asc')->lock($apply)->find();
            if ($imported && (int)$imported['user_id'] !== $owner) {
                throw new InvalidArgumentException('旧模板的所有者或共享范围已改变，请先核对已迁移模板');
            }
            if ($resumeId !== null && (int)($imported['id'] ?? 0) !== $resumeId) {
                throw new InvalidArgumentException('恢复 ID 与此前导入的平台模板不一致');
            }
            $slots = $mediaBlockers === [] && $approval !== null && array_key_exists('material_slots', $approval)
                ? MiniDramaTemplateMaterials::normalizeSlots($approval['material_slots'], $images) : null;
            $revision = (int)$source['revision'];
            $managedMedia = array_filter([$cover, $example, ...$images], static fn(?array $file): bool => isset($file['file_id']));
            $blockers = $mediaBlockers;
            $destinationMedia = ['cover' => $cover, 'example_video' => $example, 'reference_images' => $images];
            $sourceMedia = $destinationMedia;
            $missingPlatformMedia = 0;
            $stored = null;
            if ($platform) {
                if (($approval['approved'] ?? false) !== true || ($approval['revision'] ?? null) !== $revision) {
                    $blockers[] = '缺少当前旧模板版本的发布批准';
                }
                if ($managedMedia !== [] && ($approval['publish_media'] ?? false) !== true) {
                    $blockers[] = '缺少旧模板素材的平台使用批准';
                }
                if (array_filter($images) !== [] && ($slots ?? []) === []) {
                    $blockers[] = '需确认角色、商品和参考图的分组';
                }
                if ($mediaBlockers === []) {
                    if ($imported) {
                        $stored = json_decode($imported['form_schema_json'], true, flags: JSON_THROW_ON_ERROR)['legacy_template'];
                        $storedSource = $stored + ['source_cover' => $cover, 'source_example_video' => $example];
                        if (($stored['source_revision'] ?? null) !== $revision
                                || ($stored['source_reference_images'] ?? null) != $images
                                || $storedSource['source_cover'] != $cover || $storedSource['source_example_video'] != $example) {
                            $blockers[] = '旧模板版本或素材已变化，请先核对已迁移记录';
                        }
                    }
                    if ($stored === null || $blockers === []) {
                        $destinationMedia = self::platformMedia($sourceMedia, $approval['platform_media'] ?? [], $stored ?? []);
                        $missingPlatformMedia = count($managedMedia) - self::platformFileCount($destinationMedia);
                        if ($stored !== null && array_intersect_key($stored, $destinationMedia) != $destinationMedia) {
                            $blockers[] = '平台素材配置与已迁移记录不同，请先核对';
                        }
                    }
                }
            } elseif (array_key_exists('revision', $approval ?? []) && $approval['revision'] !== $revision) {
                $blockers[] = '旧模板版本与素材分组清单不一致';
            }
            $reactivate = $resumeId !== null && $imported['delete_time'] === null && (int)$imported['enabled'] === 0;
            if ($imported && ($imported['delete_time'] !== null || ((int)$imported['enabled'] !== 1 && !$reactivate))) {
                $blockers[] = '已迁移的模板已删除或停用，请先核对';
            }
            if ($reactivate && $slots === null) {
                $blockers[] = '恢复停用模板需在审核清单中声明素材分组';
            }
            $summary = ['source_id' => $sourceId, 'template_id' => $imported ? (int)$imported['id'] : null,
                'source_tenant_id' => $tenant, 'source_revision' => $revision, 'tenant_id' => $destination,
                'user_id' => $owner, 'name' => $name, 'category' => $categoryName,
                'shots' => count($shots), 'duration_ms' => array_sum(array_column($shots, 'duration_ms')),
                'has_cover' => $coverValue !== null && $coverValue !== '',
                'has_example_video' => $exampleValue !== null && $exampleValue !== '',
                'reference_images' => count($legacyImages), 'managed_media' => count($managedMedia),
                'reference_image_names' => $sourceImageNames,
                'shot_image_indices' => $shotImageIndices,
                'missing_platform_media' => $missingPlatformMedia,
                'platform_media_slots_resolved' => 0,
                'blockers' => $blockers, 'created' => false, 'updated' => false,
                'will_reactivate' => $reactivate && $blockers === [], 'reactivated' => false];
            if (!$apply || $blockers !== []) {
                return $summary;
            }
            if ($imported) {
                $changes = $reactivate ? ['enabled' => 1] : [];
                if ($slots !== null) {
                    $schema = json_decode($imported['form_schema_json'], true, flags: JSON_THROW_ON_ERROR);
                    $stored = $schema['legacy_template'];
                    if (($stored['source_reference_images'] ?? $stored['reference_images'] ?? null) != $images) {
                        throw new InvalidArgumentException('旧模板素材已变化，请先核对迁移记录');
                    }
                    $configured = array_replace($stored + ['source_tenant_id' => $tenant,
                        'source_revision' => $revision, 'source_image_names' => $sourceImageNames], ['material_slots' => $slots]);
                    if ($owner === 0) {
                        if (($stored['material_slots'] ?? []) !== $slots) {
                            unset($configured['shared_material_ids']);
                        }
                        $configured['shared_material_ids'] = MiniDramaTemplateMaterials::publishShared($destination, $configured, $slots, $media);
                    }
                    if ($stored != $configured) {
                        $schema['legacy_template'] = $configured;
                        $changes['form_schema_json'] = json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    }
                }
                if ($changes !== []) {
                    Db::name('minidrama_template')->where(['id' => (int)$imported['id'], 'tenant_id' => $destination,
                        'user_id' => $owner])->update($changes + ['update_time' => time()]);
                    $summary['updated'] = true;
                    $summary['reactivated'] = $reactivate;
                }
                return $summary;
            }

            if ($missingPlatformMedia > 0) {
                $destinationMedia = self::publishPlatformMedia($tenant, $media, $sourceMedia, $destinationMedia);
                $summary['platform_media_slots_resolved'] = $missingPlatformMedia;
                $summary['missing_platform_media'] = 0;
            }

            $now = time();
            $categoryId = self::importedCategory($destination, $owner, $categoryName, $now);
            $schema = ['fields' => [], 'legacy_template' => [
                'source_id' => $sourceId, 'source_tenant_id' => $tenant, 'source_owner' => $sourceOwner,
                'source_revision' => $revision, 'platform_media_approved' => $platform && ($approval['publish_media'] ?? false) === true,
                'source_cover' => $cover, 'source_example_video' => $example,
                'ratio' => $ratio, 'source_reference_images' => $images, 'source_image_names' => $sourceImageNames,
                'material_slots' => $slots ?? [], 'shot_image_indices' => $shotImageIndices,
            ] + $destinationMedia];
            if ($owner === 0 && $slots !== null) {
                $schema['legacy_template']['shared_material_ids'] = MiniDramaTemplateMaterials::publishShared(
                    $destination, $schema['legacy_template'], $slots, $media
                );
            }
            $summary['template_id'] = (int)Db::name('minidrama_template')->insertGetId([
                'tenant_id' => $destination, 'user_id' => $owner, 'category_id' => $categoryId,
                'name' => $name, 'description' => $description, 'script_template' => $script,
                'form_schema_json' => json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'shots_json' => json_encode($shots, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'enabled' => 1, 'create_time' => $now, 'update_time' => $now,
            ]);
            $summary['created'] = true;
            return $summary;
        });
    }

    private static function platformMedia(array $source, mixed $values, array $stored): array
    {
        if (!is_array($values) || array_diff(array_keys($values), ['cover_file_id', 'example_video_file_id', 'reference_file_ids'])) {
            throw new InvalidArgumentException('平台素材配置无效');
        }
        $refs = $values['reference_file_ids'] ?? [];
        if (!is_array($refs) || array_diff(array_keys($refs), array_keys($source['reference_images']))) {
            throw new InvalidArgumentException('平台参考图序号无效');
        }
        $resolve = static function (?array $old, mixed $id, int $type): ?array {
            if (isset($old['file_id'])) {
                if ($id === null) {
                    return null;
                }
                if (!is_int($id) || $id <= 0) {
                    throw new InvalidArgumentException('平台素材 ID 无效');
                }
                return MiniDramaLegacyTemplateMedia::platformLocator($id, $type);
            }
            if ($id !== null) {
                throw new InvalidArgumentException('平台素材和旧模板素材的位置不匹配');
            }
            return $old;
        };
        return [
            'cover' => $resolve($source['cover'], $values['cover_file_id'] ?? $stored['cover']['platform_file_id'] ?? null, FileEnum::IMAGE_TYPE),
            'example_video' => $resolve($source['example_video'], $values['example_video_file_id'] ?? $stored['example_video']['platform_file_id'] ?? null, FileEnum::VIDEO_TYPE),
            'reference_images' => array_map(static fn(?array $old, int $index): ?array =>
                $resolve($old, $refs[$index] ?? $stored['reference_images'][$index]['platform_file_id'] ?? null, FileEnum::IMAGE_TYPE),
                $source['reference_images'], array_keys($source['reference_images'])),
        ];
    }

    private static function publishPlatformMedia(int $tenant, MiniDramaLegacyTemplateMedia $media, array $source, array $destination): array
    {
        $pending = [];
        $queue = static function (?array $old, ?array $new, int $type, string $label) use (&$pending): void {
            if ($new === null && isset($old['file_id'])) {
                $pending[$old['file_id']] = ['type' => $type, 'label' => $label];
            }
        };
        $queue($source['cover'], $destination['cover'], FileEnum::IMAGE_TYPE, '封面');
        $queue($source['example_video'], $destination['example_video'], FileEnum::VIDEO_TYPE, '示例视频');
        foreach ($source['reference_images'] as $index => $old) {
            $queue($old, $destination['reference_images'][$index], FileEnum::IMAGE_TYPE, '参考图 ' . ($index + 1));
        }
        // Lock shared original files in a stable order so concurrent imports can reuse the same copy.
        ksort($pending, SORT_NUMERIC);
        $rows = [];
        foreach ($pending as $id => $file) {
            $rows[$id] = $media->managedSource($id, $file['type']);
        }
        $copies = [];
        foreach ($pending as $id => $file) {
            try {
                $copies[$id] = MiniDramaLegacyTemplateAssetPublisher::publish($rows[$id], $tenant, $file['type']);
            } catch (InvalidArgumentException | \RuntimeException | \think\Exception $error) {
                throw new InvalidArgumentException($file['label'] . '转存失败：' . $error->getMessage(), 0, $error);
            }
        }
        $published = static fn(?array $old, ?array $new): ?array => $new ?? $copies[$old['file_id'] ?? 0] ?? null;
        return [
            'cover' => $published($source['cover'], $destination['cover']),
            'example_video' => $published($source['example_video'], $destination['example_video']),
            'reference_images' => array_map($published, $source['reference_images'], $destination['reference_images']),
        ];
    }

    private static function platformFileCount(array $media): int
    {
        return count(array_filter([$media['cover'], $media['example_video'], ...$media['reference_images']],
            static fn(?array $file): bool => isset($file['platform_file_id'])));
    }

    private static function legacyShots(array $body, string $title): array
    {
        $segments = array_values((array)($body['segments'] ?? []));
        if ($segments === []) {
            $segments = array_map(static fn(array $beat): array => [
                'title' => $beat['name'] ?? '', 'prompt' => $beat['description'] ?? '',
                'duration' => (float)($beat['end'] ?? 0) - (float)($beat['start'] ?? 0),
            ], array_values((array)($body['beats'] ?? [])));
        }
        return self::normalizeShots(array_map(static fn(array $segment, int $index): array => [
            'key' => 'legacy-' . ($index + 1), 'name' => trim((string)($segment['title'] ?? '')) ?: $title,
            'prompt_template' => (string)($segment['prompt'] ?? ''), 'dialogue' => (string)($segment['dialogue'] ?? ''),
            'duration_ms' => (int)round((float)($segment['duration'] ?? 0) * 1000),
            'use_product' => ($segment['product_visible'] ?? false) === true,
        ], $segments, array_keys($segments)));
    }

    private static function importedCategory(int $tenant, int $owner, string $name, int $now): ?int
    {
        if ($name === '') {
            return null;
        }
        $scope = ['tenant_id' => $tenant, 'user_id' => $owner, 'name' => $name];
        $query = Db::name('minidrama_template_category')->where($scope);
        $id = $query->value('id');
        if ($id !== null) {
            return (int)$id;
        }
        try {
            return (int)Db::name('minidrama_template_category')->insertGetId($scope + ['create_time' => $now, 'update_time' => $now]);
        } catch (PDOException $error) {
            if ((int)($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0) !== 1062) {
                throw $error;
            }
            return (int)($query->lock(true)->value('id') ?? throw $error);
        }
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
        $script = self::text($input['script_template'] ?? '', 20000, '模板正文');
        $shots = array_key_exists('shots', $input) ? self::normalizeShots($input['shots']) : null;

        return Db::transaction(static function () use (
            $user, $id, $name, $description, $categoryId, $categoryName, $changeCategory, $script, $shots
        ): array {
            $owned = self::owned($user);
            if ($id === null) {
                $template = new MiniDramaTemplate();
                $template->user_id = $user;
                $template->form_schema_json = '{"fields":[]}';
                $template->shots_json = '[]';
            } else {
                $template = $owned->where('id', $id)->lock(true)->findOrEmpty();
                if ($template->isEmpty()) {
                    throw new InvalidArgumentException('模板不存在');
                }
            }

            $category = $changeCategory
                ? self::resolveCategory($user, $categoryId, $categoryName)
                : self::findCategory($user, $template->getData()['category_id'] ?? null);
            $template->category_id = $category['id'] ?? null;
            if ($shots !== null) {
                // 已有分镜按稳定 key 保留表单绑定、画布和模型默认值等未在这里编辑的属性。
                $previous = self::storedShots($template);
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
            $template->save(['name' => $name, 'description' => $description, 'script_template' => $script]);
            return self::describe($template, $category);
        });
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
        return $query->where(static function (Query $scope) use ($tenantId, $user): void {
            $scope->where('tenant_id', 0)->whereOr(static function (Query $tenant) use ($tenantId, $user): void {
                $tenant->where('tenant_id', $tenantId)->whereIn('user_id', [0, $user]);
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

    private static function describe(MiniDramaTemplate $template, ?MiniDramaTemplateCategory $category): array
    {
        $metadata = $template->legacyTemplate();
        $preview = $metadata ? new MiniDramaLegacyTemplateMedia((int)$template['tenant_id'], (int)$metadata['source_owner']) : null;
        return [
            'id' => (int)$template['id'],
            'name' => (string)$template['name'],
            'description' => (string)$template['description'],
            'scope' => self::scope((int)$template['tenant_id'], (int)$template['user_id']),
            'category_id' => $category === null ? null : (int)$category['id'],
            'category' => $category['name'] ?? '未分类',
            'script_template' => (string)$template['script_template'],
            'shots' => self::shotDefaults($template),
            'ratio' => $metadata['ratio'] ?? '',
            'cover_url' => $preview?->url($metadata['cover'] ?? null, FileEnum::IMAGE_TYPE) ?? '',
            'example_video_url' => $preview?->url($metadata['example_video'] ?? null, FileEnum::VIDEO_TYPE) ?? '',
            'has_imported_materials' => MiniDramaTemplateMaterials::supported($template),
            'update_time' => (int)$template->getData('update_time'),
        ];
    }

    public static function shotDefaults(MiniDramaTemplate $template): array
    {
        return array_values(array_map(static fn(array $shot): array => [
            'key' => $shot['key'],
            'name' => (string)($shot['name'] ?? ''),
            'prompt_template' => (string)($shot['prompt_template'] ?? ''),
            'dialogue' => (string)($shot['dialogue'] ?? ''),
            'duration_ms' => (int)($shot['duration_ms'] ?? 3000),
            'use_product' => ($shot['use_product'] ?? false) === true,
        ] + MiniDramaShots::modelSettings($shot['model'] ?? null, $shot['model_options']['provider'] ?? null,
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

    private static function normalizeShots(mixed $input): array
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
            unset($shot['reference_file_ids']);
            $items[] = ['role_ids' => [], 'id' => null] + $shot;
        }
        return array_map(static function (array $shot, string $key): array {
            unset($shot['id'], $shot['role_ids']);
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
