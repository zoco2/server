<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\{MovieProjects, Problem, Scope, Tasks};
use app\common\enum\FileEnum;
use app\common\model\geo\GeoOrder;
use app\common\model\merchant\MerchantBrand;
use app\common\service\user_task\UserTaskPlanService;
use think\facade\Db;

/** 只选取用于显示的字段，结果不进入模型上下文。 */
final class Overview
{
    public function __construct(private Actor $actor) {}

    public function read(string $topic, string $question): ?array
    {
        $s = $this->actor->mobile;
        if ($s) {
            return match ($topic) {
                'tasks', 'return', 'review', 'assign' => $this->tasks($s, $question),
                'movies' => $this->movies($s),
                'draft', 'library' => $this->drafts($s),
                'stores', 'team' => $this->stores($s),
                'brandInfo' => $this->brands($s),
                default => null,
            };
        }
        return match ($topic) {
            'billing' => $this->credits(),
            'brand', 'geo', 'knowledge' => $this->brands(),
            'geoRecords' => $this->geo(),
            'orders', 'media' => $this->orders(),
            'plans' => $this->plans(),
            'store' => $this->stores(),
            'publish' => $this->publish(),
            'copyItems', 'topicItems' => $this->textItems($topic),
            'works', 'copy', 'topic' => $this->groups($topic),
            'drama', 'dramaRecords' => $this->drama(),
            'avatar' => $this->avatar(),
            'materials', 'clip', 'editing' => $this->materials(),
            default => null,
        };
    }

    private function summary(string $topic, string $text, array $lines, string $label): array
    {
        return ['topic' => $topic, 'text' => $text, 'rows' => $lines, 'links' => [Guides::link($topic, $label)]];
    }

    private function credits(): array
    {
        $balance = $this->actor->account()->value('user_money');
        Problem::need(is_numeric($balance), '暂时无法读取算力余额，请稍后再试');
        return $this->summary('billing', '当前可用算力 ' . (float)$balance . ' 点', [], '查看使用记录');
    }

    private function brands(?Scope $s = null): array
    {
        $q = $this->actor->merchant('brand');
        if ($s) {
            Problem::allow($s->role === 'brand');
            $q->where('id', $s->brand);
        }
        $fields = MerchantBrand::SECTION_LABELS;
        $records = $q->field(['name', ...array_keys($fields)])->order('id desc')->limit(10)->select()->toArray();
        $lines = [];
        foreach ($records as $row) {
            $missing = [];
            foreach ($fields as $key => $label) {
                if (trim((string)$row[$key]) === '') {
                    $missing[] = $label;
                }
            }
            $lines[] = $row['name'] . ' · ' . ($missing ? '待补充' . implode('、', $missing) : '四段资料均已填写');
        }
        $result = $this->summary($s ? 'brandInfo' : 'brand',
            $lines ? ($s ? '当前品牌资料检查' : '品牌资料检查（按最近创建的 10 个品牌）') : '当前账号还没有可用品牌，请先联系负责人分配品牌。',
            $lines, '完善资料');
        if (!$s && $lines) {
            $result['links'][] = Guides::link('geo', '去做 GEO 诊断');
        }
        return $result;
    }

    private function stores(?Scope $s = null): array
    {
        if ($s) {
            $s->managers();
        }
        $q = $s ? $s->stores() : $this->actor->merchant('store');
        $total = (clone $q)->count();
        $rows = $q->field('id,name')->order('id desc')->limit(8)->select()->toArray();
        $staff = $s ? $s->staff() : $this->actor->merchant('staff');
        $counts = $staff->whereIn('store_id', array_column($rows, 'id') ?: [0])
            ->group('store_id')->column('COUNT(*) AS total', 'store_id');
        $list = array_map(fn($r) => $r['name'] . ' · ' . ($counts[$r['id']] ?? 0) . ' 名员工', $rows);
        $target = !$s ? 'store' : ($s->role === 'brand' ? 'stores' : 'team');
        return $this->summary($target, "可管理 {$total} 家门店" . ($total > 8 ? '，列出最近 8 家' : ''), $list,
            $target === 'team' ? '查看员工' : '查看门店');
    }

    private function plans(): array
    {
        $result = UserTaskPlanService::lists($this->actor->tenant, $this->actor->user, 1, 6);
        $states = ['enabled' => '运行中', 'paused' => '已暂停', 'finished' => '已结束'];
        $lines = array_map(function ($item) use ($states) {
            $next = $item['next_run_at'] ? ' · 下次 ' . self::date((int)$item['next_run_at']) : '';
            return $item['name'] . ' · ' . ($states[$item['status']] ?? '请查看详情') . $next;
        }, $result['lists']);
        return $this->summary('plans', '共有 ' . $result['count'] . ' 个计划任务' . ($lines ? '（北京时间）' : ''),
            $lines, '管理计划');
    }

