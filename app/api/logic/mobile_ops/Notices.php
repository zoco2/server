<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\publish_task\{PublishTaskSchedule, PublishTaskService};
use think\facade\Db;

/** 电脑端发布计划和小程序任务分开显示。前者的状态只描述通知投递。 */
final class Notices
{
    public function __construct(private Scope $s) {}

    private function visible(array $p, array $staff): array
    {
        $ids = json_decode((string) $p['staff_ids'], true);
        if (!is_array($ids) || !$ids) {
            return [];
        }
        $visible = array_intersect(array_map('intval', $ids), array_keys($staff));
        if (!$visible) {
            return [];
        }
        $all = count($ids) === count($visible);
        return [
            'id' => $p['id'],
            'content' => $p['content'],
            'platforms' => json_decode((string) $p['platforms'], true) ?: [],
            'start' => (string) ($p['start_date'] ?? ''),
            'end' => (string) ($p['end_date'] ?? ''),
            'pushTime' => (string) ($p['push_time'] ?? ''),
            'rule' => (string) ($p['schedule_type'] ?? ''),
            'weekday' => (int) ($p['weekday'] ?? 0),
            'next' => (int) $p['next_run_at'],
            'last' => (int) $p['last_run_at'],
            'status' => $p['status'],
            'lastStatus' => $all ? $p['last_run_status'] : '',
            'count' => count($visible),
            'canEdit' => $all && $this->s->role === 'brand' && in_array($p['status'], ['scheduled', 'paused'], true),
            'people' => array_intersect_key($staff, array_flip($visible)),
        ];
    }

    private function schedule(array $v): array
    {
        $s = $this->s;
        Problem::allow($s->role === 'brand', '仅品牌负责人可创建公众号发布计划');
        Problem::need(($v['confirmed'] ?? null) === true, '请核对后确认通知计划');
        $staff = Tasks::ids($v, 'staff_ids', 50);
        Problem::need($staff, '请至少选择一位已绑定的员工');
        $data = [
            'staff_ids' => $staff,
            'platforms' => $v['platforms'] ?? [],
            'content' => Problem::text($v, 'content', 500, '通知内容'),
            'work_group_ids' => $v['work_group_ids'] ?? [],
            'push_mode' => 'scheduled',
            'schedule_type' => 'date_range',
            'start_date' => $v['start_date'] ?? '',
            'end_date' => $v['end_date'] ?? '',
            'push_time' => $v['push_time'] ?? '',
        ];
        return $s->once('plan', Problem::requestKey($v), $data, function () use ($s, $data, $staff) {
            $targets = $s->staff()->whereIn('id', $staff)->lock(true)->column('id');
            Problem::allow(count($targets) === count($staff), '部分员工已调店或无权通知');
            try {
                $rule = PublishTaskSchedule::normalize($data);
                $first = strtotime($data['start_date'] . ' ' . $data['push_time'] . ':00 Asia/Shanghai');
                Problem::need($first && $first >= time() + 120, '首次通知请至少提前 2 分钟设置', 'push_time');
                $next = PublishTaskSchedule::first($rule, time());
                Problem::need($next && $next >= time() + 120, '首次通知请至少提前 2 分钟设置');
                $plan = PublishTaskService::create($s->tenant, $s->user, $data);
            } catch (\InvalidArgumentException $e) {
                throw new Problem($e->getMessage());
            }
            $id = (int) $plan['ids'][0];
            $s->audit('plan.create', $id);
            return ['id' => $id];
        });
    }

    public function run(string $op, array $v): array
    {
        $s = $this->s;
        $s->managers();
        if ($op === 'planGroups') {
            Problem::allow($s->role === 'brand');
            $groups = Db::name('work_group')
                ->where($s->owner)
                ->whereNull('delete_time')
                ->field('id,type,name,max_uses')
                ->order('id desc')
                ->select()
                ->toArray();
            // 仅展示自定义分组的入组数。默认组按发布时的作品池动态解析。
            if (
                $groups &&
                in_array(Db::connect()->getConfig('prefix') . 'work_item', Db::connect()->getTables(), true)
            ) {
                $counts = Db::name('work_item')
                    ->where($s->owner)
                    ->whereNull('delete_time')
                    ->whereIn('group_id', array_column($groups, 'id'))
                    ->field('group_id,COUNT(*) AS amount')
                    ->group('group_id')
                    ->select()
                    ->toArray();
                $map = array_column($counts, 'amount', 'group_id');
                foreach ($groups as &$group) {
                    $group['items'] = (int) ($map[$group['id']] ?? 0);
                }
                unset($group);
            }
            return ['list' => $groups];
        }
        if ($op === 'createPlan') {
            return $this->schedule($v);
        }
        $staff = $s->staff()->column('name', 'id');
        $q = Db::name('publish_task')->where($s->owner);
        if ($op === 'plans') {
            $page = max(1, (int) ($v['page'] ?? 1));
            $search = Problem::text($v, 'search', 60, '通知内容', false);
            if ($search !== '') {
                $q->whereLike('content', '%' . addcslashes($search, '_%\\') . '%');
            }
            $filter = $v['filter'] ?? '';
            if (in_array($filter, ['scheduled', 'paused'], true)) {
                $q->where('status', $filter);
            } elseif ($filter === 'ended') {
                $q->whereIn('status', ['ended', 'completed', 'failed', 'cancelled']);
            }
            $list = [];
            $rows = $q->order('id desc')->page($page, 60)->select()->toArray();
            foreach ($rows as $p) {
                $item = $this->visible($p, $staff);
                if ($item) {
                    unset($item['people']);
                    $list[] = $item;
                }
            }
            return ['list' => $list, 'more' => count($rows) === 60];
        }
        $id = Problem::id($v['id'] ?? null);
        $p = $q->where('id', $id)->find();
        $item = $p ? $this->visible($p, $staff) : [];
        Problem::allow($item);
        if ($op === 'planState') {
            Problem::allow($item['canEdit'] && is_bool($v['paused'] ?? null));
            try {
                PublishTaskService::setPaused($s->tenant, $s->user, $id, $v['paused']);
            } catch (\InvalidArgumentException $e) {
                throw new Problem($e->getMessage());
            }
            $s->audit($v['paused'] ? 'plan.pause' : 'plan.resume', $id);
            return ['ok' => true];
        }
        $run = Db::name('publish_task_run')
            ->where($s->owner + ['task_id' => $id])
            ->order('id desc')
            ->find();
        $results = json_decode((string) ($run['recipient_results'] ?? ''), true) ?: [];
        $detail = [];
        foreach ($item['people'] as $staffId => $name) {
            $value = $results[$staffId] ?? [];
            $status = $value['last_run_status'] ?? '';
            $detail[] = [
                'name' => $name,
                'status' => $status,
                'reason' => match ($status) {
                    'failed' => match (true) {
                        str_contains((string) ($value['last_error'] ?? ''), '未绑定') => '请先核对员工的服务号绑定',
                        str_contains((string) ($value['last_error'] ?? ''), '域名')
                            => '请让品牌管理员检查站点访问域名',
                        default => '请核对服务号绑定和通知模板',
                    },
                    'unknown' => '请先与员工确认是否收到，避免重复通知',
                    'skipped' => '本次未发送，请查看排期',
                    default => '',
                },
            ];
        }
        $item['people'] = $detail;
        return $item;
    }
}
