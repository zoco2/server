<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaTemplate;
use InvalidArgumentException;
use RuntimeException;
use think\db\exception\PDOException;
use think\facade\Db;

final class MiniDramaTemplateApprovals
{
    private const TABLE = 'minidrama_template_approval';

    public static function available(): bool
    {
        $query = Db::name(self::TABLE);
        try {
            $fields = $query->getConnection()->getTableFields($query->getTable());
        } catch (PDOException $error) {
            if (($error->getData()['PDO Error Info']['SQLSTATE'] ?? '') === '42S02') {
                return false;
            }
            throw $error;
        } catch (\PDOException $error) {
            if (($error->errorInfo[0] ?? '') === '42S02') {
                return false;
            }
            throw $error;
        }
        return in_array('source_snapshot_json', $fields, true);
    }

    public static function submit(int $user, array $input): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        if ($user <= 0 || $tenant <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $templateId = MiniDramaLibrary::id($input['template_id'] ?? null) ?? throw new InvalidArgumentException('请选择要申请共享的模板');
        $scope = $input['target_scope'] ?? null;
        if (!in_array($scope, ['platform', 'tenant'], true)) {
            throw new InvalidArgumentException('请选择平台共享或当前租户共享');
        }
        if (!self::available()) {
            throw new RuntimeException('模板共享申请尚未启用');
        }

        return Db::transaction(static function () use ($user, $tenant, $templateId, $scope): array {
            // 与保存模板共用行锁，使审批申请的快照读取和项目编辑串行。
            $template = MiniDramaTemplate::where([
                'id' => $templateId, 'tenant_id' => $tenant, 'user_id' => $user, 'enabled' => 1,
            ])->whereNull('delete_time')->lock(true)->findOrEmpty();
            if ($template->isEmpty()) {
                throw new InvalidArgumentException('只能申请共享自己的可用模板');
            }

            $pending = Db::name(self::TABLE)->where([
                'template_id' => $templateId, 'tenant_id' => $tenant, 'user_id' => $user, 'status' => 'pending',
            ])->lock(true)->find();
            if ($pending) {
                if ($pending['target_scope'] !== $scope) {
                    throw new InvalidArgumentException('该模板已有其他公开范围的待审核申请');
                }
                return self::present($pending);
            }

            $source = $template->getData();
            $snapshot = self::snapshot($source);
            $planRevision = MiniDramaPublishedTemplates::planRevision(MiniDramaPublishedTemplates::plan($source, $scope === 'tenant' ? $tenant : 0));
            $submitted = json_decode($snapshot, flags: JSON_THROW_ON_ERROR);
            $submitted->material_revision = $planRevision;
            $now = time();
            $row = [
                'template_id' => $templateId, 'tenant_id' => $tenant, 'user_id' => $user,
                'target_scope' => $scope, 'target_tenant_id' => $scope === 'tenant' ? $tenant : 0,
                'status' => 'pending', 'reason' => '', 'review_time' => 0,
                'source_revision' => hash('sha256', $snapshot),
                'source_snapshot_json' => json_encode($submitted, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'create_time' => $now, 'update_time' => $now,
            ];
            $row['id'] = Db::name(self::TABLE)->insertGetId($row);
            return self::present($row);
        });
    }

    public static function closeForDeletedTemplate(int $tenant, int $user, int $templateId, int $now): void
    {
        if (!self::available()) {
            return;
        }
        Db::name(self::TABLE)->where([
            'tenant_id' => $tenant, 'user_id' => $user, 'template_id' => $templateId, 'status' => 'pending',
        ])->update([
            'status' => 'rejected', 'reason' => '申请人已删除原模板',
            'review_time' => $now, 'update_time' => $now,
        ]);
    }

    public static function sourceRevision(array $template): string
    {
        return hash('sha256', self::snapshot($template));
    }

    /** @return array<int, array> 每个私有模板的最近一次申请 */
    public static function latest(int $user, array $templateIds): array
    {
        if ($templateIds === []) {
            return [];
        }
        $owner = ['tenant_id' => (int)(request()->tenantId ?? 0), 'user_id' => $user];
        $ids = Db::name(self::TABLE)->where($owner)->whereIn('template_id', $templateIds)
            ->fieldRaw('MAX(id) AS id')->group('template_id')->select()->column('id');
        if ($ids === []) {
            return [];
        }
        $approvals = [];
        foreach (Db::name(self::TABLE)->where($owner)->whereIn('id', $ids)
            ->field('id,template_id,target_scope,status,reason,create_time,review_time')->select() as $row) {
            $approvals[(int)$row['template_id']] = self::present($row);
        }
        return $approvals;
    }

    /** 只保存审批需要的模板版本，便于比对后续编辑及复核原提交。 */
    private static function snapshot(array $template): string
    {
        return json_encode([
            'category_id' => $template['category_id'] === null ? null : (int)$template['category_id'],
            'name' => $template['name'], 'description' => $template['description'], 'script_template' => $template['script_template'],
            'form_schema' => json_decode($template['form_schema_json'], flags: JSON_THROW_ON_ERROR),
            'shots' => json_decode($template['shots_json'], flags: JSON_THROW_ON_ERROR),
            'canvas_layout' => json_decode($template['canvas_layout_json'] ?? 'null', flags: JSON_THROW_ON_ERROR),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function present(array $approval): array
    {
        return [
            'id' => (int)$approval['id'], 'target_scope' => $approval['target_scope'], 'status' => $approval['status'],
            'reason' => $approval['reason'], 'create_time' => (int)$approval['create_time'], 'review_time' => (int)$approval['review_time'],
        ];
    }
}
