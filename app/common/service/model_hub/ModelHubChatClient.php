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
     * @param array{provider?: 'ark'|'bailian'|'gemini', reasoning_effort?: string, tools?: array, tool_choice?: string, timeout_seconds?: int, temperature?: float, enable_thinking?: bool, thinking_budget?: int, enable_search?: bool, search_options?: array, remix_vision?: bool, response_format?: array} $options
     * @return array{status: 'success'|'failed'|'unknown', usage_units?: int, result: array}
     */
    public function completeMessages(
        string $model,
        array $messages,
        int $maxOutputTokens,
        bool $allowEmptyReply = false,
        array $options = []
    ): array {
        $provider = $options['provider'] ?? 'bailian';
        $thinking = match ($provider) {
            'ark' => ['thinking' => ['type' => !empty($options['enable_thinking']) ? 'enabled' : 'disabled']]
                + array_intersect_key($options, ['response_format' => true])
                + (!empty($options['enable_thinking']) ? array_intersect_key($options, ['reasoning_effort' => true]) : []),
            'gemini' => array_intersect_key($options, ['reasoning_effort' => true]),
            'bailian' => ['enable_thinking' => $options['enable_thinking'] ?? false]
                + array_intersect_key($options, ['thinking_budget' => true, 'enable_search' => true, 'search_options' => true]),
            default => throw new InvalidArgumentException('不支持的 Model Hub 对话渠道'),
        };
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => false,
            'max_tokens' => $maxOutputTokens,
        ] + $thinking + array_intersect_key($options, ['tools' => true, 'tool_choice' => true, 'temperature' => true]);
        $response = Requests::post($this->endpoint, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Model-Hub-Provider' => $provider,
        ] + (!empty($options['remix_vision']) ? ['X-Remix-Vision' => '1'] : []), json_encode($payload, JSON_THROW_ON_ERROR), [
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
            // A local vision gate can refuse the request before dispatch. Never mark
            // a response with a request identifier or usage as safe for replay.
            if (!empty($options['remix_vision']) && $status === 503 && $errorCode === 'offline_mode'
                && $result['model_hub_request_id'] === '' && !isset($body['id']) && !isset($body['request_id'])
                && !isset($body['usage']) && !isset($body['usage_units']) && !isset($response->headers['x-model-hub-usage-source'])) {
                $result['offline_rejection'] = true;
            }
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

        // 仅接受网关已与原始回执逐项核对的用量。Helium 的总量可另含推理，直接用实报总数。
        $input = $usage['prompt_tokens'] ?? null;
        $output = $usage['completion_tokens'] ?? null;
        $total = $usage['total_tokens'] ?? null;
        if (($response->headers['x-model-hub-usage-source'] ?? '') === 'upstream'
            && is_int($input) && $input >= 0 && is_int($output) && $output >= 0
            && is_int($total) && $total > 0
            && ($total - $input === $output
                || ($provider === 'gemini' && $model === 'gemini-helium' && $input > 0 && $total - $input > $output))
        ) {
            $receipt['usage_units'] = $total;
        }

        return $receipt;
    }

    public function streamMessages(
        string $model,
        array $messages,
        int $maxOutputTokens,
        callable $onDelta,
        ?float $temperature = null
    ): string
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => $maxOutputTokens,
            'stream' => true,
            'enable_thinking' => false,
        ];
        if ($temperature !== null) {
            $payload['temperature'] = $temperature;
        }
        $curl = curl_init($this->endpoint);
        $text = '';
        $pending = '';
        $done = false;
        $failed = false;
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $this->apiKey,
                    'Accept: text/event-stream',
                    'X-Model-Hub-Provider: bailian',
                ],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_setopt($curl, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$pending, &$text, &$done, &$failed, $onDelta): int {
                if (curl_getinfo($handle, CURLINFO_HTTP_CODE) !== 200) {
                    return strlen($chunk);
                }

                $pending .= $chunk;
                while (($newline = strpos($pending, "\n")) !== false) {
                    $line = substr($pending, 0, $newline);
                    $pending = substr($pending, $newline + 1);
                    if (!str_starts_with($line, 'data:')) {
                        continue;
                    }

                    $data = trim(substr($line, 5));
                    if ($data === '[DONE]') {
                        $done = true;
                        continue;
                    }
                    $event = json_decode($data, true);
                    $failed = $failed || isset($event['error']);
                    $delta = $event['choices'][0]['delta']['content'] ?? null;
                    if (!$failed && !$done && is_string($delta) && $delta !== '') {
                        $text .= $delta;
                        $onDelta($delta);
                    }
                }

                return strlen($chunk);
            });

            if (curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200 || !$done || $failed) {
                throw new \RuntimeException('ModelHub 文本生成失败');
            }

            return $text;
        } finally {
            curl_close($curl);
        }
    }
}
