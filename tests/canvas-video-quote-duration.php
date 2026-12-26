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

namespace WpOrg\Requests {
    class Requests
    {
        public static string $metric = 'upstream_video_seconds';
        public static string $rate = '600000000';
        public static string $hold = '38400000000';
        public static string $model = 'happywan';
        public static int $version = 1;
        public static function get($url, ...$args): object
        {
            if ($url !== 'https://gateway.invalid/v1/billing/catalog') throw new \RuntimeException('Unexpected call');
            $video = [
                'features' => ['reference_image' => true, 'reference_video' => true],
                'limits' => ['sizes' => ['720p', '1280x720'], 'max_reference_videos' => 10, 'max_reference_images' => 50,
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
            if ($url !== 'https://gateway.invalid/v1/billing/quote' || $headers['X-Model-Hub-Provider'] !== 'bailian'
                || isset($payload['reference_video_seconds']) || empty($payload['reference_videos'])) {
                throw new \RuntimeException('The upstream reservation must be independent of client timing');
            }
            return (object)['status_code' => 200, 'body' => json_encode([
                'estimated_amount_nano' => self::$hold, 'provider' => 'bailian',
                'reference_image_count' => count($payload['reference_images'] ?? []),
                'price_version' => self::$version, 'sku_id' => 'test-720p',
            ])];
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
    require __DIR__ . '/../app/common/service/InfiniteCanvasMedia.php';
    require __DIR__ . '/../app/api/controller/InfiniteCanvasController.php';
    $request = new class {
        public int $tenantId = 12;
        public array $body;
        public function param(string $field, ...$args): mixed { return $this->body[$field] ?? null; }
        public function post(bool $filter): array { return $this->body; }
        public function isPost(): bool { return true; }
    };
    $controller = new InfiniteCanvasController($request);
    $base = [
        'tenant_id' => 12, 'owner_id' => 999, 'board_id' => 'tool-viral-remix', 'node_id' => 'remix',
        'provider' => 'bailian', 'model' => 'happywan', 'seconds' => 19, 'size' => '720p', 'prompt' => '测试',
        'reference_file_ids' => [1], 'reference_video_file_ids' => [23],
    ];
    $quote = static function (array $changes) use ($request, $controller, $base) {
        $request->body = $changes + $base;
        return $controller->videoQuote();
    };
    $old = $quote([]);
    if (!is_array($old) || $old['reserved_points'] !== '3840.00' || isset($old['estimated_points'])) {
        throw new \RuntimeException('Old clients must still receive the original reservation');
    }
    foreach ([[19.071995, '2284.32'], [19.1, '2286.00'], [1, '1200.00'], [45, '3840.00']] as [$seconds, $price]) {
        $preview = $quote(['reference_video_seconds' => $seconds]);
        if ($preview !== $old + ['estimated_points' => $price]) throw new \RuntimeException('Wrong preview or changed quote key');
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
    echo "Canvas video duration and reservation checks passed\n";
}
