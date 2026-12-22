<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaTemplate;
use app\common\model\minidrama\MiniDramaTemplateCategory;
use app\common\service\model_hub\ModelHubVideoClient;
use InvalidArgumentException;
use RuntimeException;
use think\db\exception\PDOException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaTemplateReview
{
    private const APPROVAL_TABLE = 'minidrama_template_approval';

    public static function lists(int $tenant, array $input): array
    {
        $query = self::approvals($tenant);
        $status = $input['status'] ?? 'pending';
        if (!in_array($status, ['pending', 'approved', 'rejected', 'all', ''], true)) {
            throw new InvalidArgumentException('审核状态无效');
        }
        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('status', $status);
        }
        $keyword = self::text($input['keyword'] ?? '', 120, '关键词');
        if ($keyword !== '') {
            $query->whereRaw("JSON_EXTRACT(source_snapshot_json, '$.name') LIKE ?", ['%' . $keyword . '%']);
        }
        return self::paginate($query, $input, static fn(array $row): array => self::describeApproval($row, false));
    }

    public static function detail(int $tenant, int $id): array
    {
        return self::describeApproval(self::approval($tenant, $id), true);
    }

    public static function catalog(int $tenant, array $input): array
    {
        $query = self::catalogRows($tenant);
        if (array_key_exists('enabled', $input)) {
            $query->where('enabled', self::enabled($input['enabled']));
        }
        $keyword = self::text($input['keyword'] ?? '', 120, '关键词');
        if ($keyword !== '') {
            $query->whereLike('name', '%' . $keyword . '%');
        }
        return self::paginate($query, $input, static fn(array $row): array => self::describeCatalog($row, false));
    }

    public static function catalogDetail(int $tenant, int $id, array $input = []): array
    {
        $row = self::catalogRow($tenant, $id);
        if (array_key_exists('material_kind', $input)) {
            $kind = $input['material_kind'];
            if (!is_string($kind)) {
                throw new InvalidArgumentException('请选择角色或商品');
            }
            return MiniDramaSharedMaterialAdmin::choices($kind, $tenant, $input);
        }
        if (($input['view'] ?? null) === 'video_models') {
            try {
                return ['models' => ModelHubVideoClient::configured()->textVideoModels()];
            } catch (RuntimeException $error) {
                throw new InvalidArgumentException('视频模型目录暂时无法读取，请重试', previous: $error);
            }
        }
        return self::describeCatalog($row, true);
    }

    public static function catalogSave(int $tenant, int $id, array $input): array
    {
        $name = self::text($input['name'] ?? '', 120, '模板名称');
        if ($name === '') {
            throw new InvalidArgumentException('请填写模板名称');
        }
        $description = self::text($input['description'] ?? '', 500, '说明');
        if (!array_key_exists('category_id', $input)) {
            throw new InvalidArgumentException('请选择模板分类或未分类');
        }
        $categoryId = $input['category_id'] === null ? null : (MiniDramaLibrary::id($input['category_id'])
            ?? throw new InvalidArgumentException('请选择有效的共享分类'));

        $hasMaterialEdits = array_intersect(['material_replacements', 'material_additions', 'material_removals'], array_keys($input)) !== [];
        $base = $hasMaterialEdits ? self::catalogRow($tenant, $id) : null;
        $materials = $base === null ? null : MiniDramaCatalogMaterials::stage($base, $tenant, $input);
        $media = self::catalogMediaChanges($tenant, $id, $input);
        $row = Db::transaction(static function () use ($tenant, $id, $name, $description, $categoryId, $media, $input, $base, $materials): array {
            if ($categoryId !== null && self::sharedCategoryRows($tenant)->where('id', $categoryId)->lock(true)->find() === null) {
                throw new InvalidArgumentException('该分类不属于当前共享范围');
            }
            $template = self::catalogRow($tenant, $id, true);
            if ($base !== null && MiniDramaTemplateApprovals::sourceRevision($template) !== MiniDramaTemplateApprovals::sourceRevision($base)) {
                throw new InvalidArgumentException('模板已变化，请重新打开后编辑');
            }
            $changes = [
                'name' => $name, 'description' => $description, 'category_id' => $categoryId,
            ];
            $changes += MiniDramaCatalogGeneration::changes($template, $input, $media, $materials['additions'] ?? []);
            if ($materials !== null) {
                $changes = MiniDramaCatalogMaterials::changes(array_replace($template, $changes), $materials) + $changes;
            }
            return self::updateCatalogRow($tenant, $template, $changes);
        });
        return self::describeCatalog($row, true);
    }

    private static function catalogMediaChanges(int $tenant, int $id, array $input): array
    {
        $fields = ['cover' => FileEnum::IMAGE_TYPE, 'example_video' => FileEnum::VIDEO_TYPE];
        if (!array_key_exists('cover_file_id', $input) && !array_key_exists('example_video_file_id', $input)) {
            return [];
        }
        self::catalogRow($tenant, $id);
        $sources = [];
        foreach ($fields as $key => $type) {
            $field = $key . '_file_id';
            if (!array_key_exists($field, $input)) {
                continue;
            }
            if ($input[$field] === null) {
                $sources[$key] = null;
                continue;
            }
            $fileId = MiniDramaLibrary::id($input[$field])
                ?? throw new InvalidArgumentException('请选择有效的模板素材');
            $sources[$key] = MiniDramaTemplatePublishedMedia::catalogSource($tenant, $fileId, $type);
        }
        return array_map(static fn (?array $source): ?array => $source === null ? null
            : MiniDramaTemplatePublishedMedia::copyToScope($source, $tenant), $sources);
    }

    public static function catalogStatus(int $tenant, int $id, array $input): array
    {
        $enabled = self::enabled($input['enabled'] ?? null);
        $row = Db::transaction(static function () use ($tenant, $id, $enabled): array {
            $template = self::catalogRow($tenant, $id, true);
            return (int)$template['enabled'] === $enabled ? $template
                : self::updateCatalogRow($tenant, $template, ['enabled' => $enabled]);
        });
        return self::describeCatalog($row, true);
    }

    public static function catalogCategories(int $tenant): array
    {
        $categories = MiniDramaTemplateCategory::ordered(self::sharedCategoryRows($tenant)->field('id,name'))->select()->all();
        $lists = array_map(static fn(array $category): array => [
            'id' => (int)$category['id'], 'name' => $category['name'],
        ], $categories);
        if ($tenant === 0 && $lists !== []) {
            $references = Db::name('minidrama_template')->whereIn('category_id', array_column($lists, 'id'))
                ->fieldRaw('category_id, COUNT(*) AS template_count')->group('category_id')->select()->all();
            $counts = array_column($references, 'template_count', 'category_id');
            foreach ($lists as &$category) {
                $category['template_count'] = (int)($counts[$category['id']] ?? 0);
            }
            unset($category);
        }
        return ['lists' => $lists];
    }

    public static function catalogCategoryDelete(array $input): array
    {
        $id = MiniDramaLibrary::id($input['id'] ?? null) ?? throw new InvalidArgumentException('请选择有效的平台模板分类');
        try {
            return Db::transaction(static function () use ($id): array {
                $category = self::sharedCategoryRows(0)->where('id', $id);
                if ((clone $category)->lock(true)->find() === null) {
                    throw new InvalidArgumentException('平台模板分类不存在或已删除');
                }
                // 加锁读取，确保看到等待分类锁时刚提交的模板关联。
                $reference = Db::name('minidrama_template')->where('category_id', $id)->field('id')->lock('LOCK IN SHARE MODE')->find();
                if ($reference !== null) {
                    throw new InvalidArgumentException('该分类仍有模板使用，无法删除');
                }
                $category->delete();
                return ['id' => $id];
            });
        } catch (PDOException $error) {
            $code = (int)($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0);
            if (!in_array($code, [1205, 1213], true)) {
                throw $error;
            }
            throw new InvalidArgumentException('模板分类正在使用，请稍后重试', previous: $error);
        }
    }

    public static function catalogCategorySave(int $tenant, array $input): array
    {
        if (array_key_exists('category_ids', $input)) {
            if ($tenant !== 0) {
                throw new InvalidArgumentException('仅平台可调整平台模板分类顺序');
            }
            return self::sortPlatformCategories($input['category_ids']);
        }
        $id = array_key_exists('id', $input) ? (MiniDramaLibrary::id($input['id'])
            ?? throw new InvalidArgumentException('请选择有效的共享分类')) : null;
        $name = self::text($input['name'] ?? '', 60, '分类名称');
        if ($name === '') {
            throw new InvalidArgumentException('请填写分类名称');
        }

        try {
            return Db::transaction(static function () use ($tenant, $id, $name): array {
                $categories = self::sharedCategoryRows($tenant);
                if ($id !== null) {
                    $category = (clone $categories)->where('id', $id)->lock(true)->find();
                    if ($category === null) {
                        throw new InvalidArgumentException('该分类不属于当前共享范围');
                    }
                    if ($category['name'] === $name) {
                        return ['id' => $id, 'name' => $name];
                    }
                }
                if ((clone $categories)->where('name', $name)->find() !== null) {
                    throw new InvalidArgumentException('当前共享范围已有同名分类');
                }
                if ($id === null) {
                    $row = ['tenant_id' => $tenant, 'user_id' => 0, 'name' => $name,
                        'create_time' => time(), 'update_time' => time()];
                    return ['id' => (int)Db::name('minidrama_template_category')->insertGetId($row), 'name' => $name];
                }
                $categories->where('id', $id)->update(['name' => $name, 'update_time' => time()]);
                return ['id' => $id, 'name' => $name];
            });
        } catch (PDOException $error) {
            if ((int)($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0) !== 1062) {
                throw $error;
            }
            throw new InvalidArgumentException('当前共享范围已有同名分类', previous: $error);
        }
    }

    private static function sortPlatformCategories(mixed $categoryIds): array
    {
        if (!is_array($categoryIds) || !array_is_list($categoryIds) || $categoryIds === []) {
            throw new InvalidArgumentException('请提交完整的平台模板分类顺序');
        }
        $positions = [];
        $categoryCount = count($categoryIds);
        foreach ($categoryIds as $index => $value) {
            $id = MiniDramaLibrary::id($value);
            if ($id === null || isset($positions[$id])) {
                throw new InvalidArgumentException('平台模板分类顺序包含无效或重复的分类');
            }
            $positions[$id] = $categoryCount - $index;
        }

        return Db::transaction(static function () use ($positions): array {
            $categories = self::sharedCategoryRows(0)->field('id,sort')->order('id')->lock(true)->select()->all();
            if (count($categories) !== count($positions) || array_diff(array_column($categories, 'id'), array_keys($positions)) !== []) {
                throw new InvalidArgumentException('平台模板分类已变更，请刷新后重新排序');
            }
            foreach ($categories as $category) {
                $id = (int)$category['id'];
                if ((int)$category['sort'] !== $positions[$id]) {
                    self::sharedCategoryRows(0)->where('id', $id)->update(['sort' => $positions[$id]]);
                }
            }
            return self::catalogCategories(0);
        });
    }

    public static function review(int $tenant, int $admin, array $input): array
    {
        $id = MiniDramaLibrary::id($input['id'] ?? null) ?? throw new InvalidArgumentException('请选择模板申请');
        $decision = $input['decision'] ?? null;
        if ($admin <= 0 || !in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('请选择有效的审核结论');
        }
        $reason = self::text($input['reason'] ?? '', 500, '审核说明');
        if ($decision === 'rejected' && $reason === '') {
            throw new InvalidArgumentException('请填写拒绝原因');
        }

        $request = self::approval($tenant, $id);
        if ($request['status'] !== 'pending') {
            if ($request['status'] !== $decision) {
                throw new InvalidArgumentException('申请已处理，请刷新后查看');
            }
            return self::describeApproval($request, true);
        }

        $plan = $published = null;
        if ($decision === 'approved') {
            $template = self::ownedSource($request);
            $plan = self::submittedPlan($request, $template);
            // 存储操作在事务外完成，发布目标只有在模板重新校验并提交后才可见。
            $published = MiniDramaPublishedTemplates::publish($plan, $tenant);
        }
        Db::transaction(static function () use ($tenant, $admin, $id, $decision, $reason, $request, $plan, $published): void {
            // 申请接口先锁模板再锁申请。拒绝无需读取或改动模板。
            $template = $decision === 'approved' ? self::sourceRow($request, true) : null;
            $current = self::approval($tenant, $id, true);
            if ($current['status'] !== 'pending') {
                if ($current['status'] !== $decision) {
                    throw new InvalidArgumentException('申请已处理，请刷新后查看');
                }
                return;
            }
            if ($template !== null) {
                self::assertRevision($current, $template);
                if (self::submittedPlan($current, $template) !== $plan) {
                    throw new InvalidArgumentException('模板关联素材已更新，请重新打开申请核对');
                }
                $category = self::sharedCategory($template, $tenant);
                $schema = json_decode($template['form_schema_json'], flags: JSON_THROW_ON_ERROR);
                $schema = is_object($schema) ? $schema : (object)['fields' => $schema];
                unset($schema->native_template, $schema->legacy_template);
                $schema->published_template = $published;
                // 审核通过后使用公共素材映射，不发布原作者的个人画布、素材编号或起草提示。
                $removePrivateLayout = MiniDramaCanvasTemplates::stored($template) === null ? [] : ['canvas_layout_json' => null];
                Db::name('minidrama_template')->where('id', (int)$template['id'])->update($removePrivateLayout + [
                    'tenant_id' => $tenant, 'user_id' => 0, 'category_id' => $category,
                    'form_schema_json' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'update_time' => time(),
                ]);
            } elseif ($decision === 'approved') {
                throw new InvalidArgumentException('原模板不可用，无法通过此申请');
            }
            Db::name(self::APPROVAL_TABLE)->where('id', $id)->update([
                'status' => $decision, 'reason' => $reason, 'review_admin_id' => $admin,
                'review_time' => time(), 'update_time' => time(),
            ]);
        });
        return self::detail($tenant, $id);
    }

    private static function approvals(int $tenant): Query
    {
        if ($tenant < 0 || !MiniDramaTemplateApprovals::available()) {
            throw new InvalidArgumentException('模板共享审核尚未启用');
        }
        $query = Db::name(self::APPROVAL_TABLE)->where([
            'target_scope' => $tenant === 0 ? 'platform' : 'tenant', 'target_tenant_id' => $tenant,
        ]);
        return $tenant === 0 ? $query : $query->where('tenant_id', $tenant);
    }

    private static function approval(int $tenant, int $id, bool $lock = false): array
    {
        $query = self::approvals($tenant)->where('id', $id);
        return ($lock ? $query->lock(true) : $query)->find() ?? throw new InvalidArgumentException('模板申请不存在');
    }

    private static function catalogRows(int $tenant): Query
    {
        if ($tenant < 0) {
            throw new InvalidArgumentException('当前租户无效');
        }
        $query = Db::name('minidrama_template')->where('tenant_id', $tenant)->whereNull('delete_time');
        return $tenant === 0 ? $query : $query->where('user_id', 0);
    }

    private static function catalogRow(int $tenant, int $id, bool $lock = false): array
    {
        $query = self::catalogRows($tenant)->where('id', $id);
        return ($lock ? $query->lock(true) : $query)->find() ?? throw new InvalidArgumentException('共享模板不存在');
    }

    private static function updateCatalogRow(int $tenant, array $template, array $changes): array
    {
        $changes['update_time'] = time();
        self::catalogRows($tenant)->where('id', (int)$template['id'])->update($changes);
        return array_replace($template, $changes);
    }

    private static function sharedCategoryRows(int $tenant): Query
    {
        if ($tenant < 0) {
            throw new InvalidArgumentException('当前租户无效');
        }
        $query = Db::name('minidrama_template_category')->where('tenant_id', $tenant);
        return $tenant === 0 ? $query : $query->where('user_id', 0);
    }

    private static function ownedSource(array $request): array
    {
        $template = self::sourceRow($request);
        if ($template === null) {
            throw new InvalidArgumentException('原模板不可用，无法通过此申请');
        }
        self::assertRevision($request, $template);
        return $template;
    }

    private static function sourceRow(array $request, bool $lock = false): ?array
    {
        // 审核员可以跨租户处理平台申请，查询仍须匹配申请时的明确租户和所有者。
        $query = Db::name('minidrama_template')->where([
            'id' => (int)$request['template_id'], 'tenant_id' => (int)$request['tenant_id'],
            'user_id' => (int)$request['user_id'], 'enabled' => 1,
        ])->whereNull('delete_time');
        return ($lock ? $query->lock(true) : $query)->find();
    }

    private static function assertRevision(array $request, array $template): void
    {
        if (!hash_equals($request['source_revision'], MiniDramaTemplateApprovals::sourceRevision($template))) {
            throw new InvalidArgumentException('申请后模板已修改，请拒绝本申请并请申请人重新提交');
        }
    }

    private static function submittedPlan(array $request, array $template): array
    {
        $plan = MiniDramaPublishedTemplates::plan($template, (int)$request['target_tenant_id']);
        $snapshot = json_decode($request['source_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $revision = $snapshot['material_revision'] ?? null;
        if ($revision === null) {
            $hasMaterials = $plan['roles'] !== [] || $plan['product'] !== null || $plan['references'] !== []
                || $plan['cover'] !== null || $plan['example_video'] !== null;
            if ($hasMaterials) {
                throw new InvalidArgumentException('旧申请没有记录关联素材版本，请拒绝后请申请人重新提交');
            }
        } elseif (!hash_equals($revision, MiniDramaPublishedTemplates::planRevision($plan))) {
            throw new InvalidArgumentException('申请后关联的角色、商品或素材已变化，请拒绝并请申请人重新提交');
        }
        return $plan;
    }

    private static function describeApproval(array $row, bool $detail): array
    {
        $snapshot = json_decode($row['source_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $template = [
            'id' => (int)$row['template_id'], 'tenant_id' => (int)$row['tenant_id'], 'user_id' => (int)$row['user_id'],
            'category_id' => $snapshot['category_id'], 'name' => $snapshot['name'], 'description' => $snapshot['description'],
            'script_template' => $snapshot['script_template'], 'update_time' => (int)$row['create_time'],
            'shots_json' => json_encode($snapshot['shots'], JSON_THROW_ON_ERROR),
            'form_schema_json' => json_encode($snapshot['form_schema'], JSON_THROW_ON_ERROR),
        ];
        $destination = (int)$row['target_tenant_id'];
        $blocked = '';
        $previewPlan = null;
        if ($detail && $row['status'] !== 'approved') {
            try {
                $previewPlan = self::submittedPlan($row, self::ownedSource($row));
            } catch (InvalidArgumentException $error) {
                if ($row['status'] === 'pending') {
                    $blocked = $error->getMessage();
                }
            }
        }
        if ($row['status'] === 'approved') {
            $published = self::catalogRows($destination)->where('id', (int)$row['template_id'])->find();
        }
        $view = isset($published) ? self::describeCatalog($published, $detail)
            : self::templateInfo($template, 'user', $detail) + ($previewPlan === null ? [] : MiniDramaPublishedTemplates::preview($previewPlan, true));
        return [
            'id' => (int)$row['id'], 'template_id' => (int)$row['template_id'], 'tenant_id' => (int)$row['tenant_id'],
            'user_id' => (int)$row['user_id'], 'target_scope' => $row['target_scope'], 'status' => $row['status'],
            'reason' => $row['reason'], 'create_time' => (int)$row['create_time'], 'review_time' => (int)$row['review_time'],
            'template' => $view, 'blocked_reason' => $blocked,
        ];
    }

    private static function describeCatalog(array $row, bool $detail): array
    {
        $tenant = (int)$row['tenant_id'];
        $category = empty($row['category_id']) ? null
            : self::sharedCategoryRows($tenant)->where('id', (int)$row['category_id'])->field('id,name')->find();
        $info = self::templateInfo($row, $tenant === 0 ? 'platform' : 'tenant', $detail, $category['name'] ?? '未分类');
        $preview = MiniDramaPublishedTemplates::previewCatalog($row, $detail);
        if ($detail) {
            $info['generation_items'] = MiniDramaCatalogGeneration::items($row);
            $info['material_slots'] = MiniDramaCatalogMaterials::slots($row, $preview);
            $info['material_next_mention_id'] = MiniDramaCatalogMaterials::nextMentionId($row);
        }
        return $info + ['category_id' => $category === null ? null : (int)$category['id'], 'enabled' => (int)$row['enabled']] + $preview;
    }

    private static function templateInfo(array $row, string $scope, bool $detail, ?string $category = null): array
    {
        $info = [
            'id' => (int)$row['id'], 'name' => $row['name'], 'description' => $row['description'],
            'category' => ($category ?? self::categoryName($row)) ?: '未分类',
            'scope' => $scope, 'update_time' => (int)$row['update_time'],
        ];
        return $detail ? $info + [
            'script_template' => (string)$row['script_template'], 'shots' => MiniDramaTemplates::shotDefaults(new MiniDramaTemplate($row)),
        ] : $info;
    }

    private static function categoryName(array $row): string
    {
        if (empty($row['category_id'])) {
            return '';
        }
        return (string)Db::name('minidrama_template_category')->where([
            'id' => (int)$row['category_id'], 'tenant_id' => (int)$row['tenant_id'], 'user_id' => (int)$row['user_id'],
        ])->value('name');
    }

    private static function sharedCategory(array $template, int $tenant): ?int
    {
        $name = self::categoryName($template);
        if ($name === '') {
            return null;
        }
        $scope = ['tenant_id' => $tenant, 'user_id' => 0, 'name' => $name];
        $existing = Db::name('minidrama_template_category')->where($scope)->value('id');
        if ($existing !== null) {
            $locked = Db::name('minidrama_template_category')->where($scope + ['id' => $existing])->lock(true)->value('id');
            if ($locked !== null) {
                return (int)$locked;
            }
        }
        try {
            return (int)Db::name('minidrama_template_category')->insertGetId($scope + ['create_time' => time(), 'update_time' => time()]);
        } catch (PDOException $error) {
            if ((int)($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0) !== 1062) {
                throw $error;
            }
            $existing = Db::name('minidrama_template_category')->where($scope)->lock(true)->value('id');
            return $existing !== null ? (int)$existing : throw $error;
        }
    }

    private static function paginate(Query $query, array $input, callable $present): array
    {
        $page = max(1, (int)($input['page_no'] ?? 1));
        $size = min(100, max(1, (int)($input['page_size'] ?? 20)));
        $count = (clone $query)->count();
        $items = $query->order('id', 'desc')->page($page, $size)->select()->all();
        return ['lists' => array_map($present, $items), 'count' => $count, 'page_no' => $page, 'page_size' => $size];
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($label . '最多 ' . $limit . ' 字');
        }
        return trim($value);
    }

    private static function enabled(mixed $value): int
    {
        if (!in_array($value, [0, 1, '0', '1'], true)) {
            throw new InvalidArgumentException('请选择有效的上下架状态');
        }
        return (int)$value;
    }
}
