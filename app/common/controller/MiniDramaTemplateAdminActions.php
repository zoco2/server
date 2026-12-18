<?php

declare(strict_types=1);

namespace app\common\controller;

use app\common\service\minidrama\MiniDramaLibrary;
use app\common\service\minidrama\MiniDramaSharedMaterialAdmin;
use app\common\service\minidrama\MiniDramaTemplateReview;
use InvalidArgumentException;
use think\response\Json;

trait MiniDramaTemplateAdminActions
{
    abstract protected function templateReviewTenant(): int;

    public function lists(): Json
    {
        return $this->templateResponse('GET', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::lists($tenant, $input));
    }

    public function detail(): Json
    {
        return $this->templateResponse('GET', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::detail($tenant, self::templateRequestId($input)));
    }

    public function catalog(): Json
    {
        return $this->templateResponse('GET', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::catalog($tenant, $input));
    }

    public function catalogDetail(): Json
    {
        return $this->templateResponse('GET', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::catalogDetail($tenant, self::templateRequestId($input)));
    }

    public function catalogMaterialChoices(): Json
    {
        return $this->templateResponse('GET', static fn(int $tenant, array $input): array =>
            MiniDramaSharedMaterialAdmin::choices(is_string($input['kind'] ?? null) ? $input['kind'] : '', $tenant, $input));
    }

    public function catalogSave(): Json
    {
        return $this->templateResponse('POST', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::catalogSave($tenant, self::templateRequestId($input), $input));
    }

    public function catalogStatus(): Json
    {
        return $this->templateResponse('POST', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::catalogStatus($tenant, self::templateRequestId($input), $input));
    }

    public function catalogCategories(): Json
    {
        return $this->templateResponse('GET', static fn(int $tenant): array =>
            MiniDramaTemplateReview::catalogCategories($tenant));
    }

    public function catalogCategorySave(): Json
    {
        return $this->templateResponse('POST', static fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::catalogCategorySave($tenant, $input));
    }

    public function review(): Json
    {
        return $this->templateResponse('POST', fn(int $tenant, array $input): array =>
            MiniDramaTemplateReview::review($tenant, $this->adminId, $input));
    }

    private function templateResponse(string $method, callable $action): Json
    {
        if ($this->request->method() !== $method) {
            return $this->fail('请使用 ' . $method . ' 请求');
        }
        if ($this->adminId <= 0) {
            return $this->fail('请先登录');
        }
        try {
            $input = $method === 'GET' ? $this->request->get() : $this->request->post();
            return $this->data($action($this->templateReviewTenant(), $input))->header(['Cache-Control' => 'private, no-store']);
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }

    private static function templateRequestId(array $input): int
    {
        return MiniDramaLibrary::id($input['id'] ?? null) ?? throw new InvalidArgumentException('请选择模板');
    }
}
