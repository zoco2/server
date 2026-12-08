<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\ai\ModelHubCall;
use app\common\service\model_hub\ModelHubVideoClient;
use think\Response;
use think\facade\Db;
use Throwable;

final class MiniDramaVideoPlayback
{
    private const TTL = 900;
    private const PATH = '/v1.minidrama/shotVideoPlayback';
    private const RENEW_BEFORE = 900;

    /** @param ModelHubCall[] $calls 已校验归属及产物的分镜调用单。 */
    public static function directLinks(int $user, array $calls): array
    {
        $links = $pending = [];
        foreach ($calls as $call) {
            $id = (int)$call['id'];
            $result = (array)$call['result'];
            $videoId = $result['gateway_video_id'] ?? null;
            if ($call['status'] !== 'settled' || ($result['video_status'] ?? '') !== 'completed'
                || !ModelHubVideoClient::isVideoId($videoId)) {
                continue;
            }
            $cached = self::cachedLink($result, $videoId);
            if ($cached !== null) {
                $links[$id] = $cached;
            } else {
                $pending[$id] = $videoId;
            }
        }
        if ($pending === []) {
            return $links;
        }

        // 地址查询在事务外完成。未归档和旧版网关继续使用播放票据。
        try {
            $archived = ModelHubVideoClient::configured()->playbackUrls(array_values($pending));
            $pending = array_filter($pending, static fn(string $videoId): bool =>
                isset($archived[$videoId]) && self::isFresh($archived[$videoId]['expires_at']));
            if ($pending !== []) {
                $links += self::saveLinks($user, $pending, $archived);
            }
        } catch (Throwable) {
            // 预览地址可在下次请求刷新，结算和记录查询继续完成。
        }
        return $links;
    }

    private static function cachedLink(array $result, string $videoId): ?array
    {
        $link = $result['video_playback'] ?? null;
        return is_array($link) && ($link['video_id'] ?? null) === $videoId
            && is_string($link['object_key'] ?? null) && is_int($link['expires_at'] ?? null)
            && self::isFresh($link['expires_at']) && ModelHubVideoClient::isPlaybackUrl($link['url'] ?? null, $link['expires_at'])
            ? $link : null;
    }

    private static function isFresh(int $expiresAt): bool
    {
        return $expiresAt === 0 || $expiresAt > time() + self::RENEW_BEFORE;
    }

    private static function saveLinks(int $user, array $pending, array $archived): array
    {
        return Db::transaction(static function () use ($user, $pending, $archived): array {
            $links = [];
            $calls = ModelHubCall::where(['user_id' => $user, 'capability' => 'video', 'status' => 'settled'])
                ->whereIn('id', array_keys($pending))->order('id', 'asc')->lock(true)->select();
            foreach ($calls as $call) {
                $id = (int)$call['id'];
                $videoId = $pending[$id];
                $result = (array)$call['result'];
                if (($result['gateway_video_id'] ?? null) !== $videoId || ($result['video_status'] ?? '') !== 'completed') {
                    continue;
                }
                $link = $archived[$videoId];
                $cached = self::cachedLink($result, $videoId);
                // 并发更新时优先保留已保存的永久地址，临时地址之间保留剩余时间更长的条目。
                if ($cached !== null && ($cached['expires_at'] === 0
                    || ($link['expires_at'] > 0 && $cached['expires_at'] >= $link['expires_at']))) {
                    $links[$id] = $cached;
                    continue;
                }
                $result['video_playback'] = $link;
                $call->save(['result' => $result]);
                $links[$id] = $link;
            }
            return $links;
        });
    }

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
