<?php

namespace app\api\lists\merchant;

use app\api\lists\BaseApiDataLists;
use app\common\lists\ListsExtendInterface;
use app\common\model\merchant\MerchantStaff;
use think\db\Query;

/**
 * 员工列表。
 */
class StaffLists extends BaseApiDataLists implements ListsExtendInterface
{
    /**
     * @notes 员工列表
     * @return array
     */
    public function lists(): array
    {
        return $this->query()
            ->order('id', 'desc')
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();
    }

    /**
     * @notes 员工数量
     * @return int
     */
    public function count(): int
    {
        return $this->query()->count();
    }

    public function extend(): array
    {
        if (($this->params['scene'] ?? '') !== 'store_workspace') {
            return [];
        }

        $groups = $this->staffQuery()
            ->fieldRaw('store_id, COUNT(*) AS staff_count')
            ->group('store_id')
            ->order('store_id')
            ->select()
            ->toArray();
        $total = 0;
        $counts = [];
        foreach ($groups as $group) {
            $count = (int)$group['staff_count'];
            $total += $count;
            $counts[] = ['store_id' => (int)$group['store_id'], 'staff_count' => $count];
        }
        return ['staff_count' => $total, 'staff_count_by_store' => $counts];
    }

    private function query(): Query
    {
        $query = $this->staffQuery();
        if ((int)($this->params['store_id'] ?? 0) > 0) {
            $query->where('store_id', (int)$this->params['store_id']);
        }
        $keyword = trim((string)($this->params['keyword'] ?? ''));
        if ($keyword !== '') {
            $safe = str_replace(['%', '_'], ['\%', '\_'], $keyword);
            $query->where(function ($inner) use ($safe) {
                $inner->whereLike('name', '%' . $safe . '%')->whereOr('mobile', 'like', '%' . $safe . '%');
            });
        }
        return $query;
    }

    private function staffQuery(): Query
    {
        return MerchantStaff::where('user_id', $this->userId);
    }
}
