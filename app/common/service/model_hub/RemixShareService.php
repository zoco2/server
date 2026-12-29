<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\service\minidrama\MiniDramaPlotMedia;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\open_platform\OpenStreamResponse;
use app\common\service\power\MarketGenericImageAppRuntimeService;
use app\common\service\SubmitLockService;
use InvalidArgumentException;
use RuntimeException;

/** 仅供爆款复刻导入公开作品，沿用前端原片校验和上传流程。 */
final class RemixShareService
{
    private const MAX_BYTES = 100 * 1024 * 1024;
    private const DOMAINS = [
        'douyin.com', 'iesdouyin.com', 'kuaishou.com', 'gifshow.com',
        'chenzhongtech.com', 'xiaohongshu.com', 'xhslink.com',
    ];

    public static function import(int $tenant, int $user, mixed $url): OpenStreamResponse
    {
        if ($tenant <= 0 || $user <= 0 || !self::validShare($url)) {
            throw new InvalidArgumentException('请粘贴一条抖音、快手或小红书视频分享链接。');
        }
        $lock = SubmitLockService::tryAcquire('viral_remix_import_share', $tenant, $user);
        if ($lock === null) {
            throw new InvalidArgumentException('正在解析视频，请稍后再试。');
        }
        try {
            // 只复用平台的分享链接工具，不启动短剧分析、去水印应用任务或钱包预占。
            try {
                $video = MarketGenericImageAppRuntimeService::platformShareVideo($url);
            } catch (\Exception $error) {
                // 仅识别本地配置错误，不把供应商响应、签名或媒体地址透传给用户。
                $message = match ($error->getMessage()) {
                    '未配置平台分享解析服务', '去水印应用 API 暂不可用' =>
                        '平台尚未配置视频链接解析服务，请联系管理员或直接上传视频。',
                    default => '未能解析分享链接，请确认作品公开可播放，或直接上传视频。',
                };
                throw new InvalidArgumentException($message, 0, $error);
            }
            return self::videoResponse($video);
        } finally {
            SubmitLockService::release($lock);
        }
    }

    private static function validShare(mixed $url): bool
    {
        if (!is_string($url) || strlen($url) > 2048 || str_contains($url, '\\')
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])
            || (trim($parts['path'] ?? '', '/') === '' && empty($parts['query']))) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        foreach (self::DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }
        return false;
    }

    private static function videoResponse(string $video): OpenStreamResponse
    {
        // 临时文件由响应闭包持有。异常、断开连接或请求结束时随句柄释放。
        $file = tmpfile();
        if (!$file) {
            throw new RuntimeException('无法创建视频临时文件');
        }
        $path = stream_get_meta_data($file)['uri'];
        try {
            // 对上游返回的媒体地址和每一跳重定向校验公网 IP，固定 DNS，限制落盘大小。
            OpenSafeHttp::download($video, $path, self::MAX_BYTES, 60);
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('下载原片失败，请检查视频是否可访问且不超过 100 MB，或直接上传视频。', 0, $error);
        }
        $size = fstat($file)['size'];
        if ($size < 16 || $size > self::MAX_BYTES || MiniDramaPlotMedia::videoType($path) !== 'video/mp4') {
            throw new InvalidArgumentException('没有获取到有效的 MP4 视频，请更换作品链接或直接上传视频。');
        }
        return new OpenStreamResponse(static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, [
            'Content-Type' => 'video/mp4',
            'Content-Length' => (string)$size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
