<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use RuntimeException;
use think\Response;

/** 保留实际送给模型的影片。分享页、供应商的短期直链均不作为浏览器播放地址。 */
final class MiniDramaPlotMedia
{
    private const ROUTE = '/platformapi/minidrama.plotSkill/media?ticket=';
    private const TTL = 900;

    // 使用独立于 public 和运行时缓存的私有目录。多机部署时 Web 与 Worker 需挂载同一目录。
    private static function base(int $admin, array $job): string
    {
        $root = env('minidrama.plot_media_root', root_path() . 'storage/minidrama-plot');
        $identity = implode('|', [config('mns.environment'), $admin, $job['id'], $job['create_time'], $job['source_url']]);
        $key = hash('sha256', $identity);
        return rtrim($root, '/') . '/' . substr($key, 0, 2) . '/' . $key;
    }

    /** @param callable(string):void $write 将已验证来源的视频写入指定临时文件。 */
    public static function store(int $admin, array $job, callable $write): void
    {
        $base = self::base($admin, $job);
        $dir = dirname($base);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('视频预览目录不可写');
        }
        $video = $base . '.video';
        $poster = $base . '.jpg';
        $tmp = $base . '.' . bin2hex(random_bytes(8));
        try {
            if (!is_file($video)) {
                $write($tmp);
                if (!self::videoType($tmp) || !@rename($tmp, $video)) {
                    throw new RuntimeException('视频预览文件无效');
                }
            }
            if (!is_file($poster)) {
                MiniDramaTailFrame::poster($video, $tmp . '.jpg');
                if (!@rename($tmp . '.jpg', $poster)) {
                    throw new RuntimeException('无法保存视频封面');
                }
            }
        } finally {
            @unlink($tmp);
            @unlink($tmp . '.jpg');
        }
    }

    private static function videoType(string $file): ?string
    {
        $header = (string)@file_get_contents($file, false, null, 0, 16);
        return match (true) {
            str_starts_with($header, "\x1a\x45\xdf\xa3") => 'video/webm',
            substr($header, 4, 4) === 'ftyp' && substr($header, 8, 4) !== 'qt  ' => 'video/mp4',
            in_array(substr($header, 4, 4), ['ftyp', 'moov', 'mdat', 'wide', 'free'], true) => 'video/quicktime',
            default => null,
        };
    }

    private static function signature(string $claims): string
    {
        $key = trim((string)env('model_hub.api_key', ''));
        return $key === '' ? '' : hash_hmac('sha256', 'minidrama.plot.media.v1|' . config('mns.environment') . '|' . $claims, $key);
    }

    /** 只为当前管理员在本环境可见的任务发放票据。列表轮询不拉取视频内容。 */
    public static function links(int $admin, array $job): array
    {
        $base = self::base($admin, $job);
        if (!is_file($base . '.video')) {
            return [];
        }
        $links = [];
        // 轮询任务列表时维持相同封面地址，避免页面每几秒重新下载全部缩略图。
        $expires = intdiv(time(), 300) * 300 + self::TTL;
        foreach (['video' => '.video', 'poster' => '.jpg'] as $kind => $ext) {
            if (!is_file($base . $ext)) {
                continue;
            }
            $claims = implode('.', [$admin, $job['id'], basename($base), $kind, $expires]);
            $mac = self::signature($claims);
            if ($mac !== '') {
                $links[$kind . '_url'] = self::ROUTE . $claims . '.' . $mac;
            }
        }
        return $links;
    }

    public static function serve(mixed $ticket, string $range, bool $head): Response
    {
        $deny = static fn() => response('', 404, ['Cache-Control' => 'no-store']);
        if (!is_string($ticket)
            || !preg_match('/\A([1-9]\d{0,18}\.[1-9]\d{0,18}\.[a-f0-9]{64}\.(?:video|poster)\.\d{10})\.([a-f0-9]{64})\z/', $ticket, $match)
            || !hash_equals(self::signature($match[1]), $match[2])) {
            return $deny();
        }
        [$admin, $id, $key, $kind, $expires] = explode('.', $match[1]);
        if ((int)$expires <= time()) {
            return $deny();
        }
        $job = MiniDramaPlotAnalysisJobs::mediaJob((int)$admin, (int)$id);
        if (!$job) {
            return $deny();
        }
        $base = self::base((int)$admin, $job);
        if (basename($base) !== $key) {
            return $deny();
        }
        $path = $base . ($kind === 'poster' ? '.jpg' : '.video');
        if (!is_file($path) || !is_readable($path)) {
            return $deny();
        }
        $type = $kind === 'poster' ? 'image/jpeg' : self::videoType($path);
        return $type ? MiniDramaPlotStream::file($path, $type, $range, $head) : $deny();
    }
}
