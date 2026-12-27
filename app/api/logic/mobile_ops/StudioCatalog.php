<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\app\smart_clip\SmartClipService;
use app\common\service\minidrama\{MiniDramaTemplates, MiniDramaPlotSkills, MiniDramaStores};
use think\facade\Cache;
use think\facade\Db;

/** 复用 PC 端的可见范围。模板按租户缓存，个人剧本、门店和角色从不放进公共缓存。 */
final class StudioCatalog
{
    public function __construct(private Scope $s) {}

    public function run(string $op, array $v): array
    {
        try {
            return match ($op) {
                'clipTemplates' => $this->clips(),
                'dramaStores' => $this->stores($v),
                'dramaGallery' => $this->gallery($v),
                'dramaTemplate' => $this->template(Problem::id($v['id'] ?? 0)),
                'dramaPlots' => $this->plots(),
                'dramaProject' => $this->project($v),
            };
        } catch (Problem $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($op === 'clipTemplates' && str_contains($e->getMessage(), '接口渠道中配置')) {
                return [
                    'list' => [],
                    'groups' => [],
                    'total' => 0,
                    'reason' => '本站尚未配置自动剪辑，可保留口播原片。',
                ];
            }
            throw new Problem(
                match ($op) {
                    'clipTemplates' => '口播剪辑模板暂时无法读取，请重试',
                    'dramaStores' => '门店场景暂不可用，可直接上传门店照片',
                    'dramaPlots' => '剧情库暂不可用，可先填写创意',
                    'dramaProject' => '项目已更新或不可用，请重新选择',
                    default => '剧本模板暂时无法读取，请重试',
                },
                '',
                503,
            );
        }
    }

    private static function url(mixed $url): string
    {
        if (!is_string($url) || strlen($url) > 4096 || !str_starts_with($url, 'https://')) {
            return '';
        }
        $parts = parse_url($url);
        return !empty($parts['host']) &&
            !isset($parts['user']) &&
            !isset($parts['pass']) &&
            filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            ? $url
            : '';
    }

    /** 上游按 sid 翻页，不能拿第一页充当全库。客户端只按当前可见范围挂载封面。 */
    public function clips(): array
    {
        $key = 'mobile:realMan:v2:' . $this->s->tenant;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        (new Identity($this->s->tenant))->throttle('clip.catalog:' . $this->s->user, 30);
        $list = $groups = $seen = [];
        $sid = '';
        do {
            $res = SmartClipService::templateLists($this->s->tenant, [
                'scene' => 'realMan',
                'pageSize' => 50,
                'sortBy' => 'desc',
                'sid' => $sid,
            ]);
            $data = $res['data'] ?? ($res['result']['data'] ?? $res);
            $rows = $data['results'] ?? ($data['lists'] ?? ($data['items'] ?? $data));
            Problem::need(is_array($rows) && array_is_list($rows), '模板库响应无效，请重试');
            $before = count($list);
            foreach ($data['groups'] ?? [] as $group) {
                if (is_string($group) && trim($group) !== '') {
                    $groups[trim($group)] = true;
                }
            }
            foreach ($rows as $r) {
                if (!is_array($r) || ($r['scene'] ?? 'realMan') !== 'realMan') {
                    continue;
                }
                $id = trim((string) ($r['id'] ?? ($r['styleId'] ?? ($r['style_id'] ?? ''))));
                if ($id === '' || strlen($id) > 128) {
                    continue;
                }
                $group = trim((string) ($r['catalogGroup'] ?? ''));
                if ($group !== '') {
                    $groups[$group] = true;
                }
                $list[$id] = [
                    'id' => $id,
                    'name' => trim((string) ($r['name'] ?? ($r['title'] ?? ''))) ?: $id,
                    'cover' => self::url($r['coverUrl'] ?? ($r['cover_url'] ?? '')),
                    'demo' => self::url($r['demoUrl'] ?? ($r['demo_url'] ?? '')),
                    'ratio' => (string) ($r['ratio'] ?? ''),
                    'group' => $group,
                ];
            }
            $sid = trim((string) ($data['sid'] ?? ''));
            if (!$rows || $sid === '') {
                break;
            }
            Problem::need(
                count($list) > $before && !isset($seen[$sid]) && count($seen) < 40,
                '模板分页已变化，请重新读取',
            );
            $seen[$sid] = true;
        } while (true);
        $result = ['list' => array_values($list), 'groups' => array_keys($groups), 'total' => count($list)];
        if ($list) {
            Cache::set($key, $result, 900);
        }
        return $result;
    }

