<?php
declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\api\logic\mobile_ops\Problem;
use app\api\logic\StoreMenu;
use app\common\service\tenant\MerchantImpersonationService;
use think\facade\Log;

final class StoreMenuController extends BaseApiController
{
    public function run()
    {
        header('Cache-Control: private, no-store');
        try {
            Problem::need($this->request->isPost(), '请使用 POST 请求', '', 405);
            $tenant = (int)($this->request->tenantId ?? 0);
            $token = (string)$this->request->header('token');
            Problem::allow($tenant === (int)($this->userInfo['tenant_id'] ?? 0) && $token !== '');
            Problem::allow(!MerchantImpersonationService::isToken($token), '请由商家本人使用 AI 菜单');
            Problem::need(str_starts_with(strtolower((string)$this->request->header('content-type')), 'application/json'),
                '请使用 JSON 请求');
            $input = json_decode($this->request->getInput(), true, 12);
            Problem::need(is_array($input), '请检查请求格式');
            return $this->data((new StoreMenu($tenant, (int)$this->userId))->run($input));
        } catch (Problem $e) {
            return $this->fail($e->getMessage(), ['field' => $e->field], $e->getCode(), 0);
        } catch (\Throwable $e) {
            Log::warning('Store menu ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
            return $this->fail('门店报价图服务暂不可用，请稍后重试', [], 500, 0);
        }
    }
}
