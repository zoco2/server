<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\facade\Db;

final class Recordings
{
    public function __construct(private Scope $s) {}

    public function save(array $v): array
    {
        (new Identity($this->s->tenant))->throttle('voice:' . $this->s->user . ':' . $this->s->memberId, 20);
        $raw = $v['sound'] ?? null;
        Problem::need(
            is_string($raw) &&
                strlen($raw) <= 2100000 &&
                ($bytes = base64_decode($raw, true)) !== false &&
                strlen($bytes) > 160,
            '请提供 1.5 MB 以内的录音',
        );
        $key = isset($v['key']) ? Problem::requestKey($v) : null;
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $format = self::format($type);
        Problem::need(MovieMedia::ready(), '请先配置服务端媒体处理环境');
        $dir = MovieMedia::temp($this->s);
        $name = bin2hex(random_bytes(24)) . '.mp3';
        $path = (new Library($this->s))->mediaFolder() . $name;
        try {
            file_put_contents($dir . '/raw', $bytes);
            $length = self::encode($dir, $format);
            $secs = min(30, (int) ceil($length));
            // 编码结束后再锁定请求。重试只复用同一身份、门店下的原始录音。
            $store = function () use ($dir, $path, $name, $secs): array {
                Problem::need(rename($dir . '/voice.mp3', $path), '录音保存失败');
                $id = Db::name('mobile_recording')->insertGetId(
                    $this->s->bound + [
                        'actor' => $this->s->memberId,
                        'store_id' => $this->s->storeId,
                        'file_key' => $name,
                        'duration' => $secs,
                        'created_at' => time(),
                    ],
                );
                return ['id' => (int) $id, 'duration' => $secs];
            };
            if ($key === null) {
                return $store();
            }
            $result = $this->s->once('movie.voice', $key, [$this->s->storeId, hash('sha256', $bytes)], $store);
            if (empty($result['replay'])) {
                return $result;
            }
            $replay = $this->get((int) $result['id']);
            return ['id' => $replay['id'], 'duration' => $replay['duration']];
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        } finally {
            MovieMedia::clean($dir);
        }
    }

    public static function bounds(array $v): array
    {
        $from = $v['startMs'] ?? null;
        $span = $v['lengthMs'] ?? null;
        Problem::need(
            is_int($from) && $from >= 0 && $from <= 3600000 && is_int($span) && $span >= 1000 && $span <= 30000,
            '请选择 1 至 30 秒的口播片段',
        );
        return [$from, $span];
    }

    public function slice(array $v): array
    {
        [$start, $span] = self::bounds($v);
        $current = $this->get(Problem::id($v['id'] ?? null));
        Problem::need($start + 1000 <= $current['duration'] * 1000, '起点太靠后，请至少保留 1 秒');
        Problem::need(MovieMedia::ready(), '请先配置服务端媒体处理环境');
        (new Identity($this->s->tenant))->throttle('slice:' . $this->s->user . ':' . $this->s->memberId, 30);
        $dir = MovieMedia::temp($this->s);
        try {
            Problem::need(copy($current['path'], $dir . '/raw'), '录音读取失败，请重新选择');
            return self::previewSlice($dir, $start, $span);
        } finally {
            MovieMedia::clean($dir);
        }
    }

    public static function previewSlice(string $dir, int $start, int $span): array
    {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($dir . '/raw');
        $length = self::encode($dir, self::format((string) $type), $start, $span);
        return [
            'sound' => base64_encode(file_get_contents($dir . '/voice.mp3')),
            'actualMs' => (int) round($length * 1000),
        ];
    }

    private static function format(string $type): string
    {
        return match ($type) {
            'audio/ogg', 'application/ogg' => 'ogg',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/webm', 'video/webm' => 'matroska',
            'audio/mp4', 'video/mp4', 'audio/x-m4a' => 'mov',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/aac', 'audio/x-hx-aac-adts' => 'aac',
            default => throw new Problem('录音格式无效，请重新录制或使用 MP3'),
        };
    }

    private static function encode(string $dir, string $format, int $start = 0, int $span = 31000): float
    {
        MovieMedia::run(
            $dir,
            [
                ...MovieMedia::input($dir . '/raw', $format),
                '-ss',
                number_format($start / 1000, 3, '.', ''),
                '-map',
                '0:a:0',
                '-vn',
                '-t',
                number_format($span / 1000, 3, '.', ''),
                '-ac',
                '1',
                '-ar',
                '24000',
                '-f',
                's16le',
                'voice.pcm',
            ],
            12,
        );
        $length = filesize($dir . '/voice.pcm') / 48000;
        Problem::need(
            $length >= 1 && $length <= 30.2,
            $span <= 30000 ? '这段口播不足 1 秒，请调整起点或时长' : '请录制 1 到 30 秒的口播',
        );
        MovieMedia::run(
            $dir,
            [
                '-ac',
                '1',
                '-ar',
                '24000',
                ...MovieMedia::input($dir . '/voice.pcm', 's16le'),
                '-codec:a',
                'libmp3lame',
                '-b:a',
                '96k',
                '-map_metadata',
                '-1',
                'voice.mp3',
            ],
            10,
        );
        return $length;
    }

    public function get(int $id): array
    {
        $r = $this->s
            ->rows('recording')
            ->where(['actor' => $this->s->memberId, 'store_id' => $this->s->storeId, 'id' => $id])
            ->find();
        Problem::allow($r && preg_match('/^[a-f0-9]{48}\.mp3$/D', $r['file_key']), '录音不存在或无权限');
        $file = (new Library($this->s))->mediaFolder() . $r['file_key'];
        Problem::need(is_file($file), '录音文件已失效，请重新录制');
        return ['id' => $id, 'duration' => (int) $r['duration'], 'path' => $file];
    }
}
