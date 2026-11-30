<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\common\service\model_hub\ModelHubChatClient;
use app\common\service\model_hub\ModelHubRuntimeService;
use InvalidArgumentException;
use RuntimeException;
use think\response\Json;

final class ModelHubController extends BaseApiController
{
    private const TEST_MODEL = 'qwen3.8-flash';

    public function chatTest(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }
        if ((int)($this->request->userId ?? 0) <= 0) {
            return $this->fail('请先登录');
        }

        $requestId = $this->request->post('request_id');
        $prompt = $this->request->post('prompt');
        if (!is_string($requestId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            return $this->fail('request_id 必须是 1 至 64 位字母、数字或 . _ : -');
        }
        if (!is_string($prompt) || trim($prompt) === '' || mb_strlen($prompt) > 2000) {
            return $this->fail('请填写 1 至 2000 字的提示词');
        }

        $apiKey = trim((string)env('model_hub.api_key', ''));
        if ($apiKey === '') {
            return $this->fail('请在 Server 配置 Model Hub 的 API Key');
        }
        $baseUrl = trim((string)env('model_hub.base_url', 'http://127.0.0.1:8080'));

        try {
            $client = new ModelHubChatClient($baseUrl, $apiKey);
            $call = ModelHubRuntimeService::run('chat-test:' . $requestId, [
                'capability' => 'chat',
                'model' => self::TEST_MODEL,
                // 首轮联调固定预占 10000 Token，按测试单价折合 10 点。
                'estimated_units' => 10_000,
                'parameters' => ['prompt' => trim($prompt)],
            ], static fn(string $capability, string $model, array $parameters): array =>
                $client->complete($model, $parameters['prompt'])
            );
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }

        return $this->data([
            'call_id' => (int)$call['id'],
            'request_id' => $requestId,
            'model' => (string)$call['model'],
            'mock' => false,
            'status' => (string)$call['status'],
            'reason' => (string)($call['reason'] ?: ($call['result']['error_code'] ?? '')),
            'estimated_units' => (int)$call['estimated_units'],
            'actual_units' => $call['actual_units'] === null ? null : (int)$call['actual_units'],
            'reserved_points' => number_format((float)$call['reserved_points'], 2, '.', ''),
            'charged_points' => number_format((float)$call['charged_points'], 2, '.', ''),
            'reply' => $call['result']['reply'] ?? '',
            'model_hub_request_id' => $call['result']['model_hub_request_id'] ?? '',
        ]);
    }
}
