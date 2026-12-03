<?php

declare(strict_types=1);

namespace app\platformapi\controller\power;

use app\common\service\model_hub\ModelHubCatalogService;
use app\platformapi\controller\BaseAdminController;
use InvalidArgumentException;
use RuntimeException;
use think\response\Json;

final class ModelHubController extends BaseAdminController
{
    public function catalog(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('请使用 GET 请求');
        }
        return $this->data(ModelHubCatalogService::cached())->header(['Cache-Control' => 'private, no-store']);
    }

    public function sync(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        try {
            return $this->success('同步成功', ModelHubCatalogService::sync(), 1, 1)
                ->header(['Cache-Control' => 'private, no-store']);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
