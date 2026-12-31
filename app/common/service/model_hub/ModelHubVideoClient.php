<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use RuntimeException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/** 只向配置的网关发送请求。视频地址始终由网关任务 ID 构造。 */
final class ModelHubVideoClient extends ModelHubBillingClient
{
    private const MEDIA_LIMIT = 32 * 1024 * 1024;
    private const MERGE_MEDIA_LIMIT = 256 * 1024 * 1024;
    private const VIDEO_STATES = ['queued', 'in_progress', 'completed', 'failed'];

    /** 公开目录按供应商分别声明规格，同一模型在不同供应商可以有不同的尺寸或时长。 */
    public function textVideoModels(bool $includeReferenceLimits = false): array
    {
        $catalog = $includeReferenceLimits
            ? ModelHubCatalogService::videoPickerSnapshot($this)
            : ModelHubCatalogService::snapshot($this);
        $models = [];
        foreach ($catalog['models'] as $entry) {
            $model = $entry['id'] ?? null;
            foreach ((array)($entry['providers'] ?? []) as $offer) {
                $provider = $offer['id'] ?? null;
                $video = $offer['model_metadata']['video'] ?? [];
                $limits = $video['limits'] ?? [];
                if (!self::isRoute($provider, $model) || !is_array($offer['capabilities'] ?? null)
                    || !in_array('video', $offer['capabilities'], true) || ($video['features']['text'] ?? false) !== true
                    || !is_array($limits['sizes'] ?? null) || !is_int($limits['min_seconds'] ?? null)
                    || !is_int($limits['max_seconds'] ?? null) || $limits['min_seconds'] <= 0
                    || $limits['max_seconds'] < $limits['min_seconds']) {
                    continue;
                }
                $sizes = array_values(array_unique(array_filter($limits['sizes'], static fn($size): bool =>
                    self::isSize($size) && ModelHubCatalogService::hasMediaQuote($catalog, 'video', $provider, $model, $size))));
                if ($sizes !== []) {
                    $modelOffer = [
                        'provider' => $provider,
                        'provider_name' => is_string($offer['name'] ?? null) && $offer['name'] !== '' ? $offer['name'] : $provider,
                        'model' => $model,
                        'sizes' => $sizes,
                        'min_seconds' => $limits['min_seconds'],
                        'max_seconds' => $limits['max_seconds'],
                    ];
                    $displayName = $video['display_name'] ?? $entry['display_name'] ?? null;
                    if (is_string($displayName) && trim($displayName) !== '') {
                        $modelOffer['display_name'] = trim($displayName);
                    }
                    $models[] = $modelOffer
                        + ($includeReferenceLimits ? self::referenceModelCapabilities($catalog, $provider, $model, $sizes, $video) : []);
                }
            }
        }
        return $models;
    }

    private static function referenceModelCapabilities(array $catalog, string $provider, string $model, array $sizes, array $video): array
    {
        $limits = $video['limits'];
        $features = $video['features'];
        $capabilities = [];
        $audioOnly = ($features['reference_audio_only'] ?? false) === true;
        $mediaCases = [
            'image' => [[1, 0, 0]],
            'video' => [[0, 1, 0]],
            'audio' => $audioOnly ? [[0, 0, 1]] : [[1, 0, 1], [0, 1, 1]],
        ];
        foreach ($mediaCases as $type => $cases) {
            $limitKey = 'max_reference_' . $type . 's';
            $maximum = $limits[$limitKey] ?? 0;
            $eligible = [];
            if (($features['reference_' . $type] ?? false) === true && is_int($maximum) && $maximum > 0) {
                foreach ($sizes as $size) {
                    foreach ($cases as $counts) {
                        try {
                            ModelHubCatalogService::videoReferenceSku($catalog, $provider, $model, $size, ...$counts);
                            $eligible[] = $size;
                            break;
                        } catch (InvalidArgumentException | RuntimeException) {
                            // This size and reference combination is not available for generation.
                        }
                    }
                }
            }
            $capabilities[$limitKey] = $eligible === [] ? 0 : $maximum;
            $capabilities['reference_' . $type . '_sizes'] = $eligible;
        }
        if (($features['reference_task_type'] ?? false) === true && ($features['auto_duration'] ?? false) === true) {
            $capabilities['video_edit_sizes'] = array_values(array_filter(
                $capabilities['reference_video_sizes'],
                static fn(string $size): bool => self::isEditSize($provider, $model, $size)
            ));
        }
        return $capabilities + [
            'max_reference_video_seconds' => (int)($limits['max_reference_video_seconds'] ?? 0),
            'max_combined_video_seconds' => (int)($limits['max_combined_video_seconds'] ?? 0),
            'reference_audio_only' => $audioOnly,
        ];
    }

