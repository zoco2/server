<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\ModelHubCall;
use RuntimeException;

final class ModelHubWenanService
{
    private const MODEL = 'qwen3.8-flash';
    private const MAX_OUTPUT_TOKENS = 1024;
    private const MAX_OUTPUT_LENGTH = 300;
    private const MAX_TITLE_LENGTH = 120;
    private const MAX_TITLE_COUNT = 6;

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

    // 与旧 GEO 候选标题场景实际发送的系统提示词一致。
    private const TITLES_PROMPT = '围绕同一选题方向拟定 6 个中文宣传稿标题，覆盖不同读者的搜索意图。每行只写一个「标题｜类别」，类别用 2 至 8 个字概括。只输出候选列表，避免虚构数据和绝对化宣传。每个标题最多 120 字。';
    private const TITLE_META_PATTERN = '/<(?:think|reasoning)>|用户让我|用户要求|我需要|首先，我|首先我|任务描述|场景约束|字数上限|原文是|占位符'
        . '|根据任务|仔细阅读|硬性规则|输出铁律|嗯，用户|好的，用户|让我优化|让我美化/iu';

    public static function enhance(string $requestId, string $text): array
    {
        $userContent = implode("\n", [
            '补充：' . self::GEO_HINT,
            '场景：通用文案（最多300字）',
            '原文：' . $text,
            '请强化后只返回文案正文。',
        ]);
        $call = self::run(
            'wenan-enhance:' . $requestId,
            ['text' => $text],
            [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                ['role' => 'user', 'content' => $userContent],
            ],
            static function (array $result): array {
                // 以服务端字数上限为准，并保存最终文本供同请求号重放。
                $result['reply'] = mb_substr(trim($result['reply']), 0, self::MAX_OUTPUT_LENGTH, 'UTF-8');
                return $result;
            }
        );

        $data = self::responseData($call, $requestId);
        if ($call['status'] === 'settled') {
            // 页面只在生成和结算完成后应用新选题。
            $data['text'] = (string)($call['result']['reply'] ?? '');
        }
        return $data;
    }

    public static function expandTitles(string $requestId, string $text, string $hint): array
    {
        $userContent = ($hint === '' ? '' : "补充：{$hint}\n") . '选题方向：' . $text;
        $call = self::run(
            'wenan-expand-titles:' . $requestId,
            ['text' => $text, 'hint' => $hint],
            [
                ['role' => 'system', 'content' => self::TITLES_PROMPT],
                ['role' => 'user', 'content' => $userContent],
            ],
            static function (array $result): array {
                $titles = self::titleCandidates($result['reply']);
                if ($titles === []) {
                    // 标题格式错误仍保留原回执，Runtime 按已确认的用量结算。
                    $result['error_code'] = 'invalid_geo_titles_output';
                } else {
                    $result['titles'] = $titles;
                }
                return $result;
            },
            allowEmptyReply: true
        );

        $data = self::responseData($call, $requestId);
        if ($call['status'] === 'settled' && isset($call['result']['titles'])) {
            $data['titles'] = $call['result']['titles'];
        }
        return $data;
    }

    /**
     * @param list<array{role:string,content:string}> $messages
     * @param callable(array): array $formatResult
     */
    private static function run(
        string $requestKey,
        array $parameters,
        array $messages,
        callable $formatResult,
        bool $allowEmptyReply = false
    ): ModelHubCall {
        $apiKey = trim((string)env('model_hub.api_key', ''));
        if ($apiKey === '') {
            throw new RuntimeException('请在 Server 配置 Model Hub 的 API Key');
        }
        $client = new ModelHubChatClient((string)env('model_hub.base_url', 'http://127.0.0.1:8080'), $apiKey);

        // 各文案操作使用独立的请求号命名空间。预占 10 点，按上游实报用量结算。
        return ModelHubRuntimeService::run($requestKey, [
            'capability' => 'chat',
            'model' => self::MODEL,
            'estimated_units' => 10_000,
            'parameters' => $parameters,
        ], static function (string $capability, string $model) use ($client, $messages, $formatResult, $allowEmptyReply): array {
            $receipt = $client->completeMessages($model, $messages, self::MAX_OUTPUT_TOKENS, $allowEmptyReply);
            if ($receipt['status'] === 'success') {
                $receipt['result'] = $formatResult($receipt['result']);
            }
            return $receipt;
        });
    }

    private static function responseData(ModelHubCall $call, string $requestId): array
    {
        $result = (array)$call['result'];
        return [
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
    }

    /** @return list<array{title:string,category:string}> */
    private static function titleCandidates(string $reply): array
    {
        $visible = preg_replace('~<(think|reasoning)>.*?(?:</\1>|\z)~is', '', $reply) ?? '';
        $titles = [];
        foreach (preg_split('/\R/u', $visible) ?: [] as $line) {
            $line = trim(preg_replace('/^(?:[-*•]\s+|\d+[.、)．）]\s*)/u', '', trim($line)) ?? '');
            if ($line === '' || str_starts_with($line, '```') || preg_match('/[:：]$/u', $line)) {
                continue;
            }
            $category = '';
            if (preg_match('/^(.*?)\s*[｜|]\s*([^｜|]{2,12})$/u', $line, $match)) {
                $line = trim($match[1]);
                $category = trim($match[2]);
            }
            if ($line === '' || mb_strlen($line, 'UTF-8') > self::MAX_TITLE_LENGTH || isset($titles[$line])
                || preg_match(self::TITLE_META_PATTERN, $line)) {
                continue;
            }
            $titles[$line] = ['title' => $line, 'category' => $category];
            if (count($titles) === self::MAX_TITLE_COUNT) {
                break;
            }
        }
        return array_values($titles);
    }
}
