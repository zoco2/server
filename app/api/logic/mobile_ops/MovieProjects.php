<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\facade\Db;

final class MovieProjects
{
    public function __construct(private Scope $s) {}

    public function run(string $op, array $v): array
    {
        return match ($op) {
            'movieModels' => MovieHub::models($this->s),
            'movieVoicePreview' => (new Recordings($this->s))->slice($v),
            'movieVoice' => (new Recordings($this->s))->save($v),
            'movieSound' => [
                'sound' => base64_encode(
                    file_get_contents((new Recordings($this->s))->get(Problem::id($v['id'] ?? null))['path']),
                ),
            ],
            'movieList' => $this->history($v),
            'movieSave' => $this->save($v),
            'movieDetail' => $this->describe($this->row($v), true),
            'movieQuote' => $this->quote($v),
            'movieLaunch' => $this->launch($v),
            'movieCancel' => $this->cancel($v),
            'movieRestore' => $this->restore($v),
        };
    }

    private function owned()
    {
        return $this->s->rows('movie')->where(['actor' => $this->s->memberId, 'store_id' => $this->s->storeId]);
    }

    private function row(array $v, bool $lock = false): array
    {
        $row = $this->owned()->where('id', Problem::id($v['id'] ?? null))->lock($lock)->find();
        Problem::allow($row, '作品不存在或已无权访问');
        if (isset($v['revision']) || $lock) {
            Problem::need((int) $row['revision'] === (int) ($v['revision'] ?? 0), '作品已更新，请重新打开', '', 409);
        }
        return $row;
    }

    private function describe(array $row, bool $full = false, ?array $available = null): array
    {
        $d = MovieSpec::read($row);
        // 旧稿没有入口标记。按当时的想法/剧本模式显示分类，保留原稿直到本人再次保存。
        $dramaEntry = $d['entry'] ?? (($d['mode'] ?? '') === 'idea' ? 'quick' : 'drama');
        $r = [
            'id' => (int) $row['id'],
            'revision' => (int) $row['revision'],
            'title' => $row['title'],
            'kind' => $row['kind'],
            'entry' => $row['kind'] === 'drama' ? $dramaEntry : $row['kind'],
            'engine' => $row['engine'],
            'state' => $row['state'],
            'time' => (int) $row['updated_at'],
            'asset' => (int) $row['asset_id'],
            'message' => $row['message'],
            'points' => (float) $row['reserved'],
            'charged' => $row['charged'] !== null ? (float) $row['charged'] : null,
            'cover' => empty($d['clips'][0]['video']) ? (int) ($d['clips'][0]['id'] ?? 0) : 0,
            'length' =>
                $d['kind'] === 'film'
                    ? $d['pace'] * count($d['clips'])
                    : (($row['engine'] === 'local' ||
                        ($row['state'] === 'draft' && empty($d['model']) && empty($d['source']))) &&
                    $d['kind'] === 'avatar'
                        ? $d['duration']
                        : $d['seconds']),
        ];
        if ($row['kind'] === 'avatar' && !empty($d['recording'])) {
            $r['voice'] = ['id' => (int) $d['recording'], 'duration' => (int) $d['duration']];
        }
        if (
            $r['asset'] &&
            !($available !== null
                ? isset($available[$r['asset']])
                : $this->s
                    ->rows('asset')
                    ->where(['id' => $r['asset'], 'author' => $this->s->memberId])
                    ->whereNull('deleted_at')
                    ->find())
        ) {
            $r['asset'] = 0;
            $r['message'] = '成片已从内容库移除';
        }
        if ($full) {
            $r['spec'] = $d;
            if (MoviePlan::multi($d)) {
                $r += MoviePlan::details($this->s, $row);
            }
        }
        return $r;
    }

