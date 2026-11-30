<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;

final class ModelHubGeoArticleRoundService
{
    private const MODEL = 'qwen3.8-flash';

    public static function run(array $task, array $params, int $round): array
    {
        $apiKey = trim((string)env('model_hub.api_key', ''));
        if ($apiKey === '') {
            throw new InvalidArgumentException('请在 Server 配置 Model Hub 的 API Key');
        }
        $client = new ModelHubChatClient((string)env('model_hub.base_url', 'http://127.0.0.1:8080'), $apiKey);
        $messages = [
            ['role' => 'system', 'content' => $params['system_prompt']],
            ...$params['messages'],
        ];
        $maxTokens = (int)$params['max_tokens'];
        $toolOptions = array_intersect_key($params, ['tools' => true, 'tool_choice' => true]);
        $options = $toolOptions + ['timeout_seconds' => (int)$params['request_timeout_seconds']];

        // 队列恢复租户上下文，结算的用户取已认领任务的归属。每轮独立预占 10 点。
        $call = ModelHubRuntimeService::runForUser(
            (int)$task['user_id'],
            'geo-article:' . $task['request_id'] . ':round-' . $round,
            [
                'capability' => 'chat',
                'model' => self::MODEL,
                'estimated_units' => 10_000,
                'parameters' => ['messages' => $messages, 'max_tokens' => $maxTokens] + $toolOptions,
            ],
            static fn(string $capability, string $model): array =>
                $client->completeMessages($model, $messages, $maxTokens, allowEmptyReply: true, options: $options)
        );

        if ($call['status'] === 'refunded') {
            throw new InvalidArgumentException('Model Hub 拒绝了当前稿件请求，请检查模型和渠道配置');
        }
        if ($call['status'] !== 'settled') {
            throw new InvalidArgumentException('模型结果或费用待核对，请勿重复提交');
        }

        $result = (array)$call['result'];
        return [
            'content' => (string)($result['reply'] ?? ''),
            'tool_calls' => (array)($result['tool_calls'] ?? []),
            'finish_reason' => (string)($result['finish_reason'] ?? ''),
            'effective_max_tokens' => $maxTokens,
        ];
    }
}
