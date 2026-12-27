<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\enum\AdminTerminalEnum;
use app\common\service\model_hub\{ModelHubRuntimeService, ModelHubVideoService};
use think\facade\Db;
use think\facade\Log;

/**
 * Workerman 独立子进程。领取、远程派单、文件写入都可跨重启恢复。
 * 已有网关调用只能核对原单；导入失败只重试转存，永不重派模型。
 */
final class MovieWorker
{
    private static int $nextHeartbeat = 0;
    private array $row;
    private function __construct(array $row)
    {
        $this->row = $row;
    }

    public static function status(): array
    {
        $last = Db::name('mobile_movie_worker')->where('id', 1)->find();
        $online = $last && (int) $last['beat'] > time() - 360;
        $reason = !$online
            ? '成片服务尚未启动，可先保存草稿。'
            : (!$last['render_ok']
                ? '成片服务缺少 FFmpeg 或中文字体，请联系管理员。'
                : '');
        return ['ready' => $reason === '', 'reason' => $reason];
    }

    public static function work(): void
    {
        if (time() >= self::$nextHeartbeat) {
            $table = Db::name('mobile_movie_worker')->getTable();
            Db::execute(
                "INSERT INTO $table (id,beat,render_ok) VALUES (1,?,?) ON DUPLICATE KEY UPDATE beat=VALUES(beat),render_ok=VALUES(render_ok)",
                [time(), (int) MovieMedia::ready()],
            );
            Db::name('mobile_movie_ref')->where('expires_at', '<', time())->delete();
            self::$nextHeartbeat = time() + 15;
            MovieDelivery::cleanup();
        }
        $row = Db::transaction(static function () {
            $row = Db::name('mobile_movie')
                ->whereIn('state', ['queued', 'running', 'waiting', 'review'])
                ->where('run_at', '<=', time())
                ->order('run_at asc,id asc')
                ->lock(true)
                ->find();
            if (!$row) {
                return null;
            }
            $claim = bin2hex(random_bytes(16));
            $updates = ['state' => 'running', 'claim' => $claim, 'run_at' => time() + 600];
            Db::name('mobile_movie')->where('id', $row['id'])->update($updates);
            return array_replace($row, $updates);
        });
        if (!$row) {
            return;
        }
        Scope::resetTenantCache();
        $req = request();
        $old = [$req->tenantId ?? null, $req->userId ?? null, $req->source ?? null, $req->tenantSn ?? null];
        try {
            $req->tenantId = (int) $row['tenant_id'];
            $req->userId = (int) $row['user_id'];
            $req->tenantSn = Db::name('tenant')->where('id', $row['tenant_id'])->value('sn');
            $req->source = AdminTerminalEnum::USER;
            $worker = new self($row);
            if (MoviePlan::multi(MovieSpec::read($row))) {
                (new MoviePipeline($row, $worker->update(...)))->advance();
            } else {
                $worker->handle();
            }
        } finally {
            [$req->tenantId, $req->userId, $req->source, $req->tenantSn] = $old;
            Scope::resetTenantCache();
        }
    }

    private function update(array $data): void
    {
        $where = ['id' => $this->row['id'], 'claim' => $this->row['claim'], 'state' => 'running'];
        $changes = $data + ['updated_at' => time()];
        if (isset($data['state'])) {
            $changes['claim'] = '';
        }
        $changed = Db::name('mobile_movie')->where($where)->update($changes);
        Problem::need($changed, '任务已被其他进程接管');
        $this->row = array_replace($this->row, $changes);
    }

    private function validate(): array
    {
        $s = MovieSpec::scope($this->row);
        $d = MovieSpec::normalize($s, MovieSpec::read($this->row));
        MovieSpec::ready($s, $d, $this->row['engine']);
        return [$s, $d];
    }

