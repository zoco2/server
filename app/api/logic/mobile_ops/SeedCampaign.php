<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\api\logic\merchant\StoreDesignLogic;
use app\common\service\tenant\TenantUrlService;
use think\facade\Db;

/** 同一家门店的顾客入口和已有素材。概览不发码、不绑定、不触发生成。 */
final class SeedCampaign
{
    public function __construct(private readonly Scope $s) {}

    public function inspect(array $store, array $front): array
    {
        $id = (int) $store['id'];
        $gate = $this->gate($store, $front);
        $plateCount = $this->optional(fn() => Db::name('merchant_nfc_code')
            ->where(['tenant_id' => $this->s->tenant, 'store_id' => $id])->count());
        $lottery = $this->optional(fn() => (bool) Db::name('merchant_store_lottery')
            ->where($this->s->owner + ['store_id' => $id])->value('enabled'));
        $series = null;
        // 旧的生成记录没有品牌 ID。只在原始门店表能唯一确定所属门店时展示本人的内容。
        if ($this->s->role === 'brand' && !$this->s->memberId
            && Scope::table($this->s->tenant, 'merchant_store') === 'merchant_store') {
            $series = $this->optional(fn() => [
                'copy' => $this->series($id, 'copy'),
                'topic' => $this->series($id, 'topic'),
            ]);
        }
        return [
            'store' => $id,
            'front' => $front,
            'gate' => $gate['state'],
            'reason' => $gate['reason'],
            'plates' => $plateCount,
            'lottery' => $lottery,
            'lotteryVisible' => $gate['state'] === 'ready' && $gate['lottery'],
            'series' => $series,
        ];
    }

    public function code(array $store, array $front): array
    {
        $id = (int) $store['id'];
        $gate = $this->gate($store, $front);
        if ($gate['state'] !== 'ready') {
            return ['url' => '', 'state' => $gate['state'], 'reason' => $gate['reason']];
        }
        $this->s->audit('store.qr', $id);
        return ['url' => 'https://' . $gate['host'] . '/pc/storefront/' . $id . '?tenant_id=' . $this->s->tenant];
    }

    public function access(array $store, array $front): array
    {
        $blocked = static fn(string $state, string $reason) => compact('state', 'reason');
        if ((int) $store['status'] !== 1) {
            return $blocked('closed', '门店当前未营业。恢复营业后再查看门店码。');
        }
        if ((int) $front['revision'] < 1) {
            return $blocked('new', $this->s->role === 'brand'
                ? '这家店还没有保存装修。核对头图和标语后，保存并开启顾客页。'
                : '这家店还没有保存装修。保存头图和标语后，请品牌管理员开启顾客页。');
        }
        if (!$front['enabled']) {
            return $blocked('disabled', '顾客页已关闭。请由品牌管理员在门店装修中开启。');
        }
        // 使用实际对客接口的读取逻辑二次核实，避免拿默认装修或失效门店生成码。
        $public = StoreDesignLogic::storefront((int) $store['id']);
        if (!$public) return $blocked('unavailable', '顾客页暂时无法读取，请稍后重试。');
        return ['state' => 'ready', 'reason' => '', 'lottery' => !empty($public['lottery_features'])];
    }

    private function gate(array $store, array $front): array
    {
        $access = $this->access($store, $front);
        if ($access['state'] !== 'ready') return $access;
        $t = Db::name('tenant')->where('id', $this->s->tenant)->find();
        $links = TenantUrlService::links($t);
        $host = TenantUrlService::normalizeHost($links['current']['pc'] ?? $links['subdomain']['pc'] ?? '');
        if (in_array(strtolower((string) env('app.env', '')), ['local', 'test', 'development'], true)
            || !$host || !str_contains($host, '.') || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || str_contains($host, 'localhost') || filter_var($host, FILTER_VALIDATE_IP)
            || preg_match('/\.(local|test|invalid|example|internal)$/iD', $host)) {
            return ['state' => 'domain', 'reason' => '请联系站点管理员配置顾客可访问的 HTTPS 域名，再获取门店码。'];
        }
        return $access + ['host' => $host];
    }

    private function optional(callable $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), '42S02') || str_contains($e->getMessage(), '1146')
                || str_contains($e->getMessage(), '42S22')) return null;
            throw $e;
        }
    }

    private function series(int $id, string $type): ?array
    {
        $last = Db::name('model_hub_seed_card_job')
            ->where($this->s->owner + ['store_id' => $id, 'mode' => $type])
            ->order('id desc')->field('items,quantity,status')->find();
        if (!$last) return null;
        $decoded = json_decode((string) $last['items'], true, 8);
        if (!is_array($decoded) || !array_is_list($decoded)) return null;
        $ids = array_unique(array_filter(array_slice($decoded, 0, 100),
            static fn($v) => is_string($v) && preg_match('/^[1-9][0-9]{0,18}$/D', $v)));
        $items = [];
        if ($ids) {
            $table = 'merchant_' . $type;
            $removed = Db::name('work_item')->where($this->s->owner + ['type' => $type])
                ->whereNotNull('delete_time')->whereNotNull('source_ref')->field('source_ref')->buildSql();
            $rows = Db::name(Scope::table($this->s->tenant, $table))->where($this->s->owner)
                ->whereIn('id', $ids)->whereRaw("CONCAT('{$table}:', id) NOT IN " . $removed)
                ->column($type === 'topic' ? 'name' : 'content', 'id');
            foreach ($ids as $itemId) {
                $text = trim((string) ($rows[$itemId] ?? ''));
                if ($text !== '') $items[] = $type === 'topic' ? '#' . ltrim($text, '#') : $text;
            }
        }
        return ['status' => (string) $last['status'], 'items' => $items, 'quantity' => (int) $last['quantity']];
    }
}
