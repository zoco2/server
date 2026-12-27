<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

/** 短视频预览。调用方必须先校验本次访问权限；文件和派生封面均留在该站点的私有目录。 */
final class ClipCover
{
    public static function read(Scope $scope, string $file): array
    {
        Problem::allow(preg_match('/^[a-f0-9]{48}\.mp4$/D', $file) === 1);
        $path = (new Library($scope))->mediaFolder() . $file;
        Problem::need(is_file($path), '视频暂不可用');
        // 文件名随每一次上传更新。锁原视频，避免为同一文件并发启动多次解码。
        $fp = @fopen($path, 'rb');
        Problem::need($fp, '无法读取视频');
        try {
            $cache = $path . '.preview';
            if ($value = self::cached($cache)) {
                return $value;
            }
            Problem::need(MovieMedia::binary() && function_exists('proc_open'), '暂时无法提取封面');
            Problem::need(flock($fp, LOCK_EX), '视频正在处理中');
            if ($value = self::cached($cache)) {
                return $value;
            }
            $dir = MovieMedia::temp($scope);
            try {
                $result = self::render($dir, $path);
                // 写完整后原子改名，避免半张图。缓存失败不影响本次预览。
                if (@file_put_contents($dir . '/cache', json_encode($result, JSON_UNESCAPED_SLASHES))) {
                    @rename($dir . '/cache', $cache);
                }
                return $result;
            } finally {
                MovieMedia::clean($dir);
            }
        } finally {
            fclose($fp);
        }
    }

    private static function cached(string $file): ?array
    {
        clearstatcache(true, $file);
        if (!is_file($file) || filesize($file) > 524288) {
            return null;
        }
        $row = json_decode((string) @file_get_contents($file), true);
        return !empty($row['jpg']) && is_string($row['jpg'])
            ? ['jpg' => $row['jpg'], 'seconds' => (int) ($row['seconds'] ?? 0)] : null;
    }

    private static function render(string $dir, string $path): array
    {
        MovieMedia::run($dir, [
            '-loglevel', 'info', ...MovieMedia::input($path),
            '-map', '0:v:0', '-frames:v', '1', '-an', '-sn', '-dn',
            '-vf', 'scale=420:420:force_original_aspect_ratio=decrease,thumbnail=6',
            '-threads', '1', '-q:v', '4', '-update', '1', 'cover.jpg',
        ], 7);
        $file = $dir . '/cover.jpg';
        Problem::need(is_file($file) && filesize($file) > 0 && filesize($file) <= 350000, '视频暂无封面');
        $seconds = 0;
        $log = file_get_contents($dir . '/stderr', false, null, 0, 32768);
        if (preg_match('/^\s*Duration:\s*(\d{2}):(\d{2}):(\d{2}(?:\.\d+)?),/m', (string) $log, $time)) {
            $seconds = max(1, (int) round((int) $time[1] * 3600 + (int) $time[2] * 60 + (float) $time[3]));
        }
        return ['jpg' => base64_encode(file_get_contents($file)), 'seconds' => $seconds];
    }
}
