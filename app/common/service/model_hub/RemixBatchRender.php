<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\service\minidrama\MiniDramaTailFrame;
use app\common\service\smart_edit\SmartEditService;
use InvalidArgumentException;
use RuntimeException;

/** Render one continuous soundtrack before applying a single full-length IMS subtitle pass. */
final class RemixBatchRender
{
    private const FPS = 30;

    /**
     * All files are worker-owned, in an isolated temporary directory. Only the uploaded
     * original and the authenticated Model Hub downloads are allowed as media inputs.
     * @param list<array{start:float,end:float}> $parts
     * @return array{audio_mode:string,audio_note:string}
     */
    public static function render(string $dir, array $parts, string $mode, string $ratio): array
    {
        $original = $mode === 'original' ? self::probe($dir . '/source') : null;
        $total = (float)end($parts)['end'];
        if ($original && abs($original['duration'] - $total) > 0.5) {
            throw new InvalidArgumentException('原片时长与分镜时间轴不符，请检查原片和切点');
        }
        $note = '';
        if ($original && !$original['audio']) {
            $mode = 'mute';
            $note = '原片没有音轨，已生成静音成片，未添加语音字幕。';
        }
        $videos = [];
        foreach ($parts as $i => $part) {
            $video = self::probe($dir . "/$i", true);
            if ($video['video_duration'] > 50) {
                throw new InvalidArgumentException('第 ' . ($i + 1) . ' 段视频过长，请局部重做后再拼接');
            }
            $videos[] = $video;
        }
        if ($mode === 'generated' && !array_filter(array_column($videos, 'audio'))) {
            $mode = 'mute';
            $note = '所有生成片段均无音轨，已生成静音成片，未添加语音字幕。';
        }

        [$w, $h] = SmartEditService::resolveOutputSize($ratio);
        $scale = min(1.0, max(array_map(static fn($v) => max($v['width'], $v['height']), $videos)) / max($w, $h));
        $w = max(2, 2 * (int)round($w * $scale / 2));
        $h = max(2, 2 * (int)round($h * $scale / 2));
        $args = ['-nostdin', '-y', '-filter_complex_threads', '2'];
        $filters = [];
        $links = '';
        $generated = $mode === 'generated';
        $fps = self::FPS;
        $lastFrame = 0;
        $sum = 0.0;
        foreach ($videos as $i => $video) {
            array_push($args, ...self::input($video['path']));
            // Round absolute boundaries once, never each clip length. Sub-frame errors
            // must not accumulate across a long chain of fractional cuts.
            $sum = $generated ? $sum + $video['video_duration'] : (float)$parts[$i]['end'];
            $endFrame = (int)round($sum * $fps);
            $frames = $endFrame - $lastFrame;
            if ($frames < 1) {
                throw new InvalidArgumentException('分镜时间轴存在过短的片段，请检查切点');
            }
            $lastFrame = $endFrame;
            $speed = sprintf('%.12F', $frames / ($fps * $video['video_duration']));
            // Older FFmpeg builds timestamp EOF at the start of the last frame. Repeat
            // that frame before retiming so fps cannot shorten every slowed-down clip.
            $last = $video['packets'] - 1;
            $filters[] = "[$i:{$video['index']}]loop=loop=2:size=1:start=$last,settb=AVTB,setpts=(PTS-STARTPTS)*$speed,"
                . "fps=$fps,trim=end_frame=$frames,scale=$w:$h:force_original_aspect_ratio=increase,"
                . "crop=$w:$h,setsar=1,format=yuv420p[v$i]";
            $links .= "[v$i]";
            if ($generated) {
                $duration = sprintf('%.8F', $frames / $fps);
                $input = $video['audio'] ? "[$i:a:0]aresample=48000:async=1:first_pts=0,apad"
                    : 'anullsrc=r=48000:cl=stereo';
                $filters[] = "$input,atrim=duration=$duration,aformat=channel_layouts=stereo,asetpts=PTS-STARTPTS[a$i]";
                $links .= "[a$i]";
            }
        }
        $count = count($videos);
        $duration = sprintf('%.8F', $lastFrame / $fps);
        $filters[] = $links . "concat=n=$count:v=1:a=" . ($generated ? '1[out][audio]' : '0[out]');
        if ($mode === 'original') {
            // Do not concatenate per-clip audio or restart the music. Preserve source
            // leading silence and fill a short final audio packet with silence.
            array_push($args, ...self::input($original['path']));
            $filters[] = "[$count:a:0]aresample=48000:async=1:first_pts=0,apad,atrim=duration={$duration}[audio]";
        }
        $target = $dir . '/movie.mp4';
        self::run('ffmpeg', [
            ...$args, '-filter_complex', implode(';', $filters), '-map', '[out]',
            ...($mode === 'mute' ? ['-an'] : ['-map', '[audio]', '-c:a', 'aac', '-ac', '2', '-ar', '48000', '-b:a', '192k']),
            '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1', '-r', (string)$fps, '-t', $duration,
            '-c:v', 'libx264', '-preset', 'veryfast', '-threads', '4', '-crf', '18', '-maxrate', '9M', '-bufsize', '18M',
            '-movflags', '+faststart', $target,
        ], 900);
        $result = self::probe($target);
        if ($result['audio'] !== ($mode !== 'mute') || abs($result['video_duration'] - (float)$duration) > 0.08
            || abs($result['duration'] - (float)$duration) > 0.1 || $result['width'] !== $w || $result['height'] !== $h) {
            throw new InvalidArgumentException('全片时长或音轨校验失败，已保留各段视频，请检查切点后再合并');
        }
        return ['audio_mode' => $mode, 'audio_note' => $note];
    }

