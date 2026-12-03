<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use WpOrg\Requests\Requests;

final class ModelHubChatClient
{
    public const MAX_OUTPUT_TOKENS = 128;

    private string $endpoint;
    private string $apiKey;

    public function __construct(string $baseUrl, string $apiKey)
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);
        $apiKey = trim($apiKey);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || $apiKey === '' || preg_match('/[\r\n\x00]/', $apiKey)
        ) {
            throw new InvalidArgumentException('Model Hub 地址或密钥配置无效');
        }

        $this->endpoint = $baseUrl . '/v1/chat/completions';
        $this->apiKey = $apiKey;
    }

    /** @return array{status: 'success'|'failed'|'unknown', usage_units?: int, result: array} */
    public function complete(string $model, string $prompt): array
    {
        return $this->completeMessages($model, [['role' => 'user', 'content' => $prompt]], self::MAX_OUTPUT_TOKENS);
    }

    /**
     * @param list<array{role: string, content: string|list<array>, tool_calls?: array, tool_call_id?: string}> $messages
     * @param array{tools?: array, tool_choice?: string, timeout_seconds?: int} $options
     * @return array{status: 'success'|'failed'|'unknown', usage_units?: int, result: array}
     */
    public function completeMessages(
        string $model,
        array $messages,
        int $maxOutputTokens,
        bool $allowEmptyReply = false,
        array $options = []
    ): array {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => false,
            'max_tokens' => $maxOutputTokens,
            'enable_thinking' => false,
        ] + array_intersect_key($options, ['tools' => true, 'tool_choice' => true]);
        $response = Requests::post($this->endpoint, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Model-Hub-Provider' => 'bailian',
        ], json_encode($payload, JSON_THROW_ON_ERROR), [
            'connect_timeout' => 5,
            'timeout' => $options['timeout_seconds'] ?? 30,
            'follow_redirects' => false,
            'max_bytes' => 1048576,
        ]);

        $result = ['model_hub_request_id' => (string)($response->headers['x-request-id'] ?? '')];
        $body = json_decode($response->body, true);
        if (!is_array($body)) {
            return ['status' => 'unknown', 'result' => $result];
        }

        $errorCode = $body['error']['code'] ?? '';
        if (is_string($errorCode) && $errorCode !== '') {
            $result['error_code'] = $errorCode;
            $status = (int)$response->status_code;
            // 超时、断连及网关故障无法确认上游是否受理。
            $failed = $status >= 400 && $status < 500 && !in_array($status, [408, 499], true);
            return ['status' => $failed ? 'failed' : 'unknown', 'result' => $result];
        }

        $choice = $body['choices'][0] ?? [];
        $message = $choice['message'] ?? null;
        $reply = $message['content'] ?? null;
        $hasReply = is_string($reply) && trim($reply) !== '';
        // 工具调用和无可用标题的回复也可能携带有效的用量回执。
        if ($response->status_code !== 200 || (!$hasReply && !($allowEmptyReply && is_array($message)))) {
            return ['status' => 'unknown', 'result' => $result];
        }

        $result['reply'] = $hasReply ? $reply : '';
        if (is_array($message['tool_calls'] ?? null)) {
            $result['tool_calls'] = array_values($message['tool_calls']);
        }
        if (is_string($choice['finish_reason'] ?? null)) {
            $result['finish_reason'] = $choice['finish_reason'];
        }
        if (is_string($body['id'] ?? null)) {
            $result['completion_id'] = $body['id'];
        }
        $usage = $body['usage'] ?? null;
        if (is_array($usage)) {
            $result['usage'] = $usage;
        }
        $receipt = ['status' => 'success', 'result' => $result];

        // 只有上游实报且总量一致的 Token 用量才能结算。
        $input = $usage['prompt_tokens'] ?? null;
        $output = $usage['completion_tokens'] ?? null;
        $total = $usage['total_tokens'] ?? null;
        if (($response->headers['x-model-hub-usage-source'] ?? '') === 'upstream'
            && is_int($input) && $input >= 0 && is_int($output) && $output >= 0
            && is_int($total) && $total > 0 && $total - $input === $output
        ) {
            $receipt['usage_units'] = $total;
        }

        return $receipt;
    }
}