    public function quoteVideo(
        string $provider,
        array $spec,
        array $referenceImages = [],
        array $referenceVideos = [],
        array $referenceAudios = [],
        ?float $referenceVideoSeconds = null
    ): array {
        $expectedSku = null;
        if ($referenceVideos !== [] || $referenceAudios !== []) {
            // Older versions silently ignore these JSON fields. Verify the live capability before quoting.
            $expectedSku = ModelHubCatalogService::videoReferenceSku(
                $this->catalog(), $provider, $spec['model'], $spec['size'],
                count($referenceImages), count($referenceVideos), count($referenceAudios), $referenceVideoSeconds
            );
        }
        $quote = $this->quote($provider, $spec + self::referencePayload($referenceImages, $referenceVideos, $referenceAudios));
        if (isset($spec['first_frame_image']) && ($quote['first_frame_image_count'] ?? null) !== 1) {
            throw new InvalidArgumentException('Model Hub 未确认首帧输入');
        }
        if ($referenceImages !== [] && ($quote['reference_image_count'] ?? null) !== count($referenceImages)) {
            throw new InvalidArgumentException('Model Hub 未确认参考图片，请核对所选模型或网关版本');
        }
        if ($expectedSku !== null && ($quote['sku_id'] !== $expectedSku['id'] || $quote['price_version'] !== $expectedSku['version'])) {
            throw new InvalidArgumentException('Model Hub 媒体报价规格已更新，请重新报价');
        }
        $probedRefSeconds = null;
        $reservedRefSeconds = null;
        if ($referenceVideos !== [] && $expectedSku !== null
            && isset($quote['reference_video_duration_ms'], $quote['reference_video_reserved_seconds'])) {
            $maxRefSeconds = (int)$expectedSku['max_reference_video_seconds'];
            $probedMs = $quote['reference_video_duration_ms'];
            $gatewayReserved = $quote['reference_video_reserved_seconds'];
            // 网关实测参考视频时长超过模型上限时直接拦截（保留 500ms 封装容差），防止客户端少报时长绕过限制。
            if ($probedMs > $maxRefSeconds * 1000 + 500) {
                throw new InvalidArgumentException('参考视频总时长超出所选模型限制');
            }
            $minReserved = min(intdiv($probedMs + 999, 1000) + 1, $maxRefSeconds);
            if ($gatewayReserved < $minReserved || $gatewayReserved > $maxRefSeconds) {
                throw new InvalidArgumentException('Model Hub 参考视频预占时长异常，请重新核价');
            }
            $probedRefSeconds = $probedMs / 1000;
            $reservedRefSeconds = $gatewayReserved;
        }
        // 固定成片时长的 HappyWan 参考任务，询价和派单都校验足额预占。仅采信网关实测时长，客户端少报不能降低预占。
        if ($provider === 'bailian' && $spec['model'] === 'happywan' && $referenceVideos !== [] && $spec['seconds'] > 0) {
            $requiredRefSeconds = $reservedRefSeconds ?? (int)$expectedSku['max_reference_video_seconds'];
            $required = ModelHubCatalogService::estimateReferenceVideo(
                $expectedSku, $requiredRefSeconds, $spec['seconds']
            );
            if ($required === null || $required <= 0 || $quote['estimated_amount_nano'] < $required) {
                throw new InvalidArgumentException('HappyWan 参考视频费率或预占金额异常，请重新核价');
            }
            // 随本单保存舍入规则，历史订单和其他模型仍沿用原结算方式。
            $quote['round_up_points'] = true;
        }
        // 网关的 estimated_amount_nano 是预占额。优先用网关实测时长另算展示值，无实测时回退到客户端上报时长。
        $previewRefSeconds = $probedRefSeconds ?? $referenceVideoSeconds;
        if ($expectedSku !== null && $previewRefSeconds !== null && $spec['seconds'] > 0) {
            $amount = ModelHubCatalogService::estimateReferenceVideo($expectedSku, $previewRefSeconds, $spec['seconds']);
            if ($amount !== null) {
                $quote['preview_amount_nano'] = $amount;
            }
        }
        return $quote;
    }

    private static function referencePayload(array $images, array $videos, array $audios): array
    {
        return array_filter([
            'reference_images' => $images,
            'reference_videos' => $videos,
            'reference_audios' => $audios,
        ]);
    }

