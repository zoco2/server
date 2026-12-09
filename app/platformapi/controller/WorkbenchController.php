<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

namespace app\platformapi\controller;

use app\platformapi\logic\WorkbenchLogic;
use app\common\service\geo\GeoDiagProvider;
use app\common\service\geo\GeoMediaCatalogService;
use app\common\service\geo\GeoMediaSyncService;
use app\common\service\geo\GeoOrderService;
use app\common\model\geo\GeoMedia;
use app\common\service\geo\GeoDiagConfigService;
use app\common\service\workbench\OperationsAccess;

/**
 * 工作台
 * Class WorkbenchCotroller
 * @package app\platformapi\controller
 */
class WorkbenchController extends BaseAdminController
{

    /**
     * @notes 工作台
     * @return \think\response\Json
     * @author 段誉
     * @date 2021/12/29 17:01
     */
    public function index()
    {
        $result = WorkbenchLogic::index();
        return $this->data($result);
    }

    public function geoBalance()
    {
        if (!OperationsAccess::allowed($this->adminInfo, true)) {
            return $this->fail('权限不足，无法查看 GEO 账户余额');
        }


        try {
            if (GeoDiagConfigService::getPlatform()['api_key'] === '') {
                return $this->data(['balance_cents' => null, 'status' => 'unconfigured']);
            }
            $balance = (new GeoDiagProvider())->accountBalanceCents();
        } catch (\Throwable $e) {
            $balance = null;
        }

        return $this->data([
            'balance_cents' => $balance,
            'status' => $balance === null ? 'unavailable' : 'available',
        ]);
    }

    public function geoMediaCatalog()
    {
        if (!OperationsAccess::allowed($this->adminInfo, true)) {
            return $this->fail('权限不足，无法查看平台媒体目录');
        }

        return $this->data([
            'types' => array_map(
                static fn(int $type, string $name): array => ['type' => $type, 'name' => $name],
                array_keys(GeoMediaSyncService::RESOURCE_TYPES),
                array_values(GeoMediaSyncService::RESOURCE_TYPES)
            ),
            'catalog' => GeoMediaCatalogService::lists($this->request->get()),
        ]);
    }

    public function syncGeoMedia()
    {
        if (!OperationsAccess::allowed($this->adminInfo, true)) {
            return $this->fail('权限不足，无法同步平台媒体目录');
        }
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }

        try {
            return $this->data(GeoMediaSyncService::syncType(
                GeoMedia::CATALOG_TENANT_ID,
                (int)$this->request->post('type', 0),
                true
            ));
        } catch (\Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function geoOrders()
    {
        if (!OperationsAccess::allowed($this->adminInfo, true)) {
            return $this->fail('权限不足，无法查看 GEO 投稿订单');
        }

        return $this->data(GeoOrderService::lists($this->request->get()));
    }

    public function operations()
    {
        if (!\app\common\service\workbench\OperationsAccess::allowed($this->adminInfo, true)) {
            return $this->fail('权限不足，无法查看运营统计');
        }
        try {
            return $this->data(\app\common\service\workbench\OperationsDashboard::build(0, $this->request->get()));
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }
}
