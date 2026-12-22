<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\minidrama\MiniDramaTemplate;
use app\common\service\app\aigc_video\AigcVideoAssetService;
use app\common\service\FileService;
use app\common\service\smart_edit\SmartEditImsConfigService;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class MiniDramaProjectTemplates
{
    public static function source(int $user, int $projectId, mixed $revision, bool $lock = false): array
    {
        $snapshot = MiniDramaShots::list($user, $projectId, $lock);
        if (!is_string($revision) || !hash_equals($snapshot['revision'], $revision)) {
            throw new InvalidArgumentException('项目或分镜已有更新，请重新选择项目');
        }
        return $snapshot;
    }

    public static function bindings(array $source): array
    {
        return [
            'source_project_id' => $source['project']['id'],
            'role_ids' => $source['project']['role_ids'],
            'product_id' => $source['project']['product_id'],
            'store_id' => $source['project']['store_id'] ?? null,
            'reference_file_ids' => array_column($source['project']['reference_materials'], 'id'),
        ];
    }

    public static function shots(array $source): array
    {
        $shots = [];
        foreach ($source['items'] as $shot) {
            $key = 'source-' . $shot['id'];
            unset($shot['id']);
            $shots[$key] = ['key' => $key] + $shot;
        }
        return $shots;
    }

    public static function ownedMetadata(int $user, MiniDramaTemplate $template): array
    {
        if ($user <= 0 || (int)($template['tenant_id'] ?? 0) <= 0
            || (int)$template['tenant_id'] !== (int)(request()->tenantId ?? 0)
            || (int)($template['user_id'] ?? 0) !== $user) {
            return [];
        }
        return $template->nativeTemplate();
    }

    public static function prepare(int $user, MiniDramaTemplate $template, array $metadata): array
    {
        $roleIds = $metadata['role_ids'] ?? [];
        $productId = $metadata['product_id'] ?? null;
        MiniDramaLibrary::requireScriptReferences($user, $roleIds, $productId);
        $files = $metadata['reference_file_ids'] ?? [];
        MiniDramaReferenceMaterials::requireOwned($user, $files);
        $storeId = $metadata['store_id'] ?? null;
        $stores = MiniDramaStores::lookup($user, [$storeId]);
        return [
            'role_ids' => $roleIds,
            'product_id' => $productId,
            'store_id' => $storeId,
            'store' => $stores[$storeId] ?? null,
            'reference_materials' => MiniDramaReferenceMaterials::describe($user, $files),
            'script_text' => (string)$template['script_template'],
            'shots' => MiniDramaTemplates::shotDefaults($template, true),
        ] + MiniDramaCanvasTemplates::settings($template, $metadata);
    }

    public static function checkShotBindings(array $shots, array $metadata): void
    {
        foreach ($shots as $shot) {
            MiniDramaMaterialMentions::storeToken(($shot['prompt_template'] ?? '') . "\n" . ($shot['dialogue'] ?? ''), $metadata['store_id'] ?? null);
            if (!empty($shot['use_store']) && empty($metadata['store_id'])) {
                throw new InvalidArgumentException('请选择来源项目已关联的门店');
            }
            if (array_diff($shot['role_ids'] ?? [], $metadata['role_ids'] ?? []) !== []
                || array_diff($shot['reference_file_ids'] ?? [], $metadata['reference_file_ids'] ?? []) !== []
                || ($shot['use_product'] && ($metadata['product_id'] ?? null) === null)) {
                throw new InvalidArgumentException('请选择来源项目已有的角色、商品或参考素材');
            }
        }
    }

    public static function mediaFile(int $user, int $type, int $id): ?TenantFile
    {
        $file = TenantFile::where([
            'id' => $id, 'type' => $type,
            'source' => FileEnum::SOURCE_USER, 'source_id' => $user,
        ])->findOrEmpty();
        return $file->isEmpty() ? null : $file;
    }

    public static function mediaUrl(int $user, int $type, ?int $id, bool $smartEdit = false): string
    {
        $file = $id === null ? null : self::mediaFile($user, $type, $id);
        return self::fileUrl($file, $smartEdit);
    }

    /** 仅解析当前用户个人模板的文件。缺失、类型不符的文件保留空地址。 */
    public static function galleryUrls(int $user, array $templates): array
    {
        $targets = [];
        $urls = [];
        foreach ($templates as $template) {
            $native = self::ownedMetadata($user, $template);
            $templateId = (int)$template['id'];
            foreach (['cover' => FileEnum::IMAGE_TYPE, 'example_video' => FileEnum::VIDEO_TYPE] as $key => $type) {
                if (!array_key_exists($key . '_file_id', $native)) {
                    continue;
                }
                $urls[$templateId][$key . '_url'] = '';
                $id = (int)$native[$key . '_file_id'];
                if ($id > 0) {
                    $smartEdit = $key === 'example_video' && ($native['example_video_storage'] ?? '') === 'smart_edit';
                    $targets[$id][$type][] = [$templateId, $key . '_url', $smartEdit];
                }
            }
        }
        if (!$targets) {
            return $urls;
        }
        $files = TenantFile::where(['source' => FileEnum::SOURCE_USER, 'source_id' => $user])
            ->whereIn('id', array_keys($targets))->select();
        foreach ($files as $file) {
            foreach ($targets[(int)$file['id']][(int)$file['type']] ?? [] as [$templateId, $field, $smartEdit]) {
                $urls[$templateId][$field] = self::fileUrl($file, $smartEdit);
            }
        }
        return $urls;
    }

    private static function fileUrl(?TenantFile $file, bool $smartEdit): string
    {
        if ($file === null) {
            return '';
        }
        if ($smartEdit) {
            try {
                $config = SmartEditImsConfigService::requirePlatform();
                return $file['storage_domain'] === $config['domain']
                    ? SmartEditImsConfigService::objectUrl($config, (string)$file['uri']) : '';
            } catch (Throwable) {
                return '';
            }
        }
        try {
            return FileService::getFileUrlByStorage((string)$file['uri'], (string)$file['storage_scope'],
                (string)$file['storage_engine'], (string)$file['storage_domain']);
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(), ['PRIVATE_MEDIA_URL_INVALID', 'PRIVATE_MEDIA_URL_UNAVAILABLE'], true)) {
                throw $error;
            }
            return '';
        }
    }

    public static function videoRatio(string $size): string
    {
        if (!preg_match('/\A([1-9][0-9]{0,5})x([1-9][0-9]{0,5})\z/', $size, $parts)) {
            return '';
        }
        $width = $a = (int)$parts[1];
        $height = $b = (int)$parts[2];
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }
        return intdiv($width, $a) . ':' . intdiv($height, $a);
    }

    public static function archiveVideo(int $user, array $media): int
    {
        $extension = match ($media['type']) {
            'video/webm' => '.webm',
            'video/quicktime' => '.mov',
            default => '.mp4',
        };
        $path = tempnam(sys_get_temp_dir(), 'minidrama_template_');
        if ($path === false) {
            throw new RuntimeException('无法创建模板成片临时文件');
        }
        $video = $path . $extension;
        try {
            if (!rename($path, $video) || file_put_contents($video, $media['body']) !== strlen($media['body'])) {
                throw new RuntimeException('无法写入模板成片临时文件');
            }
            try {
                $result = AigcVideoAssetService::persistGeneratedVideoFile($video, (int)request()->tenantId, $user);
            } catch (Throwable $error) {
                throw new RuntimeException('模板成片保存失败，请重试', previous: $error);
            }
            $fileId = TenantFile::where([
                'source' => FileEnum::SOURCE_USER, 'source_id' => $user,
                'type' => FileEnum::VIDEO_TYPE, 'uri' => $result['uri'],
            ])->order('id', 'desc')->value('id');
            return MiniDramaLibrary::id($fileId) ?? throw new RuntimeException('已保存的模板成片不可用');
        } finally {
            if (is_file($video)) {
                unlink($video);
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