    private function geo(): array
    {
        $states = ['queued' => '排队中', 'running' => '进行中', 'completed' => '已完成', 'partial_failed' => '部分失败',
            'failed' => '失败', 'cancelled' => '已取消'];
        $rows = Db::name(Scope::table($this->actor->tenant, 'geo_diag_batch'))->where($this->actor->owner)
            ->field('title,status,question_count')->order('id desc')->limit(5)->select()->toArray();
        $lines = array_map(fn($r) => $r['title'] . ' · ' . $r['question_count'] . ' 题 · ' .
            ($states[$r['status']] ?? '请查看详情'), $rows);
        return $this->summary('geoRecords', $lines ? '最近的 GEO 诊断' : '还没有诊断记录', $lines, '查看诊断记录');
    }

    private function orders(): array
    {
        $rows = Db::name(Scope::table($this->actor->tenant, 'geo_order'))->where($this->actor->owner)
            ->field('title,media_name,status')->order('id desc')->limit(5)->select()->toArray();
        $lines = array_map(fn($r) => $r['title'] . ' · ' . $r['media_name'] . ' · ' .
            (GeoOrder::STATUS_TEXT[$r['status']] ?? '请查看详情'), $rows);
        return $this->summary('orders', $lines ? '最近的投稿' : '还没有投稿记录', $lines, '查看投稿记录');
    }

    private function textItems(string $topic): array
    {
        $type = $topic === 'copyItems' ? 'copy' : 'topic';
        $title = $type === 'copy' ? '文案' : '话题';
        $query = Db::name(Scope::table($this->actor->tenant, 'merchant_' . $type))->where($this->actor->owner);
        $excluded = Db::name('work_item')->where($this->actor->owner + ['type' => $type])
            ->whereNotNull('delete_time')->field('source_ref')->buildSql();
        $query->whereRaw('CONCAT(:prefix, id) NOT IN ' . $excluded, ['prefix' => 'merchant_' . $type . ':']);
        $count = (clone $query)->count();
        $names = $query->order('id desc')->limit(6)->column('name');
        return $this->summary($type, $title . '库共有 ' . $count . ' 条' . ($count > 6 ? '，列出最近 6 条' : ''),
            $names, '查看' . $title . '库');
    }

    private function groups(string $topic): array
    {
        $type = $topic === 'works' ? 'video' : $topic;
        $q = Db::name('work_group')->where($this->actor->owner + ['type' => $type])->whereNull('delete_time');
        $total = (clone $q)->count();
        $rows = $q->field('name,max_uses')->order('id desc')->limit(8)->select()->toArray();
        $lines = array_map(fn($r) => $r['name'] . ' · ' . ($r['max_uses'] ? '每条最多使用 ' . $r['max_uses'] . ' 次' : '不限次数'), $rows);
        return $this->summary($topic, '共有 ' . $total . ' 个自建' . ['video' => '成片组', 'copy' => '文案组', 'topic' => '话题组'][$type],
            $lines, '查看分组');
    }

    private function drama(): array
    {
        $count = fn(string $kind) => Db::name('minidrama_' . $kind)->where($this->actor->owner)->whereNull('delete_time')->count();
        $products = $count('product');
        $roles = $count('role');
        return $this->summary('drama', '短剧带货个人资料', [
            "商品 {$products} 个" . (!$products ? '，可先添加商品图片和卖点' : ''),
            "角色 {$roles} 个" . (!$roles ? '，按剧本需要补充角色或使用模板' : ''),
            '项目 ' . $count('project') . ' 个',
        ], '去做短剧') + ['suggestions' => ['教我制作短剧带货视频']];
    }

    private function avatar(): array
    {
        $photos = Db::name('image_human_avatar')->where($this->actor->owner + [
            'delete_time' => 0, 'source' => 'mine', 'media_type' => 'image', 'status' => 'ready',
        ])->count();
        $audio = Db::name('aigc_music_asset')->where($this->actor->owner + [
            'delete_time' => 0, 'status' => 1, 'asset_type' => 'pic_lipsync_audio',
        ])->whereNotIn('auth_status', ['rejected','failed','blocked','denied','revoked'])
            ->whereNotIn('audit_status', ['rejected','failed','blocked','denied','revoked'])->count();
        return $this->summary('avatar', '图片数字人个人素材', [
            '可用个人形象 ' . $photos . ' 个' . (!$photos ? '，先选择或上传人物照片' : ''),
            '已保存口播 ' . $audio . ' 条' . (!$audio ? '，可录音或选择文字驱动' : ''),
        ], '打开数字人视频');
    }

    private function materials(): array
    {
        $query = Db::name('tenant_file')->where(['tenant_id' => $this->actor->tenant, 'source_id' => $this->actor->user,
            'source' => FileEnum::SOURCE_USER])->whereNull('delete_time');
        $counts = $query->group('type')->column('COUNT(*) AS total', 'type');
        $lines = [];
        foreach ([FileEnum::VIDEO_TYPE => '视频', FileEnum::IMAGE_TYPE => '图片', FileEnum::AUDIO_TYPE => '音频'] as $type => $name) {
            $lines[] = $name . ' ' . ($counts[$type] ?? 0) . ' 份';
        }
        return $this->summary('materials', '当前账号上传的素材', $lines, '管理素材');
    }

