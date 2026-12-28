<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\facade\Db;

final class Tasks
{
    public function __construct(private Scope $s) {}

    public function run(string $op, array $v): array
    {
        return match ($op) {
            'tasks' => $this->listing($v),
            'createTask' => $this->create($v),
            'task' => $this->detail(Problem::id($v['id'] ?? null)),
            'finish', 'cancelTask', 'review', 'delegate' => $this->update($op, $v),
            'plans', 'plan', 'planState', 'planGroups', 'createPlan' => (new Notices($this->s))->run($op, $v),
        };
    }

    private function recipients()
    {
        $q = $this->s->rows('recipient');
        if ($this->s->storeId) {
            $q->where('store_id', $this->s->storeId);
        }
        if ($this->s->role === 'employee') {
            $q->where('member_id', $this->s->memberId);
        }
        return $q;
    }

    private function query()
    {
        $s = $this->s;
        $q = $s->rows('task');
        if ($s->storeId) {
            $q->whereIn('id', function ($sub) use ($s) {
                $sub->name('mobile_recipient')
                    ->field('task_id')
                    ->where($s->bound + ['store_id' => $s->storeId]);
                if ($s->role === 'employee') {
                    $sub->where('member_id', $s->memberId);
                }
            });
        }
        return $q;
    }

    /** 等上级验收的工作保留在“待验收”，不再催促执行人处理。 */
    private function actionable($query): void
    {
        if ($this->s->role === 'employee') {
            $query->where('submitted_at', 0);
        } elseif ($this->s->role === 'manager') {
            $query->where(function ($q) {
                $q->where('submitted_at', 0)->whereOr(function ($review) {
                    $review->whereNotIn('member_id', $this->managerIds());
                });
            });
        }
    }

    private ?array $managers = null;

    private function managerIds(): array
    {
        return $this->managers ??= array_map(
            'intval',
            $this->s
                ->rows('member')
                ->where(['role' => 'manager', 'store_id' => $this->s->storeId])
                ->column('id'),
        );
    }

    private function canReview(array $r): bool
    {
        if (!$r['submitted_at'] || $r['done_at'] || !$r['member_id']) {
            return false;
        }
        return $this->s->role === 'brand' ||
            ($this->s->role === 'manager' && !in_array((int) $r['member_id'], $this->managerIds(), true));
    }

    public function metrics(): array
    {
        $start = strtotime('today Asia/Shanghai');
        $active = $this->query()->where('cancelled_at', 0);
        $unfinished = $this->recipients()->where('done_at', 0)->field('task_id');
        $open = (clone $unfinished)->buildSql();
        $this->actionable($unfinished);
        $pending = (clone $active)->whereIn('id', Db::raw($unfinished->buildSql()))->count();
        $today = $active->whereBetween('due_at', [$start, $start + 86399]);
        $total = (clone $today)->count();
        return [
            'pending' => $pending,
            'today' => $total,
            'done' => $total - $today->whereIn('id', Db::raw($open))->count(),
            'drafts' => $this->s
                ->rows('asset')
                ->whereNull('deleted_at')
                ->where(['author' => $this->s->memberId, 'visibility' => 'private'])
                ->count(),
        ];
    }

