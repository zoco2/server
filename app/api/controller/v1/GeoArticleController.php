<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\common\service\geo\GeoArticleGenerationService;
use InvalidArgumentException;
use think\response\Json;

final class GeoArticleController extends BaseApiController
{
    /** 提交一笔由 Model Hub 执行模型调用的企业知识库写稿任务。 */
    public function generate(): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }

        $value = $this->request->post('brand_id');
        $brandId = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $prompt = $this->request->post('prompt', '');
        if ($brandId === false || !is_string($prompt)) {
            return $this->fail('请提供品牌和写稿要求');
        }

        try {
            $data = GeoArticleGenerationService::submit(
                (int)$this->request->tenantId, $this->userId, $brandId, $prompt, throughModelHub: true
            );
            return $this->success('任务已提交', $data);
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
