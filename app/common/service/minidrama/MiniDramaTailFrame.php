<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaJob;
use app\common\model\minidrama\MiniDramaShot;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\model_hub\ModelHubVideoService;
use app\common\service\smart_edit\SmartEditImsConfigService;
use InvalidArgumentException;
use OSS\OssClient;
use RuntimeException;
use Throwable;

/** 从已授权的上一段分镜提取尾帧，或从本地分析视频提取预览封面。 */
final class MiniDramaTailFrame
{
    private const TTL = 3600;
    private const MAX_EDGE = 1536;
    private const MAX_BYTES = 8 * 1024 * 1024;

    public static function url(int $user, int $projectId, int $shotId, int $jobId): string
    {
        $tenant = (int)(request()->tenantId ?? 0);
        $videoId = self::source($tenant, $user, $projectId, $shotId, $jobId);
        $hash = hash('sha256', "v1:$tenant:$user:$projectId:$shotId:$jobId:$videoId");
        $key = 'smart-edit-generated/minidrama-tail/' . $hash . '.png';
        try {
            $config = SmartEditImsConfigService::requirePlatform();
            $domain = parse_url($config['domain']);
            if (($domain['scheme'] ?? '') !== 'https' || empty($domain['host']) || isset($domain['user'])
                || isset($domain['pass']) || isset($domain['query']) || isset($domain['fragment'])) {
                throw new RuntimeException();
            }
            $oss = new OssClient($config['access_key'], $config['secret_key'], $config['domain'], true);
            $oss->setConnectTimeout(5);
            $oss->setTimeout(20);
            $bucket = $config['bucket'];
            $exists = $oss->doesObjectExist($bucket, $key);
        } catch (Throwable) {
            throw new RuntimeException('无法读取尾帧存储，请检查智能剪辑的存储配置');
        }
        if (!$exists) {
            self::stage($oss, $bucket, $key, $videoId);
        }
        try {
            // 即使成片使用公开域名，辅助帧也只允许短时签名读取。
            $url = $oss->signUrl($bucket, $key, self::TTL, OssClient::OSS_HTTP_GET);
            $parts = parse_url($url);
            if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $domain['host']
                || empty($parts['query']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                throw new RuntimeException();
            }
            return $url;
        } catch (Throwable) {
            throw new RuntimeException('暂时无法签发上一段尾帧，请稍后重试');
        }
    }

    private static function source(int $tenant, int $user, int $projectId, int $shotId, int $jobId): string
    {
        MiniDramaScripts::project($user, $projectId);
        $owner = ['tenant_id' => $tenant, 'user_id' => $user];
        $scope = $owner + ['project_id' => $projectId];
        if (!MiniDramaShot::where($scope + ['id' => $shotId])->whereNull('delete_time')->find()) {
            throw new InvalidArgumentException('上一段分镜不存在，请刷新项目');
        }
        $job = MiniDramaJob::where($scope + ['id' => $jobId, 'shot_id' => $shotId, 'action' => 'shot_video',
            'status' => 'completed'])->find();
        if (!$job) {
            throw new InvalidArgumentException('请选择上一段已生成的视频');
        }
        $call = ModelHubVideoService::ownedCall((int)$job['model_hub_call_id'], $user);
        $asset = MiniDramaAsset::where($owner + [
            'target_kind' => 'shot', 'target_id' => $shotId, 'job_id' => $jobId, 'media_kind' => 'video', 'output_no' => 1,
        ])->whereNull('delete_time')->find();
        $videoId = $asset['gateway_resource_id'] ?? null;
        if (!$asset || !ModelHubVideoClient::isVideoId($videoId) || $call->isEmpty() || (int)$call['tenant_id'] !== $tenant
            || $call['status'] !== 'settled' || ($call['result']['minidrama_shot_video'] ?? false) !== true
            || ($call['result']['gateway_video_id'] ?? null) !== $videoId) {
            throw new InvalidArgumentException('上一段视频尚未结算或素材不可用，请核对生成记录');
        }
        return $videoId;
    }

