<?php

declare(strict_types=1);

namespace WpOrg\Requests {
    final class Requests
    {
        public static array $requests = [];
        public static bool $confirm = true;

        public static function post(string $url, array $headers, string $body, array $options): Response
        {
            $spec = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            self::$requests[] = $spec;
            $response = new Response();
            if (str_ends_with($url, '/billing/quote')) {
                $response->status_code = 200;
                $response->body = json_encode([
                    'provider' => 'ark', 'sku_id' => 'base', 'price_version' => 1,
                    'reference_image_count' => count($spec['reference_images'] ?? []),
                    'estimated_amount_nano' => '60',
                ] + (self::$confirm && isset($spec['first_frame_image']) ? ['first_frame_image_count' => 1] : []));
            } else {
                $response->status_code = 202;
                $response->body = '{"id":"vid_generated","status":"queued"}';
            }
            return $response;
        }
    }
}

namespace {
    use app\common\service\minidrama\MiniDramaVideoContinuity as Chain;
    use app\common\service\model_hub\ModelHubVideoClient;
    use WpOrg\Requests\Requests;

    $root = dirname(__DIR__, 2);
    $loader = require ($argv[1] ?? $root . '/vendor') . '/autoload.php';
    $loader->setPsr4('app\\', $root . '/app');

    function check(bool $ok, string $what): void
    {
        if (!$ok) {
            throw new RuntimeException($what);
        }
    }

    $options = ['provider' => 'ark', 'model' => 'sample', 'size' => '1280x720', 'seconds' => 6];
    $counts = ['image' => 2, 'video' => 0, 'audio' => 1];
    $limits = [
        'max_reference_images' => 3, 'max_reference_videos' => 1, 'max_reference_audios' => 1,
        'sizes' => ['1280x720'], 'max_reference_video_seconds' => 8, 'max_combined_video_seconds' => 12,
    ];
    $features = ['text' => true, 'first_frame_image' => true, 'reference_image' => true,
        'reference_video' => true, 'reference_audio' => true];
    $sku = ['capability' => 'video', 'model' => 'sample', 'enabled' => true, 'version' => 1,
        'rates' => [['metric' => 'video_seconds', 'price_nano' => '10']]];
    $catalog = ['models' => [['id' => 'sample', 'providers' => [[
        'id' => 'ark', 'capabilities' => ['video'], 'model_metadata' => ['video' => compact('limits', 'features')],
    ]]]], 'skus' => [['id' => 'base', 'variant' => '720p'] + $sku, ['id' => 'clip', 'variant' => '720p-with-video'] + $sku]];
    $video =& $catalog['models'][0]['providers'][0]['model_metadata']['video'];
    $modes = static function (string $relation = 'match', int $seconds = 6) use (&$catalog, &$options, &$counts): array {
        return Chain::modes($catalog, $options, $counts, $relation, $seconds);
    };
    check($modes() === ['image', 'video'], '不擅自组合独立首帧和多模态参考');
    $video['features']['first_frame_with_references'] = true;
    check($modes() === ['first_frame', 'image', 'video'], '连续动作优先首帧');
    check($modes('angle') === ['image'], '换机位不锁首帧');
    foreach (['scene', 'reverse', 'product', 'independent'] as $relation) {
        check(!$modes($relation), '不应传入上段图像 ' . $relation);
    }
    $video['features']['first_frame_image'] = false;
    $counts['image'] = 3;
    check($modes() === ['video'] && !$modes('match', 7), '参考图片已满时不挤占，参考视频遵守合计时长');
    $video['limits']['max_combined_video_seconds'] = 0;
    check(!$modes('match', 9), '上段时长超过单段参考限制');
    check(!Chain::videoQuote($catalog, $options, $counts, ['estimated_amount_nano' => 50]), '禁止升价');
    check(Chain::videoQuote($catalog, $options, $counts, ['estimated_amount_nano' => 60])['sku_id'] === 'clip',
        '单独绑定同价视频参考的计费规格和版本');
    $catalog['skus'][1]['rates'][0]['metric'] = 'upstream_video_seconds';
    check(!Chain::videoQuote($catalog, $options, $counts, ['estimated_amount_nano' => 60]), '不能预先确认视频输入费用时禁止加入');
    $counts['image'] = 0;
    $options['provider'] = 'bailian';
    check(!$modes(), '同名不同供应商不能共用能力');
    $options['provider'] = 'ark';
    $options['size'] = '720x1280';
    check(!$modes(), '尺寸不支持时保留文字衔接');

    $client = new ModelHubVideoClient('https://test.invalid', 'test');
    $first = 'https://media.invalid/tail.png';
    $images = ['https://media.invalid/cast.png', 'https://media.invalid/scene.png'];
    $spec = ['capability' => 'video', 'first_frame_image' => $first, 'model' => 'sample', 'size' => '1280x720', 'seconds' => 6];
    Requests::$confirm = false;
    try {
        $client->quoteVideo('ark', $spec, $images);
        throw new RuntimeException('未确认原生首帧却接受了报价');
    } catch (InvalidArgumentException $error) {
        check(str_contains($error->getMessage(), '首帧'), '应识别旧网关忽略首帧');
    }
    Requests::$confirm = true;
    $client->quoteVideo('ark', $spec, $images);
    $client->submit('fixture', 'ark', 'sample', '画面', '1280x720', 6, '', $images, firstFrameImage: $first);
    foreach (array_slice(Requests::$requests, 1) as $request) {
        check($request['first_frame_image'] === $first && $request['reference_images'] === $images,
            '报价和派单保持相同首帧且不改变原素材编号');
    }
    $client->submit('fixture2', 'ark', 'sample', '独立', '1280x720', 6, '', $images);
    check(!isset(Requests::$requests[3]['first_frame_image']), '独立镜头保持原网关协议');
    echo "MiniDrama capability, pricing and first-frame request checks passed.\n";
}