    private function publish(): array
    {
        $staff = $this->actor->merchant('staff');
        $all = (clone $staff)->count();
        $bound = $staff->where('openid', '<>', '')->where('appid', '<>', '')->count();
        $groups = Db::name('work_group')->where($this->actor->owner + ['type' => 'video'])->whereNull('delete_time')->count();
        return $this->summary('publish', '员工发稿准备情况', [
            "员工档案 {$all} 人，已有微信绑定记录 {$bound} 人",
            "自建成片组 {$groups} 个，具体可用条数随任务平台、人员和使用上限变化。",
            '选择实际接收人和分组后，在任务页核对每人可分配的素材。',
        ], '检查任务分配');
    }

    private function tasks(Scope $s, string $text): array
    {
        $review = str_contains($text, '验收') && $s->role !== 'employee';
        $filter = $review ? 'review' : (str_contains($text, '已完成') ? 'done' : 'open');
        $params = ['filter' => $filter];
        $label = ['open' => '待处理', 'done' => '已完成', 'review' => '待验收'][$filter];
        $target = $review ? 'review' : ($filter === 'done' ? 'doneTasks' : 'tasks');
        if (preg_match('/今天|今日/u', $text)) {
            $params = ['date' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d')];
            $label = '今天截止的';
            $target = 'today';
        }
        $term = '';
        if (preg_match('/[「“"]([^」”"]+)[」”"]/u', $text, $m)) {
            $term = mb_substr(trim($m[1]), 0, 60);
            $params['search'] = $term;
        }
        if (preg_match('/最近|最新|全部任务/u', $text)) {
            unset($params['filter'], $params['date']);
            $label = '最近的';
            $target = 'allTasks';
        }
        $page = preg_match('/第\s*(\d{1,4})\s*页/u', $text, $n) ? max(1, (int)$n[1]) : 1;
        $params['page'] = intdiv($page - 1, 10) + 1;
        $result = (new Tasks($s))->run('tasks', $params);
        $states = ['done' => '已完成', 'pending' => '待处理', 'opened' => '已查看', 'late' => '已逾期',
            'returned' => '已退回', 'delegate' => '待分派', 'review' => '待验收', 'cancelled' => '已撤回'];
        $links = [];
        $mine = [];
        foreach (array_slice($result['list'], (($page - 1) % 10) * 4, 4) as $item) {
            if ($item['toDo'] && $item['status'] !== 'cancelled') {
                $mine[] = $item['id'];
            }
            $links[] = Guides::link('task', $item['title'] . ' · ' . ($states[$item['status']] ?? '查看详情') .
                ' · ' . self::date($item['due']), $item['id']) + [
                    'title' => $item['title'], 'state' => $states[$item['status']] ?? '查看详情',
                    'when' => self::date($item['due']),
                ];
        }
        $links[] = Guides::link($target, '打开任务列表');
        $query = '查看' . $label . '任务' . ($term !== '' ? '「' . $term . '」' : '');
        $next = [];
        if ($result['total'] > 4 * $page) {
            $next[] = $query . '第' . ($page + 1) . '页';
        }
        if ($page > 1) {
            $next[] = $query . '第' . ($page - 1) . '页';
        }
        if (!empty($mine) && Availability::flag('writes_enabled')) {
            $next[] = count($mine) === 1 ? '提交回执 #' . $mine[0] : '提交回执';
        }
        return ['text' => $label . '任务 ' . $result['total'] . ' 项' . ($result['total'] > 4 ? ' · 第 ' . $page . ' 页' : ''),
            'links' => $links, 'topic' => 'tasks', 'suggestions' => $next];
    }

    private function movies(Scope $s): array
    {
        $result = (new MovieProjects($s))->run('movieList', []);
        $states = ['draft' => '草稿', 'queued' => '排队中', 'running' => '进行中', 'waiting' => '等待结果',
            'review' => '待核对', 'ready' => '已完成', 'error' => '生成失败', 'import_error' => '保存失败'];
        $lines = array_map(fn($r) => $r['title'] . ' · ' . ($states[$r['state']] ?? '查看详情'), array_slice($result['list'], 0, 5));
        return $this->summary('movies', '我的作品 ' . $result['total'] . ' 件', $lines, '查看视频作品');
    }

    private function drafts(Scope $s): array
    {
        $q = $s->rows('asset')->where(['author' => $s->memberId, 'visibility' => 'private'])->whereNull('deleted_at');
        $total = (clone $q)->count();
        $links = [];
        foreach ($q->order('id desc')->limit(5)->column('title', 'id') as $id => $title) {
            $links[] = Guides::link('asset', $title, (int)$id);
        }
        $links[] = Guides::link('draft', '打开个人草稿');
        return ['text' => '我的个人草稿 ' . $total . ' 份', 'links' => $links, 'topic' => 'draft'];
    }

    private static function date(int $time): string
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('m月d日 H:i');
    }
}
