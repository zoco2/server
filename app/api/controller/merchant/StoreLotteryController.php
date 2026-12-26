<?php

declare(strict_types=1);

namespace app\api\controller\merchant;

use app\api\controller\BaseApiController;
use app\api\logic\merchant\StoreLotteryLogic;
use InvalidArgumentException;
use think\facade\Log;
use Throwable;

class StoreLotteryController extends BaseApiController
{
    public array $notNeedLogin = ['prepare', 'draw'];

    public function detail()
    {
        return $this->respond('detail');
    }

    public function save()
    {
        return $this->respond('save');
    }

    public function prepare()
    {
        return $this->respond('prepare');
    }

    public function draw()
    {
        return $this->respond('draw');
    }

    private function respond(string $action)
    {
        $read = $action === 'detail';
        if ($read ? !$this->request->isGet() : !$this->request->isPost()) {
            return $this->fail('请求方式不正确');
        }
        $input = $this->request->get('store_id');
        $id = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id || (int)($this->request->tenantId ?? 0) <= 0) {
            return $this->fail('门店不存在');
        }
        try {
            $data = $read ? StoreLotteryLogic::detail($id)
                : StoreLotteryLogic::$action($id, $this->request->post(false));
            $response = $this->data($data);
        } catch (InvalidArgumentException $e) {
            $response = $this->fail($e->getMessage());
        } catch (Throwable $e) {
            Log::error('门店抽奖请求失败', ['store_id' => $id, 'action' => $action, 'exception' => get_class($e)]);
            $response = $this->fail('抽奖服务暂不可用，请稍后重试');
        }
        return $response->header(['Cache-Control' => 'private, no-store']);
    }
}