    private function summary(array $task, array $recs, array $assetIds): array
    {
        $done = count(array_filter($recs, fn($r) => $r['done_at'] > 0));
        $opened = count(array_filter($recs, fn($r) => $r['opened_at'] > 0));
        $pending = count(array_filter($recs, fn($r) => $r['kind'] === 'store'));
        $review = count(array_filter($recs, fn($r) => $r['submitted_at'] && !$r['done_at']));
        $returned = count(array_filter($recs, fn($r) => $r['feedback'] && !$r['submitted_at'] && !$r['done_at']));
        $requiresReview =
            (bool) $task['needs_review'] &&
            array_filter(
                $recs,
                fn($r) => $r['kind'] === 'store' ||
                    ($r['member_id'] && (int) $task['author'] !== (int) $r['member_id']),
            );
        $mine = array_filter(
            $recs,
            fn($r) => $r['kind'] === 'person' && (int) $r['member_id'] === $this->s->memberId,
        );
        $status = match (true) {
            $task['cancelled_at'] > 0 => 'cancelled',
            $done === count($recs) => 'done',
            $pending > 0 => 'delegate',
            $returned > 0 => 'returned',
            $review > 0 => 'review',
            $task['due_at'] < time() => 'late',
            $opened > 0 => 'opened',
            default => 'pending',
        };
        return [
            'id' => (int) $task['id'],
            'title' => $task['title'],
            'brief' => $task['brief'],
            'platform' => $task['platform'],
            'due' => (int) $task['due_at'],
            'source' => $task['store_id'] ? '门店分配' : '品牌总部分配',
            'status' => $status,
            'count' => count($recs) - $pending,
            'pending' => $pending,
            'review' => $review,
            'reviewable' => count(array_filter($recs, fn($r) => $this->canReview($r))),
            'returned' => $returned,
            'needsReview' => $requiresReview,
            'mine' => (bool) $mine,
            'toDo' => count(array_filter($mine, fn($r) => !$r['done_at'] && !$r['submitted_at'])),
            'toFix' => count(array_filter($mine, fn($r) => !$r['done_at'] && !$r['submitted_at'] && $r['feedback'])),
            'storeCount' => count(array_unique(array_column($recs, 'store_id'))),
            'done' => $done,
            'read' => $opened,
            'assetIds' => $task['cancelled_at'] ? [] : $assetIds,
            'canCancel' =>
                !$task['cancelled_at'] &&
                ($this->s->role === 'brand' ||
                    ($this->s->role === 'manager' && (int) $task['author'] === $this->s->memberId)),
        ];
    }

    private function listing(array $v): array
    {
        $q = $this->query();
        $term = Problem::text($v, 'search', 60, '关键词', false);
        $store = $v['store'] ?? 0;
        if ($store !== 0 && $store !== '0') {
            $store = Problem::id($store, 'store');
            $this->s->store($store);
            $selected = $this->recipients()->where('store_id', $store)->field('task_id')->buildSql();
            $q->whereIn('id', Db::raw($selected));
        }
        if ($term !== '') {
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $q->where(function ($where) use ($like) {
                $where->whereLike('title', $like)->whereOr('brief', 'like', $like);
            });
        }
        $week = Problem::text($v, 'week', 10, '周起始日', false);
        $month = Problem::text($v, 'month', 7, '月份', false);
        $days = [];
        $zone = new \DateTimeZone('Asia/Shanghai');
        if ($week !== '' || $month !== '') {
            $byMonth = $month !== '';
            $key = $byMonth ? $month . '-01' : $week;
            $base = \DateTimeImmutable::createFromFormat('!Y-m-d', $key, $zone);
            $field = $byMonth ? 'month' : 'week';
            Problem::need($base && $base->format('Y-m-d') === $key,
                $byMonth ? '请选择有效的月份' : '请选择有效的周起始日', $field);
            $from = $base->getTimestamp();
            $to = $base->modify($byMonth ? '+1 month' : '+7 days')->getTimestamp();
            // 周视图与月历只统计当前身份、门店、关键词范围内的有效任务。翻月只取按日汇总。
            $buckets = (clone $q)
                ->where('cancelled_at', 0)
                ->whereBetween('due_at', [$from, $to - 1])
                ->fieldRaw("FLOOR((due_at - $from) / 86400) AS day_index, COUNT(*) AS hits")
                ->group('day_index')
                ->select();
            foreach ($buckets as $bucket) {
                $key = $base->modify('+' . (int) $bucket['day_index'] . ' day')->format('Y-m-d');
                $days[$key] = (int) $bucket['hits'];
            }
            if ($byMonth) {
                return ['month' => $month, 'days' => $days];
            }
        }
        $date = Problem::text($v, 'date', 10, '日期', false);
        if ($date !== '') {
            $base = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
            Problem::need($base && $base->format('Y-m-d') === $date, '日期格式无效');
            $start = $base->getTimestamp();
            $q->whereBetween('due_at', [$start, $start + 86399])->order('due_at asc,id asc');
        } elseif (in_array($v['filter'] ?? '', ['open', 'done', 'review'], true)) {
            $filter = $v['filter'];
            $method = $filter === 'done' ? 'whereNotIn' : 'whereIn';
            $q->where('cancelled_at', 0)
                ->$method('id', function ($sub) use ($filter) {
                    $sub->name('mobile_recipient')->field('task_id')->where($this->s->bound)->where('done_at', 0);
                    if ($filter === 'review') {
                        $sub->where('submitted_at', '>', 0);
                    }
                    if ($filter === 'open') {
                        $this->actionable($sub);
                    }
                    if ($this->s->storeId) {
                        $sub->where('store_id', $this->s->storeId);
                    }
                    if ($this->s->role === 'employee') {
                        $sub->where('member_id', $this->s->memberId);
                    }
                })
                ->order($filter === 'done' ? 'due_at desc,id desc' : 'due_at asc,id asc');
        } else {
            $q->order('id desc');
        }
        $page = max(1, (int) ($v['page'] ?? 1));
        $total = (clone $q)->count();
        $rows = $q->page($page, 40)->select()->toArray();
        $ids = array_column($rows, 'id') ?: [0];
        $rec = [];
        $images = [];
        foreach ($this->recipients()->whereIn('task_id', $ids)->select() as $r) {
            $rec[$r['task_id']][] = $r;
        }
        foreach (Db::name('mobile_attachment')->whereIn('task_id', $ids)->select() as $a) {
            $images[$a['task_id']][] = (int) $a['asset_id'];
        }
        $list = [];
        $files = $images
            ? $this->s
                ->rows('asset')
                ->whereNull('deleted_at')
                ->whereLike('file_key', '%.jpg')
                ->whereIn('id', array_merge(...array_values($images)))
                ->column('id')
            : [];
        foreach ($rows as $row) {
            $id = $row['id'];
            if (!empty($rec[$id])) {
                $item = $this->summary($row, $rec[$id], $images[$id] ?? []);
                $item['coverId'] = array_values(array_intersect($item['assetIds'], $files))[0] ?? 0;
                $list[] = $item;
            }
        }
        return ['list' => $list, 'more' => $page * 40 < $total, 'total' => $total, 'days' => (object) $days];
    }