    private static function stage(OssClient $oss, string $bucket, string $key, string $videoId): void
    {
        $ffmpeg = self::binary();
        $dir = sys_get_temp_dir() . '/minidrama-tail-' . bin2hex(random_bytes(16));
        if (!@mkdir($dir, 0700)) {
            throw new RuntimeException('无法创建尾帧临时目录');
        }
        $source = $dir . '/clip';
        $frame = $dir . '/frame.png';
        try {
            try {
                ModelHubVideoClient::configured()->downloadForMerge($videoId, $source);
            } catch (Throwable) {
                throw new RuntimeException('暂时无法读取上一段视频，请稍后重试');
            }
            self::extract($ffmpeg, $source, $frame);
            try {
                $oss->uploadFile($bucket, $key, $frame, [
                    OssClient::OSS_CONTENT_TYPE => 'image/png',
                    OssClient::OSS_HEADERS => [
                        OssClient::OSS_OBJECT_ACL => OssClient::OSS_ACL_TYPE_PRIVATE,
                        'x-oss-forbid-overwrite' => 'true',
                    ],
                ]);
            } catch (Throwable) {
                // 并发提交可能已先写入同一不可变对象。只接受相同键的已存在对象。
                try {
                    if ($oss->doesObjectExist($bucket, $key)) {
                        return;
                    }
                } catch (Throwable) {
                    // 不向调用方透传对象存储的请求详情。
                }
                throw new RuntimeException('尾帧保存失败，请稍后重试');
            }
        } finally {
            @unlink($frame);
            @unlink($source);
            @rmdir($dir);
        }
    }

