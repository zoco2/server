<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\common\service\model_hub\ModelHubWenanService;
use InvalidArgumentException;
use RuntimeException;
use think\response\Json;

final class WenanController extends BaseApiController
{
    public function enhance(): Json
    {
        return $this->runWenan(ModelHubWenanService::enhance(...));
    }

    public function expandTitles(): Json
    {
        return $this->runWenan(function (string $requestId, string $text): array {
            $hint = $this->request->post('hint', '');
            if (!is_string($hint)) {
                throw new InvalidArgumentException('hint 必须是文本');
            }

            return ModelHubWenanService::expandTitles($requestId, $text, mb_substr(trim($hint), 0, 500, 'UTF-8'));
        });
    }

    /** @param callable(string, string): array $operation */
    private function runWenan(callable $operation): Json
    {
        if (!$this->request->isPost()) {
            return $this->fail('仅支持 POST 请求');
        }
        if ((int)($this->request->userId ?? 0) <= 0) {
            return $this->fail('请先登录');
        }
        if (strtolower($this->request->contentType()) !== 'application/json') {
            return $this->fail('请使用 JSON 请求体');
        }

        $requestId = $this->request->post('request_id');
        $text = $this->request->post('text');
        if (!is_string($requestId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            return $this->fail('request_id 必须是 1 至 64 位字母、数字或 . _ : -');
        }
        $text = is_string($text) ? trim($text) : '';
        if ($text === '' || mb_strlen($text, 'UTF-8') > 2000) {
            return $this->fail('请填写 1 至 2000 字的选题方向');
        }

        try {
            return $this->data($operation($requestId, $text));
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
