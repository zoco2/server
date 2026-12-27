<?php
declare(strict_types=1);

namespace app\api\controller;

use app\api\controller\concern\ReadsWorkspaceLibrary;
use app\common\service\WorkspaceLibrary;

final class MerchantWorkspaceController extends BaseApiController
{
    use ReadsWorkspaceLibrary;

    public function folders()
    {
        return $this->readLibrary([WorkspaceLibrary::class, 'folders']);
    }

    public function library()
    {
        return $this->readLibrary([WorkspaceLibrary::class, 'library']);
    }

    public function articleLibrary()
    {
        return $this->readLibrary([WorkspaceLibrary::class, 'articles']);
    }
}