    public static function isSize(mixed $size): bool
    {
        return is_string($size) && strlen($size) <= 64 && preg_match('/\A(?:[1-9][0-9]*x[1-9][0-9]*|480p|720p|1080p)\z/', $size) === 1;
    }

    public static function isEditSize(string $provider, string $model, string $size): bool
    {
        return $provider === 'bailian' && $model === 'happywan' && in_array($size, ['480p', '720p', '1080p'], true);
    }

    public function submit(string $key, string $provider, string $model, string $prompt, string $size, int $seconds, string $webhookId,
        array $referenceImages = [], array $referenceVideos = [], array $referenceAudios = [],
        ?string $referenceTaskType = null, ?string $firstFrameImage = null, bool $remixVideo = false): array
    {
        $headers = $this->headers() + [
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $key,
            'X-Model-Hub-Provider' => $provider,
        ];
        if ($remixVideo) {
            $headers['X-Remix-Video'] = '1';
        }
        if ($webhookId !== '') {
            $headers['X-Model-Hub-Webhook-ID'] = $webhookId;
        }
        $payload = [
            'model' => $model,
            'prompt' => $prompt,
            'size' => $size,
            'seconds' => $seconds,
        ] + self::referencePayload($referenceImages, $referenceVideos, $referenceAudios);
        if ($referenceTaskType !== null) {
            $payload['reference_task_type'] = $referenceTaskType;
        }
        if ($firstFrameImage !== null) {
            $payload['first_frame_image'] = $firstFrameImage;
        }
        $response = Requests::post($this->baseUrl . '/videos', $headers, json_encode($payload, JSON_THROW_ON_ERROR), self::options());
        return $this->receipt($response, 202, remixVideo: $remixVideo);
    }

    public function status(string $videoId): array
    {
        $response = Requests::get($this->baseUrl . '/videos/' . self::videoId($videoId), $this->headers(), self::options());
        return $this->receipt($response, 200, $videoId);
    }

    /** @return array<string, array{video_id:string,object_key:string,url:string,expires_at:int}> */
    public function playbackUrls(array $videoIds): array
    {
        $videoIds = array_values(array_unique(array_map(self::videoId(...), $videoIds)));
        if ($videoIds === []) {
            return [];
        }
        if (count($videoIds) > 50) {
            throw new InvalidArgumentException('一次最多读取 50 个视频播放地址');
        }
        $response = Requests::post(
            $this->baseUrl . '/videos/playback-urls',
            $this->headers() + ['Content-Type' => 'application/json'],
            json_encode(['video_ids' => $videoIds], JSON_THROW_ON_ERROR),
            ['connect_timeout' => 1, 'timeout' => 2, 'max_bytes' => 512 * 1024] + self::options()
        );
        if ((int)$response->status_code !== 200) {
            return [];
        }
        $items = json_decode($response->body, true)['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            return [];
        }
        $links = [];
        foreach ($items as $item) {
            $id = $item['video_id'] ?? null;
            $key = $item['object_key'] ?? null;
            $url = $item['url'] ?? null;
            $expires = $item['expires_at'] ?? null;
            if (!in_array($id, $videoIds, true) || !is_string($key) || $key === '' || strlen($key) > 1024
                || !is_int($expires) || ($expires !== 0 && $expires <= time()) || !self::isPlaybackUrl($url, $expires)) {
                continue;
            }
            $links[$id] = ['video_id' => $id, 'object_key' => $key, 'url' => $url, 'expires_at' => $expires];
        }
        return $links;
    }

    public static function isPlaybackUrl(mixed $url, int $expiresAt): bool
    {
        if (!is_string($url) || strlen($url) > 8192 || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        return $parts !== false && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
            && ($expiresAt !== 0 || !isset($parts['query']));
    }

    /** @return array{body:string,type:string} */
    public function content(string $videoId): array
    {
        $response = Requests::get(
            $this->baseUrl . '/videos/' . self::videoId($videoId) . '/content',
            ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'video/*, application/octet-stream'],
            ['max_bytes' => self::MEDIA_LIMIT, 'timeout' => 90] + self::options()
        );
        $type = strtolower(trim(explode(';', (string)($response->headers['content-type'] ?? ''), 2)[0]));
        if ((int)$response->status_code !== 200 || !in_array($type, ['video/mp4', 'video/quicktime', 'video/webm', 'application/octet-stream'], true)) {
            throw new RuntimeException('视频暂时无法下载');
        }
        if ($response->body === '' || strlen($response->body) >= self::MEDIA_LIMIT) {
            throw new RuntimeException('视频没有可播放内容或超出 32 MiB 预览限制');
        }
        return ['body' => $response->body, 'type' => $type === 'application/octet-stream' ? 'video/mp4' : $type];
    }

