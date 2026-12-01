<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\common\service\model_hub\ModelHubSeedCardJobService;
use app\common\service\model_hub\ModelHubSeedCardService;
use InvalidArgumentException;
use think\response\Json;

final class SeedCardController extends BaseApiController
{
    /** mode 为 copy 时生成文案，为 topic 时生成话题。 */
    public function submit(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }
        $tenantId = (int)($this->request->tenantId ?? 0);
        if ($tenantId <= 0 || $this->userId <= 0) {
            return $this->fail('请先登录');
        }

        $input = $this->request->post();
        $storeId = $this->storeId($input['store_id'] ?? null);
        if ($storeId === false || !is_string($input['mode'] ?? null) || !is_string($input['prompt'] ?? null)) {
            return $this->fail('请提供门店、生成类型和提示词');
        }
        $input['store_id'] = $storeId;

        try {
            return $this->data(ModelHubSeedCardJobService::submit($tenantId, $this->userId, $input));
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }

    /** 按当前租户、用户、门店和生成类型查询最新任务。 */
    public function status(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        $tenantId = (int)($this->request->tenantId ?? 0);
        if ($tenantId <= 0 || $this->userId <= 0) {
            return $this->fail('请先登录');
        }
        $storeId = $this->storeId($this->request->get('store_id'));
        $mode = $this->request->get('mode');
        if ($storeId === false || !in_array($mode, ['copy', 'topic'], true)) {
            return $this->fail('请提供有效的门店和生成类型');
        }

        return $this->data(ModelHubSeedCardJobService::latest($tenantId, $this->userId, $storeId, $mode) ?? []);
    }

    /** 返回批次数、单批预占和 Token 单价，供生成前确认费用。 */
    public function quote(): Json
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求');
        }
        if ((int)($this->request->tenantId ?? 0) <= 0 || $this->userId <= 0) {
            return $this->fail('请先登录');
        }
        $value = $this->request->get('count');
        $count = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]])
            : false;
        if ($count === false) {
            return $this->fail('请输入 1–100 的整数数量');
        }

        return $this->data(ModelHubSeedCardService::quote($count));
    }

    private function storeId(mixed $value): int|false
    {
        return is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
    }
}
