<?php

declare(strict_types=1);

namespace app\api\controller;

use think\response\Json;
use WpOrg\Requests\Exception as RequestException;
use WpOrg\Requests\Requests;

class LlmController extends BaseApiController
{
    public array $notNeedLogin = ['generate'];

    public function generate(): Json
    {
        if (!$this->request->isPost()) {
            return json(['error' => '仅支持 POST 请求'], 405)->header(['Allow' => 'POST']);
        }

        $prompt = $this->request->post('prompt');
        if (!is_string($prompt) || trim($prompt) === '' || strlen($prompt) > 24000) {
            return json(['error' => 'prompt 必须是非空文本，且最多 24000 字节'], 400);
        }

        $baseUrl = rtrim(trim((string) env('model_hub.base_url', '')), '/');
        $apiKey = trim((string) env('model_hub.api_key', ''));
        $model = trim((string) env('model_hub.model', ''));
        $url = parse_url($baseUrl);
        if (!$url || !in_array($url['scheme'] ?? '', ['http', 'https'], true)
            || empty($url['host']) || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment']) || !empty($url['path'])
            || $apiKey === '' || preg_match('/[\r\n]/', $apiKey) || $model === '') {
            return json(['error' => 'ModelHub 算力中心未配置'], 503);
        }

        $payload = json_encode([
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'max_tokens' => 1024,
            'stream' => false,
        ]);
        if ($payload === false) {
            return json(['error' => 'prompt 必须使用有效的 UTF-8 编码'], 400);
        }

        try {
            $response = Requests::post($baseUrl . '/v1/chat/completions', [
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ], $payload, ['connect_timeout' => 5, 'timeout' => 60, 'follow_redirects' => false]);
        } catch (RequestException $exception) {
            return json(['error' => '无法连接 ModelHub 算力中心'], 502);
        }

        if (!$response->success) {
            return json(['error' => 'ModelHub 文本生成失败'], 502);
        }

        $result = json_decode($response->body, true);
        $text = $result['choices'][0]['message']['content'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            return json(['error' => 'ModelHub 未返回生成文本'], 502);
        }

        return json(['text' => $text]);
    }
}
