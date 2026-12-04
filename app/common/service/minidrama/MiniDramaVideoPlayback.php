<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use think\Response;

final class MiniDramaVideoPlayback
{
    private const TTL = 900;
    private const PATH = '/v1.minidrama/shotVideoPlayback';

    public static function url(int $tenant, int $user, int $project, int $shot, int $job, string $videoId): ?string
    {
        $claims = implode('.', [time() + self::TTL, $user, $project, $shot, $job, hash('sha256', $videoId)]);
        $signature = self::signature($tenant, $claims);
        return $signature === ''
            ? null
            : self::PATH . '?ticket=' . $claims . '.' . $signature . '&tenant_id=' . $tenant;
    }

    public static function verify(int $tenant, mixed $ticket): ?array
    {
        if ($tenant <= 0 || !is_string($ticket)
            || !preg_match('/\A((?:[1-9][0-9]{0,18}\.){5}[a-f0-9]{64})\.([a-f0-9]{64})\z/', $ticket, $parts)) {
            return null;
        }
        [$expires, $user, $project, $shot, $job, $videoHash] = explode('.', $parts[1]);
        if ((int)$expires <= time() || !hash_equals(self::signature($tenant, $parts[1]), $parts[2])) {
            return null;
        }
        return [
            'user_id' => (int)$user, 'project_id' => (int)$project, 'shot_id' => (int)$shot, 'job_id' => (int)$job,
            'video_hash' => $videoHash,
        ];
    }

    private static function signature(int $tenant, string $claims): string
    {
        // 使用已有的服务端密钥签发单个视频的访问权限，网关凭据不会随链接返回。
        $key = trim((string)env('model_hub.api_key', ''));
        return $key === '' ? '' : hash_hmac('sha256', 'minidrama.video.playback.v1|' . $tenant . '|' . $claims, $key);
    }

    /** @param array{body:string,type:string} $media */
    public static function response(array $media, string $range, ?int $downloadJob): Response
    {
        $body = $media['body'];
        $length = strlen($body);
        $headers = [
            'Content-Type' => $media['type'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, no-transform',
            'Referrer-Policy' => 'no-referrer',
            'Accept-Ranges' => 'bytes',
        ];
        if ($downloadJob !== null) {
            $extension = match ($media['type']) {
                'video/webm' => 'webm',
                'video/quicktime' => 'mov',
                default => 'mp4',
            };
            $headers['Content-Disposition'] = 'attachment; filename="video-' . $downloadJob . '.' . $extension . '"';
        }

        if (!preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', $range, $bounds) || ($bounds[1] === '' && $bounds[2] === '')) {
            return response($body, 200, $headers + ['Content-Length' => (string)$length]);
        }
        $start = $bounds[1] === '' ? max(0, $length - (int)$bounds[2]) : (int)$bounds[1];
        $end = $bounds[1] === '' || $bounds[2] === '' ? $length - 1 : min($length - 1, (int)$bounds[2]);
        if ($start >= $length || $start > $end) {
            return response('', 416, $headers + ['Content-Range' => 'bytes */' . $length]);
        }
        $size = $end - $start + 1;
        return response(substr($body, $start, $size), 206, $headers + [
            'Content-Range' => "bytes $start-$end/$length",
            'Content-Length' => (string)$size,
        ]);
    }
}
