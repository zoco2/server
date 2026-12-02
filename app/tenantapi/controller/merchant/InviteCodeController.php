<?php

namespace app\tenantapi\controller\merchant;

use app\common\service\merchant\InviteCodeService;
use app\tenantapi\controller\BaseAdminController;
use DomainException;

class InviteCodeController extends BaseAdminController
{
    public function lists()
    {
        try {
            return $this->data(InviteCodeService::tenantLists($this->tenantId, $this->request->get()));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
