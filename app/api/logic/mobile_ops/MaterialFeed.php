<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\db\Query;

/**
 * 用已有的权限查询合并内容时间线。每类最多取一页索引，排序后只读取入选记录。
 * 游标是上一条的时间、来源和原始编号。每次都重新校验可见范围，不能用游标改变权限。
 */
final class MaterialFeed
{
    private const PAGE = 18;
    private const SOURCES = [
        'product' => 'product', 'role' => 'role', 'project' => 'project',
        'portrait' => 'portrait', 'talking' => 'talking',
        'image' => 'photo', 'video' => 'video', 'text' => 'copy',
    ];
    private const TYPES = ['image', 'video', 'text', 'script', 'poster', 'seed'];
    private Library $library;
    private PcLibrary $originals;

    public function __construct(private Scope $s)
    {
        $this->library = new Library($s);
        $this->originals = new PcLibrary($s);
    }

    public function read(array $input): array
    {
        Problem::allow($this->s->role === 'brand', '仅品牌账号可读取全部内容');
        $type = Problem::text($input, 'type', 16, '内容类型', false);
        $term = Problem::text($input, 'search', 60, '关键词', false);
        $cursor = Problem::text($input, 'cursor', 64, '列表位置', false);
        $pick = ($input['pick'] ?? false) === true;
        $sources = $this->sources($type, $pick);
        $after = [];
        if ($cursor !== '') {
            Problem::need(preg_match('/^(\d{1,12})\.([a-z]{2,16})\.([1-9]\d{0,15})$/D', $cursor, $m)
                && in_array($m[2], $sources, true), '列表已变化，请刷新后重试');
            $after = [(int)$m[1], $m[2], (int)$m[3]];
        }
        $indices = [];
        $missing = [];
        foreach ($sources as $source) {
            try {
                $q = $source === 'entry' ? $this->library->materials($type, $term, $pick)
                    : $this->originals->materials($source, $term);
                array_push($indices, ...$this->batch($q, $source, $after));
            } catch (Problem $problem) {
                throw $problem;
            } catch (\Throwable $e) {
                // 未安装某个可选模块时，其余已授权素材仍可用。
                if (count($sources) === 1 || $source === 'entry') {
                    throw $e;
                }
                $missing[] = $source;
            }
        }
        usort($indices, fn($a, $b) => ($b['time'] <=> $a['time'])
            ?: strcmp($a['source'], $b['source']) ?: ($b['id'] <=> $a['id']));
        $page = array_slice($indices, 0, self::PAGE);
        $groups = [];
        foreach ($page as $item) {
            $groups[$item['source']][] = $item['id'];
        }
        $byId = [];
        foreach ($groups as $source => $ids) {
            $rows = $source === 'entry' ? $this->library->materialDetails($ids, $term)
                : $this->originals->materialDetails($source, $ids, $term);
            foreach ($rows as $row) {
                $byId[$source . '.' . $row['id']] = $row;
            }
        }
        $list = [];
        foreach ($page as $index) {
            $key = $index['source'] . '.' . $index['id'];
            if (isset($byId[$key])) {
                $list[] = ['key' => $key, 'source' => $index['source'], 'item' => $byId[$key]];
            }
        }
        $last = end($page);
        $more = count($indices) > self::PAGE;
        return ['list' => $list, 'more' => $more, 'missing' => $missing,
            'cursor' => $more ? $last['time'] . '.' . $last['source'] . '.' . $last['id'] : ''];
    }

    private function sources(string $type, bool $pick): array
    {
        if ($type === '') {
            return ['entry', ...array_values(self::SOURCES)];
        }
        $sources = in_array($type, self::TYPES, true) ? ['entry'] : [];
        if (isset(self::SOURCES[$type])) {
            $sources[] = self::SOURCES[$type];
        }
        if ($type === 'video' && !$pick) {
            $sources[] = 'talking';
        }
        if ($type === 'script') {
            $sources[] = 'project';
        }
        Problem::need($sources, '请选择内容类型');
        return $sources;
    }

    private function batch(Query $q, string $source, array $after): array
    {
        $date = $source === 'entry' ? 'updated_at' : 'update_time';
        // 早期上传记录可以没有更新时间。统一排入时间 0，确保 0 与 NULL 在分页时顺序一致。
        if ($source === 'photo' || $source === 'video') {
            $date = 'COALESCE(update_time, 0)';
        }
        if ($after) {
            [$time, $kind, $id] = $after;
            if ($source === $kind) {
                $q->whereRaw("($date < ? OR ($date = ? AND id < ?))", [$time, $time, $id]);
            } else {
                $operator = strcmp($source, $kind) > 0 ? '<=' : '<';
                $q->whereRaw("$date $operator ?", [$time]);
            }
        }
        $rows = $q->fieldRaw("id, $date AS feed_order")->order('feed_order desc,id desc')
            ->limit(self::PAGE + 1)->select()->toArray();
        return array_map(fn($row) => [
            'source' => $source, 'time' => (int)$row['feed_order'], 'id' => (int)$row['id'],
        ], $rows);
    }
}
