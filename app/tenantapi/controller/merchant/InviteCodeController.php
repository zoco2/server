<?php

namespace app\tenantapi\controller\merchant;

use app\common\service\merchant\InviteCodeService;
use app\tenantapi\controller\BaseAdminController;
use DomainException;
use Throwable;

class InviteCodeController extends BaseAdminController
{
    public function lists()
    {
        try {
            $result = InviteCodeService::tenantLists($this->tenantId, $this->request->get());
            return $this->data($result + ['extend' => ['can_create' => (int) ($this->adminInfo['root'] ?? 0) === 1]]);
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function createTenant()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        if ((int) ($this->adminInfo['root'] ?? 0) !== 1) {
            return $this->fail('仅租户超级管理员可使用邀请码创建租户');
        }
        try {
            return $this->success('租户创建成功', InviteCodeService::createTenant(
                $this->tenantId,
                $this->adminId,
                $this->request->post()
            ));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        } catch (Throwable $error) {
            \think\facade\Log::error('邀请码创建租户失败：' . $error::class);
            return $this->fail('租户创建失败，请稍后重试');
        }
    }
}
