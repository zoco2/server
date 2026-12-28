<?php
declare(strict_types=1);

namespace app\common\service\store_menu;

use app\common\enum\FileEnum;
use app\common\model\ai\ModelHubCall;
use app\common\model\file\TenantFile;
use app\common\service\FileService;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use app\common\service\WorkspaceAssetService;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/** 只转存已结算的任务。并行回查或存储短暂失败时，重用相同的成品路径和原网关任务。 */
final class MenuOutput
{
    public static function persist(ModelHubCall $call): ModelHubCall
    {
        $result = (array)$call['result'];
        if ($call['status'] !== 'settled' || ($result['image_status'] ?? '') !== 'completed'
            || !empty($result['file_id']) || ($result['render_after'] ?? 0) > time()) {
            return $call;
        }
        $locked = static fn() => ModelHubCall::where([
            'tenant_id' => (int)$call['tenant_id'], 'user_id' => (int)$call['user_id'], 'id' => (int)$call['id'],
        ])->lock(true)->findOrFail();
        $lease = time() + 120;
        $claimed = Db::transaction(static function () use ($locked, $lease) {
            $current = $locked();
            $data = (array)$current['result'];
            if (!empty($data['file_id']) || ($data['render_after'] ?? 0) > time()) {
                return false;
            }
            $data['render_after'] = $lease;
            $current->save(['result' => $data]);
            return true;
        });
        if (!$claimed) {
            return $call;
        }
        $source = $output = '';
        try {
            $source = tempnam(sys_get_temp_dir(), 'menu-src-');
            $output = tempnam(sys_get_temp_dir(), 'menu-out-');
            if (!$source || !$output) {
                throw new RuntimeException('无法创建排版临时文件');
            }
            if (!rename($output, $output . '.jpg')) {
                throw new RuntimeException('无法准备导出文件');
            }
            $output .= '.jpg';
            self::download($result, $source);
            MenuPoster::render($result['store_menu'], $source, $output);
            $file = self::save($call, $output);
            return Db::transaction(static function () use ($locked, $file) {
                $current = $locked();
                $data = (array)$current['result'];
                if (empty($data['file_id'])) {
                    $data['file_id'] = (int)TenantFile::create($file)['id'];
                    unset($data['render_after'], $data['save_attempts'], $data['images']);
                    $current->save(['result' => $data]);
                }
                return $current;
            });
        } catch (Throwable $error) {
            Log::warning('Store menu save #' . (int)$call['id'] . ' ' . get_class($error)
                . ' ' . basename($error->getFile()) . ':' . $error->getLine());
            return Db::transaction(static function () use ($locked, $lease) {
                $current = $locked();
                $data = (array)$current['result'];
                if (($data['render_after'] ?? null) === $lease && empty($data['file_id'])) {
                    $data['save_attempts'] = 1 + (int)($data['save_attempts'] ?? 0);
                    $data['render_after'] = time() + min(300, 3 * (2 ** min(7, $data['save_attempts'])));
                    $current->save(['result' => $data]);
                }
                return $current;
            });
        } finally {
            if ($source) @unlink($source);
            if ($output) @unlink($output);
        }
    }

    private static function download(array $result, string $path): void
    {
        $url = $result['images'][0]['url'] ?? '';
        try {
            OpenSafeHttp::download($url, $path, 24 * 1024 * 1024);
        } catch (Throwable $error) {
            // 签名过期时只刷新同一任务的图片。不会重新请求模型生成。
            $client = ModelHubImageClient::configured();
            $updated = $client->status((string)$result['gateway_image_task_id']);
            $fresh = $updated['images'][0]['url'] ?? '';
            if (!$fresh || $fresh === $url || $updated['model_hub_request_id'] !== $result['model_hub_request_id']) {
                throw $error;
            }
            OpenSafeHttp::download($fresh, $path, 24 * 1024 * 1024);
        }
    }

    private static function save(ModelHubCall $call, string $path): array
    {
        $tenant = (int)$call['tenant_id'];
        $config = StorageConfigService::getEffectiveConfig($tenant);
        $driver = new Driver($config);
        $directory = 'uploads/store_menu/' . date('Ymd', (int)$call->getData('create_time'));
        $driver->setUploadFileByReal($path, hash('sha256', 'store-menu/' . $call['call_key']) . '.jpg');
        if (!$driver->upload($directory)) {
            throw new RuntimeException('报价图保存失败');
        }
        return [
            'tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => (int)$call['user_id'],
            'type' => FileEnum::IMAGE_TYPE, 'cid' => 0, 'upload_origin' => 'finished',
            'name' => mb_substr((string)$call['result']['store_menu']['draft']['title'], 0, 18) . '.jpg',
            'uri' => $directory . '/' . $driver->getFileName(), 'create_time' => time(),
            'storage_scope' => (string)($config['scope'] ?? 'tenant'),
            'storage_engine' => (string)($config['default'] ?? 'local'),
            'storage_domain' => ($config['default'] ?? 'local') === 'local'
                ? '' : (string)StorageConfigService::getEffectiveDomain($tenant),
        ];
    }

    public static function urls(int $tenant, int $user, array $ids): array
    {
        $urls = [];
        foreach (WorkspaceAssetService::visibleFinishedImages($tenant, $user, $ids) as $id => $row) {
            $urls[$id] = $row['storage_engine'] === 'local' ? '/' . ltrim($row['uri'], '/')
                : FileService::getFileUrlByStorage($row['uri'], $row['storage_scope'], $row['storage_engine'], $row['storage_domain']);
        }
        return $urls;
    }
}
