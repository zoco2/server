<?php

namespace app\tenantapi\logic\geo;

use app\common\logic\BaseLogic;
use app\common\model\geo\GeoMedia;
use app\common\service\geo\GeoMediaSyncService;

/**
 * GEO 媒体资源后台逻辑。
 */
class GeoMediaLogic extends BaseLogic
{
    /**
     * 分类统计：每个资源类型的在架数量与价格区间。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function types(): array
    {
        // 售价不落库，按成本 × 倍率在内存里算区间。
        $rows = GeoMedia::catalog()->where(['flag' => 1, 'deleted' => 1, 'local_hidden' => 0])
            ->field('resource_type, costprice, price_ratio')
            ->select()
            ->toArray();
        $defaultRatio = GeoMediaSyncService::markup();
        $counts = [];
        foreach ($rows as $row) {
            $type = (int)$row['resource_type'];
            $ratio = (float)($row['price_ratio'] ?? 0);
            $ratio = $ratio > 0 ? $ratio : $defaultRatio;
            $sale = GeoMediaSyncService::suggestSalePrice((float)($row['costprice'] ?? 0), $ratio);
            if (!isset($counts[$type])) {
                $counts[$type] = ['total' => 0, 'min_price' => $sale, 'max_price' => $sale];
            }
            $counts[$type]['total']++;
            $counts[$type]['min_price'] = min($counts[$type]['min_price'], $sale);
            $counts[$type]['max_price'] = max($counts[$type]['max_price'], $sale);
        }
        $result = [];
        foreach (GeoMediaSyncService::RESOURCE_TYPES as $type => $name) {
            $row = $counts[$type] ?? [];
            $result[] = [
                'type' => $type,
                'name' => $name,
                'total' => (int)($row['total'] ?? 0),
                'min_price' => (float)($row['min_price'] ?? 0),
                'max_price' => (float)($row['max_price'] ?? 0),
            ];
        }
        return $result;
    }

}
