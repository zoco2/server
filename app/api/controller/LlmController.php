<?php

declare(strict_types=1);

namespace app\api\controller;

use app\common\service\model_hub\ModelHubChatClient;
use Exception;
use InvalidArgumentException;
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

        try {
            $client = new ModelHubChatClient(
                (string) env('model_hub.base_url', 'http://127.0.0.1:8080'),
                (string) env('model_hub.api_key', '')
            );
        } catch (InvalidArgumentException $exception) {
            return json(['error' => 'ModelHub 直连渠道未配置'], 503);
        }

        $model = trim((string) env('model_hub.model', '')) ?: 'qwen3.8-flash';
        $messages = [['role' => 'user', 'content' => trim($prompt)]];
        if ($this->request->header('accept') === 'application/x-ndjson') {
            $this->streamText($client, $model, $messages);
        }

        try {
            $result = $client->completeMessages($model, $messages, 1024, false, ['timeout_seconds' => 60]);
            if ($result['status'] !== 'success') {
                return json(['error' => 'ModelHub 文本生成失败'], 502);
            }
            $text = $result['result']['reply'];
        } catch (Exception $exception) {
            return json(['error' => 'ModelHub 文本生成失败'], 502);
        }

        if (!is_string($text) || trim($text) === '') {
            return json(['error' => 'ModelHub 未返回生成文本'], 502);
        }

        return json(['text' => $text]);
    }

    private function streamText(ModelHubChatClient $client, string $model, array $messages): void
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
            $text = $client->streamMessages($model, $messages, 1024, static fn (string $delta) => $send(['delta' => $delta]));
            $send(trim($text) === '' ? ['error' => '未收到生成文本'] : ['text' => $text]);
        } catch (\Throwable $exception) {
            $send(['error' => '文案生成失败，请重试。']);
        }
        exit;
    }
}
