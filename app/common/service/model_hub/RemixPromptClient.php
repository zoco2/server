<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;
use RuntimeException;
use WpOrg\Requests\Requests;

final class RemixPromptClient extends ModelHubBillingClient
{
    public const MODEL = 'las-video-prompt-reverse-pro';

    public function pricing(int $segmentCount = 1): array
    {
        $quote = $this->quote('las', [
            'model'=>self::MODEL, 'capability'=>'video_prompt', 'segment_count'=>$segmentCount,
        ]);
        if (($quote['reserved_amount_nano'] ?? 0) <= 0) {
            throw new InvalidArgumentException('智能分镜反推计费暂未就绪，请联系管理员配置。');
        }
        // Invalidate confirmations from versions that did not charge the user wallet.
        return $quote + ['reserved_fen'=>self::points($quote['reserved_amount_nano'], true), 'wallet_version'=>1];
    }

    public function submit(string $key, string $url, array $input): array
    {
        $body = ['model'=>self::MODEL, 'source_video_url'=>$url, 'prompt_profile'=>$input['prompt_profile']];
        if ($input['output_template'] !== '') $body['output_template'] = $input['output_template'];
        foreach ($input['shots'] as $shot) {
            $body['storyboard_segments'][] = [
                'segment_id'=>self::segmentId($shot),
                'start_time'=>$shot['start']/1000, 'end_time'=>$shot['end']/1000,
            ];
        }
        $response = Requests::post($this->baseUrl.'/video-prompts', $this->headers() + [
            'Content-Type'=>'application/json', 'X-Model-Hub-Provider'=>'las', 'Idempotency-Key'=>$key,
        ], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ['timeout'=>45, 'max_bytes'=>4194304] + self::options());
        $code = (int)$response->status_code;
        if ($code === 503 && (json_decode($response->body, true)['error']['code'] ?? '') === 'las_not_configured'
            && empty($response->headers['x-request-id'])) {
            throw new InvalidArgumentException('LAS 反推服务暂未配置，请联系管理员。');
        }
        if (in_array($code, [400, 401, 402, 403, 404, 413, 422, 429], true)) {
            throw new InvalidArgumentException(match ($code) {
                402 => '当前服务算力余额不足，暂时无法发起分镜反推。',
                401, 403, 404 => '智能分镜反推服务暂不可用，请联系管理员检查配置。',
                429 => '分镜反推请求过于频繁，请稍后重试。',
                default => '分镜反推参数未被接受，请检查原片、时间范围或高级输出要求。',
            });
        }
        return self::decode($response);
    }

    /** A lost POST response must never trigger a second dispatch, even if the signed URL expired. */
    public function recover(string $attempt): ?array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $attempt)) throw new RuntimeException('LAS 请求号无效');
        $response = Requests::get($this->baseUrl.'/video-prompts/by-key', $this->headers() + [
            'Idempotency-Key'=>'las-'.$attempt,
        ], ['max_bytes'=>4194304] + self::options());
        if ((int)$response->status_code === 404) return null;
        return self::decode($response);
    }

    public function poll(string $id): array
    {
        if (!self::validId($id)) throw new RuntimeException('LAS 任务编号无效');
        return self::decode(Requests::get($this->baseUrl.'/video-prompts/'.$id, $this->headers(),
            ['max_bytes'=>4194304] + self::options()), $id);
    }

    public static function segmentId(array $shot): string
    {
        return 's'.$shot['start'].'-'.$shot['end'];
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\Areq_[a-zA-Z0-9_-]{1,96}\z/', $id) === 1;
    }

    private static function decode(object $response, ?string $id = null): array
    {
        $body = json_decode($response->body, true);
        if (!in_array((int)$response->status_code, [200, 202], true)
            || ($body['model'] ?? '') !== self::MODEL || !self::validId($body['id'] ?? null)
            || ($id !== null && $id !== $body['id'])
            || !in_array($body['status'] ?? '', ['submitting','running','completed','failed','unknown'], true)) {
            throw new RuntimeException('LAS 任务回执无效');
        }
        return $body;
    }
}
