<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\facade\Db;

/** 总部可交给多店待分派，或直接指派具体员工。单店老板与店长可以亲自执行。 */
final class Dispatch
{
    public function __construct(private Scope $s) {}

    public function targets(array $v, ?int $onlyStore = null): array
    {
        $s = $this->s;
        $s->managers();
        $ids = Tasks::ids($v, 'staff', 50);
        $stores = Tasks::ids($v, 'stores', 50);
        $self = ($v['self'] ?? false) === true;
        if ($stores) {
            Problem::allow(!$onlyStore && $s->role === 'brand');
            Problem::need(!$ids && !$self, '请分开选择门店或执行人', 'staff');
            $owned = $s->stores()->whereIn('id', $stores)->order('id')->lock(true)->column('id');
            Problem::allow(count($owned) === count($stores), '所选门店不属于当前品牌');
            return array_map(fn($id) => ['kind' => 'store', 'store_id' => $id, 'member_id' => 0], $owned);
        }
        $result = [];
        if ($self) {
            $store = $onlyStore ?: $s->storeId;
            if (!$store) {
                $all = $s->stores()->column('id');
                $store = count($all) === 1 ? (int) $all[0] : Problem::id($v['selfStore'] ?? 0, 'store');
            }
            $s->store($store, true);
            $result[] = ['kind' => 'person', 'store_id' => $store, 'member_id' => $s->memberId];
        }
        if ($ids) {
            $staff = $s->staff()->whereIn('id', $ids)->order('id')->lock(true)->select()->toArray();
            $members = $s
                ->rows('member')
                ->whereIn('staff_id', $ids)
                ->where('enabled', 1)
                ->whereIn('role', $s->role === 'brand' ? ['employee', 'manager'] : ['employee'])
                ->lock(true)
                ->select()
                ->toArray();
            $map = array_column($members, null, 'staff_id');
            Problem::allow(count($staff) === count($ids), '请核对员工是否属于当前门店');
            foreach ($staff as $row) {
                $m = $map[$row['id']] ?? [];
                Problem::allow(!$onlyStore || (int) $row['store_id'] === $onlyStore, '只能指派本店员工');
                Problem::need(
                    $m && $m['phone'] === $row['mobile'] && (int) $m['store_id'] === (int) $row['store_id'],
                    '请选择已开通登录的在店员工',
                    'staff',
                );
                $result[] = ['kind' => 'person', 'store_id' => $m['store_id'], 'member_id' => $m['id']];
            }
        }
        Problem::need($result, '请选择接收员工或自己执行', 'staff');
        return $result;
    }

    public function apply(string $op, array $task, array $v): void
    {
        $s = $this->s;
        $s->managers();
        $id = Problem::id($v['recipient'] ?? null);
        $query = $s->rows('recipient')->where(['id' => $id, 'task_id' => $task['id']]);
        $r = (clone $query)->lock(true)->find();
        Problem::allow($r && (!$s->storeId || (int) $r['store_id'] === $s->storeId));
        Problem::need(!$r['done_at'], '已完成的记录不能更改');
        if ($s->role === 'manager' && $r['kind'] === 'person' && (int) $r['member_id'] !== $s->memberId) {
            Problem::allow(
                !$s
                    ->rows('member')
                    ->where(['id' => $r['member_id'], 'role' => 'manager'])
                    ->lock(true)
                    ->find(),
                '其他店长的任务请由品牌负责人处理',
            );
        }
        if ($op === 'review') {
            Problem::allow($r['kind'] === 'person' && (int) $r['member_id'] !== $s->memberId);
            Problem::need(
                $r['submitted_at'] && (int) $r['attempts'] === (int) ($v['attempts'] ?? 0),
                '该回执已变化，请重新核对',
            );
            $approve = $v['approve'] ?? null;
            Problem::need(is_bool($approve), '请选择审核结果');
            $note = Problem::text($v, 'feedback', 300, '退回原因', !$approve);
            $query->update([
                'reviewer' => $s->memberId,
                'feedback' => $note,
                'done_at' => $approve ? time() : 0,
                'submitted_at' => $approve ? $r['submitted_at'] : 0,
            ]);
            $s->rows('receipt')
                ->where([
                    'task_id' => $task['id'],
                    'recipient_id' => $id,
                    'attempt' => $r['attempts'],
                    'decision' => 'submitted',
                ])
                ->update([
                    'decision' => $approve ? 'approved' : 'returned',
                    'feedback' => $note,
                    'reviewer' => $s->memberId,
                    'reviewed_at' => time(),
                ]);
            $s->audit($approve ? 'task.approve' : 'task.return', $id);
            return;
        }
        Problem::allow($r['kind'] === 'store' || $s->role === 'brand' || (int) $r['member_id'] !== 0);
        Problem::need(!$r['submitted_at'], '请先审核员工回执');
        $targets = $this->targets($v, (int) $r['store_id']);
        if ($r['kind'] === 'person') {
            Problem::need(
                !in_array((int) $r['member_id'], array_map('intval', array_column($targets, 'member_id')), true),
                '改派时请选择其他执行人',
            );
        }
        $query->delete();
        foreach ($targets as $target) {
            Problem::need(
                !$s
                    ->rows('recipient')
                    ->where([
                        'task_id' => $task['id'],
                        'store_id' => $target['store_id'],
                        'member_id' => $target['member_id'],
                    ])
                    ->count(),
                '该执行人已在任务中',
            );
            Db::name('mobile_recipient')->insert($s->bound + ['task_id' => $task['id']] + $target);
        }
        $s->audit('task.assign', $task['id']);
    }
}
