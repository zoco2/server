<?php

declare(strict_types=1);

use app\common\service\model_hub\CanvasVideoService;
use app\common\service\model_hub\ModelHubBillingClient;
use app\common\service\minidrama\MiniDramaProductImages;
use app\common\service\model_hub\ModelHubCatalogService;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\model_hub\ModelHubImageClient;
use think\App;
use think\app\MultiApp;
use think\facade\Cache;

$vendor = $argv[1] ?? dirname(__DIR__) . '/vendor';
$loader = require $vendor . '/autoload.php';
$loader->setPsr4('app\\', dirname(__DIR__) . '/app');
require_once $vendor . '/topthink/framework/src/helper.php';

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function startApp(string $root, string $name, string $cachePath = ''): void
{
    $app = new App($root);
    $app->config->set(['default' => 'file', 'stores' => ['file' => [
        'type' => 'File', 'path' => $cachePath, 'prefix' => 'test', 'cache_subdir' => false,
    ]]], 'cache');
    (new ReflectionMethod(MultiApp::class, 'setApp'))->invoke(new MultiApp($app), $name);
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'model-hub-shared-catalog-' . bin2hex(random_bytes(8));
mkdir($root . '/app/platformapi', 0755, true);
mkdir($root . '/app/api', 0755, true);

try {
    $key = 'model_hub:platform_catalog:v1';
    $model = 'doubao-seedance-2-0-260128';
    $catalog = [
        'models' => [['id' => $model, 'display_name' => 'Seedance 2.0', 'providers' => [[
            'id' => 'ark', 'capabilities' => ['video'],
            'model_metadata' => ['video' => ['features' => ['text' => true, 'reference_image' => true],
                'limits' => ['min_seconds' => 4, 'max_seconds' => 15, 'max_reference_images' => 9, 'sizes' => ['864x480']]]],
        ]]]],
        'skus' => [['id' => 'test-video-sku', 'model' => $model, 'capability' => 'video', 'enabled' => true, 'version' => 2,
            'variant' => '480p', 'rates' => [['metric' => 'video_seconds', 'price_nano' => '1000000']]]],
    ];
    $imageModel = 'gpt-image-2.6';
    $catalog['models'][] = [
        'id' => $imageModel, 'display_name' => 'GPT Image 2.6', 'providers' => [[
            'id' => 'power_market', 'name' => '算力超市', 'capabilities' => ['image'],
            'model_metadata' => ['image' => ['features' => ['async_only' => true, 'reference_image' => true],
                'limits' => ['max_images' => 1, 'sizes' => ['1:1', '16:9', 'auto', 'bogus']]]],
        ]],
    ];
    $catalog['skus'][] = [
        'id' => 'test-image-sku', 'model' => $imageModel, 'capability' => 'image', 'variant' => '',
        'enabled' => true, 'version' => 1, 'rates' => [['metric' => 'images', 'price_nano' => '250000000']],
    ];
    $catalog['models'][] = [
        'id' => 'happywan', 'providers' => [[
            'id' => 'bailian', 'capabilities' => ['video'],
            'model_metadata' => ['video' => ['display_name' => 'HappyWan',
                'features' => ['text' => true, 'reference_image' => true, 'reference_video' => true,
                    'reference_task_type' => true, 'auto_duration' => true],
                'limits' => ['min_seconds' => 2, 'max_seconds' => 45, 'max_reference_images' => 50,
                    'max_reference_videos' => 10, 'max_reference_video_seconds' => 45,
                    'sizes' => ['480p', '854x480', '720p', '2206x946', '832x480']],
            ]],
        ]],
    ];
    foreach ([
        '480p' => ['video_seconds', '300000000'],
        '480p-with-video' => ['upstream_video_seconds', '300000000'],
        '720p' => ['video_seconds', '600000000'],
        '1080p' => ['video_seconds', '1200000000'],
        '1080p-with-video' => ['upstream_video_seconds', '1200000000'],
    ] as $variant => [$metric, $price]) {
        $catalog['skus'][] = ['id' => 'happywan-' . $variant, 'model' => 'happywan', 'capability' => 'video',
            'enabled' => true, 'version' => 1, 'variant' => $variant, 'rates' => [['metric' => $metric, 'price_nano' => $price]]];
    }
    $old = ['synced_at' => 1] + $catalog;
    unset($old['models'][0]['providers'][0]['model_metadata']['video']['features']['reference_image']);
    $client = new class('https://model-hub.fixture.invalid', 'test') extends ModelHubBillingClient {
        public ?array $fixture = null;
        public int $reads = 0;

        public function catalog(): array
        {
            ++$this->reads;
            return $this->fixture ?? throw new RuntimeException('网关暂不可用');
        }
    };

    startApp($root, 'api');
    Cache::set($key, $old, 0);
    Cache::set('unrelated', 'api-only', 0);

    startApp($root, 'platformapi');
    check(Cache::get($key) === null && Cache::get('unrelated') === null, 'ordinary File caches remain app-scoped');
    check(ModelHubCatalogService::cached()['synced_at'] === null, 'obsolete app-local catalog is ignored');
    $client->fixture = $catalog;
    $fresh = ModelHubCatalogService::sync($client);
    check($client->reads === 1 && ModelHubCatalogService::cached() === $fresh, 'platform sync persists catalog');

    startApp($root, 'api');
    check(Cache::get($key) === $old && Cache::get('unrelated') === 'api-only', 'sync leaves app-local cache untouched');
    check(ModelHubCatalogService::cached() === $fresh, 'API sees the platform-synced catalog despite its stale app-local cache');
    $client->fixture = null;
    $quote = ModelHubCatalogService::quote('ark', [
        'capability' => 'video', 'model' => $model, 'size' => '864x480', 'seconds' => 4, 'reference_image_count' => 3,
    ], $client);
    check($quote['price_version'] === 2 && $quote['estimated_amount_nano'] === 4_000_000 && $client->reads === 1,
        'reference-image quote uses updated capability and SKU without reading Model Hub');

    $imageClient = new ModelHubImageClient('https://model-hub.fixture.invalid', 'test');
    $imageOffer = $imageClient->textImageModels();
    check($imageOffer === [[
        'provider' => 'power_market', 'provider_name' => '算力超市', 'model' => $imageModel,
        'sizes' => ['1:1', '16:9', 'auto'], 'display_name' => 'GPT Image 2.6', 'reference_image' => true,
    ]], 'synced image offer exposes its friendly name and advertised aspect ratios');
    $imageClient->requireAvailableSize('power_market', $imageModel, '1:1', true);
    $productQuote = ModelHubCatalogService::quote('power_market', [
        'capability' => 'image', 'model' => $imageModel, 'size' => '1:1', 'n' => 1,
    ], $client);
    check($productQuote['estimated_amount_nano'] === 250_000_000 && $productQuote['sku_id'] === 'test-image-sku',
        'square aspect ratio resolves the default per-image SKU');
    $requireSquare = new ReflectionMethod(MiniDramaProductImages::class, 'requireSquare');
    foreach (['1:1', '1024x1024', '1K'] as $squareSize) {
        $requireSquare->invoke(null, $squareSize);
    }
    foreach (['16:9', '1280x720', 'auto'] as $nonSquareSize) {
        try {
            $requireSquare->invoke(null, $nonSquareSize);
            throw new LogicException('non-square image size was accepted');
        } catch (InvalidArgumentException $error) {
            check($error->getMessage() === '商品四视图需要正方形分辨率', 'four-view quote rejects non-square sizes');
        }
    }

    $videoModels = (new ModelHubVideoClient('https://model-hub.fixture.invalid', 'test'))->textVideoModels(includeReferenceLimits: true);
    check($videoModels[0]['display_name'] === 'Seedance 2.0' && $videoModels[0]['model'] === $model,
        'Seedance display name preserves its routing ID in the video catalog');
    check($videoModels[1]['display_name'] === 'HappyWan'
        && $videoModels[1]['sizes'] === ['480p', '854x480', '720p', '2206x946']
        && $videoModels[1]['reference_video_sizes'] === ['480p', '854x480', '2206x946']
        && $videoModels[1]['video_edit_sizes'] === ['480p'],
        'HappyWan offers are filtered by its resolution tiers and reference-video SKUs');
    $happywanQuote = ModelHubCatalogService::quote('bailian', [
        'capability' => 'video', 'model' => 'happywan', 'size' => '854x480', 'seconds' => 2,
    ], $client);
    check($happywanQuote['estimated_amount_nano'] === 600_000_000 && $happywanQuote['sku_id'] === 'happywan-480p',
        'HappyWan fixed dimensions select its resolution SKU');
    check(ModelHubCatalogService::videoReferenceSku($fresh, 'bailian', 'happywan', '2206x946', 1, 1, 0)['id']
        === 'happywan-1080p-with-video', 'HappyWan reference-video requests use the matching special SKU');
    $canvasOptions = CanvasVideoService::options([
        'provider' => 'bailian', 'model' => 'happywan', 'size' => '480p', 'seconds' => 2,
        'prompt' => '示例', 'reference_file_ids' => range(1, 50),
    ]);
    check($canvasOptions['size'] === '480p' && count($canvasOptions['reference_file_ids']) === 50,
        'Canvas can pass the catalog-declared adaptive size and image count');
    $editRequest = [
        'provider' => 'bailian', 'model' => 'happywan', 'size' => '480p', 'seconds' => '-1',
        'reference_task_type' => 'edit', 'prompt' => '只重拍视频1的 1.2–6.7 秒', 'reference_video_file_ids' => [12],
    ];
    $edit = CanvasVideoService::options($editRequest);
    check($edit['seconds'] === -1 && $edit['reference_task_type'] === 'edit' && $edit['reference_video_file_ids'] === [12],
        'Canvas accepts HappyWan edit with adaptive resolution, automatic duration, and a source video');
    foreach ([
        ['reference_task_type' => null],
        ['reference_task_type' => 'extend'],
        ['size' => '854x480'],
        ['seconds' => 5],
        ['provider' => 'ark'],
        ['reference_video_file_ids' => []],
    ] as $invalid) {
        try {
            CanvasVideoService::options(array_replace($editRequest, $invalid));
            throw new RuntimeException('Canvas must reject invalid HappyWan edit settings');
        } catch (InvalidArgumentException) {
            // Each invalid edit is rejected before a quote or submission.
        }
    }

    startApp($root, 'platformapi');
    try {
        ModelHubCatalogService::sync($client);
        throw new LogicException('sync should fail with the simulated gateway outage');
    } catch (RuntimeException $error) {
        check($error->getMessage() === '网关暂不可用', 'gateway outage reported');
    }
    startApp($root, 'api');
    check(ModelHubCatalogService::cached() === $fresh, 'failed sync preserves the shared catalog');

    $customPath = $root . '/configured-cache';
    startApp($root, 'platformapi', $customPath);
    Cache::set($key, $old, 0);
    check(ModelHubCatalogService::cached() === $old, 'explicitly configured File path is honored');
    $client->fixture = null;
    try {
        ModelHubCatalogService::videoPickerSnapshot($client);
        throw new LogicException('expired catalog must not be offered');
    } catch (RuntimeException $error) {
        check($error->getMessage() === '网关暂不可用', 'outage without recent picker data is visible');
    }
    $recent = ['synced_at' => time() - 360] + $catalog;
    Cache::set($key, $recent, 0);
    check(ModelHubCatalogService::videoPickerSnapshot($client) === $recent
        && ModelHubCatalogService::cached() === $recent, 'temporary picker fallback never renews stale data');
    $client->fixture = $catalog;
    $configured = ModelHubCatalogService::videoPickerSnapshot($client);
    check($configured['synced_at'] > $recent['synced_at'], 'refresh resumes after outage');
    startApp($root, 'api', $customPath);
    check(Cache::get($key) === $configured && ModelHubCatalogService::cached() === $configured,
        'configured File store continues to share its original key');

    echo "PASS: Model Hub 目录跨应用同步、报价与缓存隔离\n";
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
