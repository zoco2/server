<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;

/** 只有平台在入库前按原图校验过的文件才能关联为剧情卡片背景。 */
final class MiniDramaPlotBackground
{
    public const PURPOSE = 'minidrama_plot_card';
    public const DIRECTORY = 'uploads/images/minidrama-card';

    public static function validateImage(string $path, string $extension): void
    {
        $formats = ['jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP];
        $format = $formats[strtolower($extension)] ?? null;
        if (!$format || !is_file($path) || filesize($path) > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('请上传 2 MB 以内的 JPG、PNG 或 WebP 图片');
        }
        $info = @getimagesize($path);
        if (!$info || $info[2] !== $format || $info[0] !== 800 || $info[1] !== 160) {
            throw new InvalidArgumentException('卡片背景须为 800 × 160 像素的横图，格式须与扩展名一致');
        }
    }

    public static function requireFile(int $id): void
    {
        $row = MiniDramaLegacyTemplateMedia::platformImageSource(['platform_file_id' => $id]);
        if (!str_starts_with($row['uri'], self::DIRECTORY . '/')) {
            throw new InvalidArgumentException('请从卡片背景入口上传 800 × 160 像素的横图');
        }
    }
}
