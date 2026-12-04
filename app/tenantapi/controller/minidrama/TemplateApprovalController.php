<?php

declare(strict_types=1);

namespace app\tenantapi\controller\minidrama;

use app\common\controller\MiniDramaTemplateAdminActions;
use app\tenantapi\controller\BaseAdminController;
use InvalidArgumentException;

final class TemplateApprovalController extends BaseAdminController
{
    use MiniDramaTemplateAdminActions;

    protected function templateReviewTenant(): int
    {
        return $this->tenantId > 0 ? $this->tenantId : throw new InvalidArgumentException('当前租户无效');
    }
}
