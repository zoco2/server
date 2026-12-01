<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\service\wenan\SeedCardJobService;

/** Model Hub 任务由独立 Worker 认领，共用种草卡生成和入库规则。 */
final class ModelHubSeedCardJobService extends SeedCardJobService
{
    protected const TABLE = 'model_hub_seed_card_job';

    protected static function generate(array $job, array $params): string
    {
        return ModelHubSeedCardService::generate($job, $params);
    }
}
