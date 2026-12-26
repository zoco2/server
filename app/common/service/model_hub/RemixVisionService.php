<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\model\ai\AiAppTask;
use InvalidArgumentException;
use think\facade\Db;

/** Vision fallback for tenants with no market vision product. */
final class RemixVisionService
{
    private const INPUT = 8192;
    private const OUTPUT = 1200;

    public static function pricing(array $catalog): array
    {
        $vision = [];
        foreach ($catalog['models'] as $model) {
            foreach ($model['providers'] ?? [] as $p) {
                if (($p['id'] ?? '') === 'bailian' && in_array('chat', $p['capabilities'] ?? [], true)
                    && ($p['model_metadata']['chat']['features']['vision'] ?? false) === true) {
                    $vision[$model['id']] = true;
                }
            }
        }
        $options = [];
        foreach (['qwen3.8-flash', 'qwen3.7-plus'] as $id) {
            if (!isset($vision[$id])) continue;
            foreach ($catalog['skus'] as $sku) {
                if (($sku['model'] ?? '') !== $id || ($sku['capability'] ?? '') !== 'chat'
                    || ($sku['variant'] ?? '') !== '' || ($sku['enabled'] ?? false) !== true) continue;
                $tier = $sku['input_tiers'][0] ?? null;
                if ($tier && $tier['max_input_tokens'] < self::INPUT) continue;
                $rates = array_column($tier['rates'] ?? $sku['rates'], 'price_nano', 'metric');
                foreach (['input_tokens','output_tokens','cached_input_tokens'] as $metric) {
                    $rate = $rates[$metric] ?? ($metric === 'cached_input_tokens' ? $rates['input_tokens'] ?? null : null);
                    if (!is_string($rate) || !preg_match('/^[0-9]{1,14}$/D', $rate)) continue 2;
                    $rates[$metric] = (int)$rate;
                }
                $display = static fn(int $price) => ['points'=>$price / 10000000, 'tokens'=>1000000];
                $options[$id] = ['source'=>'model_hub', 'id'=>$id, 'name'=>$id, 'sku'=>$sku['id'],
                    'version'=>$sku['version'], 'rates'=>$rates, 'input'=>$display($rates['input_tokens']),
                    'output'=>$display($rates['output_tokens']), 'catalog_only'=>!empty($catalog['catalog_only'])];
                break;
            }
        }
        if (!$options) throw new InvalidArgumentException('请在 Model Hub 启用百炼 Qwen 视觉模型及对应的对话报价。');
        return reset($options) + ['available'=>array_keys($options)];
    }

    public static function amount(array $rates, int $input, int $output, int $cached = 0): int
    {
        if ($input < 0 || $output < 0 || $input > self::INPUT || $output > self::OUTPUT || $cached < 0 || $cached > $input) {
            throw new InvalidArgumentException('分镜分析用量需核对');
        }
        return intdiv(($input - $cached) * $rates['input_tokens'] + $output * $rates['output_tokens']
            + $cached * $rates['cached_input_tokens'] + 500000, 1000000);
    }

    public static function describe(int $user, int $id, string $attempt, array $price, string $system, string $text, string $sheet): array
    {
        $task = AiAppTask::where('id', $id)->find();
        $rates = $price['rates'];
        $amount = self::amount($rates, self::INPUT, self::OUTPUT);
        $request = ['capability'=>'chat', 'model'=>$price['id'], 'estimated_units'=>self::INPUT+self::OUTPUT,
            'parameters'=>['task'=>$id, 'attempt'=>$attempt, 'sheet_hash'=>hash('sha256', $sheet)]];
        try {
            $client = new ModelHubChatClient((string)env('model_hub.base_url', 'http://127.0.0.1:8080'), (string)env('model_hub.api_key', ''));
            [$call, $fresh] = ModelHubRuntimeService::reserveCall($user, 'remix-vision:'.$attempt, $request, [],
                static fn()=>['estimated_amount_nano'=>$amount, 'sku_id'=>$price['sku'], 'price_version'=>$price['version'], 'provider'=>'bailian']);
        } catch (\Throwable $e) {
            $task->save(['status'=>'failed','finish_time'=>time(),'update_time'=>time()]);
            throw new InvalidArgumentException('分镜分析预占失败，请检查账户余额和模型配置。', 0, $e);
        }
        if (!$fresh) return ['status'=>'pending'];
        try {
            $receipt = $client->completeMessages($price['id'], [
                ['role'=>'system','content'=>$system],
                ['role'=>'user','content'=>[['type'=>'text','text'=>$text],['type'=>'image_url','image_url'=>['url'=>$sheet]]]]
            ], self::OUTPUT, false, ['timeout_seconds'=>180, 'remix_vision'=>true]);
            $result = $receipt['result'];
            $call->result = $result + ($call['result'] ?? []);
            $failed = $receipt['status'] === 'failed';
            $units = $receipt['usage_units'] ?? null;
            if (!$failed && (!is_int($units) || $receipt['status'] !== 'success')) throw new \RuntimeException('usage_unconfirmed');
            $usage = $result['usage'] ?? [];
            $nano = $failed ? 0 : self::amount($rates, $usage['prompt_tokens'], $usage['completion_tokens'],
                $usage['prompt_tokens_details']['cached_tokens'] ?? $usage['cached_tokens'] ?? 0);
            $points = ModelHubBillingClient::points($nano, false);
            $prompt = trim($result['reply'] ?? '');
            Db::transaction(static function () use ($task,$call,$units,$failed,$points,$prompt) {
                ModelHubRuntimeService::finishReservedCall($call, $units ?? 0, $failed, '', $points);
                $task->save(['status'=>$failed?'failed':'success','progress'=>100,'finish_time'=>time(),'update_time'=>time(),
                    'result_summary'=>['prompt'=>$prompt]]);
            });
        } catch (\Throwable $error) {
            $call->save(['status'=>'needs_review','reason'=>'vision_usage_unconfirmed']);
            return ['status'=>'pending'];
        }
        if ($failed) throw new InvalidArgumentException('Model Hub 未受理视觉请求，已释放预占，请检查百炼配置和网关余额。');
        return ['status'=>'done','cached'=>false,'prompt'=>$prompt,'points'=>$points];
    }
}
