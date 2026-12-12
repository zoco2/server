<?php

declare(strict_types=1);

namespace app\platformapi\controller\minidrama;

use app\common\controller\MiniDramaTemplateAdminActions;
use app\common\service\minidrama\MiniDramaTemplateReview;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\model_hub\ModelHubVideoClient;
use app\platformapi\controller\BaseAdminController;
use think\facade\Log;
use think\response\Json;

final class TemplateApprovalController extends BaseAdminController
{
    use MiniDramaTemplateAdminActions;

    public function catalogDetail(): Json
    {
        return $this->templateResponse('GET', static function (int $tenant, array $input): array {
            $detail = MiniDramaTemplateReview::catalogDetail($tenant, self::templateRequestId($input));
            foreach ([
                'video_models' => static fn(): array => ModelHubVideoClient::configured()->textVideoModels(includeReferenceLimits: true),
                'image_models' => static fn(): array => ModelHubImageClient::configured()->textImageModels(),
            ] as $field => $read) {
                try {
                    $detail[$field] = $read();
                } catch (\Throwable $error) {
                    Log::warning('模板模型目录读取失败 ' . $field . ' ' . $error->getMessage());
                }
            }
            return $detail;
        });
    }

    public function catalogCategoryDelete(): Json
    {
        return $this->templateResponse('POST', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::catalogCategoryDelete($input));
    }

    protected function templateReviewTenant(): int
    {
        return 0;
    }
}
