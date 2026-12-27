<?php
declare(strict_types=1);

namespace app\api\controller;

use app\api\controller\concern\ReadsWorkspaceLibrary;
use app\common\service\WorkspaceLibrary;

final class MerchantPublishingController extends BaseApiController
{
    use ReadsWorkspaceLibrary;

    public function films()
    {
        // 智能剪辑有独立的分组和分页接口，在此只返回其他应用生成的视频，防止重复计数。
        return $this->readLibrary(fn(int $tenant, int $user, array $params) =>
            WorkspaceLibrary::feed($tenant, $user, ['type' => 'video'] + $params));
    }
}