    /** @return array{stream:resource,type:string} 由响应接管临时文件，关闭句柄即删除。 */
    public function openContent(string $videoId): array
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('无法创建分镜视频临时文件');
        }
        try {
            $type = $this->downloadForMerge($videoId, stream_get_meta_data($stream)['uri']);
            return ['stream' => $stream, 'type' => $type];
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    /** 分镜播放、下载与剪辑共用落盘传输，完整校验后才能对外提供局部 Range。 */
    public function downloadForMerge(string $videoId, string $filename): string
    {
        $response = Requests::get(
            $this->baseUrl . '/videos/' . self::videoId($videoId) . '/content',
            ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'video/*, application/octet-stream',
                'Accept-Encoding' => 'identity'],
            ['filename' => $filename, 'max_bytes' => self::MERGE_MEDIA_LIMIT + 1, 'timeout' => 120] + self::options()
        );
        clearstatcache(true, $filename);
        $bytes = filesize($filename);
        $type = strtolower(trim(explode(';', (string)($response->headers['content-type'] ?? ''), 2)[0]));
        $length = trim((string)($response->headers['content-length'] ?? ''));
        if ((int)$response->status_code !== 200 || !$bytes || $bytes > self::MERGE_MEDIA_LIMIT
            || isset($response->headers['content-range']) || ($length !== '' && $length !== (string)$bytes)
            || !in_array($type, ['video/mp4', 'video/quicktime', 'video/webm', 'application/octet-stream'], true)) {
            throw new RuntimeException('无法读取分镜视频，或视频超过 256 MiB');
        }
        return $type === 'application/octet-stream' ? 'video/mp4' : $type;
    }

    public static function isVideoId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\Avid_[a-zA-Z0-9_-]{1,80}\z/', $id) === 1;
    }

    public static function errorCode(mixed $error): string
    {
        $code = is_array($error) ? $error['code'] ?? null : $error;
        return is_string($code) && preg_match('/\A[a-zA-Z0-9_.-]{1,48}\z/', $code) ? $code : '';
    }

    private static function videoId(string $id): string
    {
        if (!self::isVideoId($id)) {
            throw new InvalidArgumentException('视频任务号无效');
        }
        return $id;
    }

    private function receipt(Response $response, int $successStatus, string $expectedVideoId = '', bool $remixVideo = false): array
    {
        $body = json_decode($response->body, true);
        $state = $body['status'] ?? '';
        $id = $body['id'] ?? null;
        $httpStatus = (int)$response->status_code;
        $requestId = (string)($response->headers['x-request-id'] ?? '');
        $result = ['model_hub_request_id' => preg_match('/\A[a-zA-Z0-9._:-]{1,128}\z/', $requestId) ? $requestId : ''];
        if ($httpStatus === $successStatus && self::isVideoId($id)
            && ($expectedVideoId === '' || $id === $expectedVideoId) && in_array($state, self::VIDEO_STATES, true)
        ) {
            return $result + [
                'video_id' => $id,
                'video_status' => $state,
                'error_code' => self::errorCode($body['error'] ?? null),
                'accepted_submission' => $successStatus === 202,
            ];
        }

        $error = self::errorCode($body['error'] ?? null);
        $location = (string)($response->headers['location'] ?? '');
        if ($expectedVideoId === '' && preg_match('#\A/v1/videos/(vid_[a-zA-Z0-9_-]{1,80})\z#', $location, $match)) {
            $result['video_id'] = $match[1];
        }
        // 只有提交能明确被拒绝。查询失败无法证明原任务在供应商侧失败。
        $rejected = $expectedVideoId === '' && $error !== '' && (
            ($httpStatus >= 400 && $httpStatus < 500 && !in_array($httpStatus, [408, 499], true))
            || ($httpStatus === 502 && $error === 'upstream_auth_error')
            || ($httpStatus === 503 && in_array($error, ['billing_unavailable', 'request_log_unavailable'], true))
            // 仅本机预览网关明确在派单前拦截时释放预占，普通 503 仍需核对。
            || ($remixVideo && $httpStatus === 503 && $error === 'offline_mode' && $this->baseUrl === 'http://127.0.0.1:18090/v1'
                && in_array($response->headers['x-local-model-hub'] ?? '', ['qwen-vision', 'catalog-and-quote'], true)
                && $requestId === '' && $location === '' && $id === null)
        );
        return $result + [
            'video_status' => $rejected ? 'failed' : 'submission_unknown',
            'error_code' => $error,
            'rejected_submission' => $rejected,
        ];
    }
}
