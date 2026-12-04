<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaTemplate;
use InvalidArgumentException;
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
        $keyword = self::text($input['keyword'] ?? '', 120, '关键词');
        if ($keyword !== '') {
            $query->whereLike('name', '%' . $keyword . '%');
        }
        return self::paginate($query, $input, static fn(array $row): array => self::describeCatalog($row, false));
    }

    public static function catalogDetail(int $tenant, int $id): array
    {
        $row = self::catalogRows($tenant)->where('id', $id)->find();
        if (!$row) {
            throw new InvalidArgumentException('共享模板不存在');
        }
        return self::describeCatalog($row, true);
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
                Db::name('minidrama_template')->where('id', (int)$template['id'])->update([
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
        return self::templateInfo($row, (int)$row['tenant_id'] === 0 ? 'platform' : 'tenant', $detail)
            + MiniDramaPublishedTemplates::previewCatalog($row, $detail);
    }

    private static function templateInfo(array $row, string $scope, bool $detail): array
    {
        $info = [
            'id' => (int)$row['id'], 'name' => $row['name'], 'description' => $row['description'],
            'category' => self::categoryName($row) ?: '未分类', 'scope' => $scope, 'update_time' => (int)$row['update_time'],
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
            return (int)$existing;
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
}