    private static function input(string $path): array
    {
        $format = MiniDramaTailFrame::videoFormat($path) ?? throw new InvalidArgumentException('无法读取复刻视频，请检查原片和生成片段的格式');
        return ['-protocol_whitelist', 'file', '-threads', '1', '-f', $format,
            ...($format === 'mov' ? ['-enable_drefs', '0', '-use_absolute_path', '0'] : []), '-i', $path];
    }

    private static function probe(string $path, bool $countPackets = false): array
    {
        $json = self::run('ffprobe', [...($countPackets ? ['-count_packets'] : []),
            '-show_entries', 'stream=index,codec_type,duration,width,height,nb_read_packets:stream_disposition=attached_pic:format=duration',
            '-of', 'json', ...self::input($path)], 30);
        $info = json_decode($json, true);
        $audio = false;
        $video = null;
        foreach ($info['streams'] ?? [] as $stream) {
            if ($stream['codec_type'] === 'audio') $audio = true;
            if ($stream['codec_type'] === 'video' && empty($stream['disposition']['attached_pic'])) $video ??= $stream;
        }
        $duration = (float)($info['format']['duration'] ?? $video['duration'] ?? 0);
        $width = (int)($video['width'] ?? 0);
        $height = (int)($video['height'] ?? 0);
        $seconds = (float)($video['duration'] ?? $duration);
        $packets = (int)($video['nb_read_packets'] ?? 0);
        if (!$video || ($countPackets && $packets < 1) || $width <= 0 || $height <= 0 || $width * $height > 16777216 || !is_finite($duration)
            || !is_finite($seconds) || $seconds <= 0 || $duration <= 0 || max($duration, $seconds) > 901) {
            throw new InvalidArgumentException('原片或分镜没有有效的视频轨道，或视频超过处理上限');
        }
        return compact('path', 'duration', 'width', 'height', 'audio', 'packets') + ['index' => (int)$video['index'], 'video_duration' => $seconds];
    }

    private static function run(string $name, array $args, int $timeout): string
    {
        $binary = getenv('MICRO_VIDEO_' . strtoupper($name)) ?: getenv(strtoupper($name) . '_BINARY')
            ?: env($name . '_binary', '') ?: env($name . '.binary', '');
        if (!$binary) {
            foreach (['/usr/bin/', '/usr/local/bin/', '/opt/homebrew/bin/'] as $prefix) {
                if (is_executable($prefix . $name)) {
                    $binary = $prefix . $name;
                    break;
                }
            }
        }
        if (!$binary || !is_executable($binary) || !is_file($binary) || !function_exists('proc_open')) {
            throw new RuntimeException("请配置后台视频处理程序 $name");
        }
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $output = tmpfile();
        if (!$output) throw new RuntimeException('无法创建媒体处理临时文件');
        $process = @proc_open([$binary, '-v', 'error', '-max_alloc', '134217728', ...$args], [
            ['file', $null, 'r'], $output, ['file', $null, 'w'],
        ], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new RuntimeException("无法启动 $name");
        try {
            $until = microtime(true) + $timeout;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) break;
                if (microtime(true) > $until) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('全片音视频处理超时，已保留各段视频');
                }
                usleep(50000);
            } while (true);
            if ($status['exitcode'] !== 0) throw new RuntimeException("全片处理失败，请检查原片、分镜和 $name 配置");
            rewind($output);
            return (string)stream_get_contents($output, 1048576);
        } finally {
            proc_close($process);
            fclose($output);
        }
    }
}
