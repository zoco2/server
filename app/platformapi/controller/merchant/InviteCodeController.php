<?php

namespace app\platformapi\controller\merchant;

use app\common\service\merchant\InviteCodeService;
use app\platformapi\controller\BaseAdminController;
use app\common\model\tenant\Tenant;
use DomainException;

class InviteCodeController extends BaseAdminController
{
    /** 查询邀请码 */
    public function lists()
    {
        try {
            return $this->data(InviteCodeService::adminLists($this->request->get()));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    /** 查询可分配租户 */
    public function tenantChoices()
    {
        $keyword = trim($this->request->get('keyword/s', ''));
        $query = Tenant::where('disable', 0);
        if ($keyword !== '') {
            $query->whereLike('name', '%' . $keyword . '%');
        }
        return $this->data($query->field('id,name')->order('id', 'desc')->limit(30)->select()->toArray());
    }

    /** 批量生成邀请码 */
    public function generate()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        try {
            return $this->success('生成成功', InviteCodeService::generate($this->adminId, $this->request->post()));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    /** 分配邀请码给租户 */
    public function assignTenant()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        try {
            return $this->success('分配成功', InviteCodeService::assignTenant($this->adminId, $this->request->post()));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
