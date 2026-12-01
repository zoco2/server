<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\AdminTerminalEnum;
use app\common\service\wenan\SeedCardJobService;
use app\common\service\wenan\WenanEnhanceService;
use Exception;
use InvalidArgumentException;
use RuntimeException;

final class ModelHubSeedCardService
{
    private const MODEL = 'qwen3.8-flash';
    private const ESTIMATED_UNITS = 10_000;
    private const MAX_OUTPUT_TOKENS = 1024;
    private const REQUEST_TIMEOUT_SECONDS = 90;

    public static function quote(int $count): array
    {
        if ($count < 1 || $count > 100) {
            throw new InvalidArgumentException('请输入 1–100 的整数数量');
        }

        $quote = ModelHubRuntimeService::reservationQuote('chat', self::MODEL, self::ESTIMATED_UNITS);
        $batchSize = SeedCardJobService::BATCH_SIZE;
        return [
            'count' => $count,
            'batch_size' => $batchSize,
            'batch_count' => intdiv($count + $batchSize - 1, $batchSize),
            'reserved_points_per_batch' => number_format($quote['reserved_points'], 2, '.', ''),
            'points_per_1000_tokens' => number_format($quote['unit_price'] * 1000, 2, '.', ''),
        ];
    }

    /**
     * @param array{tenant_id:int|string,user_id:int|string,id:int|string,processed:int|string} $job
     * @param array{text:string,hint:string,max_length:int} $params
     */
    public static function generate(array $job, array $params): string
    {
        $apiKey = trim((string)env('model_hub.api_key', ''));
        if ($apiKey === '') {
            throw new InvalidArgumentException('请在 Server 配置 Model Hub 的 API Key');
        }

        $client = new ModelHubChatClient((string)env('model_hub.base_url', 'http://127.0.0.1:8080'), $apiKey);
        // 通用帮写要求一条正文。种草卡需要按原批次规则逐条输出。
        $messages = [
            [
                'role' => 'system',
                'content' => "按本批要求逐条生成可直接用于视频发布的标题文案或话题。\n" . $params['hint'],
            ],
            ['role' => 'user', 'content' => $params['text']],
        ];
        $request = request();
        $tenantId = $request->tenantId ?? null;
        $source = $request->source ?? null;
        // 常驻进程没有 HTTP 登录态，使用已认领任务的租户及用户归属结算。
        $request->tenantId = (int)$job['tenant_id'];
        $request->source = AdminTerminalEnum::USER;
        try {
            $call = ModelHubRuntimeService::runForUser(
                (int)$job['user_id'],
                'seed-card:' . (int)$job['id'] . ':offset-' . (int)$job['processed'],
                [
                    'capability' => 'chat',
                    'model' => self::MODEL,
                    'estimated_units' => self::ESTIMATED_UNITS,
                    'parameters' => ['messages' => $messages, 'max_tokens' => self::MAX_OUTPUT_TOKENS],
                ],
                static fn(string $capability, string $model): array => $client->completeMessages(
                    $model,
                    $messages,
                    self::MAX_OUTPUT_TOKENS,
                    // 空正文也可能有已确认的上游用量，先结算，再校验结果。
                    allowEmptyReply: true,
                    options: ['timeout_seconds' => self::REQUEST_TIMEOUT_SECONDS]
                )
            );
        } catch (RuntimeException $error) {
            if (str_ends_with($error->getMessage(), '不足，请充值')
                || str_ends_with($error->getMessage(), '不足，请联系管理员')) {
                throw new InvalidArgumentException($error->getMessage(), 0, $error);
            }
            throw $error;
        } finally {
            $request->tenantId = $tenantId;
            $request->source = $source;
        }

        if ($call['status'] === 'refunded') {
            $message = match ($call['result']['error_code'] ?? '') {
                'insufficient_balance' => 'Model Hub 账户余额不足，请联系管理员',
                'price_not_configured' => 'Model Hub 模型尚未配置可用价格，请联系管理员',
                default => 'Model Hub 拒绝了当前生成请求，本批预占已退回',
            };
            throw new InvalidArgumentException($message);
        }
        if ($call['status'] !== 'settled') {
            throw new InvalidArgumentException('模型结果或费用待核对，请勿重复提交');
        }

        try {
            return WenanEnhanceService::normalizeSeedCardReply(
                (string)($call['result']['reply'] ?? ''), $params['text'], $params['max_length']
            );
        } catch (Exception $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }
    }
}
