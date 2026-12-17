<?php

declare(strict_types=1);

namespace app\platformapi\controller\minidrama;

use app\common\controller\MiniDramaSharedMaterialAdminActions;
use app\platformapi\controller\BaseAdminController;

final class RoleController extends BaseAdminController
{
    use MiniDramaSharedMaterialAdminActions;

    protected function sharedMaterialKind(): string
    {
        return 'role';
    }

    protected function sharedMaterialTenant(): int
    {
        return 0;
    }
}
