<?php

declare(strict_types=1);

namespace app\platformapi\controller\minidrama;

use app\common\controller\MiniDramaSharedMaterialAdminActions;
use app\platformapi\controller\BaseAdminController;

final class ProductController extends BaseAdminController
{
    use MiniDramaSharedMaterialAdminActions;

    protected function sharedMaterialKind(): string
    {
        return 'product';
    }

    protected function sharedMaterialTenant(): int
    {
        return 0;
    }
}
