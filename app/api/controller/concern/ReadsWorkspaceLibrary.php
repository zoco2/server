<?php
declare(strict_types=1);

namespace app\api\controller\concern;

use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use think\facade\Log;

trait ReadsWorkspaceLibrary
{
    private function readLibrary(callable $reader)
    {
        if (!$this->request->isGet()) {
            return $this->fail('请使用 GET 请求');
        }
        $tenant = (int)($this->userInfo['tenant_id'] ?? 0);
        $input = $this->request->get();
        if ($this->userId < 1 || $tenant < 1 || (int)$this->request->tenantId !== $tenant
            || (isset($input['tenant_id']) && (string)$tenant !== $input['tenant_id'])
            || (isset($input['owner_id']) && (string)$this->userId !== $input['owner_id'])) {
            return $this->fail('账号与租户不匹配，请重新登录');
        }
        try {
            $result = StorageConfigService::withStoredFileConfigCache(
                fn() => $reader($tenant, $this->userId, $input)
            );
            return $this->data($result)->header(['Cache-Control' => 'private, no-store']);
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        } catch (\Throwable $error) {
            Log::warning('Workspace library ' . $this->request->action() . ': ' . get_class($error));
            return $this->fail('内容库暂不可用，请稍后重试');
        }
    }
}
