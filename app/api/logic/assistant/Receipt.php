<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\{Problem, Scope, Tasks};

/** 只提交本人明确填写的完成说明，照片、附件和管理人员验收仍在任务详情操作。 */
final class Receipt
{
    public static function prepare(Scope $s, string $text): ?array
    {
        if (!preg_match('/^(?:请|帮我|请帮我|我要|我想)*(?:提交|填写|交|补交)(?:一个|一份)?(?:任务)?(?:文字)?回执\s*(?:[「“"]([^」”"]+)[」”"]|[#＃]\s*(\d{1,15}))?\s*(?:[：:]\s*(.*))?$/us', $text, $m)
            && !preg_match('/^(?:给|为)(?:任务)?(?:[「“"]([^」”"]+)[」”"]|[#＃]\s*(\d{1,15}))\s*提交(?:任务)?回执\s*(?:[：:]\s*(.*))?$/us', $text, $m)) {
            return null;
        }
        $title = trim($m[1] ?? '');
        $id = (int)($m[2] ?? 0);
        $report = trim($m[3] ?? '');
        Problem::need(mb_strlen($report) <= 500, '完成说明最多 500 字', 'text');
        $all = self::mine($s);
        $query = $s->rows('task')->where('cancelled_at', 0)->whereIn('id', \think\facade\Db::raw($all->field('task_id')->buildSql()));
        if ($id) {
            $query->where('id', $id);
        } elseif ($title !== '') {
            $query->where('title', $title);
        }
        $matches = $query->order('due_at asc,id desc')->limit(6)->select()->toArray();
        if (!$matches) {
            return ['text' => '没有找到分配给你、仍可提交回执的这项任务。请在任务列表核对名称和状态。',
                'links' => [Guides::link('tasks', '查看待处理任务')]];
        }
        if (count($matches) !== 1 || (!$id && $title === '')) {
            $options = $receipts = [];
            foreach ($matches as $task) {
                $command = '提交回执 #' . $task['id'] . ($report !== '' ? '：' . $report : '');
                $options[] = $command;
                $due = (new \DateTimeImmutable('@' . $task['due_at']))->setTimezone(new \DateTimeZone('Asia/Shanghai'));
                $receipts[] = [
                    'id' => (int)$task['id'], 'title' => $task['title'], 'when' => $due->format('m月d日 H:i'),
                ];
            }
            return [
                'text' => '选择要提交回执的任务',
                'rows' => array_map(fn($task) => '#' . $task['id'] . ' · ' . $task['title'], $matches),
                'suggestions' => $options, 'receipts' => $receipts,
                'links' => [Guides::link('tasks', '打开完整任务列表')],
            ];
        }
        $task = $matches[0];
        $id = (int)$task['id'];
        $people = self::mine($s)->where('task_id', $id)->limit(2)->select()->toArray();
        if (count($people) !== 1) {
            return ['text' => '该任务有多个执行门店，请到详情选择门店并提交回执。',
                'links' => [Guides::link('task', '打开任务', $id)]];
        }
        $recipient = $people[0];
        $review = (bool)$task['needs_review'] && $s->role !== 'brand' && (int)$task['author'] !== $s->memberId;
        $slot = ['type' => 'body', 'prefix' => '提交回执 #' . $id . '：'];
        $rows = ['任务 #' . $id . ' · ' . $task['title']];
        if ($recipient['feedback'] !== '') {
            $rows[] = '上次反馈 · ' . $recipient['feedback'];
        }
        if ($report === '') {
            return ['text' => '请回复真实完成情况。要附图片或作品，请从任务详情提交。', 'rows' => $rows,
                'links' => [Guides::link('task', '打开任务详情', $id)], '_slot' => $slot, 'example' => $slot['prefix']];
        }
        return ['text' => '提交本人的文字回执', 'detail' => $report, 'rows' => $rows, 'topic' => 'return',
            'note' => '不附加文件。' . ($review ? '提交后等待上级验收。' : '提交后本项任务标记为完成。'),
            'confirm' => '确认提交回执', '_slot' => $slot,
            '_plan' => ['kind' => 'finish', 'id' => $id, 'title' => $task['title'], 'report' => $report,
                'recipient' => (int)$recipient['id'], 'attempts' => (int)$recipient['attempts'], 'review' => $review]];
    }

    private static function mine(Scope $s)
    {
        $q = $s->rows('recipient')->where(['member_id' => $s->memberId, 'kind' => 'person', 'done_at' => 0, 'submitted_at' => 0]);
        return $s->storeId ? $q->where('store_id', $s->storeId) : $q;
    }

    public static function save(Scope $s, array $plan): array
    {
        $task = $s->rows('task')->where('id', $plan['id'])->lock(true)->find();
        $recipient = self::mine($s)->where(['task_id' => $plan['id'], 'id' => $plan['recipient']])->lock(true)->find();
        Problem::need($task && !$task['cancelled_at'] && $task['title'] === $plan['title']
            && $recipient && (int)$recipient['attempts'] === $plan['attempts'],
            '任务已变更，请在任务列表核对回执状态', '', 409);
        (new Tasks($s))->run('finish', ['id' => $plan['id'], 'recipient' => $plan['recipient'], 'report' => $plan['report']]);
        $receipt = $s->rows('receipt')->where(['member_id' => $s->memberId, 'recipient_id' => $plan['recipient'],
            'task_id' => $plan['id'], 'attempt' => $plan['attempts'] + 1])->find();
        Problem::need($receipt && $receipt['report'] === $plan['report'] &&
            $receipt['decision'] === ($plan['review'] ? 'submitted' : 'completed'), '回执结果与预览不符，请重新核对');
        return ['target' => (int)$receipt['id'], 'answer' => [
            'text' => '「' . $plan['title'] . '」已提交文字回执，' . ($plan['review'] ? '等待验收。' : '任务已完成。'),
            'links' => [Guides::link('task', '查看回执', $plan['id'])],
        ]];
    }
}