    private function history(array $v): array
    {
        $q = $this->owned();
        if (!empty($v['kind'])) {
            $kind = Problem::text($v, 'kind', 12, '类型');
            Problem::need(in_array($kind, ['drama', 'avatar', 'film', 'story'], true), '请选择有效的作品类型');
            $q->where('kind', $kind);
        }
        // 一键成片和短剧使用同一种任务。显式保存创作入口，兼容没有入口记录的旧稿。
        if (($v['withVoice'] ?? false) === true) {
            // 复用本人在作品中明确保存的录音，临时录制后已放弃的文件不在列表内。
            $q->where('kind', 'avatar')->whereRaw(
                "CAST(JSON_UNQUOTE(JSON_EXTRACT(`spec`,'$.recording')) AS UNSIGNED)>0",
            );
        }
        if (!empty($v['entry'])) {
            $entry = Problem::text($v, 'entry', 12, '创作入口');
            Problem::need(in_array($entry, ['quick', 'drama'], true), '请选择有效的创作入口');
            $q->where('kind', 'drama')->whereRaw(
                "COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`spec`, '$.entry')), 'null'), " .
                    "IF(JSON_UNQUOTE(JSON_EXTRACT(`spec`,'$.mode')) = 'idea','quick','drama')) = ?",
                [$entry],
            );
        }
        $term = Problem::text($v, 'search', 60, '作品名称', false);
        if ($term !== '') {
            $q->whereLike('title', '%' . addcslashes($term, '_%\\') . '%');
        }
        $groups = [
            'draft' => ['draft'],
            'working' => ['queued', 'running', 'waiting', 'review'],
            'ready' => ['ready'],
            'error' => ['error', 'import_error'],
        ];
        $group = !empty($v['drafts']) ? 'draft' : Problem::text($v, 'stage', 16, '作品状态', false);
        if ($group !== '') {
            Problem::need(isset($groups[$group]), '请选择有效的作品状态');
            $q->whereIn('state', $groups[$group]);
        }
        $page = max(1, min(10000, (int) ($v['page'] ?? 1)));
        $ids = Tasks::ids($v, 'refreshIds', 30);
        if ($ids) {
            $rows = $q->whereIn('id', $ids)->select()->toArray();
            $total = count($rows);
        } else {
            $total = (clone $q)->count();
            $rows = $q->order('updated_at desc,id desc')->page($page, 15)->select()->toArray();
        }
        $files = array_values(array_filter(array_column($rows, 'asset_id')));
        $exists = $files
            ? array_flip(
                $this->s
                    ->rows('asset')
                    ->where('author', $this->s->memberId)
                    ->whereIn('id', $files)
                    ->whereNull('deleted_at')
                    ->column('id'),
            )
            : [];
        return [
            'total' => $total,
            'list' => array_map(fn($r) => $this->describe($r, false, $exists), $rows),
            'more' => !$ids && $page * 15 < $total,
        ];
    }

