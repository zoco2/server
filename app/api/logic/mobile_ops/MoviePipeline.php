<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\model_hub\{ModelHubRuntimeService as Runtime, ModelHubVideoService};
use app\common\model\ai\ModelHubCall;
use think\facade\Db;
use think\facade\Log;

/** 每次 Workerman 领取只推进一个步骤。已受理的步骤用原单对账，不重提。 */
final class MoviePipeline
{
    private Scope $s;
    private array $d;
    private array $step = [];
    private array $videos = [];
    private bool $archive = false;
    private bool $last = false;
    private string $script = '';
    private float $paid = 0;

    public function __construct(private array $row, private \Closure $update) {}

    public function advance(): void
    {
        try {
            $this->s = MovieSpec::scope($this->row);
            $this->d = DramaPlan::active(MovieSpec::normalize($this->s, MovieSpec::read($this->row)));
            MovieSpec::ready($this->s, $this->d, $this->row['engine']);
            $steps = MoviePlan::rows($this->row)->order('seq')->select()->toArray();
            foreach ($steps as $item) {
                if ($item['kind'] === 'video') {
                    $this->videos[] = $item;
                }
                if ($item['state'] === 'done') {
                    $this->paid += (float) $item['charged'];
                    if ($item['kind'] === 'script') {
                        $this->script = json_decode($item['result'], true)['script'];
                    }
                } elseif (!$this->step) {
                    $this->step = $item;
                }
            }
            Problem::need($this->step, '项目步骤缺失，请重新确认报价');
            $this->last = (int) $this->step['seq'] === count($steps);
            $type = $this->step['kind'];
            if ($type === 'script') {
                $this->write();
            } elseif ($type === 'video') {
                $this->video();
            } elseif ($type === 'edit') {
                $this->edit();
            } elseif ($type === 'local') {
                $this->finish(0, MovieRenderer::render($this->s, $this->d));
            } elseif ($type === 'join') {
                $this->archive = true;
                $this->finish(0, MovieJoin::merge($this->s, $this->row, $this->d, $this->videos));
            } else {
                throw new Problem('任务步骤无效');
            }
        } catch (\Throwable $e) {
            $this->failure($e);
        }
    }

    private function change(array $fields): void
    {
        $owned = Db::name('mobile_movie')
            ->where(['id' => $this->row['id'], 'state' => 'running', 'claim' => $this->row['claim']])
            ->find();
        Problem::need($owned, '处理权已变更');
        MoviePlan::rows($this->row)
            ->where('seq', $this->step['seq'])
            ->update($fields + ['updated_at' => time()]);
        $this->step = array_replace($this->step, $fields);
    }

    private function remember(int $id): void
    {
        Problem::need($id > 0, '任务回执缺少编号');
        if ((int) $this->step['remote_id'] === $id) {
            return;
        }
        Db::transaction(function () use ($id) {
            $this->change(['remote_id' => $id, 'state' => 'running']);
            ($this->update)(['call_id' => $id, 'run_at' => time() + 600]);
            $this->row['call_id'] = $id;
        });
    }

    private function verify(ModelHubCall $call): bool
    {
        $this->remember((int) $call['id']);
        if ($call['status'] === 'refunded') {
            $this->change(['state' => 'refunded', 'charged' => 0]);
            throw new Problem('本步未能生成，预占已退回。已完成的步骤会保留。');
        }
        if ($call['status'] !== 'settled') {
            $review = $call['status'] === 'needs_review';
            $index = array_search(
                (int) $this->step['seq'],
                array_map('intval', array_column($this->videos, 'seq')),
                true,
            );
            $msg =
                $this->step['kind'] === 'script'
                    ? '正在起草分镜剧本'
                    : '正在生成第 ' . ($index + 1) . ' / ' . count($this->videos) . ' 段视频';
            ($this->update)([
                'state' => $review ? 'review' : 'waiting',
                'run_at' => time() + ($review ? 45 : 8),
                'message' => $review ? '核对模型回执中，请勿再次生成' : $msg,
            ]);
            return false;
        }
        $this->change(['charged' => $call['charged_points']]);
        return true;
    }

