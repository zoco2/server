<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\AdminTerminalEnum;
use app\common\model\ai\AiAppTask;
use app\common\model\ai\ModelHubCall;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;

/** LAS delivers the script before the provider's invoice. Only the latter settles the wallet. */
final class RemixLasBilling
{
    private const ROUTE = ['capability'=>'video_prompt', 'model'=>RemixPromptClient::MODEL];
    private const BUSINESS = ['app_code'=>'viral_remix', 'action_code'=>'remix_describe'];

    /** Called inside the locked storyboard creation transaction, before contacting LAS. */
    public static function reserve(AiAppTask $task, array $pricing): void
    {
        $summary = $task['request_summary'];
        if ((int)$task['tenant_id'] !== (int)request()->tenantId || $summary['model'] !== RemixPromptClient::MODEL) {
            throw new InvalidArgumentException('反推账号或模型不匹配。');
        }
        $binding = [
            'remix_task_id'=>(int)$task['id'], 'remix_attempt'=>$summary['attempt'],
            'remix_environment'=>RemixBatchService::environment(),
        ];
        try {
            [$call, $fresh] = ModelHubRuntimeService::reserveCall(
                (int)$task['user_id'], 'remix-las:'.$summary['attempt'],
                self::ROUTE + ['estimated_units'=>$pricing['estimated_tokens'] ?? 1, 'parameters'=>$binding],
                $binding, static fn() => $pricing
            );
        } catch (RuntimeException $e) {
            if (str_ends_with($e->getMessage(), '不足，请充值') || str_ends_with($e->getMessage(), '不足，请联系管理员')) {
                throw new InvalidArgumentException($e->getMessage(), 0, $e);
            }
            throw $e;
        }
        if (!$fresh || (float)$call['reserved_points'] !== (float)$pricing['reserved_fen']) {
            throw new RuntimeException('LAS 预占单与报价不匹配。');
        }
        $task->save(['request_summary'=>$summary + ['model_hub_call_id'=>(int)$call['id']]]);
    }

    private static function call(AiAppTask $task, bool $lock): ModelHubCall
    {
        $summary = $task['request_summary'];
        $call = ModelHubCall::where(self::ROUTE + [
            'id'=>(int)$summary['model_hub_call_id'], 'tenant_id'=>(int)$task['tenant_id'],
            'user_id'=>(int)$task['user_id'],
        ])->lock($lock)->findOrFail();
        $data = $call['result'];
        if ((int)$data['remix_task_id'] !== (int)$task['id'] || $data['remix_attempt'] !== $summary['attempt']
            || $data['remix_environment'] !== RemixBatchService::environment()) {
            throw new RuntimeException('LAS 调用单与反推任务不匹配。');
        }
        return $call;
    }

    /** Null is reserved for a definite pre-acceptance rejection, never a timeout. */
    public static function bind(AiAppTask $task, ?string $receipt): void
    {
        $call = Db::transaction(static function () use ($task, $receipt): ModelHubCall {
            $call = self::call($task, true);
            $result = $call['result'];
            if (!self::awaitingReceipt($call)) {
                if (($result['model_hub_request_id'] ?? null) !== $receipt) {
                    throw new RuntimeException('LAS 回执与原调用不一致。');
                }
                return $call;
            }
            if ($receipt === null) {
                $result['submission_rejected'] = true;
                $task->save(['status'=>'failed', 'finish_time'=>time(), 'update_time'=>time()]);
            } else {
                $result['model_hub_request_id'] = $receipt;
                $task->save(['result_summary'=>['receipt'=>$receipt], 'update_time'=>time()]);
            }
            $call->save(['status'=>'needs_review', 'reason'=>'billing_pending', 'result'=>$result]);
            return $call;
        });
        if ($receipt === null) self::settle($call);
    }

    private static function awaitingReceipt(ModelHubCall $call): bool
    {
        return $call['status'] === 'running'
            || ($call['status'] === 'needs_review' && $call['reason'] === 'receipt_missing');
    }

    private static function lockedTask(ModelHubCall $call): AiAppTask
    {
        return AiAppTask::where(self::BUSINESS + [
            'tenant_id'=>(int)$call['tenant_id'], 'user_id'=>(int)$call['user_id'],
            'id'=>(int)$call['result']['remix_task_id'],
        ])->lock(true)->findOrFail();
    }

