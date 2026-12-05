<?php

declare(strict_types=1);

namespace app\api\controller;

use app\common\service\power\MarketTextModelRuntimeService;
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

        $tenantId = (int) ($this->request->tenantId ?? 0);
        if ($tenantId <= 0) {
            return json(['error' => '当前站点未配置算力租户'], 503);
        }

        try {
            $model = MarketTextModelRuntimeService::resolveModel($tenantId, '');
        } catch (Exception $exception) {
            return json(['error' => '当前站点暂无可用文本模型'], 503);
        }

        if ($this->request->header('accept') === 'application/x-ndjson') {
            $this->streamText($model, trim($prompt));
        }

        try {
            $text = MarketTextModelRuntimeService::generatePublicText($model, trim($prompt));
        } catch (Exception $exception) {
            return json(['error' => 'ModelHub 文本生成失败'], 502);
        }

        if (!is_string($text) || trim($text) === '') {
            return json(['error' => 'ModelHub 未返回生成文本'], 502);
        }

        return json(['text' => $text]);
    }

    private function streamText(array $model, string $prompt): void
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
            $text = MarketTextModelRuntimeService::generatePublicText($model, $prompt, static function (string $event, array $data) use ($send): void {
                if ($event === 'delta') {
                    $send(['delta' => $data['delta']]);
                }
            });
            $send(trim($text) === '' ? ['error' => '未收到生成文本'] : ['text' => $text]);
        } catch (\Throwable $exception) {
            $send(['error' => '文案生成失败，请重试。']);
        }
        exit;
    }
}
