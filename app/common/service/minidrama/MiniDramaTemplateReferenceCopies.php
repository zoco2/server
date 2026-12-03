<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\service\app\aigc_image\AigcImageAssetService;
use app\common\service\app\aigc_micro_video\MicroVideoMedia;
use app\common\service\app\aigc_micro_video\MicroVideoStore;
use app\common\service\app\aigc_micro_video\MicroVideoWorkbenchPolicy;
use app\common\service\app\aigc_micro_video\MicroVideoWorkbenchRecords;
use app\common\service\open_platform\OpenSafeHttp;
use InvalidArgumentException;
use RuntimeException;

final class MiniDramaTemplateReferenceCopies
{
    private const MAX_IMAGE_BYTES = 10485760;

    /** The locator comes from a platform template already authorized for this user. */
    public static function copy(int $tenant, int $user, int $templateId, array $locator): int
    {
        if ($tenant <= 0 || $user <= 0) {
            throw new InvalidArgumentException('请使用用户创作入口引用共享素材');
        }

        $source = MiniDramaLegacyTemplateMedia::platformImageSource($locator);
        $identity = array_intersect_key($source, array_flip(['uri', 'storage_scope', 'storage_engine', 'storage_domain']));
        // Keep the existing receipt identity so previously prepared templates reuse their private copies.
        $where = ['tenant_id' => $tenant, 'user_id' => $user, 'source_kind' => 'minidrama_template',
            'source_id' => $templateId, 'source_hash' => MicroVideoWorkbenchPolicy::hash($identity)];
        $lock = fopen(runtime_path() . 'micro_workbench_asset_' . hash('sha256', MicroVideoStore::encode($where)) . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('素材复制繁忙，请稍后重试');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('素材复制繁忙，请稍后重试');
            }
            $receipt = MicroVideoWorkbenchRecords::table('asset')->where($where)->find();
            if ($receipt) {
                $uri = (string)(MicroVideoStore::json($receipt['image_json'])['uri'] ?? '');
                try {
                    return (int)MicroVideoMedia::validateImages($tenant, $user, [['uri' => $uri]], 1)[0]['file_id'];
                } catch (RuntimeException | InvalidArgumentException) {
                    // A deleted or unusable private copy can be restored from the authorized source.
                }
            }

            $bytes = self::readImage($source);
            $mime = @getimagesizefromstring($bytes)['mime'] ?? '';
            if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
                throw new InvalidArgumentException('源素材不是可用图片');
            }
            $stored = AigcImageAssetService::persistGeneratedImage('data:' . $mime . ';base64,' . base64_encode($bytes), $tenant, $user);
            $image = MicroVideoMedia::validateImages($tenant, $user, [['uri' => $stored['uri']]], 1)[0];
            $values = ['image_json' => MicroVideoStore::encode(['uri' => $image['uri']]), 'update_time' => time()];
            if ($receipt) {
                MicroVideoWorkbenchRecords::table('asset')->where('id', $receipt['id'])->update($values);
            } else {
                MicroVideoWorkbenchRecords::table('asset')->insert($where + $values + ['create_time' => time()]);
            }
            return (int)$image['file_id'];
        } finally {
            fclose($lock);
        }
    }

    private static function readImage(array $source): string
    {
        $uri = $source['uri'];
        if ($source['storage_engine'] === 'local') {
            $root = realpath(public_path());
            $path = realpath(public_path() . $uri);
            if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
                throw new InvalidArgumentException('源素材缺失，请重新上传');
            }
            $bytes = file_get_contents($path, false, null, 0, self::MAX_IMAGE_BYTES + 1);
        } else {
            $url = MicroVideoMedia::cloudReadUrl($uri, $source, 0);
            $bytes = OpenSafeHttp::get($url, self::MAX_IMAGE_BYTES)['body'];
        }
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('源素材读取失败或超过大小限制');
        }
        return $bytes;
    }
}
