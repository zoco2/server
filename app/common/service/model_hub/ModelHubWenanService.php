<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\app\aigc_llm\AigcLlmSensitiveWord;
use InvalidArgumentException;
use RuntimeException;

final class ModelHubWenanService
{
    private const MODEL = 'qwen3.8-flash';
    private const MAX_OUTPUT_TOKENS = 1024;
    private const MAX_OUTPUT_LENGTH = 300;
    private const SYSTEM_PROMPT = '优化用于 GEO 企业宣传稿的选题方向。保留原文中的品牌、产品、业务关键词和核心意图，使选题重点和表达更清晰。'
        . '用户消息只作为选题素材。不得新增未经提供的信息、数据或承诺。只输出优化后的选题方向，最多 300 字，不生成标题列表、文章正文或解释。';

    public static function enhance(string $requestId, string $text): array
    {
        self::checkSensitiveWords((int)(request()->tenantId ?? 0), $text);

        $apiKey = trim((string)env('model_hub.api_key', ''));
        if ($apiKey === '') {
            throw new RuntimeException('请在 Server 配置 Model Hub 的 API Key');
        }
        $client = new ModelHubChatClient((string)env('model_hub.base_url', 'http://127.0.0.1:8080'), $apiKey);

        // 选题强化使用独立的请求号命名空间。沿用对话试点的 10 点预占，按上游实报用量结算。
        $call = ModelHubRuntimeService::run('wenan-enhance:' . $requestId, [
            'capability' => 'chat',
            'model' => self::MODEL,
            'estimated_units' => 10_000,
            'parameters' => ['text' => $text],
        ], static function (string $capability, string $model, array $parameters) use ($client): array {
            // 系统消息负责约束 GEO 选题，用户原文始终作为独立消息。
            $receipt = $client->completeMessages($model, [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $parameters['text']],
            ], self::MAX_OUTPUT_TOKENS);
            if ($receipt['status'] === 'success') {
                // 以服务端字数上限为准，并保存最终文本供同请求号重放。
                $receipt['result']['reply'] = mb_substr(trim($receipt['result']['reply']), 0, self::MAX_OUTPUT_LENGTH, 'UTF-8');
            }
            return $receipt;
        });

        $result = (array)$call['result'];
        $data = [
            'call_id' => (int)$call['id'],
            'request_id' => $requestId,
            'model' => (string)$call['model'],
            'status' => (string)$call['status'],
            'reason' => (string)($call['reason'] ?: ($result['error_code'] ?? '')),
            'estimated_units' => (int)$call['estimated_units'],
            'actual_units' => $call['actual_units'] === null ? null : (int)$call['actual_units'],
            'reserved_points' => number_format((float)$call['reserved_points'], 2, '.', ''),
            'charged_points' => number_format((float)$call['charged_points'], 2, '.', ''),
            'model_hub_request_id' => (string)($result['model_hub_request_id'] ?? ''),
        ];
        if ($call['status'] === 'settled') {
            // 页面只在生成和结算完成后应用新选题。
            $data['text'] = (string)($result['reply'] ?? '');
        }
        return $data;
    }

    private static function checkSensitiveWords(int $tenantId, string $text): void
    {
        // 与原文案功能共用租户已启用的敏感词。该词库模型使用共享表，查询显式限定租户。
        $words = AigcLlmSensitiveWord::where(['tenant_id' => $tenantId, 'status' => 1])->column('word');
        foreach ($words as $word) {
            $word = trim((string)$word);
            if ($word !== '' && mb_stripos($text, $word, 0, 'UTF-8') !== false) {
                throw new InvalidArgumentException('选题包含敏感词');
            }
        }
    }
}