    private function write(): void
    {
        $durations = array_map('intval', array_column($this->videos, 'seconds'));
        $call = DramaScript::call($this->s, $this->row, $this->d, $this->step, $durations, $this->remember(...));
        if (!$this->verify($call)) {
            return;
        }
        $written = DramaScript::read($call, $this->d);
        $this->finish(
            (float) $call['charged_points'],
            '',
            json_encode($written, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
    }

    private function video(): void
    {
        $r = array_replace($this->row, [
            'segment' => (int) $this->step['seq'],
            'charge_plan' => $this->step['digest'],
            'reserved' => $this->step['reserved'],
        ]);
        $call = Runtime::findReceiptForUser($this->s->user, MovieHub::key($r), 'video');
        if (!$call) {
            Problem::need(!$this->step['remote_id'], '原任务暂时无法核对');
            $d = $this->d;
            if ($d['kind'] === 'drama') {
                $index = array_search(
                    (int) $this->step['seq'],
                    array_map('intval', array_column($this->videos, 'seq')),
                    true,
                );
                $body = $this->script ?: DramaPlan::written($d);
                $d['chapter'] =
                    $d['shots'] && !$this->script
                        ? DramaPlan::chapter($d, $index, array_map('intval', array_column($this->videos, 'seconds')))
                        : DramaScript::chapter($body, $index, count($this->videos));
            }
            $d['seconds'] = (int) $this->step['seconds'];
            $call = MovieHub::dispatch($r, $this->s, $d, $this->remember(...));
        } else {
            Problem::allow((int) ($call['result']['mobile_movie_id'] ?? 0) === (int) $r['id']);
            $call = ModelHubVideoService::refresh($call);
        }
        if (!$this->verify($call)) {
            return;
        }
        $this->archive = count($this->videos) === 1;
        $this->finish((float) $call['charged_points'], $this->archive ? MovieHub::import($this->s, $call) : '');
    }

    private function edit(): void
    {
        $id = (int) $this->step['remote_id'];
        if (!$id && $this->step['state'] === 'sending') {
            $id = BroadcastEdit::find($this->s, $this->row, $this->d);
            Problem::need($id, '未找到原剪辑单，已保留原片，未重复提交');
        } elseif (!$id) {
            $id = BroadcastEdit::submit(
                $this->s,
                $this->row,
                $this->d,
                $this->step,
                fn($hash) => $this->change(['state' => 'sending', 'result' => $hash]),
            );
        }
        $this->remember($id);
        $r = BroadcastEdit::status($this->s, $this->row, $this->d, $this->step, $id);
        if ($r['status'] !== 'success') {
            ($this->update)([
                'state' => 'waiting',
                'run_at' => time() + 15,
                'message' => '原片已保存，正在应用口播模板',
            ]);
            return;
        }
        $this->change(['charged' => $r['user_charge_points']]);
        $this->archive = true;
        Problem::need(!empty($r['results'][0]), '剪辑结果尚未归档');
        $this->finish((float) $r['user_charge_points'], (new PcLibrary($this->s))->importedVideo($r['results'][0]));
    }

    private function finish(float $charge, string $file = '', string $result = ''): void
    {
        $id = (int) $this->row['id'];
        try {
            Db::transaction(function () use ($id, $file, $charge, $result) {
                $s = MovieSpec::scope($this->row);
                $d = DramaPlan::active(MovieSpec::normalize($s, MovieSpec::read($this->row)));
                MovieSpec::ready($s, $d, $this->row['engine']);
                $out = [
                    'state' => $this->last ? 'ready' : 'waiting',
                    'run_at' => time(),
                    'attempts' => 0,
                    'charged' => round($this->paid + $charge, 2),
                    'message' => $this->last ? '成片已存入个人草稿' : '正在准备下一步',
                ];
                $done = ['state' => 'done', 'charged' => $charge];
                if ($result !== '') {
                    $done['result'] = $result;
                    $out['message'] = $this->last ? '分镜已生成，可编辑后继续成片' : '剧本已生成，正在准备拍摄';
                }
                if ($file !== '') {
                    $title = $d['title'] . ($this->last ? '' : ' · 原片');
                    $body = $this->script ?: MovieSpec::body($d);
                    $asset = (new Library($s))->save(
                        [
                            'title' => $title,
                            'body' => mb_substr($body, 0, 10000),
                            'type' => 'video',
                            'visibility' => 'private',
                            'key' => 'movie_' . bin2hex(random_bytes(20)),
                        ],
                        $file,
                    );
                    $done['asset_id'] = $out['asset_id'] = $asset['id'];
                    if (!$this->last) {
                        $out['message'] = '原片已保留，正在准备自动剪辑';
                    }
                }
                $this->change($done);
                ($this->update)($out);
                MovieDelivery::release($this->row);
                $s->audit('movie.' . $this->step['kind'], $id);
            });
        } catch (\Throwable $e) {
            if ($file !== '') {
                @unlink((new Library($this->s))->mediaFolder() . $file);
            }
            throw $e;
        }
    }

    private function failure(\Throwable $e): void
    {
        Log::warning(
            'mobile step ' .
                $this->row['id'] .
                ' ' .
                get_class($e) .
                ' ' .
                basename($e->getFile()) .
                ':' .
                $e->getLine(),
        );
        $attempt = (int) $this->row['attempts'] + 1;
        $charge = round($this->paid + (float) ($this->step['charged'] ?? 0), 2);
        if ($this->archive) {
            $again = $attempt <= 5;
            ($this->update)([
                'state' => $again ? 'waiting' : 'import_error',
                'attempts' => $attempt,
                'charged' => $charge,
                'run_at' => time() + min(180, 15 * $attempt),
                'message' => $again ? '正在重试转存，已生成的部分不会重做' : '成片转存失败，可重试转存，不再扣点',
            ]);
            return;
        }
        $accepted = !empty($this->step['remote_id']) || ($this->step['state'] ?? '') === 'sending';
        if (!($e instanceof Problem) && ($accepted || $attempt <= 3)) {
            ($this->update)([
                'state' => 'review',
                'attempts' => $attempt,
                'run_at' => time() + min(600, 20 * $attempt),
                'message' => '正在核对原任务，已完成部分不会重复生成',
            ]);
            return;
        }
        $msg = $e instanceof Problem ? $e->getMessage() : '未能完成这一步，请检查模型配置、余额和素材';
        if ($this->step && $this->step['state'] !== 'refunded') {
            $this->change(['state' => 'error']);
        }
        MovieDelivery::release($this->row);
        ($this->update)(['state' => 'error', 'message' => mb_substr($msg, 0, 200), 'charged' => $charge]);
    }
}