    /** The gateway can finish with no usable script. Allow retries only once the bill closes. */
    public static function markUnknown(AiAppTask $task): bool
    {
        return Db::transaction(static function () use ($task): bool {
            $call = self::call($task, true);
            $current = self::lockedTask($call);
            if ($current['status'] !== 'running') return $current['status'] === 'failed';
            $closed = in_array($call['status'], ['settled', 'refunded'], true);
            $summary = $current['result_summary'];
            if (empty($summary['gateway_unknown']) || $closed) {
                $summary['gateway_unknown'] = true;
                $current->save(['result_summary'=>$summary, 'update_time'=>time()]
                    + ($closed ? ['status'=>'failed', 'finish_time'=>time()] : []));
            }
            return $closed;
        });
    }

    /** Only the first successful poll reads the invoice. Cached scripts use local ledger data. */
    public static function receipt(AiAppTask $task, bool $reconcile): array
    {
        $call = self::call($task, false);
        if ($reconcile && ModelHubMediaSettlement::pending($call)) {
            $call = self::settle($call);
        }
        if (!in_array($call['status'], ['settled', 'refunded'], true)) return [];
        $receipt = ['charged_fen'=>(float)$call['charged_points']];
        $tokens = $call['result']['billing_charge']['usage']['total_tokens'] ?? null;
        if (is_int($tokens)) $receipt['total_tokens'] = $tokens;
        return $receipt;
    }

    private static function settle(ModelHubCall $call): ModelHubCall
    {
        return ModelHubMediaSettlement::reconcile($call, RemixPromptClient::configured(), static function (ModelHubCall $current) {
            // The call row is locked. Update business amounts in the same transaction as both wallet logs.
            $price = (float)$current['charged_points'];
            $task = self::lockedTask($current);
            $fields = ['actual_tenant_cost'=>$price, 'actual_user_price'=>$price];
            if ($task['status'] === 'running' && !empty($task['result_summary']['gateway_unknown'])) {
                $fields += ['status'=>'failed', 'finish_time'=>time(), 'update_time'=>time()];
            }
            $task->save($fields);
        });
    }

    /** Claim the oldest due call without depending on an open browser or retained original file. */
    public static function work(): bool
    {
        $env = RemixBatchService::environment();
        $now = time();
        $row = Db::name('model_hub_call')->where(self::ROUTE)
            ->whereIn('status', ['running', 'needs_review'])->where('update_time', '<=', $now - 120)
            ->whereLike('result', '%"remix_environment":"'.$env.'"%')
            ->order('update_time')->order('id')->find();
        if (!$row) return false;
        if (!Db::name('model_hub_call')->where([
            'id'=>$row['id'], 'status'=>$row['status'], 'update_time'=>$row['update_time'],
        ])->update(['update_time'=>$now])) return false;

        $data = json_decode($row['result'], true, 32, JSON_THROW_ON_ERROR);
        $request = request();
        $prior = [$request->tenantId ?? null, $request->userId ?? null, $request->source ?? null];
        try {
            $request->tenantId = (int)$row['tenant_id'];
            $request->userId = (int)$row['user_id'];
            $request->source = AdminTerminalEnum::USER;
            $task = AiAppTask::where(self::BUSINESS + [
                'id'=>(int)$data['remix_task_id'], 'tenant_id'=>$request->tenantId, 'user_id'=>$request->userId,
            ])->findOrFail();
            $call = self::call($task, false);
            if ((int)$call['id'] !== (int)$row['id']) throw new RuntimeException('LAS 账单归属不匹配。');
            if (self::awaitingReceipt($call)) {
                // A process crash or lost POST response can leave the receipt unbound.
                $reply = RemixPromptClient::configured()->recover($data['remix_attempt']);
                if (!$reply) {
                    // A lookup miss is not evidence that the provider waived the charge.
                    Db::name('model_hub_call')->where(['id'=>$row['id'], 'status'=>'running'])
                        ->update(['status'=>'needs_review', 'reason'=>'receipt_missing']);
                    return true;
                }
                self::bind($task, $reply['id']);
                if ($reply['status'] === 'unknown') self::markUnknown($task);
                $call = self::call($task, false);
            }
            self::settle($call);
            return true;
        } finally {
            [$request->tenantId, $request->userId, $request->source] = $prior;
        }
    }
}
