<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use app\common\service\UploadService;
use InvalidArgumentException;
use think\file\UploadedFile;

/** 原片随剧情或任务保留文件引用。租户、所有者来自业务记录，不接受客户端传入的存储路径。 */
final class MiniDramaPlotVideo
{
    public const PURPOSE = 'minidrama_plot_video';
    public const DIRECTORY = 'uploads/video/minidrama-plot';
    public const PREFIX = 'plot-video:';

    public static function upload(int $cid, int $user = 0): array
    {
        $file = request()->file('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new InvalidArgumentException('请选择有效的视频文件');
        }
        self::validate($file->getPathname(), $file->getOriginalExtension());
        $result = UploadService::video($cid, $user, $user > 0 ? FileEnum::SOURCE_USER : FileEnum::SOURCE_ADMIN, self::DIRECTORY);
        return $result + ['purpose' => self::PURPOSE];
    }

    public static function validate(string $path, string $extension): void
    {
        $format = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm'][strtolower($extension)] ?? null;
        if (!$format || !is_file($path) || filesize($path) > MiniDramaPlotSkillLinkAnalyzer::MAX_VIDEO_BYTES) {
            throw new InvalidArgumentException('请上传 128 MB 以内的 MP4、MOV 或 WebM 视频');
        }
        if (MiniDramaPlotMedia::videoType($path) !== $format) {
            throw new InvalidArgumentException('请检查视频格式和扩展名');
        }
    }

    public static function id(string $value): ?int
    {
        return preg_match('/\Aplot-video:([1-9]\d*)\z/', $value, $match) ? (int)$match[1] : null;
    }

    public static function url(int $id, int $tenant = 0, int $user = 0): string
    {
        try {
            $file = $tenant === 0 && $user === 0
                ? MiniDramaTemplatePublishedMedia::catalogSource(0, $id, FileEnum::VIDEO_TYPE)
                : MiniDramaTemplatePublishedMedia::source($tenant, $user, $id, FileEnum::VIDEO_TYPE);
            if (str_starts_with($file['uri'], self::DIRECTORY . '/')) {
                $url = MiniDramaTemplatePublishedMedia::url($file);
                // 常驻 Worker 没有当前站点的 HTTP 请求，用上传时记录的访问域名。
                if ($file['storage_engine'] === 'local' && $file['storage_domain'] !== '') {
                    return FileService::format($file['storage_domain'], $file['uri']);
                }
                return $url;
            }
        } catch (InvalidArgumentException) {
            // 不向调用者区分文件不存在、已删除和无权限。
        }
        throw new InvalidArgumentException('上传的视频不可用，请重新上传');
    }

    /** 仅供有权限的管理端详情使用。过期或已删除的素材不影响查看、修改其他字段。 */
    public static function describe(array $draft, int $tenant = 0, int $user = 0): array
    {
        $id = self::id((string)($draft['source_video_url'] ?? ''));
        if ($id !== null) {
            try {
                $draft['source_video_url'] = self::url($id, $tenant, $user);
                if ($tenant === 0) {
                    $draft['source_video_file_id'] = $id;
                } else {
                    $draft['user_uploaded_video'] = true;
                }
            } catch (InvalidArgumentException) {
                $draft['source_video_url'] = '';
            }
        }
        return $draft;
    }
}
