<?php

declare(strict_types=1);

namespace app\api\controller;

use app\api\logic\merchant\StoreDesignLogic;
use app\common\service\model_hub\ModelHubChatClient;
use Exception;
use InvalidArgumentException;
use think\response\Json;
use Throwable;

class LlmController extends BaseApiController
{
    private const MODEL = 'qwen3.8-flash';

    public array $notNeedLogin = ['generate'];

    public function generate(): Json
    {
        if (!$this->request->isPost()) {
            return json(['error' => '仅支持 POST 请求'], 405)->header(['Allow' => 'POST']);
        }

        $payload = $this->request->post();
        $storefrontReview = (bool)array_intersect_key($payload, array_flip(['store_id', 'feature', 'previous_draft', 'experience']));
        if ($storefrontReview) {
            $storeId = $payload['store_id'] ?? null;
            $feature = $payload['feature'] ?? null;
            $previous = $payload['previous_draft'] ?? '';
            $experience = $payload['experience'] ?? '';
            if ((!is_int($storeId) && !is_string($storeId))
                || filter_var($storeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
                || !is_string($feature) || !preg_match('/^[a-z_]{1,40}$/D', $feature)
                || !is_string($previous) || strlen($previous) > 6000 || preg_match('//u', $previous) !== 1
                || !is_string($experience) || strlen($experience) > 4000 || preg_match('//u', $experience) !== 1
                || array_key_exists('prompt', $payload)) {
                return json(['error' => '门店文案请求参数无效'], 400);
            }
            $experience = trim($experience);
            if (str_starts_with($feature, 'review_') && $experience === '') {
                return json(['error' => '请先填写一句你实际体验过的内容'], 422);
            }
            try {
                $messages = StoreDesignLogic::storefrontReviewMessages((int)$storeId, $feature, trim($previous), $experience);
            } catch (InvalidArgumentException $exception) {
                return json(['error' => '此门店的文案入口暂不可用'], 404);
            } catch (Throwable $exception) {
                return json(['error' => '门店文案资料读取失败'], 503);
            }
        } else {
            $prompt = $payload['prompt'] ?? null;
            if (!is_string($prompt) || trim($prompt) === '' || strlen($prompt) > 24000) {
                return json(['error' => 'prompt 必须是非空文本，且最多 24000 字节'], 400);
            }
            if (preg_match('//u', $prompt) !== 1) {
                return json(['error' => 'prompt 必须使用有效的 UTF-8 编码'], 400);
            }
            $messages = [['role' => 'user', 'content' => trim($prompt)]];
        }

        try {
            $client = new ModelHubChatClient(
                (string) env('model_hub.base_url', 'http://127.0.0.1:8080'),
                (string) env('model_hub.api_key', '')
            );
        } catch (InvalidArgumentException $exception) {
            return json(['error' => 'ModelHub 直连渠道未配置'], 503);
        }

        if ($this->request->header('accept') === 'application/x-ndjson') {
            $this->streamText($client, $messages, $storefrontReview);
        }

        try {
            $result = $client->completeMessages(self::MODEL, $messages, 1024, false, ['timeout_seconds' => 60]);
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
        if ($storefrontReview && self::hasDraftPlaceholder($text)) {
            return json(['error' => '文案包含未填写的内容，请重新生成'], 502);
        }

        return json(['text' => $text]);
    }

    private static function hasDraftPlaceholder(string $text): bool
    {
        return preg_match('/\[(?:[^\]\r\n]{1,40})\]|【(?:具体|填写|待补充|此处|满意\/一般)[^】\r\n]{0,40}】|\{\{[^{}\r\n]{1,40}\}\}/u', $text) === 1;
    }

    private function streamText(ModelHubChatClient $client, array $messages, bool $storefrontReview): void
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
            $text = $client->streamMessages(self::MODEL, $messages, 1024, static fn (string $delta) => $send(['delta' => $delta]));
            if ($storefrontReview && self::hasDraftPlaceholder($text)) {
                $send(['error' => '文案包含未填写的内容，请重新生成']);
                exit;
            }
            $send(trim($text) === '' ? ['error' => '未收到生成文本'] : ['text' => $text]);
        } catch (\Throwable $exception) {
            $send(['error' => '文案生成失败，请重试。']);
        }
        exit;
    }
}
