<?php

declare(strict_types=1);

namespace app\tenantapi\controller\minidrama;

use app\common\controller\MiniDramaSharedMaterialAdminActions;
use app\tenantapi\controller\BaseAdminController;
use InvalidArgumentException;

final class ProductController extends BaseAdminController
{
    use MiniDramaSharedMaterialAdminActions;

    protected function sharedMaterialKind(): string
    {
        return 'product';
    }

    protected function sharedMaterialTenant(): int
    {
        return $this->tenantId > 0 ? $this->tenantId : throw new InvalidArgumentException('当前租户无效');
    }
}