    private function detail(int $id): array
    {
        $task = $this->query()->where('id', $id)->find();
        Problem::allow($task, '任务不存在或未分配给你');
        if (!$task['cancelled_at']) {
            $this->recipients()
                ->where(['task_id' => $id, 'member_id' => $this->s->memberId, 'kind' => 'person', 'opened_at' => 0])
                ->update(['opened_at' => time()]);
        }
        $recs = $this->recipients()->where('task_id', $id)->select()->toArray();
        Problem::allow($recs);
        $members = $this->s
            ->rows('member')
            ->whereIn('id', array_column($recs, 'member_id'))
            ->column('staff_id', 'id');
        $people = $this->s
            ->staff()
            ->whereIn('id', array_values($members) ?: [0])
            ->column('name', 'id');
        $stores = $this->s->stores()->column('name', 'id');
        $ids = array_map('intval', Db::name('mobile_attachment')->where('task_id', $id)->column('asset_id'));
        $row = $this->summary($task, $recs, $ids);
        $row['people'] = array_map(function ($r) use ($people, $members, $stores, $task) {
            $mine = $r['kind'] === 'person' && (int) $r['member_id'] === $this->s->memberId;
            $name =
                $r['kind'] === 'store'
                    ? '待分派'
                    : (!$r['member_id']
                        ? '品牌负责人'
                        : $people[$members[$r['member_id']] ?? 0] ?? '原员工');
            return [
                'name' => $name,
                'store' => $stores[$r['store_id']] ?? '原门店',
                'id' => (int) $r['id'],
                'staffId' => $this->s->role === 'employee' ? 0 : (int) ($members[$r['member_id']] ?? 0),
                'storeId' => (int) $r['store_id'],
                'requiresReview' =>
                    (bool) $task['needs_review'] &&
                    (bool) $r['member_id'] &&
                    (int) $task['author'] !== (int) $r['member_id'],
                'kind' => $r['kind'],
                'mine' => $mine,
                'feedback' => $r['feedback'],
                'submitted' => (int) $r['submitted_at'],
                'attempts' => (int) $r['attempts'],
                'canReview' => $this->canReview($r),
                'canMove' =>
                    $this->s->role !== 'employee' &&
                    ($r['kind'] === 'store' ||
                        $this->s->role === 'brand' ||
                        $mine ||
                        ($r['member_id'] && !in_array((int) $r['member_id'], $this->managerIds(), true))),
                'opened' => (int) $r['opened_at'],
                'done' => (int) $r['done_at'],
                'report' => $r['report'],
            ];
        }, $recs);
        $library = new Library($this->s);
        $row['history'] = [];
        $proofs = $this->s->rows('receipt')->where('task_id', $id);
        if ($this->s->storeId) {
            $proofs->where('store_id', $this->s->storeId);
        }
        if ($this->s->role === 'employee') {
            $proofs->where('member_id', $this->s->memberId);
        }
        $participantNames = [];
        foreach ($row['people'] as $person) {
            $participantNames[$person['id']] = $person['name'];
        }
        foreach ($proofs->order('id desc')->select() as $proof) {
            $row['history'][] = [
                'id' => (int) $proof['id'],
                'recipient' => (int) $proof['recipient_id'],
                'attempt' => (int) $proof['attempt'],
                'name' => $participantNames[$proof['recipient_id']] ?? '原执行人',
                'store' => $stores[$proof['store_id']] ?? '原门店',
                'submitted' => (int) $proof['submitted_at'],
                'reviewed' => (int) $proof['reviewed_at'],
                'report' => $proof['report'],
                'decision' => $proof['decision'],
                'feedback' => $proof['feedback'],
                'proof' => $task['cancelled_at'] ? 0 : (int) $proof['asset_id'],
            ];
        }
        $row['assets'] = [];
        foreach ($row['assetIds'] as $assetId) {
            try {
                $row['assets'][] = $library->detail($assetId);
            } catch (Problem $e) {
                /* 已撤回授权 */
            }
        }
        return $row;
    }

