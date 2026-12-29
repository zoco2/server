<?php
declare(strict_types=1);

// php tests/canvas-video-quote-duration.php — run the real quote path with isolated files and gateway.
namespace {
    function env($name, $default = null) { return $name === 'model_hub.api_key' ? 'local-test' : 'https://gateway.invalid'; }
    function request(): object { return (object)['tenantId' => 12]; }
    require __DIR__ . '/../app/common/enum/FileEnum.php';
    foreach (['ModelHubBillingClient', 'ModelHubCatalogService', 'ModelHubVideoClient', 'CanvasVideoService'] as $name) {
        require __DIR__ . '/../app/common/service/model_hub/' . $name . '.php';
    }
}

namespace app\common\model\file {
    class TenantFile
    {
        private array $ids;
        public static function where(...$args): self { return new self(); }
        public function whereIn($field, $ids): self { $this->ids = $ids; return $this; }
        public function select(): array
        {
            return array_map(fn($id) => [
                'id' => $id, 'uri' => "file-$id", 'storage_scope' => 'mock',
                'storage_engine' => 'local', 'storage_domain' => '',
            ], array_reverse($this->ids));
        }
    }
}

namespace app\common\service {
    class FileService
    {
        public static function getFileUrlByStorage($uri, ...$args): string { return 'https://files.invalid/' . $uri; }
    }
}

namespace think\cache {
    // 使用当前测试的网关目录验证真实的模型门槛，不依赖站点缓存。
    class Driver
    {
        public function get(string $key): array
        {
            return ['synced_at' => time()] + \app\common\service\model_hub\ModelHubVideoClient::configured()->catalog();
        }
    }
}

namespace think\facade {
    class Cache
    {
        public static function store(): \think\cache\Driver { return new \think\cache\Driver(); }
    }
}

namespace WpOrg\Requests {
    class Response
    {
        public int $status_code = 202;
        public string $body = '{"id":"vid_prompt","status":"queued"}';
        public array $headers = [];
    }

    class Requests
    {
        public static string $metric = 'upstream_video_seconds';
        public static string $rate = '600000000';
        public static string $hold = '38400000000';
        public static string $model = 'happywan';
        public static int $version = 1;
        public static int $max = 45;
        public static bool $withoutVideo = false;
        public static ?int $probedDurationMs = null;
        public static ?int $probedReservedSeconds = null;
        public static array $lastQuote = [];
        public static ?string $submittedPrompt = null;
        public static function get($url, ...$args): object
        {
            if ($url !== 'https://gateway.invalid/v1/billing/catalog') throw new \RuntimeException('Unexpected call');
            $video = [
                'features' => ['reference_image' => true, 'reference_video' => true],
                'limits' => ['sizes' => ['720p', '1280x720'], 'max_seconds'=>self::$max, 'max_reference_videos' => 10, 'max_reference_images' => 50,
                    'max_reference_video_seconds' => 45],
            ];
            $offer = ['id' => 'bailian', 'capabilities' => ['video'], 'model_metadata' => ['video' => $video]];
            $sku = [
                'model' => self::$model, 'capability' => 'video', 'variant' => '720p-with-video',
                'id' => 'test-720p', 'enabled' => true, 'version' => 1,
                'rates' => [['metric' => self::$metric, 'price_nano' => self::$rate]],
            ];
            return (object)['status_code' => 200, 'body' => json_encode([
                'models' => [['id' => self::$model, 'providers' => [$offer]]], 'skus' => [$sku],
            ])];
        }
        public static function post($url, $headers, $body, $options): object
        {
            $payload = json_decode($body, true);
            if ($url === 'https://gateway.invalid/v1/videos') {
                self::$submittedPrompt = $payload['prompt'];
                return new Response();
            }
            if ($url !== 'https://gateway.invalid/v1/billing/quote' || $headers['X-Model-Hub-Provider'] !== 'bailian'
                || isset($payload['reference_video_seconds']) || array_key_exists('prompt', $payload)
                || empty($payload['reference_videos']) !== self::$withoutVideo) {
                throw new \RuntimeException('The upstream reservation must be independent of client timing');
            }
            self::$lastQuote = $payload;
            $reply = [
                'estimated_amount_nano' => self::$hold, 'provider' => 'bailian',
                'reference_image_count' => count($payload['reference_images'] ?? []),
                'price_version' => self::$version, 'sku_id' => 'test-720p',
            ];
            if (self::$probedDurationMs !== null) {
                $reply['reference_video_duration_ms'] = self::$probedDurationMs;
            }
            if (self::$probedReservedSeconds !== null) {
                $reply['reference_video_reserved_seconds'] = self::$probedReservedSeconds;
            }
            return (object)['status_code' => 200, 'body' => json_encode($reply)];
        }
    }
}

