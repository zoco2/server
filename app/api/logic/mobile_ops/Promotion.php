<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\db\Query;
use think\facade\Db;

/**
 * 品牌本人只读。直接读取本地结果，避免业务服务在查询时顺带轮询、补偿或变更状态。
 * 能力依赖与站点分表规则和 PC 生成、诊断、计划服务保持一致。
 */
final class Promotion
{
    private const SIZE = 12;
    private const SOURCE = [
        'articles' => 'geo_article',
        'orders' => 'geo_order',
        'geo' => 'geo_diag_batch',
        'plans' => 'user_task_plan',
    ];
    private const FIELDS = [
        'articles' => 'title,digest',
        'orders' => 'title,media_name,order_no,finish_time',
        'geo' => 'title,question_count,completed_count,failed_count,unit_count,mention_rate,coverage_rate,citation_rate,finish_time',
        'plans' => 'name,start_at,end_at,schedule_type,interval_seconds,next_run_at',
    ];
    private const SEARCH = [
        'articles' => 'title|digest',
        'orders' => 'title|media_name|order_no',
    ];
    private const PLAN_DATA = "IF(JSON_VALID(job_config),job_config,'{}')";

    public function __construct(private readonly Scope $s)
    {
    }

    public function read(array $v): array
    {
        $s = $this->s;
        Problem::allow($s->role === 'brand' && !$s->memberId && !$s->staffId && !$s->storeId
            && $s->tenant > 0 && $s->user > 0 && $s->brand > 0, '仅品牌账号可以查看营销记录');
        Problem::allow($s->merchant('brand')->where('id', $s->brand)->value('id'), '当前品牌不可用');
        $tabs = $this->tabs();
        if (($v['probe'] ?? false) === true) {
            return ['tabs' => $tabs];
        }

        $kind = $v['kind'] ?? ($tabs[0] ?? '');
        if (!$tabs && !$kind && !array_key_exists('id', $v)) {
            return ['tabs' => [], 'kind' => '', 'page' => 1, 'total' => 0, 'more' => false, 'list' => []];
        }
        Problem::need(in_array($kind, $tabs, true), '该类营销记录暂不可用', 'kind');
        $page = Problem::id($v['page'] ?? 1, 'page');
        Problem::need($page <= 10000, '请缩小搜索范围', 'page');
        $context = compact('tabs', 'kind', 'page');
        if (array_key_exists('id', $v)) {
            return $context + $this->detail($kind, Problem::id($v['id']), $page);
        }
        $q = $this->records($kind);
        $search = Problem::text($v, 'search', 60, '关键词', false);
        if ($search !== '') {
            $this->search($q, $kind, '%' . addcslashes($search, '\\%_') . '%');
        }
        $total = (clone $q)->count();
        $rows = $this->project($q, $kind, false)->order('create_time desc,id desc')->page($page, self::SIZE)->select()->toArray();
        $list = array_map(static fn(array $r) => PromotionRecord::item($kind, $r), $rows);
        return $context + ['total' => $total, 'more' => $page * self::SIZE < $total, 'list' => $list];
    }

