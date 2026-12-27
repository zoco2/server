<?php
declare(strict_types=1);

namespace app\api\controller;

use app\api\logic\assistant\{Actor, Conversation};
use app\api\logic\mobile_ops\Problem;
use think\facade\Log;

/** PC 使用工作台登录态，员工只能经 MobileOpsController 的受限身份进入。 */
final class MarketingAssistantController extends BaseApiController
{
    public function run()
    {
        header('Cache-Control: private, no-store');
        try {
            Problem::need($this->request->isPost(), '请使用 POST 请求', '', 405);
            Problem::allow(
                str_starts_with(strtolower((string)$this->request->header('content-type')), 'application/json')
                && trim((string)$this->request->header('token')) !== ''
            );
            $tenant = (int)($this->request->tenantId ?? 0);
            Problem::allow($tenant > 0 && $this->userId > 0 && $tenant === (int)($this->userInfo['tenant_id'] ?? 0));
            Problem::allow(!\app\common\service\tenant\MerchantImpersonationService::isToken(
                (string)$this->request->header('token')
            ), '代登录状态下请由商家本人使用助手');
            $input = json_decode($this->request->getInput(), true, 12);
            Problem::need(is_array($input), '请检查请求格式');
            $actor = new Actor($tenant, $this->userId);
            return $this->data((new Conversation($actor))->run($input));
        } catch (Problem $e) {
            $errors = $e->field ? [$e->field => $e->getMessage()] : [];
            return $this->fail($e->getMessage(), ['fieldErrors' => $errors], $e->getCode(), 0);
        } catch (\Throwable $e) {
            Log::error('marketing_assistant ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
            return $this->fail('助手暂时无法连接，请稍后重试', [], 500, 0);
        }
    }
}
