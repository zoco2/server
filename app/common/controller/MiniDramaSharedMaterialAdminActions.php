<?php

declare(strict_types=1);

namespace app\common\controller;

use app\common\service\minidrama\MiniDramaSharedMaterialAdmin;
use InvalidArgumentException;
use think\response\Json;

trait MiniDramaSharedMaterialAdminActions
{
    abstract protected function sharedMaterialKind(): string;
    abstract protected function sharedMaterialTenant(): int;

    public function lists(): Json
    {
        return $this->sharedMaterialResponse('GET', static fn(string $kind, int $tenant, array $input): array =>
            MiniDramaSharedMaterialAdmin::lists($kind, $tenant, $input));
    }

    public function detail(): Json
    {
        return $this->sharedMaterialResponse('GET', static fn(string $kind, int $tenant, array $input): array =>
            MiniDramaSharedMaterialAdmin::detail($kind, $tenant, $input['id'] ?? null));
    }

    public function add(): Json
    {
        return $this->sharedMaterialResponse('POST', static fn(string $kind, int $tenant, array $input): array =>
            MiniDramaSharedMaterialAdmin::add($kind, $tenant, $input));
    }

    public function edit(): Json
    {
        return $this->sharedMaterialResponse('POST', static fn(string $kind, int $tenant, array $input): array =>
            MiniDramaSharedMaterialAdmin::edit($kind, $tenant, $input));
    }

    private function sharedMaterialResponse(string $method, callable $action): Json
    {
        if ($this->request->method() !== $method) {
            return $this->fail('请使用 ' . $method . ' 请求');
        }
        if ($this->adminId <= 0) {
            return $this->fail('请先登录');
        }
        try {
            $input = $method === 'GET' ? $this->request->get() : $this->request->post();
            return $this->data($action($this->sharedMaterialKind(), $this->sharedMaterialTenant(), $input))
                ->header(['Cache-Control' => 'private, no-store']);
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