    public function style(string $id): array
    {
        foreach ($this->run('clipTemplates', [])['list'] as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        throw new Problem('当前口播模板已下架，请更换模板');
    }

    private function stores(array $v): array
    {
        $s = $this->s;
        $term = Problem::text($v, 'search', 60, '门店名称', false);
        $page = max(1, min(10000, (int) ($v['page'] ?? 1)));
        $bound = array_map('intval', $s->stores()->column('id'));
        $records =
            $s->role === 'brand'
                ? MiniDramaStores::list($s->user, ['keyword' => $term, 'page_no' => $page, 'page_size' => 20])
                : ['items' => array_values(MiniDramaStores::lookup($s->user, [$s->storeId])), 'count' => 1];
        $list = [];
        foreach ($records['items'] as $r) {
            $id = (int) $r['id'];
            if (
                $s->role !== 'brand' &&
                ($page > 1 || ($term !== '' && mb_stripos($r['name'] . ' ' . $r['address'], $term) === false))
            ) {
                continue;
            }
            $linked = in_array($id, $bound, true);
            // PC 允许独立的门店档案，但不允许把其他品牌的实体分店切进当前经营范围。
            if (!$linked && ($s->role !== 'brand' || $id <= 4503599627370496)) {
                continue;
            }
            $images = [];
            if ($s->role === 'brand') {
                foreach (
                    ['storefront_images' => '门头', 'interior_images' => '店内', 'other_images' => '实景']
                    as $key => $name
                ) {
                    foreach ($r[$key] ?? [] as $image) {
                        $images[] = [
                            'file' => (int) $image['file_id'],
                            'url' => self::url($image['url']),
                            'label' => $name,
                        ];
                    }
                }
            }
            $list[] = [
                'id' => $id,
                'name' => $r['name'],
                'linked' => $linked,
                'address' => $r['address'],
                'intro' => $r['intro'],
                'images' => $images,
            ];
        }
        return ['list' => $list, 'more' => $records['count'] > $page * 20];
    }

    private function reader(): int
    {
        return $this->s->role === 'brand' ? $this->s->user : 0;
    }

    private function gallery(array $v): array
    {
        $r = MiniDramaTemplates::gallery($this->s->user, [
            'keyword' => Problem::text($v, 'search', 60, '关键词', false),
            'category' => Problem::text($v, 'category', 80, '分类', false),
            'cursor' => Problem::text($v, 'cursor', 40, '分页标记', false),
        ]);
        $list = [];
        foreach ($r['items'] as $item) {
            if ($this->reader() === 0 && $item['scope'] === 'user') {
                continue;
            }
            $list[] = [
                'id' => (int) $item['id'],
                'name' => $item['name'],
                'group' => $item['category'] ?: '未分类',
                'scope' => $item['scope'],
                'cover' => self::url($item['cover_url'] ?? ''),
                'ratio' => $item['ratio'] ?? '',
                'seconds' => (int) round(($item['duration_ms'] ?? 0) / 1000),
            ];
        }
        $categories = array_values(
            array_unique(
                array_column(
                    array_filter($r['categories'] ?? [], fn($v) => $this->reader() || $v['scope'] !== 'user'),
                    'name',
                ),
            ),
        );
        $out = ['list' => $list, 'categories' => $categories, 'cursor' => $r['next_cursor'] ?? ''];
        if (empty($v['cursor']) && empty($v['search']) && empty($v['category'])) {
            // 和 MiniDramaTemplates 的可见范围一致。门店、员工账号不能借统计数量看到品牌私有剧本。
            $out['total'] = Db::name('minidrama_template')
                ->whereNull('delete_time')
                ->where('enabled', 1)
                ->where(function ($scope) {
                    $scope->where('tenant_id', 0)->whereOr(function ($tenant) {
                        $tenant->where('tenant_id', $this->s->tenant)->whereIn('user_id', [0, $this->reader()]);
                    });
                })
                ->count();
        }
        return $out;
    }

    private function template(int $id): array
    {
        if (!$this->reader()) {
            $record = MiniDramaTemplates::available($this->s->user, $id);
            Problem::allow((int) $record['tenant_id'] === 0 || (int) $record['user_id'] === 0, '无权读取个人剧本');
        }
        $r = MiniDramaTemplates::detail($this->s->user, $id);
        Problem::allow($this->reader() || $r['scope'] !== 'user', '模板不存在或无权使用');
        return $this->source(
            $id,
            $r['name'],
            (string) ($r['script_template'] ?? ''),
            $r['shots'] ?? [],
            (string) ($r['description'] ?? ''),
        ) + ['cover' => self::url($r['cover_url'] ?? ''), 'ratio' => $r['ratio'] ?? ''];
    }

    /** PC 剧本可能内嵌其他项目的素材 ID。用当前作品内的类别和序号重新关联。 */
    private function source(int $id, string $name, string $body, array $items, string $brief = ''): array
    {
        $slots = [];
        $clean = static function (string $text) use (&$slots): string {
            return preg_replace_callback(
                '/@(商品|角色|门店|参考图|人物|产品|场景|图片|视频|音频|素材)\h*[「【]\h*([0-9]+)\h*[·.｜|][^」】\r\n]*[」】]/u',
                static function ($m) use (&$slots) {
                    $type =
                        [
                            '人物' => '角色',
                            '产品' => '商品',
                            '场景' => '门店',
                            '图片' => '参考图',
                            '素材' => '参考图',
                        ][$m[1]] ?? $m[1];
                    $slots[$type] ??= [];
                    $n = $slots[$type][$m[2]] ??= count($slots[$type]) + 1;
                    return '【' . $type . $n . '】';
                },
                trim($text),
            );
        };
        $body = $clean($body);
        $shots = [];
        foreach ($items as $r) {
            $prompt = trim((string) ($r['prompt_template'] ?? ($r['prompt'] ?? '')));
            $line = trim((string) ($r['dialogue'] ?? ''));
            if ($prompt === '' && $line === '') {
                continue;
            }
            $shots[] = [
                'text' => $clean($prompt),
                'line' => $clean($line),
                'seconds' => max(1, (int) round(($r['duration_ms'] ?? 0 ?: 5000) / 1000)),
            ];
        }
        if (preg_match('/^\d+$/D', $body)) {
            $body = '';
        }
        $idea = !$shots && $body === '';
        $brief = $idea ? mb_substr($clean($brief), 0, 2000) : '';
        return compact('id', 'name', 'body', 'shots', 'idea', 'brief') + ['rebound' => (bool) $slots];
    }

    private function project(array $v): array
    {
        $id = Problem::id($v['id'] ?? null);
        $pc = (new PcLibrary($this->s))->run('pcRead', ['id' => $id, 'kind' => 'project']);
        $rows = Db::name('minidrama_shot')
            ->where($this->s->owner + ['project_id' => $id])
            ->whereNull('delete_time')
            ->order('sort_no asc,id asc')
            ->limit(200)
            ->select()
            ->toArray();
        Problem::need($pc['length'] <= 12000, '这份剧本超过 12000 字，请先在 PC 端按集拆分');
        $value = Db::name('minidrama_project')
            ->where($this->s->owner + ['id' => $id])
            ->whereNull('delete_time')
            ->value('form_values_json');
        $form = is_string($value) ? json_decode($value, true) : $value;
        $cfg = $form['draft_config'] ?? [];
        if (!is_array($cfg)) {
            $cfg = [];
        }
        $prompt = is_string($cfg['prompt'] ?? null) ? $cfg['prompt'] : '';
        $result = $this->source($id, $pc['title'], $pc['body'], $rows, $prompt);
        $topics = is_array($cfg['topics'] ?? null) ? $cfg['topics'] : [];
        $result['topics'] = array_slice(
            array_values(
                array_filter($topics, fn($text) => is_string($text) && trim($text) !== '' && mb_strlen($text) <= 40),
            ),
            0,
            16,
        );
        $result['tone'] = is_string($cfg['style'] ?? null) ? mb_substr($cfg['style'], 0, 60) : '';
        $result['ratio'] = is_string($cfg['ratio'] ?? null) ? $cfg['ratio'] : '';
        $result['seconds'] = (int) ($cfg['seconds'] ?? 0);
        return $result;
    }

    private function plots(): array
    {
        $items = [];
        $page = 1;
        do {
            $r = MiniDramaPlotSkills::catalog(
                ['page_no' => $page, 'page_size' => 48],
                $this->s->tenant,
                $this->reader(),
            );
            foreach ($r['items'] as $i) {
                if (!$this->reader() && !empty($i['is_mine'])) {
                    continue;
                }
                $items[] = [
                    'id' => (int) $i['id'],
                    'name' => $i['title'],
                    'group' => $i['category'],
                    'description' => $i['hook_summary'],
                    'cover' => self::url($i['cover_url'] ?? ''),
                    'style' => $i['style_hint'] ?? '',
                    'timing' => $i['recommended_seconds'] ?? '',
                ];
            }
        } while ($r['items'] && $page++ * 48 < (int) $r['count'] && $page <= 24);
        return ['list' => $items];
    }
}