    public static function ids(array $v, string $field, int $limit): array
    {
        $ids = $v[$field] ?? [];
        Problem::need(
            is_array($ids) && array_is_list($ids) && count($ids) <= $limit,
            '最多选择 ' . $limit . ' 项',
            $field,
        );
        return array_values(array_unique(array_map(fn($id) => Problem::id($id, $field), $ids)));
    }

    private function create(array $v): array
    {
        $s = $this->s;
        $s->managers();
        $key = Problem::requestKey($v);
        $title = Problem::text($v, 'title', 80, '任务标题');
        $brief = Problem::text($v, 'brief', 1500, '任务要求');
        $platform = Problem::text($v, 'platform', 24, '平台');
        Problem::need(
            in_array($platform, ['抖音', '小红书', '快手', '朋友圈', '门店执行'], true),
            '请选择发布平台',
            'platform',
        );
        $due = (int) ($v['due'] ?? 0);
        Problem::need($due >= time() - 31536000 && $due <= time() + 2 * 31536000, '请选择两年内的任务时间', 'due');
        $assets = self::ids($v, 'assets', 9);
        $request = [
            $title,
            $brief,
            $platform,
            $due,
            $assets,
            $v['self'] ?? false,
            $v['selfStore'] ?? 0,
            $v['review'] ?? false,
            self::ids($v, 'staff', 50),
            self::ids($v, 'stores', 50),
        ];
        return $s->once('task', $key, $request, function () use (
            $s,
            $v,
            $title,
            $brief,
            $platform,
            $due,
            $key,
            $assets,
        ) {
            $old = $s
                ->rows('task')
                ->where(['author' => $s->memberId, 'request_key' => $key])
                ->lock(true)
                ->find();
            if ($old) {
                Problem::need($old['title'] === $title && $old['brief'] === $brief, '该次操作已完成，请重新创建');
                return ['id' => (int) $old['id']];
            }
            // 只在首次提交校验。超时后重试已有任务，仍应返回原来的任务编号。
            Problem::need($due > time(), '请选择未来的截止时间', 'due');
            $members = (new Dispatch($s))->targets($v);
            $lib = new Library($s);
            sort($assets);
            foreach ($assets as $aid) {
                $asset = $lib->detail($aid, true);
                Problem::allow($asset['visibility'] !== 'reference', '请先将原素材另存为草稿，再作为任务附件');
                if (isset($v['assetVersions'])) {
                    Problem::need(
                        is_array($v['assetVersions']) &&
                            (int) ($v['assetVersions'][$aid] ?? 0) === $asset['revision'],
                        '「' . mb_substr($asset['title'], 0, 20) . '」已修改，请移除后重新选择素材',
                        'assets',
                    );
                }
                Problem::allow(
                    $asset['mine'] ||
                        $asset['visibility'] === 'brand' ||
                        ($asset['visibility'] === 'store' && $s->storeId),
                    '不可转发他人的私人素材或其他门店素材',
                );
            }
            $id = (int) Db::name('mobile_task')->insertGetId(
                $s->bound + [
                    'author' => $s->memberId,
                    'store_id' => $s->storeId,
                    'title' => $title,
                    'brief' => $brief,
                    'platform' => $platform,
                    'due_at' => $due,
                    'needs_review' => (int) (($v['review'] ?? false) === true),
                    'created_at' => time(),
                    'request_key' => $key,
                ],
            );
            foreach ($members as $m) {
                Db::name('mobile_recipient')->insert($s->bound + ['task_id' => $id] + $m);
            }
            foreach ($assets as $aid) {
                Db::name('mobile_attachment')->insert(['task_id' => $id, 'asset_id' => $aid]);
            }
            $s->audit('task.create', $id);
            return ['id' => $id];
        });
    }

