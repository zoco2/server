<?php

declare(strict_types=1);

namespace app\platformapi\controller\minidrama;

use app\common\controller\MiniDramaTemplateAdminActions;
use app\platformapi\controller\BaseAdminController;

final class TemplateApprovalController extends BaseAdminController
{
    use MiniDramaTemplateAdminActions;

    protected function templateReviewTenant(): int
    {
        return 0;
    }
}
