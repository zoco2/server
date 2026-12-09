<?php

namespace app\common\command;

use app\common\model\geo\GeoMedia;
use app\common\service\geo\GeoMediaSyncService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 海讯社媒体资源同步。
 *
 * 用法：
 *   php think geo:media-sync                  # 平台目录，全部 15 类
 *   php think geo:media-sync --type=1
 *   php think geo:media-sync --type=1,2 --state  # 顺带校正状态
 */
class GeoMediaSync extends Command
{
    protected function configure()
    {
        $this->setName('geo:media-sync')
            ->addOption('type', null, Option::VALUE_REQUIRED, '资源类型，多个用逗号分隔，默认全部')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '每个类型最多处理多少条，0 或不传不限')
            ->addOption('state', null, Option::VALUE_NONE, '额外用 stateON 校正本次资源的上下架状态')
            ->addOption('no-progress', null, Option::VALUE_NONE, '不输出逐页进度，只输出类型汇总')
            ->setDescription('同步海讯社媒体资源到本地 la_geo_media');
    }

    protected function execute(Input $input, Output $output)
    {
        $accountTenantId = GeoMedia::CATALOG_TENANT_ID;
        $typeOption = trim((string)$input->getOption('type'));
        $types = $this->parseTypes($typeOption);
        if ($typeOption !== '' && $types === []) {
            $output->writeln('<error>资源类型无效</error>');
            return 1;
        }
        $limit = max(0, (int)$input->getOption('limit'));
        $withState = (bool)$input->getOption('state');
        $noProgress = (bool)$input->getOption('no-progress');

        $result = GeoMediaSyncService::syncAll(
            $accountTenantId,
            $types,
            true,
            $limit,
            $noProgress ? null : $this->progressWriter($output)
        );
        $failed = false;
        foreach ($result as $type => $row) {
            if (isset($row['error'])) {
                $failed = true;
                $output->writeln(sprintf('<error>类型 %d 同步失败：%s</error>', $type, $row['error']));
                continue;
            }
            $output->writeln(sprintf(
                '类型 %d：海讯 %d 条，新增 %d，更新 %d，下线 %d',
                $type, $row['total'], $row['created'], $row['updated'], $row['gone']
            ));
        }
        if ($withState) {
            $ids = GeoMedia::catalog()->where('sync_status', '<>', 'gone')
                ->order('last_sync_time', 'desc')->limit(200)->column('sourceid');
            $state = GeoMediaSyncService::refreshStates($accountTenantId, $ids);
            $output->writeln(sprintf('状态校正：检查 %d，下架 %d，已删除 %d', $state['checked'], $state['down'], $state['removed']));
        }
        return $failed ? 1 : 0;
    }

    private function progressWriter(Output $output): callable
    {
        $lastType = -1;
        return static function (array $p) use ($output, &$lastType): void {
            if ($lastType !== $p['type']) {
                $lastType = $p['type'];
                $output->writeln(sprintf('  类型 %d（%s）共 %d 条', $p['type'], GeoMediaSyncService::RESOURCE_TYPES[$p['type']] ?? '', $p['total']));
            }
            $output->writeln(sprintf(
                '    第 %d/%d 页：已处理 %d，新增 %d，更新 %d',
                $p['page'],
                $p['pages'],
                $p['processed'],
                $p['created'],
                $p['updated']
            ));
        };
    }

    /**
     * @param string $value 逗号分隔
     * @return array<int>
     */
    private function parseTypes(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }
        $types = array_map('intval', explode(',', $value));
        return array_values(array_filter($types, static fn(int $type): bool => isset(GeoMediaSyncService::RESOURCE_TYPES[$type])));
    }
}