    private static function binary(): string
    {
        if (function_exists('proc_open')) {
            foreach ([env('ffmpeg_binary', ''), env('ffmpeg.binary', ''), getenv('FFMPEG_BINARY'), getenv('MICRO_VIDEO_FFMPEG'),
                '/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/opt/homebrew/bin/ffmpeg'] as $path) {
                if (is_string($path) && (str_starts_with($path, '/') || (DIRECTORY_SEPARATOR === '\\'
                    && preg_match('~^[A-Za-z]:[\\\\/]~', $path))) && is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }
        throw new RuntimeException('尾帧提取服务暂不可用，请检查 FFmpeg 配置');
    }

    /** 从已下载的爆款原片生成临时预览封面。只解码本地文件，不接受远程地址。 */
    public static function poster(string $video, string $target): void
    {
        $source = realpath($video);
        $directory = realpath(dirname($target));
        if (!$source || !is_file($source) || is_link($video) || filesize($source) > 134_217_728
            || !$directory || is_link($target) || realpath($target) === $source) {
            throw new RuntimeException('视频文件不可用或超过封面提取限制');
        }
        $target = $directory . DIRECTORY_SEPARATOR . basename($target);
        $format = self::videoFormat($source) ?? throw new RuntimeException('不支持从该格式提取封面');
        // 从前三秒稀疏采样，选取具有代表性的一帧。短片即使只有一帧也能在结尾输出。
        $filter = "select='not(mod(n,5))',scale=w='min(iw,768)':h='min(ih,768)'"
            . ':force_original_aspect_ratio=decrease:force_divisible_by=2,thumbnail=12';
        try {
            self::run([
                self::binary(), '-hide_banner', '-loglevel', 'error', '-nostdin', '-xerror', '-y',
                '-protocol_whitelist', 'file', '-threads', '2', '-filter_threads', '1',
                '-max_pixels', '16777216', '-max_alloc', '67108864', '-f', $format,
                ...($format === 'mov' ? ['-enable_drefs', '0', '-use_absolute_path', '0'] : []),
                '-t', '3', '-i', $source, '-map', '0:V:0', '-an', '-sn', '-dn', '-map_metadata', '-1',
                '-vf', $filter, '-frames:v', '1', '-c:v', 'mjpeg', '-q:v', '3', '-threads', '1',
                '-f', 'image2pipe', $target,
            ], microtime(true) + 10);
            clearstatcache(true, $target);
            $size = @getimagesize($target);
            if (!$size || $size[2] !== IMAGETYPE_JPEG || max($size[0], $size[1]) > 768 || filesize($target) > 2 * 1024 * 1024) {
                throw new RuntimeException('没有提取到可用的视频封面');
            }
        } catch (Throwable $error) {
            @unlink($target);
            throw $error;
        }
    }

    public static function videoFormat(string $source): ?string
    {
        // 只向解码器开放本地视频容器，不允许播放列表、网络协议或外部引用。
        $header = (string)@file_get_contents($source, false, null, 0, 12);
        return match (true) {
            str_starts_with($header, "\x1a\x45\xdf\xa3") => 'matroska',
            in_array(substr($header, 4, 4), ['ftyp', 'moov', 'mdat', 'wide', 'free'], true) => 'mov',
            default => null,
        };
    }

    /** 仅供已校验归属、已下载到独立临时目录的复刻分镜使用。 */
    public static function lastFrame(string $source, string $frame): void
    {
        if (!is_file($source) || is_link($source) || file_exists($frame) || is_link($frame)
            || dirname($source) !== dirname($frame) || basename($frame) !== 'frame.png') {
            throw new RuntimeException('尾帧临时文件无效');
        }
        self::extract(self::binary(), $source, $frame);
    }

    private static function extract(string $ffmpeg, string $source, string $frame): void
    {
        $format = self::videoFormat($source) ?? throw new RuntimeException('上一段视频格式不支持提取尾帧');
        $edge = self::MAX_EDGE;
        $scale = "scale=w='min(iw,$edge)':h='min(ih,$edge)':force_original_aspect_ratio=decrease";
        $deadline = microtime(true) + 20;
        // 首次保留最后一张实际解码帧。容器或音轨比视频长时改为从头解码，避免误取封面。
        $decoded = false;
        foreach (['-1', null, '-0.15', '-0.4', '-0.8'] as $offset) {
            if ($offset === null && $decoded) {
                continue;
            }
            $last = $offset === '-1' || $offset === null;
            @unlink($frame);
            self::run([
                $ffmpeg, '-hide_banner', '-loglevel', 'error', '-nostdin', '-xerror', '-y',
                '-protocol_whitelist', 'file', '-threads', '2', '-filter_threads', '1', '-max_alloc', '134217728',
                ...(DIRECTORY_SEPARATOR === '\\' ? [] : ['-max_pixels', '16777216']),
                ...($format === 'mov' ? ['-enable_drefs', '0', '-use_absolute_path', '0'] : []),
                '-f', $format, ...($offset === null ? [] : ['-sseof', $offset]), '-i', $source,
                '-map', '0:V:0', '-an', '-sn', '-dn', '-vf', $scale, '-c:v', 'png', '-threads', '1',
                ...(DIRECTORY_SEPARATOR === '\\' ? ['-vsync', '0'] : ['-fps_mode', 'passthrough']),
                ...($last ? ['-update', '1'] : ['-frames:v', '1']), $frame,
            ], $deadline);
            clearstatcache(true, $frame);
            if (!is_file($frame) || !filesize($frame)) {
                continue;
            }
            $decoded = true;
            if (self::usable($frame)) {
                return;
            }
        }
        throw new RuntimeException('未找到清晰的衔接画面，请检查上一段结尾是否黑屏或过曝');
    }

    private static function run(array $command, float $deadline): void
    {
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [
            ['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w'],
        ], $pipes, null, DIRECTORY_SEPARATOR === '\\' ? null : ['LANG' => 'C']);
        if (!is_resource($process)) {
            throw new RuntimeException('无法启动尾帧提取服务');
        }
        try {
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    if ($status['exitcode'] !== 0) {
                        throw new RuntimeException('上一段视频解码失败，暂时无法提取尾帧');
                    }
                    return;
                }
                if (microtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('提取上一段尾帧超时，请稍后重试');
                }
                usleep(50000);
            } while (true);
        } finally {
            proc_close($process);
        }
    }

    private static function usable(string $frame): bool
    {
        $size = @getimagesize($frame);
        if (!$size || $size[2] !== IMAGETYPE_PNG || max($size[0], $size[1]) > self::MAX_EDGE
            || filesize($frame) > self::MAX_BYTES) {
            throw new RuntimeException('提取的尾帧不是有效的参考图片');
        }
        if (!function_exists('imagecreatefrompng')) {
            return true;
        }
        $image = @imagecreatefrompng($frame);
        if (!$image) {
            return false;
        }
        $sample = imagecreatetruecolor(32, 32);
        imagecopyresampled($sample, $image, 0, 0, 0, 0, 32, 32, $size[0], $size[1]);
        $dark = $bright = 0;
        for ($y = 0; $y < 32; ++$y) {
            for ($x = 0; $x < 32; ++$x) {
                $pixel = imagecolorat($sample, $x, $y);
                $red = ($pixel >> 16) & 255;
                $green = ($pixel >> 8) & 255;
                $blue = $pixel & 255;
                $dark += (int)(max($red, $green, $blue) < 18);
                $bright += (int)(min($red, $green, $blue) > 237);
            }
        }
        return max($dark, $bright) < 32 * 32 * 0.97;
    }
}
