<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\common\service\model_hub\ModelHubAudioClient;
use app\common\service\model_hub\ModelHubAudioService;
use app\common\service\model_hub\ModelHubChatClient;
use app\common\model\ai\ModelHubCall;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\model_hub\ModelHubImageTestService;
use app\common\service\model_hub\ModelHubMediaWebhook;
use app\common\service\model_hub\ModelHubRuntimeService;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\model_hub\ModelHubVideoTestService;
use InvalidArgumentException;
use RuntimeException;
use think\Response;
use think\response\Json;
use Throwable;

final class ModelHubController extends BaseApiController
{
    private const TEST_MODEL = 'qwen3.8-flash';
    private const IMAGE_TEST_MODEL = 'qwen-image-3.0-pro';
    public const NOTIFY_PATH = 'api/v1.model_hub/notify';

    public function isNotNeedLogin(): bool
    {
        // 多应用路由可能已从 pathinfo 剥离 /api 前缀。
        $path = trim($this->request->pathinfo(), '/');
        return $this->request->isPost() && $this->request->action() === 'notify'
            && in_array($path, [self::NOTIFY_PATH, 'v1.model_hub/notify'], true);
    }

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

    public function imageTestModels(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        try {
            $models = ModelHubImageClient::configured()->textImageModels();
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        return $this->data(['models' => $models])->header(['Cache-Control' => 'no-store']);
    }

    public function imageTest(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }
        if ((int)($this->request->userId ?? 0) <= 0) {
            return $this->fail('请先登录');
        }

        $requestId = $this->request->post('request_id');
        $prompt = $this->request->post('prompt');
        $provider = $this->request->post('provider', null, null);
        $model = $this->request->post('model', null, null);
        $size = $this->request->post('size', null, null);
        if (!is_string($requestId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            return $this->fail('request_id 必须是 1 至 64 位字母、数字或 . _ : -');
        }
        $prompt = is_string($prompt) ? trim($prompt) : '';
        if ($prompt === '' || mb_strlen($prompt, 'UTF-8') > 2000) {
            return $this->fail('请填写 1 至 2000 字的提示词');
        }
        if ($provider === null && $model === null && $size === null) {
            $provider = 'bailian';
            $model = self::IMAGE_TEST_MODEL;
        } elseif (!ModelHubImageClient::isRoute($provider, $model) || !ModelHubImageClient::isSize($size)) {
            return $this->fail('请选择有效的供应商、模型和生图分辨率');
        }

        try {
            $call = ModelHubImageTestService::submit((int)$this->request->userId, $requestId, $provider, $model, $prompt, $size);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        return $this->imageResponse($call, $requestId);
    }

    public function imageTestStatus(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        $input = $this->request->get('call_id');
        $id = $input === null ? null : filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return $this->fail('图片测试任务号无效');
        }
        try {
            $call = ModelHubImageTestService::status($id, (int)$this->request->userId);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        if ($call->isEmpty()) {
            return $id === null ? $this->data([])->header(['Cache-Control' => 'no-store']) : $this->fail('图片测试任务不存在');
        }
        return $this->imageResponse($call, (string)($call['result']['request_id'] ?? ''));
    }

    private function imageResponse(ModelHubCall $call, string $requestId): Json
    {
        $result = (array)$call['result'];
        $data = [
            'call_id' => (int)$call['id'],
            'request_id' => $requestId,
            'model' => (string)$call['model'],
            'mock' => false,
            'status' => $call['status'] === 'running' ? 'reserved' : (string)$call['status'],
            'reason' => (string)($call['reason'] ?: ($result['error_code'] ?? '')),
            'estimated_units' => (int)$call['estimated_units'],
            'actual_units' => $call['actual_units'] === null ? null : (int)$call['actual_units'],
            'reserved_points' => number_format((float)$call['reserved_points'], 2, '.', ''),
            'charged_points' => number_format((float)$call['charged_points'], 2, '.', ''),
            'model_hub_request_id' => (string)($result['model_hub_request_id'] ?? ''),
        ];
        $data += array_intersect_key($result, ['image_status' => true, 'gateway_image_task_id' => true, 'provider' => true, 'size' => true]);
        if ($call['status'] === 'settled' && isset($result['images'])) {
            $data['images'] = $result['images'];
        }

        return $this->data($data)->header(['Cache-Control' => 'no-store']);
    }

    public function videoTestModels(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        try {
            $models = ModelHubVideoTestService::client()->textVideoModels();
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        return $this->data(['models' => $models])->header(['Cache-Control' => 'no-store']);
    }

    public function videoTest(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }
        $userId = (int)($this->request->userId ?? 0);
        if ($userId <= 0) {
            return $this->fail('请先登录');
        }
        $requestId = $this->request->post('request_id');
        $prompt = $this->request->post('prompt');
        $provider = $this->request->post('provider', 'bailian');
        $model = $this->request->post('model', $provider === 'ark' ? 'doubao-seedance-2-0-fast-260128' : 'wan3.0-video');
        $size = $this->request->post('size', null, null);
        $seconds = $this->request->post('seconds', null, null);
        if (!is_string($requestId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            return $this->fail('request_id 必须是 1 至 64 位字母、数字或 . _ : -');
        }
        $prompt = is_string($prompt) ? trim($prompt) : '';
        if ($prompt === '' || mb_strlen($prompt, 'UTF-8') > 2000) {
            return $this->fail('请填写 1 至 2000 字的提示词');
        }
        if (!ModelHubVideoClient::isRoute($provider, $model)) {
            return $this->fail('供应商或模型名称无效');
        }
        if (!ModelHubVideoClient::isSize($size)) {
            return $this->fail('请填写视频尺寸，格式为宽x高，例如 1280x720');
        }
        // 表单和 JSON 均可提交秒数，转成网关统一的 uint32 正整数。
        if (!(is_int($seconds) || is_string($seconds)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$seconds)
            || (int)$seconds > 4294967295) {
            return $this->fail('请填写有效的视频时长（正整数秒）');
        }
        try {
            $call = ModelHubVideoTestService::submit($userId, $requestId, $provider, $model, $prompt, $size, (int)$seconds);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        return $this->data(ModelHubVideoTestService::describe($call))->header(['Cache-Control' => 'no-store']);
    }

    public function videoTestStatus(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        $callId = $this->request->get('call_id');
        if (filter_var($callId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return $this->fail('视频测试任务号无效');
        }
        $call = ModelHubVideoTestService::ownedCall((int)$callId, (int)($this->request->userId ?? 0));
        if ($call->isEmpty()) {
            return $this->fail('视频测试任务不存在');
        }
        return $this->data(ModelHubVideoTestService::describe(ModelHubVideoTestService::refresh($call)))
            ->header(['Cache-Control' => 'no-store']);
    }

    public function videoTestContent(): Response
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求')->code(405);
        }
        $callId = $this->request->get('call_id');
        if (filter_var($callId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return $this->fail('视频测试任务号无效')->code(400);
        }
        $call = ModelHubVideoTestService::ownedCall((int)$callId, (int)($this->request->userId ?? 0));
        if ($call->isEmpty()) {
            return $this->fail('视频测试任务不存在')->code(404);
        }
        if ($call['status'] !== 'settled') {
            return $this->fail('视频尚未完成')->code(409);
        }
        try {
            $media = ModelHubVideoTestService::client()->content((string)($call['result']['gateway_video_id'] ?? ''));
        } catch (RuntimeException $error) {
            return $this->fail($error->getMessage())->code(502);
        } catch (Throwable) {
            return $this->fail('视频暂时无法下载')->code(502);
        }
        return response($media['body'], 200, [
            'Content-Type' => $media['type'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }


    public function audioModels(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        try {
            $models = ModelHubAudioClient::configured()->models();
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        return $this->data(['models' => $models])->header(['Cache-Control' => 'no-store']);
    }

    public function audioGenerate(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }
        $userId = (int)($this->request->userId ?? 0);
        if ($userId <= 0) {
            return $this->fail('请先登录');
        }
        $requestId = $this->request->post('request_id', null, null);
        $prompt = $this->request->post('prompt', null, null);
        $provider = $this->request->post('provider', 'ark', null);
        $model = $this->request->post('model', 'doubao-seed-audio-1-5-261128', null);
        $expectedPoints = $this->request->post('expected_reserved_points', null, null);
        if (!ModelHubAudioService::isRequestId($requestId)) {
            return $this->fail('request_id 必须是 1 至 64 位字母、数字或 . _ : -');
        }
        if ($expectedPoints !== null && (!is_string($expectedPoints)
            || preg_match('/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/', $expectedPoints) !== 1)) {
            return $this->fail('预计积分格式无效');
        }
        if (!is_string($prompt) || trim($prompt) === '' || preg_match('//u', $prompt) !== 1) {
            return $this->fail('请填写有效的音频提示词');
        }
        if (!ModelHubAudioClient::isRoute($provider, $model)) {
            return $this->fail('供应商或模型名称无效');
        }
        try {
            $call = ModelHubAudioService::submit($userId, $requestId, $provider, $model, trim($prompt), $expectedPoints);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        return $this->data(ModelHubAudioService::describe($call))->header(['Cache-Control' => 'no-store']);
    }

    public function audioStatus(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        $callId = $this->request->get('call_id');
        $requestId = $this->request->get('request_id', null, null);
        if ($callId !== null && $requestId !== null) {
            return $this->fail('请选择一种音频任务编号');
        }
        $selector = $requestId ?? filter_var($callId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($selector === false || ($requestId !== null && !ModelHubAudioService::isRequestId($requestId))) {
            return $this->fail('音频任务编号无效');
        }
        try {
            $call = ModelHubAudioService::status((int)($this->request->userId ?? 0), $selector);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
        return $this->data(ModelHubAudioService::describe($call))->header(['Cache-Control' => 'no-store']);
    }

    public function audioContent(): Response
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求')->code(405);
        }
        $callId = filter_var($this->request->get('call_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($callId === false) {
            return $this->fail('音频调用单编号无效')->code(400);
        }
        try {
            $call = ModelHubAudioService::status((int)($this->request->userId ?? 0), $callId);
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage())->code(404);
        } catch (RuntimeException $error) {
            return $this->fail($error->getMessage())->code(502);
        }
        try {
            $bytes = ModelHubAudioService::content($call);
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage())->code(409);
        } catch (Throwable) {
            return $this->fail('音频暂时无法下载')->code(502);
        }
        return response($bytes, 200, [
            'Content-Type' => 'audio/wav',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function notify(): Response
    {
        if (!$this->request->isPost()) {
            return response('', 405);
        }
        $body = $this->request->getInput();
        if (!ModelHubMediaWebhook::verifyNotification(
            (string)$this->request->header('x-model-hub-webhook-id', ''),
            (string)$this->request->header('x-model-hub-timestamp', ''),
            (string)$this->request->header('x-model-hub-signature', ''),
            $body
        )) {
            return response('', 401);
        }
        $event = json_decode($body, true, 32);
        if (!is_array($event)) {
            return response('', 400);
        }
        return response('', ModelHubMediaWebhook::dispatch($event));
    }
}
