<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\model_hub\{
    ModelHubBillingClient,
    ModelHubVideoClient,
    ModelHubRuntimeService,
    ModelHubVideoService,
    ModelHubMediaWebhook,
};
use app\common\model\ai\ModelHubCall;
use think\facade\Db;

/** 图片数字人和带货短剧均走视频目录。无模型、无授权或账单未知时不会降级为另一条计费链路。 */
final class MovieHub
{
    private static function origin(): string
    {
        $origin = rtrim((string) env('mobile_ops.media_origin', ''), '/');
        $host = (string) parse_url($origin, PHP_URL_HOST);
        if (
            !$host ||
            $origin !== 'https://' . $host ||
            !str_contains($host, '.') ||
            !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
            filter_var($host, FILTER_VALIDATE_IP) ||
            preg_match('/\.(local|test|invalid|example|internal|localhost)$/iD', $host)
        ) {
            return '';
        }
        return $origin;
    }

    public static function models(Scope $s): array
    {
        $r = [
            'worker' => MovieWorker::status(),
            'models' => [],
            'reason' => '',
            'pcOnly' => self::origin() === '' && $s->role === 'brand' && !MovieDelivery::available($s->tenant),
            'relay' => self::origin() !== '' || MovieDelivery::available($s->tenant),
            'script' =>
                $s->ai &&
                trim((string) env('model_hub.api_key', '')) !== '' &&
                trim((string) env('model_hub.base_url', '')) !== '',
        ];
        if (!$s->ai) {
            $r['reason'] = '当前账号未获 AI 创作授权，可用本地合成。';
        } elseif (!trim((string) env('model_hub.api_key', '')) || !trim((string) env('model_hub.base_url', ''))) {
            $r['reason'] = '本站还未接入视频模型，可先存草稿或使用本地合成。';
        } elseif (!$r['relay'] && !$r['pcOnly']) {
            $r['reason'] = '未配置模型可访问的 HTTPS 素材域名，可先使用本地合成。';
        } else {
            try {
                ModelHubMediaWebhook::config();
                $r['models'] = self::available();
                if (!$r['models']) {
                    $r['reason'] = '暂无支持参考图和同步对白的视频模型。';
                }
            } catch (\Throwable) {
                $r['reason'] = '视频模型目录暂不可用，请稍后刷新。';
            }
        }
        return $r;
    }

    public static function available(): array
    {
        $models = ModelHubVideoClient::configured()->textVideoModels(true);
        $allowed = array_filter(array_map('trim', explode(',', (string) env('mobile_ops.video_models', ''))));
        $out = [];
        foreach ($models as $m) {
            // 仅列出可输出同步声音的系列。自定义路由通过站点白名单声明。
            if (
                $allowed
                    ? !in_array($m['model'], $allowed, true)
                    : !preg_match('/^(doubao-seedance-2-|wan3\.0-video)/', $m['model'])
            ) {
                continue;
            }
            $sizes = array_values(array_filter($m['reference_image_sizes'], fn($x) => str_contains($x, 'x')));
            if (!$sizes || $m['max_reference_images'] < 1 || $m['min_seconds'] > 30) {
                continue;
            }
            $out[] = [
                'model' => $m['model'],
                'provider' => $m['provider'],
                'name' => ($m['display_name'] ?? $m['model']) . ' · ' . $m['provider_name'],
                'sizes' => $sizes,
                'textSizes' => array_values(array_intersect($sizes, $m['sizes'])),
                'audioSizes' => array_values(array_intersect($sizes, $m['reference_audio_sizes'])),
                'maxImages' => (int) $m['max_reference_images'],
                'min' => max(2, $m['min_seconds']),
                'max' => min(30, $m['max_seconds']),
            ];
        }
        return $out;
    }

    /** 报价只传相同数量、类型的占位 URL，不签发任何实际素材。正式派单时凭据绑定单个素材位置。 */
    public static function links(array $row, array $d, bool $live): array
    {
        if (!$d['clips']) {
            return [[], [], []];
        }
        $origin = self::origin();
        if ($origin === '') {
            $s = MovieSpec::scope($row);
            if (!MovieDelivery::native($s, $d) && MovieDelivery::available($s->tenant)) {
                $fn = fn($pos) => MovieDelivery::link($row, $pos, $live);
                return [array_map($fn, array_keys($d['clips'])), [], $d['recording'] ? [$fn(100)] : []];
            }
            $images = (new PcLibrary($s))->modelImages($d, $live);
            if (!$live) {
                $images = array_map(
                    static fn($image) => 'https://' .
                        parse_url($image, PHP_URL_HOST) .
                        '/mobile-quote/' .
                        bin2hex(random_bytes(24)) .
                        '.jpg',
                    $images,
                );
            }
            return [$images, [], []];
        }
        $fn = fn($pos) => self::ticket($row, $pos, $live);
        return [array_map($fn, array_keys($d['clips'])), [], $d['recording'] ? [$fn(100)] : []];
    }

    public static function ticket(array $row, int $position, bool $live): string
    {
        $origin = self::origin();
        if (!$origin) {
            return MovieDelivery::link($row, $position, $live);
        }
        $ticket = bin2hex(random_bytes(32));
        if ($live) {
            Db::name('mobile_movie_ref')->insert([
                'tenant_id' => $row['tenant_id'],
                'movie_id' => $row['id'],
                'revision' => $row['revision'],
                'ticket_hash' => hash('sha256', $ticket),
                'position' => $position,
                'expires_at' => time() + 3600,
            ]);
        }
        return $origin . '/api/mobile_ops/reference?tenant_id=' . $row['tenant_id'] . '&ticket=' . $ticket;
    }

