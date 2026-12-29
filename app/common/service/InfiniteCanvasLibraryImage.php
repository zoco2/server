<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\FileEnum;
use app\common\service\minidrama\MiniDramaLibrary;
use InvalidArgumentException;
use RuntimeException;
use WpOrg\Requests\Requests;

final class InfiniteCanvasLibraryImage
{
    private const ORIGIN = 'https://zoco2.oss-cn-beijing.aliyuncs.com';
    private const MAX_BYTES = 32 * 1024 * 1024;

    public static function copy(int $user, mixed $kind, int $id, mixed $path): array
    {
        if (!in_array($kind, ['role', 'product'], true) || !is_string($path)
            || !preg_match('~\A/model-hub/[a-f0-9]{64}/images/img_[a-z0-9_-]{1,120}\.(?:png|jpe?g|webp)\z~i', $path)) {
            throw new InvalidArgumentException('角色或商品图信息无效。');
        }

        // 画布只提供对象路径。由当前租户的素材库重新解析有效签名，避免使用旧画布中的过期链接。
        $catalog = MiniDramaLibrary::catalog($kind, $user, ['view' => 'covers', 'ids' => (string)$id]);
        $item = $catalog['items'][0] ?? null;
        if ($item && $item['id'] === $id && $item['scope'] === 'user' && $item['can_edit']) {
            foreach ($item['images'] as $image) {
                $url = $image['url'] ?? '';
                if (empty($image['file_id']) && str_starts_with($url, self::ORIGIN . $path . '?')) {
                    return self::store($user, $url);
                }
            }
        }
        throw new InvalidArgumentException('原图已更换或不可用，请重新选择角色或商品图。');
    }

    private static function store(int $user, string $url): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'canvas-');
        if ($tmp === false) {
            throw new RuntimeException('无法创建画布临时文件');
        }
        try {
            $response = Requests::get($url, [], [
                'follow_redirects' => false, 'connect_timeout' => 5, 'timeout' => 35,
                'filename' => $tmp, 'max_bytes' => self::MAX_BYTES + 1,
            ]);
            clearstatcache(true, $tmp);
            $size = filesize($tmp);
            $type = strtolower(trim(explode(';', (string)($response->headers['content-type'] ?? ''), 2)[0]));
            $extension = match ($type) {
                'image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp', default => null,
            };
            if ((int)$response->status_code !== 200 || !$size || $size > self::MAX_BYTES
                || (int)($response->headers['content-length'] ?? 0) !== $size || isset($response->headers['content-encoding'])
                || $extension === null || (@getimagesize($tmp)['mime'] ?? '') !== $type) {
                throw new InvalidArgumentException('无法读取生成图，请尝试从素材库重新选择。');
            }
            if (!rename($tmp, $tmp . $extension)) {
                throw new RuntimeException('无法准备画布图片');
            }
            $tmp .= $extension;
            $file = UploadService::image(0, $user, FileEnum::SOURCE_USER, internalFile: $tmp);
            $fileId = (int)$file['id'];
            $url = $file['uri'];
            if ($fileId < 1 || !preg_match('~\Ahttps?://[^?#\s]+\z~', $url)) {
                throw new InvalidArgumentException('未取得长期素材地址，请检查工作台存储配置。');
            }
            return ['fileId' => $fileId, 'url' => $url];
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }
}
