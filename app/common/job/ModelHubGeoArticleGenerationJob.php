<?php

declare(strict_types=1);

namespace app\common\job;

use app\common\service\geo\GeoArticleGenerationService;
use app\common\service\model_hub\ModelHubGeoArticleRoundService;

final class ModelHubGeoArticleGenerationJob extends Job
{
    public function handle(): void
    {
        GeoArticleGenerationService::run(
            (int)$this->tenantId,
            (string)($this->data['request_id'] ?? ''),
            ModelHubGeoArticleRoundService::run(...)
        );
    }
}
