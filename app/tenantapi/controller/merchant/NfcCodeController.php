<?php

declare(strict_types=1);

namespace app\tenantapi\controller\merchant;

use app\common\cache\TenantAdminAuthCache;
use app\common\service\merchant\NfcCodeService;
use app\tenantapi\controller\BaseAdminController;
use DomainException;
use think\helper\Str;

class NfcCodeController extends BaseAdminController
{
    public function lists()
    {
        if (!$this->hasPermission('lists')) {
            return $this->fail('权限不足，无法访问或操作');
        }

        try {
            return $this->data(NfcCodeService::tenantLists($this->request->get()));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function userChoices()
    {
        if (!$this->hasPermission('lists')) {
            return $this->fail('权限不足，无法访问或操作');
        }
        try {
            return $this->data(NfcCodeService::userChoices($this->request->get('keyword/s', '')));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function updateRemark()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        if (!$this->hasPermission('updateRemark')) {
            return $this->fail('权限不足，无法访问或操作');
        }
        try {
            $result = NfcCodeService::updateRemark($this->request->post('id'), $this->request->post('remark'));
            return $this->success('备注已保存', $result);
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    private function hasPermission(string $action): bool
    {
        if (($this->adminInfo['root'] ?? null) === 1) {
            return true;
        }
        $permissions = (new TenantAdminAuthCache($this->adminId))->getAdminUri() ?? [];
        $normalize = static fn (string $uri): string => strtolower(Str::camel($uri));
        return in_array($normalize('merchant.nfc_code/' . $action), array_map($normalize, $permissions), true);
    }
}
