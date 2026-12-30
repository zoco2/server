<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use app\common\service\point\PointService;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use think\db\exception\PDOException;
use think\facade\Db;

final class ModelHubRuntimeService
{
    private const FIXED_PRICES = [
        // 美拓对话按实报总 Token 计点，Model Hub 另按渠道 SKU 向服务账号结算。
        'chat' => [
            'qwen3.8-flash' => 0.001,
            'doubao-seed-2-1-pro-260915' => 0.001,
            'gemini-helium' => 0.001,
        ],
        // One user-visible storyboard plan, independent of the number of Seed requests.
        'remix_seed' => ['doubao-seed-2-0-lite-260428' => 1],
    ];

    /** @return array{unit_price:float,reserved_points:float} */
    public static function reservationQuote(string $capability, string $model, int $estimatedUnits): array
    {
        $unitPrice = self::FIXED_PRICES[$capability][$model] ?? null;
        if ($estimatedUnits <= 0 || $unitPrice === null) {
            throw new InvalidArgumentException('需要有效的请求号、模型和预估用量');
        }

        return ['unit_price' => $unitPrice, 'reserved_points' => round($estimatedUnits * $unitPrice, 2)];
    }

    /**
     * 调用方从已认证的业务请求传入请求号。
     *
     * capability 表示模型能力类型。chat 是对话，image 是生图，video 是视频生成。
     * Runtime 按 capability 和 model 查价，再把能力、模型和请求参数交给执行器。
     *
     * @param array{capability: string, model: string, estimated_units: int, parameters: array} $request
     * @param callable(string, string, array): array{status: 'success'|'failed'|'unknown', usage_units?: int, result?: array} $execute
     *        执行器在明确失败时返回 failed。超时等无法确认受理的情况抛异常。
     */
    public static function run(string $requestKey, array $request, callable $execute): ModelHubCall
    {
        return self::runForUser((int)(request()->userId ?? 0), $requestKey, $request, $execute);
    }

    /**
     * 队列任务从已认领的任务记录提供用户，租户仍取当前上下文。
     *
     * @param array{capability: string, model: string, estimated_units: int, parameters: array} $request
     * @param callable(string, string, array): array{status: 'success'|'failed'|'unknown', usage_units?: int, result?: array} $execute
     */
    public static function runForUser(int $userId, string $requestKey, array $request, callable $execute): ModelHubCall
    {
        [$call, $fresh] = self::reserveCall($userId, $requestKey, $request);
        if (!$fresh) {
            return $call;
        }

        // 预占提交后才执行模型。上游调用期间已经释放预占事务的数据库锁。
        try {
            $receipt = $execute($request['capability'], $request['model'], $request['parameters']);
        } catch (Throwable) {
            // 超时或断连时，上游可能已经受理。本单保留预占，等待核对。
            return self::review($call, 'upstream_unknown');
        }

        // 回执包含执行状态、实际用量和返回结果。结果会随调用单保存。
        $status = $receipt['status'] ?? '';
        $units = $receipt['usage_units'] ?? null;
        $call->result = $receipt['result'] ?? [];
        if ($status === 'unknown') {
            return self::review($call, 'upstream_unknown');
        }
        // 明确的 0 也是有效用量。缺失或无效用量留待核对。
        if ($status !== 'failed' && ($status !== 'success' || !is_int($units) || $units < 0)) {
            return self::review($call, 'usage_unconfirmed');
        }

        $failed = $status === 'failed';
        $actualUnits = $failed ? 0 : $units;
        // 用量和结果先入库。后续账务回滚时，这份回执仍可用于核对。
        $call->save(['status' => 'settling', 'actual_units' => $actualUnits]);
        try {
            Db::transaction(static fn() => self::finishReservedCall($call, $actualUnits, $failed));
        } catch (Throwable) {
            return self::review($call, 'settlement_failed');
        }
        return $call;
    }

    /**
     * 在外部派单之前原子地创建调用单和预占。重复的业务请求复用原调用单。
     *
     * @param array{capability:string,model:string,estimated_units:int,parameters:array} $request
     * @return array{ModelHubCall,bool}
     */
    public static function reserveCall(int $userId, string $requestKey, array $request, array $initialResult = [], ?callable $mediaQuote = null): array
    {
        [$tenantId, $callKey, $requestHash] = self::callIdentity($userId, $requestKey, $request);
        $capability = $request['capability'];
        $model = $request['model'];
        $estimatedUnits = $request['estimated_units'];
        if ($mediaQuote !== null) {
            $existing = ModelHubCall::where('user_id', $userId)->where('call_key', $callKey)->find();
            if ($existing) {
                return [self::replay($existing, $requestHash), false];
            }
            // 报价在预占事务以外读取；账单以网关终态金额为准，价格版本留在原调用单。
            $initialResult['billing_quote'] = $mediaQuote();
            $amount = $capability === 'video_prompt' ? 'reserved_amount_nano' : 'estimated_amount_nano';
            $reservedPoints = ModelHubBillingClient::points($initialResult['billing_quote'][$amount], true);
            $unitPrice = 0;
        } else {
            ['unit_price' => $unitPrice, 'reserved_points' => $reservedPoints] =
                self::reservationQuote($capability, $model, $estimatedUnits);
        }
        $pointSource = 'MH-' . substr($callKey, 0, 48);
        // 调用单和预占一起提交，事务成功后才允许执行模型。
        try {
            $call = Db::transaction(static function () use (
                $tenantId, $userId, $callKey, $requestHash, $capability, $model, $unitPrice,
                $estimatedUnits, $reservedPoints, $pointSource, $initialResult
            ): ModelHubCall {
                $call = ModelHubCall::create([
                    'user_id' => $userId,
                    'call_key' => $callKey,
                    'request_hash' => $requestHash,
                    'capability' => $capability,
                    'model' => $model,
                    'unit_price' => $unitPrice,
                    'estimated_units' => $estimatedUnits,
                    'reserved_points' => $reservedPoints,
                    'status' => 'running',
                    'result' => $initialResult,
                ]);
                PointService::reserveBusinessAmountsInCurrentTransaction(
                    $tenantId, $userId, $reservedPoints, $reservedPoints, $pointSource . '-reserve',
                    match ($capability) {
                        'video_prompt' => 'LAS Pro 反推预占',
                        'remix_seed' => '爆款复刻轻量版提示词预占',
                        default => 'Model Hub 预占',
                    },
                    ['model_hub_call_id' => (int)$call['id']]
                );
                return $call;
            });
        } catch (PDOException $error) {
            if (($error->getData()['PDO Error Info']['SQLSTATE'] ?? '') !== '23000') {
                throw $error;
            }
            // 唯一键保护并发重试。只认当前用户已有的同一笔调用。
            $existing = ModelHubCall::where('user_id', $userId)->where('call_key', $callKey)->findOrEmpty();
            if ($existing->isEmpty()) {
                throw $error;
            }
            return [self::replay($existing, $requestHash), false];
        }
        return [$call, true];
    }

