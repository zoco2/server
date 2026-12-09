<?php

namespace app\tenantapi\controller\geo;

use app\tenantapi\controller\BaseAdminController;
use app\tenantapi\lists\geo\GeoMediaLists;
use app\tenantapi\logic\geo\GeoMediaLogic;
use app\common\service\geo\GeoMediaSyncService;

/**
 * GEO 媒体资源（租户后台）。
 */
class MediaController extends BaseAdminController
{
    /** 列表 */
    public function lists()
    {
        return $this->dataLists(new GeoMediaLists());
    }

    /** 类型字典与数量统计 */
    public function types()
    {
        return $this->success('获取成功', [
            'types' => GeoMediaLogic::types(),
            'markup' => GeoMediaSyncService::markup(),
        ]);
    }

}
