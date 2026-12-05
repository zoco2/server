<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\common\service\smart_edit\VideoEditService;
use Exception;
use PDOException;
use think\db\exception\DbException;
use think\facade\Log;
use think\response\Json;

final class VideoEditController extends BaseApiController
{
    public function submit(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }

        return $this->run(fn(int $tenant) => VideoEditService::submit($tenant, $this->userId, $this->request->post(false)));
    }

    public function status(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        $id = filter_var($this->request->get('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) {
            return $this->fail('剪辑任务 ID 无效');
        }

        return $this->run(fn(int $tenant) => VideoEditService::status($tenant, $this->userId, $id));
    }

    private function run(callable $action): Json
    {
        $tenant = (int)($this->request->tenantId ?? 0);
        if ($tenant <= 0 || $this->userId <= 0) {
            return $this->fail('请先登录');
        }
        try {
            return $this->data($action($tenant))->header(['Cache-Control' => 'no-store']);
        } catch (DbException | PDOException $error) {
            Log::error('[video_edit] 数据访问失败 ' . $error->getMessage());
            return $this->fail('剪辑任务暂时不可用，请稍后重试');
        } catch (Exception $error) {
            return $this->fail($error->getMessage());
        }
    }
}