namespace app\api\controller {
    use app\common\service\model_hub\CanvasVideoService;
    use app\common\service\model_hub\ModelHubBillingClient;
    use app\common\service\model_hub\ModelHubVideoClient;
    use WpOrg\Requests\Requests;

    class BaseApiController
    {
        protected int $userId = 999;
        protected array $userInfo = ['tenant_id' => 12];
        public function __construct(protected object $request) {}
        public function data(array $data): array { return $data; }
        public function fail(string $message): string { return $message; }
    }
    require __DIR__ . '/../app/api/controller/ViralRemixController.php';
    $request = new class {
        public int $tenantId = 12;
        public array $body;
        public function param(string $field, ...$args): mixed { return $this->body[$field] ?? null; }
        public function post(bool $filter): array { return $this->body; }
        public function isPost(): bool { return true; }
    };
    $controller = new ViralRemixController($request);
    $base = [
        'tenant_id' => 12, 'owner_id' => 999,
        'provider' => 'bailian', 'model' => 'happywan', 'seconds' => 19, 'size' => '720p', 'prompt' => '测试',
        'reference_file_ids' => [1], 'reference_video_file_ids' => [23],
    ];
    $quote = static function (array $changes) use ($request, $controller, $base) {
        $request->body = $changes + $base;
        return $controller->videoQuote();
    };
    foreach (['videoQuote', 'videoSubmit'] as $action) {
        $request->body = ['provider' => 'disabled', 'remix_storyboard' => 1, 'reference_video_file_ids' => []] + $base;
        if ($controller->$action() !== '所选视频渠道已不可用，请重新选择') {
            throw new \RuntimeException("Accepted inactive provider for $action");
        }
    }
    Requests::$max = 29;
    if (!str_contains((string)$quote([]), '30 秒')) throw new \RuntimeException('Accepted 29s model');
    Requests::$max = 30;
    if (!is_array($quote([]))) throw new \RuntimeException('30s model must allow a shorter output');
    Requests::$max = 45;
    $old = $quote([]);
    if (!is_array($old) || $old['reserved_points'] !== '3840.00' || isset($old['estimated_points'])) {
        throw new \RuntimeException('Old clients must still receive the original reservation');
    }
    // Short reference, storyboard with images, and storyboard with clip must all preserve the full prompt.
    $story = ['remix_storyboard' => 1];
    $clip = $story + ['reference_video_seconds' => 19.071995];
    foreach ([[], $story + ['reference_video_file_ids' => []], $clip] as $mode) {
        Requests::$withoutVideo = ($mode['reference_video_file_ids'] ?? $base['reference_video_file_ids']) === [];
        foreach ([str_repeat('镜', 15334), str_repeat("镜\n🎬", 8333) . '尾', str_repeat('🎬', 25000)] as $text) {
            $input = $mode + ['prompt' => $text];
            $price = $quote($input);
            $changed = $quote($mode + ['prompt' => preg_replace('/.\z/u', 'x', $text)]);
            if (!is_array($price) || !is_array($changed) || $price['quote_key'] === $changed['quote_key']) {
                throw new \RuntimeException('HappyWan quote rejected or ignored a long prompt');
            }
            $options = CanvasVideoService::options($input + $base);
            ModelHubVideoClient::configured()->submit('test', 'bailian', 'happywan', $options['prompt'], '720p', 19, '',
                referenceVideos: Requests::$withoutVideo ? [] : ['https://files.invalid/file-23']);
            if (Requests::$submittedPrompt !== $text) throw new \RuntimeException('Truncated HappyWan prompt');
        }
        foreach (['x', '镜', '🎬'] as $char) {
            $request->body = $mode + ['prompt' => str_repeat($char, 25001)] + $base;
            foreach (['videoQuote', 'videoSubmit'] as $action) {
                $error = $controller->$action();
                if (!is_string($error) || !str_contains($error, '25000')) {
                    throw new \RuntimeException("Missing HappyWan prompt limit on $action");
                }
            }
        }
    }
    Requests::$withoutVideo = false;
    $price = $quote($clip);
    if ($price !== $old + ['estimated_points' => '2284.32']
        || Requests::$lastQuote['reference_videos'] !== ['https://files.invalid/file-23']
        || Requests::$lastQuote['reference_images'] !== ['https://files.invalid/file-1']
        || isset(Requests::$lastQuote['remix_storyboard'])) {
        throw new \RuntimeException('Storyboard clip lost reference media or used incorrect reservation');
    }
    if ($quote($clip + ['reference_video_file_ids' => [24]])['quote_key'] === $price['quote_key']
        || $quote($clip + ['reference_file_ids' => [2]])['quote_key'] === $price['quote_key']) {
        throw new \RuntimeException('Storyboard quote key did not bind both clip and image');
    }
    foreach ([null, 0, -1, 45.001, INF, NAN, [], true, '2 seconds'] as $invalid) {
        foreach (['videoQuote', 'videoSubmit'] as $action) {
            $request->body = ['reference_video_seconds' => $invalid] + $story + $base;
            $error = $controller->$action();
            if (!is_string($error) || !str_contains($error, '时长无效')) {
                throw new \RuntimeException("Invalid clip duration accepted for $action");
            }
        }
    }
    foreach ([['provider' => 'other'], ['model' => 'other-video']] as $route) {
        $text = str_repeat('🎬', 8000);
        CanvasVideoService::options($route + ['prompt' => $text] + $base);
        try {
            CanvasVideoService::options($route + ['prompt' => $text . 'x'] + $base);
            throw new \RuntimeException('Changed the 32000-byte limit on unrelated routes');
        } catch (\InvalidArgumentException) {
        }
    }
    foreach ([[19.071995, '2284.32'], [19.1, '2286.00'], [1, '1200.00'], [45, '3840.00']] as [$seconds, $price]) {
        $preview = $quote(['reference_video_seconds' => $seconds]);
        if ($preview !== $old + ['estimated_points' => $price]) throw new \RuntimeException('Wrong preview or changed quote key');
        if ($quote($story + ['reference_video_seconds' => $seconds]) !== $preview) {
            throw new \RuntimeException('Storyboard and short video should quote the same reference identically');
        }
    }
    if (CanvasVideoService::options($base + ['reference_video_seconds' => 1]) !== CanvasVideoService::options($base)) {
        throw new \RuntimeException('Client duration leaked into generation options');
    }
    foreach ([0, -1, 45.001, INF, NAN, [], true, '2 seconds'] as $invalid) {
        if (!is_string($quote(['reference_video_seconds' => $invalid]))) throw new \RuntimeException('Accepted invalid duration');
    }
    $timing = ['reference_video_seconds' => 19.1];
    $submitted = ModelHubVideoClient::configured()->quoteVideo('bailian',
        ['capability' => 'video', 'model' => 'happywan', 'size' => '720p', 'seconds' => 19],
        referenceVideos: ['https://files.invalid/file-23']
    );
    if (isset($submitted['preview_amount_nano']) || $submitted['estimated_amount_nano'] !== 38_400_000_000
        || ModelHubBillingClient::chargePoints(22_860_000_000, $submitted) !== 2286.0
        || ModelHubBillingClient::chargePoints(22_860_000_001, $submitted) !== 2286.01
        || ModelHubBillingClient::chargePoints(22_860_000_001, []) !== 2286.0
        || ModelHubBillingClient::chargePoints(0, $submitted) !== 0.0) {
        throw new \RuntimeException('Incorrect reservation or final point rounding');
    }
    if (!is_string($quote($timing + ['reference_video_file_ids' => [], 'remix_frame_count' => 2, 'reference_file_ids' => [1, 2]]))) {
        throw new \RuntimeException('Accepted video seconds without video');
    }
    Requests::$hold = '38399999999';
    foreach ([[], $timing, ['reference_video_seconds' => 1]] as $input) {
        if (!is_string($quote($input))) throw new \RuntimeException('Accepted an underfunded HappyWan reservation');
    }
    Requests::$hold = '38400000000';
    Requests::$rate = '0';
    if (!is_string($quote($timing))) throw new \RuntimeException('Accepted a zero HappyWan rate');
    Requests::$rate = '300000001';
    if ($quote($timing)['estimated_points'] !== '1143.01') throw new \RuntimeException('Lost a fractional point');
    Requests::$rate = '300000000';
    if ($quote($timing)['estimated_points'] !== '1143.00') throw new \RuntimeException('Ignored SKU price');
    if (isset($quote($timing + ['seconds' => -1, 'reference_task_type' => 'edit'])['estimated_points'])) {
        throw new \RuntimeException('Automatic output duration is unknown');
    }
    Requests::$metric = 'video_output_tokens';
    if (!is_string($quote($timing))) throw new \RuntimeException('Accepted a mismatched HappyWan billing metric');
    Requests::$model = 'other-video';
    $other = ['model' => Requests::$model, 'size' => '1280x720'];
    if (!is_array($quote($other)) || $quote($timing + $other) !== $quote($other)) {
        throw new \RuntimeException('Token rate treated as a seconds rate');
    }
    Requests::$model = 'happywan';
    Requests::$metric = 'upstream_video_seconds';
    Requests::$version = 2;
    if (!is_string($quote($timing))) throw new \RuntimeException('Accepted stale SKU version');
    // Gateway-probed reference video duration lowers HappyWan reservation safely and overrides spoofed client timing.
    Requests::$version = 1;
    Requests::$rate = '300000000';
    Requests::$probedDurationMs = 7641;
    Requests::$probedReservedSeconds = 9;
    Requests::$hold = '5100000000';
    $probedNoClient = $quote(['seconds' => 8]);
    $probedSpoofClient = $quote(['seconds' => 8, 'reference_video_seconds' => 1]);
    if (!is_array($probedNoClient) || $probedNoClient['reserved_points'] !== '510.00'
        || $probedNoClient['estimated_points'] !== '469.23'
        || $probedSpoofClient !== $probedNoClient) {
        throw new \RuntimeException('Gateway-probed reservation or preview mismatch');
    }
    Requests::$hold = '5099999999';
    if (!is_string($quote(['seconds' => 8]))) {
        throw new \RuntimeException('Accepted underfunded probed HappyWan hold');
    }
    Requests::$hold = '5100000000';
    Requests::$probedReservedSeconds = 8;
    if (!is_string($quote(['seconds' => 8]))) {
        throw new \RuntimeException('Accepted probed hold missing safety cushion');
    }
    Requests::$probedDurationMs = 46000;
    Requests::$probedReservedSeconds = 45;
    Requests::$hold = '15900000000';
    if (!is_string($quote(['seconds' => 8, 'reference_video_seconds' => 5]))) {
        throw new \RuntimeException('Accepted probed video exceeding model limit');
    }
    echo "Canvas video duration and reservation checks passed\n";
}