    private function search(Query $q, string $kind, string $like): void
    {
        if ($kind === 'plans') {
            $question = "JSON_EXTRACT(" . self::PLAN_DATA . ",'$.question')";
            $q->whereRaw("(name LIKE ? OR (JSON_TYPE($question)='STRING' AND JSON_UNQUOTE($question) LIKE ?))", [$like, $like]);
        } elseif ($kind === 'geo') {
            $runs = $this->table('geo_diag_run')->getTable();
            $q->alias('b')->whereRaw("(b.title LIKE ? OR EXISTS (
                SELECT 1 FROM `$runs` r WHERE r.tenant_id=b.tenant_id AND r.user_id=b.user_id
                AND r.batch_id=b.id AND r.prompt LIKE ?
            ))", [$like, $like]);
        } else {
            $q->whereLike(self::SEARCH[$kind], $like);
        }
    }

    private function table(string $name): Query
    {
        // 生成任务和定时任务由 PC 服务直接使用 Db::name，其余使用站点模型分表。
        $shared = in_array($name, ['geo_article_generation', 'user_task_plan', 'user_task_run'], true);
        return Db::name($shared ? $name : Scope::table($this->s->tenant, $name));
    }

    private function supports(string $table, string $fields): bool
    {
        $q = $this->table($table);
        try {
            $columns = $q->getTableFields();
        } catch (\Throwable $e) {
            // 旧站点可能没有完整模块，连接故障则保留真实失败态。
            if (str_contains($e->getMessage(), '42S02') || str_contains($e->getMessage(), '1146')) {
                return false;
            }
            throw $e;
        }
        return !array_diff(explode(',', 'id,tenant_id,user_id,' . $fields), $columns);
    }

    private function tabs(): array
    {
        $available = [];
        $required = 'status,create_time,update_time,';
        $has = fn(string $k, string $extra) => $this->supports(self::SOURCE[$k], $required . self::FIELDS[$k] . ',' . $extra);
        if ($has('articles', 'content,source,delete_time') &&
            $this->supports('geo_article_generation', 'brand_id,status,article_ids')) {
            $available[] = 'articles';
            if ($has('orders', 'article_id')) {
                $available[] = 'orders';
            }
        }
        if ($has('geo', 'merchant_brand_id') && $this->supports('geo_diag_run', 'batch_id,prompt,batch_item_index,status')) {
            $available[] = 'geo';
        }
        if ($has('plans', 'job_type,job_config')
            && $this->supports('user_task_run', 'plan_id,job_type,job_config,scheduled_at,status,started_at,finished_at')) {
            $available[] = 'plans';
        }
        return $available;
    }

    private function records(string $kind): Query
    {
        $q = $this->table(self::SOURCE[$kind])->where($this->s->owner);
        return match ($kind) {
            'articles' => $this->articles($q),
            'orders' => $q->whereRaw('article_id IN ' . $this->records('articles')->field('a.id')->buildSql()),
            'geo' => $q->where('merchant_brand_id', $this->s->brand),
            'plans' => $this->plans($q)->whereIn('status', ['enabled', 'paused', 'finished']),
        };
    }

    private function articles(Query $q): Query
    {
        // 稿件本身没有 brand_id。只认生成任务记录的数字 ID 数组，关联到多个品牌时一律不展示。
        $ids = "IF(JSON_VALID(g.article_ids),g.article_ids,'[]')";
        $matches = "JSON_CONTAINS($ids,CAST(a.id AS CHAR))";
        $generations = $this->table('geo_article_generation')->alias('g')->where($this->s->owner)->field('g.id');
        $mine = (clone $generations)->where('brand_id', $this->s->brand)->where('status', 'completed')
            ->whereRaw("JSON_TYPE($ids)='ARRAY' AND SUBSTRING(TRIM(g.article_ids),2,CHAR_LENGTH(TRIM(g.article_ids))-2) NOT REGEXP '[^0-9,[:space:]]'")
            ->whereRaw($matches)->buildSql();
        $conflict = $generations->where('brand_id', '<>', $this->s->brand)
            ->whereRaw("($matches OR JSON_CONTAINS($ids,JSON_QUOTE(CAST(a.id AS CHAR))))")->buildSql();
        return $q->alias('a')->where('source', 'ai')->whereNull('delete_time')
            ->whereRaw("EXISTS $mine AND NOT EXISTS $conflict");
    }

    private function plans(Query $q): Query
    {
        $brand = "JSON_EXTRACT(" . self::PLAN_DATA . ",'$.brand_id')";
        return $q->where('job_type', 'geo_ranking')
            ->whereRaw("JSON_TYPE($brand)='INTEGER' AND JSON_UNQUOTE($brand)=?", [(string) $this->s->brand]);
    }

    private function project(Query $q, string $kind, bool $detail): Query
    {
        $fields = 'id,status,create_time,update_time,' . self::FIELDS[$kind];
        if ($kind === 'articles' && $detail) {
            $fields .= ',LEFT(content,' . (PromotionRecord::BODY_LIMIT + 1) . ') AS body';
        }
        if ($kind === 'orders' && $detail) {
            $fields .= ',article_id';
        }
        if ($kind === 'plans') {
            $data = self::PLAN_DATA;
            $fields .= ",JSON_UNQUOTE(JSON_EXTRACT($data,'$.target_mention_rate')) AS target";
            if ($detail) {
                $fields .= ",LEFT(JSON_UNQUOTE(JSON_EXTRACT($data,'$.question')),2000) AS question";
            }
        }
        return $q->fieldRaw($fields);
    }

    private function detail(string $kind, int $id, int $page): array
    {
        $row = $this->project($this->records($kind)->where('id', $id), $kind, true)->find();
        Problem::need($row, '记录不存在或已移除', 'id', 404);
        $detail = PromotionRecord::item($kind, $row);
        $history = match ($kind) {
            'geo' => $this->questions($id, $page),
            'plans' => $this->executions($id, $page),
            default => ['list' => [], 'more' => false, 'total' => 0],
        };
        return ['detail' => $detail] + $history;
    }

    private function questions(int $id, int $page): array
    {
        $q = $this->table('geo_diag_run')->where($this->s->owner)->where('batch_id', $id);
        $total = (clone $q)->count();
        $rows = $q->field('id,prompt,status')->order('batch_item_index,id')->page($page, self::SIZE)->select()->toArray();
        $byRun = [];
        if ($rows && $this->supports('geo_diag_sample', 'batch_id,run_id,status,brand_mentioned,local_mentioned')) {
            $samples = $this->table('geo_diag_sample')->where($this->s->owner)->where('batch_id', $id)
                ->whereIn('run_id', array_column($rows, 'id'))->where('status', 'completed')
                ->fieldRaw('run_id,COUNT(*) AS samples,SUM(IF(brand_mentioned=1 OR local_mentioned=1,1,0)) AS mentions')
                ->group('run_id')->select();
            foreach ($samples as $sample) {
                $byRun[$sample['run_id']] = $sample;
            }
        }
        $list = array_map(static fn(array $r) => PromotionRecord::question($r, $byRun[$r['id']] ?? null), $rows);
        return ['total' => $total, 'more' => $page * self::SIZE < $total, 'list' => $list];
    }

    private function executions(int $id, int $page): array
    {
        // 每次执行还有独立的配置快照，即使关联计划匹配也必须重新核对所属品牌。
        $q = $this->plans($this->table('user_task_run')->where($this->s->owner))->where('plan_id', $id);
        $total = (clone $q)->count();
        $rows = $q->field('id,scheduled_at,status,started_at,finished_at')->order('scheduled_at desc,id desc')
            ->page($page, self::SIZE)->select()->toArray();
        return ['total' => $total, 'more' => $page * self::SIZE < $total,
            'list' => array_map([PromotionRecord::class, 'execution'], $rows)];
    }
}
