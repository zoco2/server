<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\api\logic\merchant\{StoreDesignLogic, StoreLotteryLogic};
use app\common\service\tenant\TenantUrlService;
use think\facade\Db;

final class Tools
{
    public function __construct(private Scope $s) {}

    public function run(string $op, array $v): array
    {
        $this->s->managers();
        $id = Problem::id($v['store'] ?? null, 'store');
        $this->s->store($id);
        try {
            $result = match ($op) {
                'lottery' => StoreLotteryLogic::detail($id),
                'saveLottery' => StoreLotteryLogic::save($id, $v),
                'storefront', 'saveFront' => $this->front($id, $op === 'saveFront' ? $v : null),
                'storeCode' => $this->storeCode($id),
                'nfc', 'nfcBind', 'nfcPrepare', 'nfcVerified' => (new Plates($this->s))->run($op, $id, $v),
            };
            if (str_starts_with($op, 'save')) {
                $this->s->audit($op, $id);
            }
            return $result;
        } catch (\InvalidArgumentException $e) {
            throw new Problem($e->getMessage());
        }
    }

    private function front(int $id, ?array $changes): array
    {
        return Db::transaction(function () use ($id, $changes) {
            if ($changes) {
                $this->s->store($id, true);
                Db::name(Scope::table($this->s->tenant, 'merchant_store_design'))
                    ->where($this->s->owner + ['store_id' => $id])
                    ->lock(true)
                    ->find();
            }
            $data = StoreDesignLogic::detail(['store_id' => $id]);
            Problem::need($data, '暂时无法读取门店装修');
            $front = $data['config']['storefront'];
            if (!$changes) {
                return [
                    'tagline' => $front['tagline'],
                    'theme' => $front['hero_template'],
                    'revision' => $data['revision'],
                    'enabled' => $front['enabled'],
                ];
            }
            Problem::need($data['revision'] === ($changes['revision'] ?? null), '配置已更新，请重新打开');
            $theme = $changes['theme'] ?? '';
            Problem::need(in_array($theme, ['modern', 'warm', 'bright', 'night'], true), '门店主题无效');
            $front['tagline'] = Problem::text($changes, 'tagline', 80, '门店标语');
            $front['hero_template'] = $theme;
            $data['config']['storefront'] = $front;
            $result = StoreDesignLogic::save([
                'store_id' => $id,
                'config' => $data['config'],
                'files' => $data['files'],
            ]);
            Problem::need($result, StoreDesignLogic::getError() ?: '无法保存门店装修');
            return $result;
        });
    }

    private function storeCode(int $id): array
    {
        $t = Db::name('tenant')->where('id', $this->s->tenant)->find();
        $links = TenantUrlService::links($t);
        $host = TenantUrlService::normalizeHost($links['current']['pc'] ?? $links['subdomain']['pc']);
        $valid =
            !in_array(strtolower((string) env('app.env', '')), ['local', 'test', 'development'], true) &&
            $host &&
            str_contains($host, '.') &&
            filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) &&
            !str_contains($host, 'localhost') &&
            !filter_var($host, FILTER_VALIDATE_IP) &&
            !preg_match('/\.(local|test|invalid|example|internal)$/iD', $host);
        if (!$valid) {
            return [
                'url' => '',
                'reason' => '尚未配置可供顾客访问的 HTTPS 域名。请联系站点管理员配置后再生成门店码。',
            ];
        }
        if (!$this->front($id, null)['enabled']) {
            return ['url' => '', 'reason' => '顾客页尚未开启，请先在电脑端的门店装修中开启。'];
        }
        $this->s->audit('store.qr', $id);
        return ['url' => 'https://' . $host . '/pc/storefront/' . $id . '?tenant_id=' . $this->s->tenant];
    }
}
