<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use RuntimeException;

final class ModelHubWenanService
{
    private const MODEL = 'qwen3.8-flash';
    private const MAX_OUTPUT_TOKENS = 1024;
    private const MAX_OUTPUT_LENGTH = 300;

    // 沿用旧版 GEO 选题强化实际发送的系统提示词和补充要求。
    private const SYSTEM_PROMPT = <<<'PROMPT'
你只做「通用文案」的文案改写/生成。
目标：强化记忆点和行动感，不夸张承诺。
要求：表达清楚、语气专业，可直接用于业务场景。
字数：最多 300 字（含标点）。
语气专业克制。
不要把任务说明写进结果。
输出铁律：
- 只输出最终文案本身，一个字符都不能多。
- 禁止输出思考过程、分析、自我解释、任务复述、Markdown、标题、引号包裹、前后缀。
- 禁止出现「用户」「我需要」「首先」「原文」「任务」等元叙述。
- 保留品牌名、产品名、数据；不虚构事实。
- 输出语言与原文一致。
PROMPT;

    private const GEO_HINT = '优化用于 GEO 企业宣传稿的选题方向。保留原文中的品牌、产品、业务关键词和核心意图，使选题重点与表达更清晰。不要编造事实、数据或承诺，不要新增未经提供的品牌信息。只输出优化后的选题方向，不生成标题列表或正文，不加解释，最多 300 字。';

    public static function enhance(string $requestId, string $text): array
    {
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
            $userContent = implode("\n", [
                '补充：' . self::GEO_HINT,
                '场景：通用文案（最多300字）',
                '原文：' . $parameters['text'],
                '请强化后只返回文案正文。',
            ]);
            $receipt = $client->completeMessages($model, [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $userContent],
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
}