    public static function findCallForUser(int $userId, string $requestKey, array $request, string|array|null $previousModel = null): ?ModelHubCall
    {
        [, $callKey, $requestHash] = self::callIdentity($userId, $requestKey, $request);
        $existing = ModelHubCall::where('user_id', $userId)->where('call_key', $callKey)->find();
        // 切换模型前的调用只允许按原参数重放，不为新请求回退渠道。
        if ($existing !== null && in_array($existing['model'], (array)$previousModel, true)) {
            $request['model'] = $existing['model'];
            [, , $requestHash] = self::callIdentity($userId, $requestKey, $request);
        }
        return $existing === null ? null : self::replay($existing, $requestHash);
    }

    public static function findReceiptForUser(int $userId, string $requestKey, string $capability): ?ModelHubCall
    {
        $key = self::scopedCallKey($userId, $requestKey);
        return ModelHubCall::where('user_id', $userId)->where('capability', $capability)->where('call_key', $key)->find();
    }

    private static function scopedCallKey(int $userId, string $requestKey): string
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        if ($tenantId <= 0 || $userId <= 0) {
            throw new RuntimeException('模型调用需要已登录的租户用户');
        }
        if (trim($requestKey) === '') {
            throw new InvalidArgumentException('需要有效的请求号、模型和预估用量');
        }
        return hash('sha256', $tenantId . ':' . $userId . ':' . $requestKey);
    }

    private static function callIdentity(int $userId, string $requestKey, array $request): array
    {
        $callKey = self::scopedCallKey($userId, $requestKey);
        $tenantId = (int)request()->tenantId;
        $requestHash = hash('sha256', json_encode([
            $request['capability'], $request['model'], $request['estimated_units'], $request['parameters'],
        ], JSON_THROW_ON_ERROR));
        return [$tenantId, $callKey, $requestHash];
    }

    private static function replay(ModelHubCall $existing, string $requestHash): ModelHubCall
    {
        if ($existing['request_hash'] !== $requestHash) {
            throw new InvalidArgumentException('该请求号已用于其他模型参数');
        }
        return $existing;
    }

    /** 调用方须在事务中持有调用单写锁，或确定自己是唯一同步执行者。 */
    public static function finishReservedCall(ModelHubCall $call, ?int $actualUnits, bool $failed, string $reason = '', ?float $chargedPoints = null): void
    {
        if ($actualUnits === null && $chargedPoints === null) {
            throw new InvalidArgumentException('缺少实际用量和账单金额，无法结算。');
        }
        $tenantId = (int)$call['tenant_id'];
        $userId = (int)$call['user_id'];
        $pointSource = 'MH-' . substr($call['call_key'], 0, 48);
        $reservedPoints = (float)$call['reserved_points'];
        $actualPoints = $chargedPoints ?? round($actualUnits * (float)$call['unit_price'], 2);
        $extra = ['model_hub_call_id' => (int)$call['id']];
        $label = match ($call['capability']) {
            'video_prompt' => 'LAS Pro 反推',
            'remix_seed' => '爆款复刻轻量版提示词',
            default => null,
        };
        if ($failed) {
            PointService::releaseReservedBusinessAmountsInCurrentTransaction(
                $tenantId, $userId, $reservedPoints, $reservedPoints, $pointSource . '-release',
                $label ? $label . '释放预占' : 'Model Hub 执行失败退款', $extra
            );
        } else {
            PointService::settleReservedBusinessAmountsInCurrentTransaction(
                $tenantId, $userId, $reservedPoints, $reservedPoints,
                $actualPoints, $actualPoints, $pointSource, $label ? $label . '结算' : 'Model Hub 结算', $extra
            );
        }
        $call->save([
            'status' => $failed ? 'refunded' : 'settled',
            'actual_units' => $actualUnits,
            'charged_points' => $actualPoints,
            'reason' => $reason,
        ]);
    }

    private static function review(ModelHubCall $call, string $reason): ModelHubCall
    {
        $call->save(['status' => 'needs_review', 'reason' => $reason]);
        return $call;
    }
}