    private function update(string $op, array $v): array
    {
        $id = Problem::id($v['id'] ?? null);
        return Db::transaction(function () use ($op, $v, $id) {
            $task = $this->query()->where('id', $id)->lock(true)->find();
            Problem::allow($task);
            Problem::need(!$task['cancelled_at'], '任务已撤销');
            if ($op === 'finish') {
                $q = $this->recipients()->where([
                    'task_id' => $id,
                    'member_id' => $this->s->memberId,
                    'kind' => 'person',
                ]);
                if (!empty($v['recipient'])) {
                    $q->where('id', Problem::id($v['recipient']));
                }
                $target = (clone $q)->lock(true)->find();
                Problem::allow($target);
                if (empty($v['recipient'])) {
                    Problem::need((clone $q)->count() === 1, '请指定执行门店');
                }
                if ($target['done_at'] || $target['submitted_at']) {
                    $last = $this->s
                        ->rows('receipt')
                        ->where(['recipient_id' => $target['id'], 'attempt' => $target['attempts']])
                        ->find();
                    Problem::need(
                        $last &&
                            (int) $last['asset_id'] === (int) ($v['proof'] ?? 0) &&
                            $last['report'] === Problem::text($v, 'report', 500, '完成说明', false),
                        '回执已提交，内容有变化，请刷新后查看',
                    );
                    return ['ok' => true, 'replay' => true];
                }
                $review =
                    $task['needs_review'] &&
                    $this->s->role !== 'brand' &&
                    (int) $task['author'] !== $this->s->memberId;
                $report = Problem::text($v, 'report', 500, '完成说明', $review);
                $assetId = empty($v['proof']) ? 0 : Problem::id($v['proof']);
                if ($assetId) {
                    $asset = (new Library($this->s))->detail($assetId, true);
                    Problem::allow($asset['mine'], '只能提交本人创建的内容作为回执');
                    if (isset($v['proofRevision'])) {
                        Problem::need(
                            (int) $v['proofRevision'] === $asset['revision'],
                            '这份凭证已有新版本，请移除后重新选择附件',
                            'proof',
                        );
                    }
                }
                if (isset($v['attempts'])) {
                    Problem::need((int) $v['attempts'] === (int) $target['attempts'], '当前回执已更新，请刷新后重试');
                }
                Db::name('mobile_receipt')->insert(
                    $this->s->bound + [
                        'task_id' => $id,
                        'recipient_id' => $target['id'],
                        'member_id' => $this->s->memberId,
                        'store_id' => $target['store_id'],
                        'attempt' => $target['attempts'] + 1,
                        'report' => $report,
                        'asset_id' => $assetId,
                        'submitted_at' => time(),
                        'decision' => $review ? 'submitted' : 'completed',
                    ],
                );
                $q->where('id', $target['id'])->update([
                    'done_at' => $review ? 0 : time(),
                    'submitted_at' => time(),
                    'opened_at' => $target['opened_at'] ?: time(),
                    'report' => $report,
                    'attempts' => $target['attempts'] + 1,
                    'feedback' => '',
                ]);
                $this->s->audit('task.finish', $id);
            } elseif (in_array($op, ['review', 'delegate'], true)) {
                (new Dispatch($this->s))->apply($op, $task, $v);
            } else {
                $this->s->managers();
                Problem::allow($this->s->role === 'brand' || $this->s->memberId === (int) $task['author']);
                $this->s
                    ->rows('task')
                    ->where('id', $id)
                    ->update(['cancelled_at' => time()]);
                $this->s->audit('task.cancel', $id);
            }
            return ['ok' => true];
        });
    }
}