    private function save(array $v): array
    {
        $s = $this->s;
        Problem::need(is_array($v['spec'] ?? null), '请填写创作内容');
        $d = MovieSpec::normalize($s, $v['spec']);
        $data = [
            'kind' => $d['kind'],
            'title' => $d['title'],
            'spec' => json_encode($d, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_at' => time(),
        ];
        $change = function () use ($s, $v, $d, $data) {
            if (!empty($v['id'])) {
                $row = $this->row($v, true);
                $id = (int) $row['id'];
                Problem::need($row['state'] === 'draft' && $d['kind'] === $row['kind'], '作品已经提交，请另存一份');
                $this->owned()
                    ->where('id', $id)
                    ->update(
                        $data + [
                            'revision' => $row['revision'] + 1,
                            'offer_hash' => '',
                            'offer_at' => 0,
                            'charge_plan' => '',
                            'reserved' => 0,
                            'engine' => '',
                        ],
                    );
            } else {
                $id = (int) Db::name('mobile_movie')->insertGetId(
                    $s->bound + $data + ['actor' => $s->memberId, 'store_id' => $s->storeId, 'created_at' => time()],
                );
            }
            $s->audit('movie.draft', $id);
            return ['id' => $id];
        };
        $args = ['id' => $v['id'] ?? 0, 'revision' => $v['revision'] ?? 0, 'spec' => $d];
        $result = $s->once('movie.save', Problem::requestKey($v), $args, $change);
        return $this->describe($this->row($result), true);
    }

    private function check(array $row, string $engine): array
    {
        Problem::need($row['state'] === 'draft', '本项目已提交，请前往作品记录查看', '', 409);
        $status = MovieWorker::status();
        Problem::need($status['ready'], $status['reason'], '', 503);
        $d = DramaPlan::active(MovieSpec::normalize($this->s, MovieSpec::read($row)), true);
        MovieSpec::ready($this->s, $d, $engine);
        return $d;
    }

    private function quote(array $v): array
    {
        $row = $this->row($v);
        $engine = Problem::text($v, 'engine', 8, '生成方式');
        $d = $this->check($row, $engine);
        $quote = ['reserved' => 0, 'digest' => ''];
        if ($engine === 'hub' || MoviePlan::multi($d)) {
            (new Identity($this->s->tenant))->throttle(
                'movie-quote:' . $this->s->user . ':' . $this->s->memberId,
                50,
            );
            $quote = MoviePlan::multi($d) ? MoviePlan::price($this->s, $row, $d, $engine) : MovieHub::price($row, $d);
        }
        $key = bin2hex(random_bytes(24));
        Db::transaction(function () use ($row, $key, $quote, $engine, $d) {
            $changed = $this->owned()
                ->where(['id' => $row['id'], 'revision' => $row['revision'], 'state' => 'draft'])
                ->update([
                    'offer_at' => time(),
                    'offer_hash' => hash('sha256', $key),
                    'charge_plan' => $quote['digest'],
                    'reserved' => $quote['reserved'],
                    'engine' => $engine,
                ]);
            Problem::need($changed, '作品已更新，请重新确认', '', 409);
            if (MoviePlan::multi($d)) {
                MoviePlan::put($row, $quote['steps']);
            }
        });
        $shortenedCaptions = [];
        if ($d['kind'] === 'drama' && $engine === 'local') {
            foreach (DramaPlan::layout($d) as $index => $shot) {
                if (mb_strlen(DramaPlan::caption($shot)) > DramaPlan::CAPTION_LENGTH) {
                    $shortenedCaptions[] = $index + 1;
                }
            }
        }
        return [
            'shortenedCaptions' => $shortenedCaptions,
            'steps' => MoviePlan::summary($quote['steps'] ?? []),
            'offer' => $key,
            'points' => $quote['reserved'],
            'engine' => $engine,
            'pcOnly' => $quote['pcOnly'] ?? false,
        ];
    }

    /** 提交只冻结已报价的版本。重复点击、网络重试、轮询都不能创建第二个计费请求。 */
    private function launch(array $v): array
    {
        $offer = Problem::text($v, 'offer', 48, '生成确认');
        return Db::transaction(function () use ($v, $offer) {
            $row = $this->row($v, true);
            Problem::need(hash_equals($row['offer_hash'], hash('sha256', $offer)), '报价已失效，请重新确认', '', 409);
            if ($row['state'] !== 'draft') {
                return $this->describe($row, true);
            }
            Problem::need($row['offer_at'] >= time() - 300, '报价已超过 5 分钟，请重新确认', '', 409);
            $d = $this->check($row, $row['engine']);
            if ($d['kind'] === 'avatar') {
                Problem::need(($v['rights'] ?? false) === true, '请确认肖像与声音授权');
            } elseif ($d['kind'] === 'drama' && $d['clips']) {
                Problem::need(($v['rights'] ?? false) === true, '请确认所用素材已获得授权');
            }
            if (MoviePlan::multi($d)) {
                Problem::need(MoviePlan::rows($row)->count() > 0, '请重新获取报价');
            }
            $count = $this->owned()
                ->whereIn('state', ['queued', 'running', 'waiting'])
                ->count();
            Problem::need($count < 5, '最多同时处理 5 条作品，请稍后提交');
            $updates = ['state' => 'queued', 'run_at' => time(), 'updated_at' => time(), 'submitted_at' => time()];
            $this->owned()->where('id', $row['id'])->update($updates);
            $this->s->audit($d['kind'] === 'avatar' ? 'movie.consent' : 'movie.submit', (int) $row['id']);
            return $this->describe(array_replace($row, $updates), true);
        });
    }

    private function restore(array $v): array
    {
        $row = $this->row($v);
        Problem::need($row['state'] === 'import_error' && $row['call_id'], '当前作品无法重试转存');
        $this->owned()
            ->where(['id' => $row['id'], 'state' => 'import_error'])
            ->update(['state' => 'waiting', 'attempts' => 0, 'run_at' => time(), 'message' => '正在重新转存']);
        return $this->describe($this->row($v), true);
    }

    private function cancel(array $v): array
    {
        return Db::transaction(function () use ($v) {
            $row = $this->row($v, true);
            Problem::need(
                $row['state'] === 'queued' && !$row['call_id'] && !$row['claim'],
                '已开始处理，无法撤回',
                '',
                409,
            );
            $updates = [
                'state' => 'draft',
                'offer_at' => 0,
                'offer_hash' => '',
                'engine' => '',
                'charge_plan' => '',
                'reserved' => 0,
                'submitted_at' => 0,
                'updated_at' => time(),
                'revision' => (int) $row['revision'] + 1,
            ];
            if (MoviePlan::multi(MovieSpec::read($row))) {
                MoviePlan::rows($row)->delete();
            }
            $this->owned()->where('id', $row['id'])->update($updates);
            $this->s->audit('movie.cancel', (int) $row['id']);
            return $this->describe(array_replace($row, $updates), true);
        });
    }
}
