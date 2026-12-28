<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\api\logic\mobile_ops\Problem;
use app\common\enum\AdminTerminalEnum;
use app\common\model\ai\ModelHubCall;
use app\common\service\store_menu\{MenuOutput, MenuPoster, MenuSpec};
use think\db\Query;
use think\facade\{Db, Log};
use Throwable;
use WpOrg\Requests\Exception as RequestException;

final class ModelHubStoreMenu
{
    use TracksImageTask;

    private static function owned(int $user): Query
    {
        $tenant = (int)(request()->tenantId ?? 0);
        Problem::allow($tenant > 0 && $user > 0);
        return ModelHubCall::where(['user_id' => $user, 'tenant_id' => $tenant, 'capability' => 'image'])
            ->whereRaw("JSON_EXTRACT(result, '$.store_menu.store_id') IS NOT NULL");
    }

    private static function scoped(int $user, array $store): Query
    {
        return self::owned($user)->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(result, '$.store_menu.store_id')) = ?", [(int)$store['id']])
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(result, '$.store_menu.brand_id')) = ?", [(int)$store['brand_id']]);
    }

    private static function price(string $size, bool $online): array
    {
        MenuPoster::check();
        $client = ModelHubImageClient::configured();
        $client->requireAvailableSize(MenuSpec::PROVIDER, MenuSpec::MODEL, $size);
        $spec = ['capability' => 'image', 'model' => MenuSpec::MODEL, 'size' => $size, 'n' => 1];
        $local = ModelHubCatalogService::quote(MenuSpec::PROVIDER, $spec, $client);
        if (!$online) {
            return $local;
        }
        $offer = $client->quote(MenuSpec::PROVIDER, $spec);
        foreach (['estimated_amount_nano', 'sku_id', 'price_version'] as $field) {
            Problem::need($offer[$field] === $local[$field], '图片报价已更新，请重新获取报价', 'quote', 409);
        }
        return $offer;
    }

    private static function agreement(array $menu, array $price): string
    {
        return hash('sha256', json_encode([
            MenuSpec::PROVIDER, MenuSpec::MODEL, $menu,
            $price['sku_id'], $price['price_version'], $price['estimated_amount_nano'],
        ], JSON_THROW_ON_ERROR));
    }

    public static function quote(array $menu): array
    {
        $size = $menu['draft']['size'];
        $price = self::price($size, false);
        $points = ModelHubBillingClient::points($price['estimated_amount_nano'], true);
        return [
            'model' => MenuSpec::MODEL, 'size' => $size, 'reserved_points' => number_format($points, 2, '.', ''),
            'quote' => self::agreement($menu, $price),
        ];
    }

    public static function submit(int $user, array $menu, string $key, string $quote): array
    {
        $size = $menu['draft']['size'];
        $prompt = MenuSpec::prompt($menu['draft']);
        [$webhook] = ModelHubMediaWebhook::config();
        $client = ModelHubImageClient::configured();
        [$call, $fresh] = ModelHubRuntimeService::reserveCall(
            $user, 'store-menu:' . $menu['member_id'] . ':' . $key,
            [
                'capability' => 'image', 'model' => MenuSpec::MODEL, 'estimated_units' => 1,
                'parameters' => ['menu' => $menu, 'quote' => $quote, 'provider' => MenuSpec::PROVIDER],
            ],
            [
                'store_menu' => $menu, 'provider' => MenuSpec::PROVIDER, 'size' => $size,
                'image_status' => 'queued',
            ],
            static function () use ($menu, $quote, $size) {
                $offer = self::price($size, true);
                Problem::need(hash_equals(self::agreement($menu, $offer), $quote),
                    '报价内容已变更，请重新确认价格和算力', 'quote', 409);
                return $offer;
            }
        );
        if ($fresh) {
            try {
                $receipt = $client->submit((string)$call['call_key'], MenuSpec::PROVIDER,
                    MenuSpec::MODEL, $prompt, $size, $webhook);
            } catch (RequestException) {
                $receipt = ['image_status' => 'submission_unknown'];
            }
            $call = self::applyReceipt($call, $client, $receipt);
        }
        return self::describe($call);
    }

    /** 断线后只查询原回执。即使网关未收到请求也不创建新的付费订单。 */
    public static function lookup(int $user, array $store, int $memberId, string $key): array
    {
        $receipt = ModelHubRuntimeService::findReceiptForUser($user, 'store-menu:' . $memberId . ':' . $key, 'image');
        if (!$receipt) {
            return ['job' => null];
        }
        $call = self::scoped($user, $store)->where('id', (int)$receipt['id'])->find();
        Problem::allow($call, '请在原门店核对该任务');
        return ['job' => self::describe($call)];
    }

    public static function status(int $user, array $store, int $id): array
    {
        $call = self::scoped($user, $store)->where('id', $id)->find();
        Problem::allow($call, '该门店下未找到这张报价图');
        return self::describe(MenuOutput::persist(self::refresh($call)));
    }

    public static function history(int $user, array $store, int $before = 0): array
    {
        $query = self::scoped($user, $store);
        if ($before > 0) {
            $query->where('id', '<', $before);
        }
        $calls = $query->order('id', 'desc')->limit(13)->select();
        $ids = $rows = [];
        foreach ($calls as $call) {
            if (isset($call['result']['file_id'])) $ids[] = (int)$call['result']['file_id'];
        }
        $urls = MenuOutput::urls((int)request()->tenantId, $user, $ids);
        foreach ($calls as $call) {
            if (count($rows) === 12) break;
            $rows[] = self::describe($call, $urls);
        }
        return ['lists' => $rows, 'next' => count($calls) > 12 ? $rows[11]['id'] : 0];
    }

    private static function describe(ModelHubCall $call, ?array $urls = null): array
    {
        $data = (array)$call['result'];
        $menu = $data['store_menu'];
        $fileId = (int)($data['file_id'] ?? 0);
        $urls ??= $fileId ? MenuOutput::urls((int)$call['tenant_id'], (int)$call['user_id'], [$fileId]) : [];
        $url = $urls[$fileId] ?? '';
        $image = $data['image_status'] ?? '';
        [$status, $message] = match (true) {
            $url !== '' => ['ready', '报价图已保存到图片作品库'],
            isset($data['file_id']) => ['removed', '图片已移出作品库'],
            $call['status'] === 'refunded' => ['failed', '生成失败，已退还预占算力'],
            $call['status'] === 'settled' && $image === 'failed' => ['failed', '生成失败，请核对本次结算'],
            $call['status'] === 'settled' && !empty($data['save_attempts']) =>
                ['saving', '图片已生成，正在重试保存，无需再次生成'],
            $call['status'] === 'settled' => ['saving', '图片已生成，正在排版保存'],
            $call['status'] === 'needs_review' => ['checking', '正在核对原任务和算力，无需重复提交'],
            default => ['generating', '正在生成门店主图'],
        };
        return [
            'id' => (int)$call['id'], 'store_id' => (int)$menu['store_id'], 'store_name' => $menu['store_name'],
            'status' => $status, 'message' => $message, 'draft' => $menu['draft'], 'url' => $url,
            'model' => (string)$call['model'], 'created_at' => (int)$call->getData('create_time'),
            // 长时间未收到结果时，用户可重新确认一笔独立订单。原记录继续对账。
            'allow_new' => time() - (int)$call->getData('create_time') >= 300,
            'reserved_points' => (string)$call['reserved_points'],
            'charged_points' => in_array($call['status'], ['settled', 'refunded'], true)
                ? (string)$call['charged_points'] : null,
        ];
    }

    /** 页面关闭后由 Workerman 查询已有网关任务，不会再次派单。 */
    public static function pollDue(int $limit = 12): void
    {
        if (trim((string)env('model_hub.api_key', '')) === '') return;
        // 在常驻进程中按主键循环，长期等待网关回执的任务不会一直占据首批名额。
        static $cursor = 0;
        $jobs = Db::name('model_hub_call')->where('capability', 'image')->where('id', '>', $cursor)
            ->whereRaw("JSON_EXTRACT(result, '$.store_menu.store_id') IS NOT NULL")
            ->where('create_time', '>=', time() - 7 * 86400)
            ->whereRaw("(status IN ('running', 'needs_review') OR (status = 'settled'
                AND JSON_UNQUOTE(JSON_EXTRACT(result, '$.image_status')) = 'completed'
                AND JSON_EXTRACT(result, '$.file_id') IS NULL
                AND CAST(COALESCE(JSON_EXTRACT(result, '$.render_after'), 0) AS UNSIGNED) <= ?))", [time()])
            ->order('id asc')->field('id,tenant_id,user_id')->limit($limit)->select();
        $cursor = count($jobs) === $limit ? (int)$jobs[$limit - 1]['id'] : 0;
        $request = request();
        $previous = [$request->tenantId ?? null, $request->source ?? null];
        foreach ($jobs as $job) {
            try {
                $request->tenantId = (int)$job['tenant_id'];
                $request->source = AdminTerminalEnum::USER;
                $call = self::owned((int)$job['user_id'])->where('id', (int)$job['id'])->find();
                if ($call) {
                    MenuOutput::persist(self::refresh($call));
                }
            } catch (Throwable $error) {
                Log::warning('Store menu poll #' . (int)$job['id'] . ' ' . get_class($error));
            } finally {
                [$request->tenantId, $request->source] = $previous;
            }
        }
    }
}
