<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\AdminTerminalEnum;
use app\common\model\ai\AiAppTask;
use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;

/** The first newly delivered batch pays for all remaining batches of this exact plan. */
final class RemixSeedBilling
{
    private const ROUTE = ['capability'=>'remix_seed', 'model'=>RemixSeedPromptClient::MODEL];

    public static function pricing(array $scope, array $plan, bool $submit): array
    {
        $due = true;
        if ($plan['earlier']) {
            // Submission holds the original file lock. Never trust a browser-supplied previous task as payment.
            $tasks = AiAppTask::where($scope)->whereIn('idempotency_key', $plan['earlier'])
                ->field('status,request_summary,actual_user_price')->lock($submit)->select();
            $covered = 0;
            $paid = false;
            foreach ($tasks as $task) {
                $request = $task['request_summary'];
                if ($task['status'] === 'success' || (!$submit && $task['status'] === 'running')) ++$covered;
                if (($request['seed_plan'] ?? '') !== $plan['id'] || empty($request['model_hub_call_id'])) continue;
                if (($task['status'] === 'success' && (float)$task['actual_user_price'] > 0)
                    || (!$submit && $task['status'] === 'running')) $paid = true;
            }
            $waiting = $covered < count($plan['earlier']);
            if ($submit && $waiting) throw new InvalidArgumentException('请先完成前面的轻量版反推批次。');
            // Quote only the first missing batch. Subsequent quotes become usable once it succeeds.
            $due = !$paid && !$waiting;
        }
        return ['wallet_version'=>1, 'seed_plan'=>$plan['id'], 'reserved_fen'=>$due ? 1 : 0];
    }

    /** Within the same transaction as the locked task creation. */
    public static function reserve(AiAppTask $task, array $pricing): void
    {
        $request = $task['request_summary'];
        if ((int)$task['tenant_id'] !== (int)request()->tenantId || $request['model'] !== self::ROUTE['model']) {
            throw new InvalidArgumentException('反推账号或模型不匹配。');
        }
        $binding = ['remix_task_id'=>(int)$task['id'], 'remix_attempt'=>$request['attempt'],
            'seed_plan'=>$pricing['seed_plan'], 'remix_environment'=>RemixBatchService::environment()];
        try {
            [$call, $fresh] = ModelHubRuntimeService::reserveCall((int)$task['user_id'],
                'remix-seed:'.$request['attempt'], self::ROUTE + ['estimated_units'=>1, 'parameters'=>$binding], $binding);
        } catch (RuntimeException $e) {
            if (str_ends_with($e->getMessage(), '不足，请充值') || str_ends_with($e->getMessage(), '不足，请联系管理员')) {
                throw new InvalidArgumentException($e->getMessage(), 0, $e);
            }
            throw $e;
        }
        if (!$fresh || (float)$call['reserved_points'] !== (float)$pricing['reserved_fen']) {
            throw new RuntimeException('轻量版预占单与报价不匹配。');
        }
        $task->save(['request_summary'=>$request + ['model_hub_call_id'=>(int)$call['id'], 'seed_plan'=>$pricing['seed_plan']]]);
    }

    /** The caller holds the task lock. Publish the result and settle both wallets atomically. */
    public static function finish(AiAppTask $task, string $state): int
    {
        $request = $task['request_summary'];
        if (empty($request['model_hub_call_id'])) return 0;
        $call = ModelHubCall::where(self::ROUTE + [
            'id'=>(int)$request['model_hub_call_id'], 'tenant_id'=>(int)$task['tenant_id'],
            'user_id'=>(int)$task['user_id'], 'status'=>'running',
        ])->lock(true)->findOrFail();
        $binding = $call['result'];
        if ((int)$binding['remix_task_id'] !== (int)$task['id'] || $binding['remix_attempt'] !== $request['attempt']
            || $binding['seed_plan'] !== $request['seed_plan'] || $binding['remix_environment'] !== RemixBatchService::environment()) {
            throw new RuntimeException('轻量版调用单与反推任务不匹配。');
        }
        // The upstream cost is platform-funded even when acceptance is unknown. Charge only for delivered scripts.
        $success = $state === 'success';
        ModelHubRuntimeService::finishReservedCall($call, $success ? 1 : 0, !$success, $success ? '' : $state);
        return (int)$call['charged_points'];
    }

    /** Recover an interrupted synchronous request after its 180 s budget, without calling Seed again. */
    public static function work(): bool
    {
        $env = RemixBatchService::environment();
        $now = time();
        $row = Db::name('model_hub_call')->where(self::ROUTE + ['status'=>'running'])
            ->where('update_time', '<=', $now - 300)->whereLike('result', '%"remix_environment":"'.$env.'"%')
            ->order('update_time')->order('id')->find();
        if (!$row) return false;
        // Claim one stale call. A broken record must not prevent other reservations from being released.
        if (!Db::name('model_hub_call')->where([
            'id'=>$row['id'], 'status'=>'running', 'update_time'=>$row['update_time'],
        ])->update(['update_time'=>$now])) return false;
        $binding = json_decode($row['result'], true, 32, JSON_THROW_ON_ERROR);
        $request = request();
        $prior = [$request->tenantId ?? null, $request->userId ?? null, $request->source ?? null];
        try {
            $request->tenantId = (int)$row['tenant_id'];
            $request->userId = (int)$row['user_id'];
            $request->source = AdminTerminalEnum::USER;
            return Db::transaction(static function () use ($row, $binding): bool {
                $task = AiAppTask::where([
                    'id'=>(int)$binding['remix_task_id'], 'app_code'=>'viral_remix', 'action_code'=>'remix_describe',
                    'tenant_id'=>(int)$row['tenant_id'], 'user_id'=>(int)$row['user_id'], 'status'=>'running',
                ])->lock(true)->find();
                if (!$task || (int)$task['request_summary']['model_hub_call_id'] !== (int)$row['id']) return false;
                self::finish($task, 'needs_review');
                $task->save(['status'=>'needs_review', 'finish_time'=>time(), 'update_time'=>time(),
                    'actual_user_price'=>0, 'actual_tenant_cost'=>0]);
                return true;
            });
        } finally {
            [$request->tenantId, $request->userId, $request->source] = $prior;
        }
    }
}