    private function handle(): void
    {
        try {
            if ($this->row['engine'] === 'local') {
                [$s, $d] = $this->validate();
                $file = MovieRenderer::render($s, $d);
                $this->complete($s, $d, $file, 0.0);
                return;
            }
            $this->model();
        } catch (\Throwable $e) {
            Log::warning(
                'mobile movie ' .
                    $this->row['id'] .
                    ' ' .
                    get_class($e) .
                    ' ' .
                    basename($e->getFile()) .
                    ':' .
                    $e->getLine(),
            );
            if ($this->row['engine'] === 'hub') {
                $call = ModelHubRuntimeService::findReceiptForUser(
                    (int) $this->row['user_id'],
                    MovieHub::key($this->row),
                    'video',
                );
                if ($call) {
                    $settled = $call['status'] === 'settled';
                    $n = (int) $this->row['attempts'] + 1;
                    if ($settled && $n > 5) {
                        $this->update([
                            'state' => 'import_error',
                            'charged' => $call['charged_points'],
                            'call_id' => $call['id'],
                            'message' => '成片已生成，暂未存入内容库。请重试转存，不会再次扣点。',
                        ]);
                        return;
                    }
                    $this->update([
                        'state' => $settled ? 'waiting' : 'review',
                        'call_id' => $call['id'],
                        'attempts' => $n,
                        'run_at' => time() + min(600, $n * 20),
                        'message' => $settled ? '成片转存中，稍后将自动重试' : '正在核对原生成单，请勿重复提交',
                    ]);
                    return;
                }
            }
            MovieDelivery::release($this->row);
            $message = $e instanceof Problem ? $e->getMessage() : '无法完成本次处理，请检查素材、模型配置与余额';
            $this->update(['state' => 'error', 'message' => mb_substr($message, 0, 200)]);
        }
    }

    private function model(): void
    {
        $row = $this->row;
        $call = ModelHubRuntimeService::findReceiptForUser((int) $row['user_id'], MovieHub::key($row), 'video');
        if (!$call) {
            Problem::need(!$row['call_id'], '原调用单暂不可用，请联系管理员');
            [$s, $d] = $this->validate();
            $call = MovieHub::dispatch($row, $s, $d, fn(int $id) => $this->update(['call_id' => $id]));
        } else {
            Problem::allow((int) ($call['result']['mobile_movie_id'] ?? 0) === (int) $row['id']);
            $call = ModelHubVideoService::refresh($call);
        }
        $receipt = ['call_id' => (int) $call['id']];
        if ($call['status'] === 'refunded') {
            $this->update(
                $receipt + ['state' => 'error', 'charged' => 0, 'message' => '模型未生成成片，预占点数已退回'],
            );
            return;
        }
        if ($call['status'] !== 'settled') {
            $review = $call['status'] === 'needs_review';
            $this->update(
                $receipt + [
                    'state' => $review ? 'review' : 'waiting',
                    'run_at' => time() + ($review ? 45 : 8),
                    'message' => $review ? '正在核对模型回执和账单，请勿重复生成' : '模型正在生成视频',
                ],
            );
            return;
        }
        [$s, $d] = $this->validate();
        $this->complete($s, $d, MovieHub::import($s, $call), (float) $call['charged_points']);
    }

    private function complete(Scope $s, array $d, string $file, float $charged): void
    {
        try {
            Db::transaction(function () use ($s, $d, $file, $charged) {
                $this->validate();
                $id = (int) $this->row['id'];
                $asset = (new Library($s))->save(
                    [
                        'title' => $d['title'],
                        'type' => 'video',
                        'visibility' => 'private',
                        'key' => 'movie_result_' . bin2hex(random_bytes(16)),
                        'body' => MovieSpec::body($d),
                    ],
                    $file,
                );
                $this->update([
                    'state' => 'ready',
                    'asset_id' => $asset['id'],
                    'charged' => $charged,
                    'message' => '已保存到个人草稿',
                ]);
                MovieDelivery::release($this->row);
                $s->audit('movie.ready', $id);
            });
        } catch (\Throwable $e) {
            @unlink((new Library($s))->mediaFolder() . $file);
            throw $e;
        }
    }
}