    public static function reference(int $tenant, string $ticket): array
    {
        Problem::allow($tenant > 0 && preg_match('/^[a-f0-9]{64}$/D', $ticket));
        $ref = Db::name('mobile_movie_ref')
            ->where(['tenant_id' => $tenant, 'ticket_hash' => hash('sha256', $ticket)])
            ->where('expires_at', '>', time())
            ->find();
        Problem::allow($ref);
        $row = Db::name('mobile_movie')
            ->where([
                'tenant_id' => $tenant,
                'id' => $ref['movie_id'],
                'revision' => $ref['revision'],
            ])
            ->whereIn('state', ['running', 'waiting'])
            ->find();
        $pos = (int) $ref['position'];
        Problem::allow(
            $row &&
                ($pos === 101
                    ? $row['asset_id'] || $row['engine'] === 'edit'
                    : in_array($row['engine'], ['hub', 'script'], true) && $row['call_id']),
        );
        return MovieDelivery::source($row, $pos);
    }

    public static function price(array $row, array $d): array
    {
        try {
            ModelHubMediaWebhook::config();
            $offer = null;
            foreach (self::available() as $m) {
                if ($m['model'] === $d['model'] && $m['provider'] === $d['provider']) {
                    $offer = $m;
                }
            }
            Problem::need(
                $offer &&
                    $d['seconds'] >= $offer['min'] &&
                    $d['seconds'] <= $offer['max'] &&
                    count($d['clips']) <= $offer['maxImages'] &&
                    in_array(
                        $d['size'],
                        !$d['clips']
                            ? $offer['textSizes']
                            : ($d['recording']
                                ? $offer['audioSizes']
                                : $offer['sizes']),
                        true,
                    ),
                '当前模型不支持所选的图片数量、时长、画幅或声音，请调整规格',
            );
            $spec = [
                'capability' => 'video',
                'model' => $d['model'],
                'seconds' => $d['seconds'],
                'size' => $d['size'],
            ];
            $q = ModelHubVideoClient::configured()->quoteVideo(
                $d['provider'],
                $spec,
                ...self::links($row, $d, false),
            );
            return [
                'quote' => $q,
                'pcOnly' => self::origin() === '' && !MovieDelivery::available((int) $row['tenant_id']),
                'digest' => hash(
                    'sha256',
                    json_encode(
                        [self::origin(), $q['sku_id'], $q['price_version'], $q['estimated_amount_nano']],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
                'reserved' => ModelHubBillingClient::points($q['estimated_amount_nano'], true),
            ];
        } catch (Problem $e) {
            throw $e;
        } catch (\Throwable) {
            throw new Problem('视频报价暂时不可用，请检查模型配置或稍后重试');
        }
    }

    private static function confirmedPrice(array $row, array $d): array
    {
        $p = self::price($row, $d);
        Problem::need(
            hash_equals($row['charge_plan'], $p['digest']) && (float) $p['reserved'] === (float) $row['reserved'],
            '本段报价已变动，本段未扣点，请重新获取报价',
        );
        return $p['quote'];
    }

    public static function key(array $row): string
    {
        return 'mobile-movie:' .
            $row['id'] .
            ':' .
            $row['revision'] .
            (isset($row['segment']) ? ':shot:' . $row['segment'] : '');
    }

    public static function dispatch(array $row, Scope $s, array $d, callable $remember): ModelHubCall
    {
        // 在预占之前复核 PC 原图，避免原件失效、变更时产生未派单的计费记录。
        if (self::origin() === '' && !MovieDelivery::native($s, $d) && MovieDelivery::available($s->tenant)) {
            // 临时上传前先检查价格，预占时再由网关核对。
            self::confirmedPrice($row, $d);
        }
        $sources = self::origin() === '' ? self::links($row, $d, true) : null;
        $prompt = MovieSpec::prompt($d);
        [$webhook] = ModelHubMediaWebhook::config();
        $parameters = [
            'movie' => (int) $row['id'],
            'revision' => (int) $row['revision'],
            'actor' => $s->memberId,
            'spec' => $d,
            'prompt' => $prompt,
        ];
        $request = [
            'capability' => 'video',
            'model' => $d['model'],
            'estimated_units' => 1,
            'parameters' => $parameters,
        ];
        [$call, $fresh] = ModelHubRuntimeService::reserveCall(
            $s->user,
            self::key($row),
            $request,
            [
                'mobile_movie_id' => (int) $row['id'],
                'video_status' => 'queued',
                'provider' => $d['provider'],
                'seconds' => $d['seconds'],
                'size' => $d['size'],
            ],
            static fn() => self::confirmedPrice($row, $d),
        );
        $remember((int) $call['id']);
        if (!$fresh) {
            return ModelHubVideoService::refresh($call);
        }
        return ModelHubVideoService::dispatch(
            $call,
            $d['provider'],
            $d['model'],
            $prompt,
            $d['size'],
            $d['seconds'],
            $webhook,
            ...$sources ?? self::links($row, $d, true),
        );
    }

    public static function import(Scope $s, ModelHubCall $call): string
    {
        $result = $call['result'];
        $video = $result['gateway_video_id'] ?? '';
        Problem::need(
            (int) $call['user_id'] === $s->user &&
                $call['status'] === 'settled' &&
                ($result['video_status'] ?? '') === 'completed' &&
                ModelHubVideoClient::isVideoId($video),
            '模型成片尚未归档',
        );
        $dir = MovieMedia::temp($s);
        try {
            $type = ModelHubVideoClient::configured()->downloadForMerge($video, $dir . '/input.media');
            return MovieMedia::import($s, $dir, $type);
        } finally {
            MovieMedia::clean($dir);
        }
    }
}
