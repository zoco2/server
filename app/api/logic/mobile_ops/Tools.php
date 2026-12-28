<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\api\logic\merchant\{StoreDesignLogic, StoreLotteryLogic};
use think\facade\Db;

final class Tools
{
    public function __construct(private Scope $s) {}

    public function run(string $op, array $v): array
    {
        $this->s->managers();
        $id = Problem::id($v['store'] ?? null, 'store');
        $store = $this->s->store($id);
        try {
            $result = match ($op) {
                'lottery' => StoreLotteryLogic::detail($id),
                'saveLottery' => StoreLotteryLogic::save($id, $v),
                'storefront', 'saveFront' => $this->front($id, $op === 'saveFront' ? $v : null),
                'storeCode' => (new SeedCampaign($this->s))->code($store, $this->front($id, null)),
                'storeCampaign' => (new SeedCampaign($this->s))->inspect($store, $this->front($id, null)),
                'nfc', 'nfcBind', 'nfcPrepare', 'nfcVerified' => (new Plates($this->s))->run($op, $id, $v),
            };
            if (in_array($op, ['nfc', 'lottery', 'saveLottery'], true)) {
                // 配置与门店页面的实际投放状态分开呈现，读取顾客页失败不影响已提交的奖品配置。
                try {
                    $access = (new SeedCampaign($this->s))->access($store, $this->front($id, null));
                    $result['guest'] = ['state' => $access['state'], 'reason' => $access['reason']];
                    if ($op !== 'nfc') {
                        $result['visible'] = $access['state'] === 'ready' && !empty($access['lottery']);
                    }
                } catch (\Throwable) {
                    $result['guest'] = ['state' => 'unavailable', 'reason' => '暂未取得顾客页状态，请刷新后重试。'];
                }
            }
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
            $owner = $this->s->role === 'brand' && !$this->s->memberId;
            if (!$owner && (int) $data['revision'] === 0) {
                // 未保存时商户模板默认开启。店长可以先配置装修，首次公开必须由品牌管理员确认。
                if ($changes) {
                    Problem::allow(($changes['enabled'] ?? null) === false, '顾客页首次开启需由品牌管理员确认');
                }
                $front['enabled'] = false;
            }
            if (!$changes) {
                $backgroundId = (int) ($data['config']['header']['background_file_id'] ?? 0);
                $files = array_column($data['files'], 'url', 'id');
                return [
                    'hero' => $backgroundId ? (string) ($files[$backgroundId] ?? '') : '',
                    'custom' => $backgroundId > 0,
                    'compact' => ($front['hero_size'] ?? '') === 'compact',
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
            if (($changes['useTemplate'] ?? false) === true) {
                $data['config']['header']['background_file_id'] = 0;
            }
            if (array_key_exists('enabled', $changes)) {
                Problem::need(is_bool($changes['enabled']), '请重新确认顾客页开关', 'enabled');
                if ($changes['enabled'] !== $front['enabled']) {
                    Problem::allow($owner, '仅品牌管理员可以开启或关闭顾客页');
                    $front['enabled'] = $changes['enabled'];
                }
            }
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
}
