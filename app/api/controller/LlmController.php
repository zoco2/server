<?php

declare(strict_types=1);

namespace app\api\controller;

use app\common\service\app\aigc_llm\AigcLlmGenerateRequest;
use app\common\service\app\aigc_llm\OpenAiCompatibleLlmProvider;
use Exception;
use think\response\Json;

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

        if (preg_match('//u', $prompt) !== 1) {
            return json(['error' => 'prompt 必须使用有效的 UTF-8 编码'], 400);
        }

        $baseUrl = rtrim(trim((string) env('model_hub.base_url', '')), '/');
        $apiKey = trim((string) env('model_hub.api_key', ''));
        $model = trim((string) env('model_hub.model', ''));
        $url = parse_url($baseUrl);
        if (!$url || !in_array($url['scheme'] ?? '', ['http', 'https'], true)
            || empty($url['host']) || isset($url['pass'])
            || isset($url['user']) || isset($url['query']) || isset($url['fragment'])
            || !empty($url['path']) || $apiKey === '' || preg_match('/[\r\n]/', $apiKey) || $model === '') {
            return json(['error' => 'ModelHub 直连渠道未配置'], 503);
        }

        $stream = $this->request->header('accept') === 'application/x-ndjson';
        $request = new AigcLlmGenerateRequest(
            tenantId: (int) ($this->request->tenantId ?? 0),
            userId: 0,
            sessionId: 0,
            channelCode: 'model_hub',
            modelCode: $model,
            messages: [['role' => 'user', 'content' => trim($prompt)]],
            modelConfig: ['config_json' => ['max_tokens' => 1024]],
            channelConfig: [
                'base_url' => $baseUrl,
                'api_key' => $apiKey,
                'stream_path' => '/v1/chat/completions',
                'include_channel' => 0,
                'ssl_verify' => 1,
                'timeout' => 60,
            ],
            stream: $stream
        );
        if ($stream) {
            $this->streamText($request);
        }

        try {
            $text = $this->generateText($request);
        } catch (Exception $exception) {
            return json(['error' => 'ModelHub 文本生成失败'], 502);
        }

        if (!is_string($text) || trim($text) === '') {
            return json(['error' => 'ModelHub 未返回生成文本'], 502);
        }

        return json(['text' => $text]);
    }

    private function generateText(AigcLlmGenerateRequest $request, ?callable $onDelta = null): string
    {
        $text = '';
        foreach ((new OpenAiCompatibleLlmProvider())->stream($request) as $event) {
            if (($event['type'] ?? '') === 'delta' && ($delta = $event['content'] ?? '') !== '') {
                $text .= $delta;
                $onDelta?->__invoke($delta);
            }
        }

        return $text;
    }

    private function streamText(AigcLlmGenerateRequest $request): void
    {
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0 && @ob_end_flush()) {}
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        $send = static function (array $record): void {
            echo json_encode($record, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            flush();
        };
        $send(['started' => true]);
        try {
            $text = $this->generateText($request, static fn (string $delta) => $send(['delta' => $delta]));
            $send(trim($text) === '' ? ['error' => '未收到生成文本'] : ['text' => $text]);
        } catch (\Throwable $exception) {
            $send(['error' => '文案生成失败，请重试。']);
        }
        exit;
    }
}
