<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\app\aigc_llm\AigcLlmConfig;
use app\common\model\app\aigc_llm\AigcLlmSensitiveWord;
use app\common\service\app\AppAccessService;
use app\common\service\wenan\WenanEnhanceService;
use Exception;
use InvalidArgumentException;
use RuntimeException;

final class ModelHubWenanService
{
    private const MODEL = 'qwen3.8-flash';
    private const MAX_OUTPUT_TOKENS = 1024;
    public static function enhance(string $requestId, string $text): array
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        if (AppAccessService::assertTenantAvailable($tenantId, WenanEnhanceService::LLM_APP_CODE) !== null) {
            throw new RuntimeException('对话应用未开通，暂无法处理文案');
        }
        // 使用原对话应用的启停状态。模型执行继续走 Model Hub。
        $llmStatus = AigcLlmConfig::where('tenant_id', $tenantId)->value('status');
        if ((int)($llmStatus ?? 1) !== 1) {
            throw new RuntimeException('对话应用已停用');
        }
        $messages = WenanEnhanceService::geoTopicMessages($text);
        self::checkSensitiveWords($tenantId, $messages[1]['content']);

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
        ], static function (string $capability, string $model, array $parameters) use ($client, $messages): array {
            $receipt = $client->completeMessages($model, $messages, self::MAX_OUTPUT_TOKENS);
            if ($receipt['status'] === 'success') {
                try {
                    $receipt['result']['reply'] = WenanEnhanceService::validateGeoTopicResult(
                        $receipt['result']['reply'], $parameters['text']
                    );
                } catch (Exception) {
                    // 原文案校验拒绝的结果不展示，已发生的真实用量仍进入结算。
                    $receipt['result']['error_code'] = 'invalid_wenan_output';
                    unset($receipt['result']['reply']);
                }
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
        if ($call['status'] === 'settled' && isset($result['reply'])) {
            // 页面只在生成和结算完成后应用新选题。
            $data['text'] = (string)$result['reply'];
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
