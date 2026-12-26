<?php

namespace app\api\lists\merchant;

use app\api\lists\BaseApiDataLists;
use app\api\logic\merchant\StoreLotteryLogic;
use app\common\lists\ListsExtendInterface;
use app\common\model\merchant\MerchantStaff;
use app\common\model\merchant\MerchantStore;
use DateTimeImmutable;
use think\db\Query;
use think\facade\Db;

/**
 * 门店列表。
 */
class StoreLists extends BaseApiDataLists implements ListsExtendInterface
{
    /**
     * @notes 门店列表
     * @return array
     */
    public function lists(): array
    {
        $stores = $this->query()
            ->order('id', 'desc')
            ->limit($this->limitOffset, $this->limitLength)
            ->select()
            ->toArray();
        if (!$this->usesWorkspaceFilters() || !$stores) {
            return $stores;
        }

        $counts = $this->staffQuery()
            ->whereIn('store_id', array_column($stores, 'id'))
            ->fieldRaw('store_id, COUNT(*) AS staff_count')
            ->group('store_id')
            ->select()
            ->toArray();
        $counts = array_column($counts, 'staff_count', 'store_id');
        $seedCard = ($this->params['scene'] ?? '') === 'seed_card';
        $enabled = $seedCard ? array_flip(StoreLotteryLogic::enabledStores(
            (int)request()->tenantId, $this->userId, array_column($stores, 'id')
        )) : [];
        foreach ($stores as $index => $store) {
            $stores[$index]['staff_count'] = (int)($counts[$store['id']] ?? 0);
            if ($seedCard) {
                $stores[$index]['lottery_enabled'] = isset($enabled[$store['id']]);
            }
        }
        return $stores;
    }

    /**
     * @notes 门店数量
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

        $summary = $this->storeQuery()
            ->fieldRaw('COUNT(*) AS store_count, COUNT(CASE WHEN status = 1 THEN 1 END) AS open_store_count')
            ->findOrEmpty()
            ->toArray();
        return [
            'store_count' => (int)($summary['store_count'] ?? 0),
            'open_store_count' => (int)($summary['open_store_count'] ?? 0),
        ];
    }

    private function usesWorkspaceFilters(): bool
    {
        return in_array($this->params['scene'] ?? '', ['seed_card', 'store_workspace'], true);
    }

    private function query(): Query
    {
        $query = $this->storeQuery();
        if ((int)($this->params['brand_id'] ?? 0) > 0) {
            $query->where('brand_id', (int)$this->params['brand_id']);
        }
        if ($this->usesWorkspaceFilters()) {
            $this->applyWorkspaceFilters($query);
            return $query;
        }

        $keyword = trim((string)($this->params['keyword'] ?? ''));
        if ($keyword !== '') {
            $safe = str_replace(['%', '_'], ['\%', '\_'], $keyword);
            $query->whereLike('name', '%' . $safe . '%');
        }
        if (isset($this->params['status']) && $this->params['status'] !== '') {
            $query->where('status', (int)$this->params['status']);
        }
        return $query;
    }

    private function applyWorkspaceFilters(Query $query): void
    {
        $keyword = $this->params['keyword'] ?? '';
        if (is_string($keyword) && trim($keyword) !== '') {
            $pattern = '%' . strtr(trim($keyword), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->whereRaw(
                "LOWER(CONCAT_WS('', name, phone, province, city, district, address)) LIKE LOWER(:workspace_keyword) ESCAPE '!'",
                ['workspace_keyword' => $pattern]
            );
        }

        switch ($this->params['status'] ?? '') {
            case 'open':
                $query->where('status', 1);
                break;
            case 'closed':
                $query->where('status', '<>', 1);
                break;
            case 'renovating':
                // 门店当前仅记录营业和停业，装修中筛选没有匹配项。
                $query->whereRaw('1 = 0');
                break;
        }

        $start = $this->readFilterDate('start_date');
        $end = $this->readFilterDate('end_date');
        if ($start || $end) {
            $query->where('create_time', '>=', max(1, $start?->getTimestamp() ?? 1));
            if ($end) {
                $query->where('create_time', '<', $end->modify('+1 day')->getTimestamp());
            }
        }

        $minimum = filter_var($this->params['employee_min'] ?? null, FILTER_VALIDATE_INT);
        if ($minimum > 0) {
            $matchingStores = $this->staffQuery()
                ->field('store_id')
                ->group('store_id')
                ->having('COUNT(*) >= ' . $minimum)
                ->buildSql(false);
            $query->whereIn('id', Db::raw($matchingStores));
        }
    }

    private function readFilterDate(string $key): ?DateTimeImmutable
    {
        $value = $this->params[$key] ?? null;
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    private function storeQuery(): Query
    {
        return MerchantStore::where('user_id', $this->userId);
    }

    private function staffQuery(): Query
    {
        return MerchantStaff::where('user_id', $this->userId);
    }
}
