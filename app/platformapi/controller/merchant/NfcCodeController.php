<?php

namespace app\platformapi\controller\merchant;

use app\common\service\merchant\NfcCodeService;
use app\common\cache\AdminAuthCache;
use app\platformapi\controller\BaseAdminController;
use DomainException;
use think\helper\Str;

/**
 * 平台后台的 NFC 码牌入口，负责请求和响应，业务校验及库存操作由服务处理。
 *
 * 继承平台控制器取得登录管理员 ID，访问仍受平台登录和菜单权限中间件约束。
 * 支持库存列表、批量生成及租户分配，不接收客户端指定的操作管理员 ID。
 */
class NfcCodeController extends BaseAdminController
{
    /**
     * GET /platformapi/merchant.nfc_code/lists
     *
     * 查询参数包含 code、batch_no、tenant_id、user_id、remark、page_no、page_size。
     * 参数校验失败转换为项目统一失败响应，数据库等其他异常由框架统一处理。
     *
     * @return \think\response\Json
     */
    public function lists()
    {
        try {
            $result = NfcCodeService::adminLists($this->request->get());
            foreach ($result['lists'] as &$row) {
                $row['public_url'] = NfcCodeService::publicUrl($row['code']);
            }
            return $this->data($result);
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    /**
     * POST /platformapi/merchant.nfc_code/generate
     *
     * quantity 为 1 至 1000 的整数，tenant_id 和 remark 可选。
     * 成功返回 batch_no、quantity 和实际归属 tenant_id（未分配时为 NULL）。
     * 使用当前登录态中的 adminId 记录来源，保留 quantity 原始类型交给服务严格校验。
     *
     * @return \think\response\Json
     */
    public function generate()
    {
        // 生成会写入库存，拒绝通过 GET 等只读请求方式触发。
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        try {
            $tenantId = $this->request->post('tenant_id');
            // 生成接口原本只要求生成权限；选择租户时还需具备既有分配权限。
            // 此检查只约束 NFC 业务入口，不更改公共权限中间件。
            if ($tenantId !== null && $tenantId !== '' && !$this->hasPermission('assignTenant')) {
                return $this->fail('权限不足，无法分配给租户');
            }
            // 平台请求层会解包响应中的 data，前端可直接读取 batch_no 和 quantity。
            $result = NfcCodeService::generate(
                $this->adminId,
                $this->request->post('quantity'),
                $tenantId,
                $this->request->post('remark', '')
            );
            $result['links'] = array_map(fn (string $code): array => [
                'code' => $code,
                'public_url' => NfcCodeService::publicUrl($code),
            ], $result['codes']);
            unset($result['codes']);
            return $this->success('生成成功', $result);
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }

    /**
     * GET /platformapi/merchant.nfc_code/tenantChoices
     *
     * 通过 keyword 搜索租户的名称或 ID。列表筛选选项也包括持有码牌的停用租户。
     *
     * @return \think\response\Json
     */
    public function tenantChoices()
    {
        $forFilter = $this->request->get('scope') === 'filter';
        if ($forFilter && !$this->hasPermission('lists')) {
            return $this->fail('权限不足，无法访问或操作');
        }
        return $this->data(NfcCodeService::tenantChoices($this->request->get('keyword/s', ''), $forFilter));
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
        if ((int)($this->adminInfo['root'] ?? 0) === 1) {
            return true;
        }
        $permissions = (new AdminAuthCache($this->adminId))->getAdminUri() ?? [];
        $normalize = static fn ($uri): string => strtolower(Str::camel((string)$uri));
        return in_array($normalize('merchant.nfc_code/' . $action), array_map($normalize, $permissions), true);
    }

    /**
     * POST /platformapi/merchant.nfc_code/assignTenant
     *
     * 提交 ids 数组和 tenant_id，成功返回 quantity；租户/库存校验由服务事务处理。
     * 管理员 ID 来自平台登录态，不信任请求体中的操作人字段。
     *
     * @return \think\response\Json
     */
    public function assignTenant()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        try {
            return $this->success('分配成功', NfcCodeService::assignTenant($this->adminId, $this->request->post()));
        } catch (DomainException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
