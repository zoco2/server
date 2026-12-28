<?php
declare(strict_types=1);

namespace app\api\logic;

use app\api\logic\mobile_ops\{Problem, Scope};
use app\common\service\model_hub\ModelHubStoreMenu;
use app\common\service\store_menu\MenuSpec;
use InvalidArgumentException;
use think\facade\Log;
use Throwable;

final class StoreMenu
{
    public function __construct(private int $tenant, private int $user, private ?Scope $mobile = null)
    {
        Problem::allow($tenant > 0 && $user > 0 && $tenant === (int)(request()->tenantId ?? 0));
        if ($mobile) {
            Problem::allow($mobile->tenant === $tenant && $mobile->user === $user);
        }
    }

    private function stores()
    {
        return $this->mobile?->stores()
            ?? Scope::tenantRows($this->tenant, 'merchant_store')->where('user_id', $this->user);
    }

    public function run(array $input): array
    {
        $action = Problem::text($input, 'action', 20, '操作');
        $canGenerate = $this->mobile?->ai ?? true;
        if ($action === 'stores') {
            $page = Problem::id($input['page'] ?? 1, 'page');
            Problem::need($page <= 10000, '门店页码无效');
            $query = $this->stores();
            $keyword = Problem::text($input, 'keyword', 60, '门店名称', false);
            if ($keyword !== '') $query->whereLike('name', '%' . $keyword . '%');
            $stores = $query->field('id,name,brand_id')->order('id')->page($page, 100)->select()->toArray();
            return [
                'stores' => $stores, 'has_more' => count($stores) === 100, 'can_generate' => $canGenerate,
                'model' => MenuSpec::MODEL,
            ];
        }
        $id = Problem::id($input['store_id'] ?? null, 'store_id');
        $store = $this->stores()->where('id', $id)->field('id,name,brand_id')->find();
        Problem::allow($store, '门店不存在或无权访问');
        if ($action === 'history') {
            $before = !empty($input['before']) ? Problem::id($input['before'], 'before') : 0;
            return ModelHubStoreMenu::history($this->user, $store, $before);
        }
        if ($action === 'lookup') {
            return ModelHubStoreMenu::lookup($this->user, $store, $this->mobile?->memberId ?? 0,
                Problem::requestKey($input));
        }
        if ($action === 'status') {
            return ModelHubStoreMenu::status($this->user, $store, Problem::id($input['id'] ?? null));
        }
        Problem::need(in_array($action, ['quote', 'generate'], true), '不支持的菜单操作');
        Problem::allow($canGenerate, '当前成员未开通 AI 权限，请联系品牌负责人');
        Problem::allow(Scope::tenantRows($this->tenant, 'user')->where(['id' => $this->user, 'is_disable' => 0])->find(),
            '当前商家账号不可用');
        Problem::need(is_array($input['draft'] ?? null), '请填写门店报价');
        $storeName = Problem::text($store, 'name', 80, '门店名称');
        Problem::need(!preg_match('/[\p{Cc}\p{Cf}\p{Cs}\p{Co}\x{1F000}-\x{1FAFF}]/u', $storeName),
            '门店名含无法排版的符号，请先在品牌与门店中修改', 'store_id');
        $menu = [
            'store_id' => $id, 'store_name' => $storeName, 'brand_id' => (int)$store['brand_id'],
            'member_id' => $this->mobile?->memberId ?? 0, 'draft' => MenuSpec::draft($input['draft']),
        ];
        try {
            if ($action === 'quote') {
                return ModelHubStoreMenu::quote($menu);
            }
            $key = Problem::requestKey($input);
            $quote = Problem::text($input, 'quote', 64, '报价凭据');
            Problem::need(($input['confirmed'] ?? null) === true && preg_match('/\A[a-f0-9]{64}\z/', $quote),
                '请先确认本次算力和报价内容', 'quote');
            return ModelHubStoreMenu::submit($this->user, $menu, $key, $quote);
        } catch (Problem $e) {
            throw $e;
        } catch (Throwable $e) {
            if (preg_match('/余额不足|积分不足|算力不足|点数不足/', $e->getMessage())) {
                throw new Problem('商家可用算力不足，请充值或联系负责人');
            }
            if ($e instanceof InvalidArgumentException && str_contains($e->getMessage(), '请求号')) {
                throw new Problem('请核对原任务，已提交的内容无法变更', 'key', 409);
            }
            Log::warning('Store menu ' . $action . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
            throw new Problem($action === 'quote' ? 'GPT Image 2.6 暂时无法报价，请稍后重试'
                : '暂时无法确认生成结果，请查询原任务', '', 503);
        }
    }
}
