<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

/** 私有素材只允许固定本地路径。FFmpeg 采用参数数组和受限协议，用户输入不拼接到滤镜或命令。 */
final class MovieMedia
{
    public static function binary(): string
    {
        foreach (
            [
                env('ffmpeg_binary', ''),
                env('ffmpeg.binary', ''),
                getenv('FFMPEG_BINARY'),
                '/usr/bin/ffmpeg',
                '/usr/local/bin/ffmpeg',
                '/opt/homebrew/bin/ffmpeg',
                PHP_OS_FAMILY === 'Darwin' ? getenv('HOME') . '/.local/share/meituo-ai-drama/ffmpeg' : '',
            ]
            as $p
        ) {
            if ($p && str_starts_with($p, '/') && is_file($p) && is_executable($p)) {
                return $p;
            }
        }
        return '';
    }

    public static function font(): string
    {
        foreach (
            [
                env('mobile_ops.font', ''),
                getenv('MICRO_VIDEO_SUBTITLE_FONT'),
                '/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc',
                '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
                '/System/Library/Fonts/STHeiti Medium.ttc',
            ]
            as $p
        ) {
            if ($p && str_starts_with($p, '/') && is_readable($p) && is_file($p)) {
                return $p;
            }
        }
        return '';
    }

    public static function ready(): bool
    {
        return self::binary() !== '' &&
            self::font() !== '' &&
            function_exists('proc_open') &&
            function_exists('imagettftext');
    }

    public static function temp(Scope $s): string
    {
        $base = (new Library($s))->mediaFolder();
        $dir = $base . 'work-' . bin2hex(random_bytes(16));
        Problem::need(mkdir($dir, 0700, true), '无法创建合成目录');
        return $dir;
    }

    public static function clean(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    public static function run(string $dir, array $args, int $timeout = 45, bool $probe = false): bool
    {
        $cmd = [
            self::binary(),
            '-hide_banner',
            '-nostdin',
            '-loglevel',
            'error',
            '-y',
            '-max_alloc',
            '134217728',
            '-threads',
            '2',
            '-filter_threads',
            '2',
            '-filter_complex_threads',
            '2',
            ...$args,
        ];
        $p = proc_open(
            $cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $dir . '/stderr', 'w']],
            $pipes,
            $dir,
        );
        Problem::need(is_resource($p), '视频处理服务启动失败');
        $start = microtime(true);
        try {
            do {
                usleep(50000);
                $status = proc_get_status($p);
                if (!$status['running']) {
                    break;
                }
                if (microtime(true) - $start > $timeout) {
                    proc_terminate($p, 9);
                    throw new Problem('素材处理超时，请更换较短或分辨率较低的素材');
                }
            } while (true);
        } finally {
            $exit = proc_close($p);
        }
        $ok = $status['exitcode'] === 0 || ($status['exitcode'] === -1 && $exit === 0);
        Problem::need($ok || $probe, '媒体解码或合成失败，请检查格式和时长后重试');
        return $ok;
    }

    public static function input(string $path, string $format = 'mov'): array
    {
        return ['-protocol_whitelist', 'file', '-f', $format, '-i', $path];
    }

    public static function hasSound(string $dir, string $path, string $format = 'mov'): bool
    {
        return self::run(
            $dir,
            [...self::input($path, $format), '-t', '0.1', '-map', '0:a:0', '-f', 'null', '-'],
            10,
            true,
        );
    }

    public static function bitrate(int $seconds): string
    {
        return min(3100, max(1400, (int) floor(223000 / max(1, $seconds)) - 180)) . 'k';
    }

    public static function store(Scope $s, string $path): string
    {
        return Clip::store($path, (new Library($s))->mediaFolder());
    }

    /** 保留原画幅和常用 1080P 规格，输出移动端兼容的 H.264 + AAC。 */
    public static function import(Scope $s, string $dir, string $mime): string
    {
        $fmt = $mime === 'video/webm' ? 'matroska' : 'mov';
        $path = $dir . '/input.media';
        self::run(
            $dir,
            [
                ...self::input($path, $fmt),
                '-map',
                '0:v:0',
                '-map',
                '0:a:0?',
                '-t',
                '32',
                '-vf',
                "scale=w='min(iw,2304)':h='min(ih,2304)':force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1",
                '-c:v',
                'libx264',
                '-preset',
                'veryfast',
                '-crf',
                '19',
                '-maxrate',
                '4M',
                '-bufsize',
                '6M',
                '-threads',
                '2',
                '-pix_fmt',
                'yuv420p',
                '-c:a',
                'aac',
                '-b:a',
                '128k',
                '-movflags',
                '+faststart',
                'out.mp4',
            ],
            100,
        );
        return self::store($s, $dir . '/out.mp4');
    }
}
