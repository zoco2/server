<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_canvas;

use app\api\controller\BaseApiController;
use app\common\service\app\AppAccessService;
use app\common\service\app\aigc_canvas\CanvasRequestInput;
use app\common\service\app\aigc_llm\agent\AgentSpeechTool;
use app\common\service\app\aigc_llm\agent\AgentStore;
use app\common\service\FileService;
use app\common\service\open_platform\OpenException;

/** Direct, explicitly quoted narration. No LLM planning, songs or preview-file URLs. */
class AudioController extends BaseApiController
{
    private function handle(string $method, callable $work)
    {
        $tenant = (int)$this->request->tenantId;
        $user = (int)$this->userId;
        try {
            if ($method !== strtoupper($this->request->method())) return $this->fail('请求方式不正确');
            if ($tenant < 1 || $user < 1) return $this->fail('请先登录');
            $denied = AppAccessService::assertTenantCanUse($tenant, 'aigc_canvas', $user);
            if ($denied) return $denied;
            return $this->success('', $work($tenant, $user));
        } catch (\InvalidArgumentException|OpenException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            if ($e instanceof \RuntimeException && str_contains($e->getMessage(), '不足')) {
                return $this->fail('可用余额不足，请核对账户后重新生成');
            }
            \think\facade\Log::error('Canvas speech: '.get_class($e));
            return $this->fail('配音服务暂不可用，请稍后重试或查询原任务');
        }
    }

    public function options()
    {
        return $this->handle('GET', static function (int $tenant) {
            $services = AgentSpeechTool::defaultServices($tenant);
            $limit = $services['long'] !== '' ? 10000 : ($services['short'] !== '' ? 500 : 0);
            return ['available' => $limit > 0, 'max_characters' => $limit];
        });
    }

    private function input(array $allowed): array
    {
        $input = CanvasRequestInput::post($this->request);
        if (array_diff(array_keys($input), $allowed)) {
            throw new \InvalidArgumentException('此配音服务只支持使用默认音色朗读正文');
        }
        foreach ($allowed as $key) {
            if (!isset($input[$key]) || !is_string($input[$key]) || $input[$key] === '') {
                throw new \InvalidArgumentException('请填写配音正文并确认报价');
            }
        }
        return $input;
    }

    private static function prepare(int $tenant, int $user, string $text): array
    {
        $run = ['id' => 0, 'tenant_id' => $tenant, 'preferences' => [
            '_audio_defaults' => ['speech' => AgentSpeechTool::defaultServices($tenant)]
        ]];
        $prepared = AgentSpeechTool::prepare($run, ['text' => $text]);
        $prepared['params']['quote_id'] = hash('sha256', AgentStore::encode([
            $tenant, $user, $text, $prepared['speech_payload'], $prepared['quote']
        ]));
        return $prepared;
    }

    public function estimate()
    {
        return $this->handle('POST', function (int $tenant, int $user) {
            $input = $this->input(['text']);
            $prepared = self::prepare($tenant, $user, $input['text']);
            return ['user_charge_points' => $prepared['quote']['user'], 'quote_id' => $prepared['params']['quote_id']];
        });
    }

    public function generate()
    {
        return $this->handle('POST', function (int $tenant, int $user) {
            $input = $this->input(['text', 'quote_id', 'request_id']);
            $receipt = AgentSpeechTool::canvasReceipt($tenant, $user, $input['request_id']);
            if ($receipt) {
                $summary = $receipt['request_summary'];
                if (($summary['quote_id'] ?? '') !== $input['quote_id'] || ($summary['prompt'] ?? '') !== $input['text']) {
                    throw new \InvalidArgumentException('同一个配音请求不能更换正文或报价');
                }
                return self::view(AgentSpeechTool::query($tenant, $user, (int)$receipt['id'], true));
            }
            $prepared = self::prepare($tenant, $user, $input['text']);
            if (!hash_equals($prepared['params']['quote_id'], $input['quote_id'])) {
                throw new \InvalidArgumentException('正文或配音价格已变更，请重新估算');
            }
            return self::view(AgentSpeechTool::submitCanvas($tenant, $user, $prepared, $input['request_id']));
        });
    }

    public function detail()
    {
        return $this->handle('GET', function (int $tenant, int $user) {
            $key = $this->request->get('request_id', '');
            $id = $this->request->get('id', '');
            if ($key !== '' && $id === '' && is_string($key)) {
                $receipt = AgentSpeechTool::canvasReceipt($tenant, $user, $key);
                if (!$receipt) throw new \InvalidArgumentException('尚未查到此配音请求');
                $id = (string)$receipt['id'];
            } elseif ($key !== '' || !is_scalar($id) || !preg_match('/^[1-9][0-9]{0,15}$/D', (string)$id)) {
                throw new \InvalidArgumentException('音频任务编号无效');
            }
            return self::view(AgentSpeechTool::query($tenant, $user, (int)$id, true));
        });
    }

    private static function view(array $task): array
    {
        $status = $task['status'];
        $url = '';
        $error = '';
        if ($status === 'success') {
            $file = $task['results'][0] ?? [];
            if (!empty($file['audio_uri'])) {
                $url = FileService::getFileUrlByStorage($file['audio_uri'], $file['storage_scope'] ?? '',
                    $file['storage_engine'] ?? '', $file['storage_domain'] ?? '');
            }
            if ($url === '') $status = 'needs_review';
        }
        if ($status === 'failed') $error = '本次配音失败，已释放预占积分';
        elseif ($status === 'needs_review') {
            $status = 'review';
            $error = '配音结果待核对，请查询原任务';
        } elseif ($status !== 'success') $status = 'running';
        return ['task_id' => (int)$task['task_id'], 'status' => $status, 'audio_url' => $url, 'error' => $error];
    }
}
