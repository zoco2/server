<?php

declare(strict_types=1);

namespace app\platformapi\controller\minidrama;

use app\common\controller\MiniDramaTemplateAdminActions;
use app\common\service\minidrama\MiniDramaTemplateReview;
use app\platformapi\controller\BaseAdminController;
use think\response\Json;

final class TemplateApprovalController extends BaseAdminController
{
    use MiniDramaTemplateAdminActions;

    public function catalogCategoryDelete(): Json
    {
        return $this->templateResponse('POST', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::catalogCategoryDelete($input));
    }

    protected function templateReviewTenant(): int
    {
        return 0;
    }
}
