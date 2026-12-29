<?php

declare(strict_types=1);

// php tests/smart-edit/video-edit-template-title.php (mbstring). No network or billing.
namespace app\common\service\open_platform {
    final class OpenSafeHttp
    {
        public static function resolve(string $url): void {}
    }
}

namespace app\common\model\smart_edit {
    final class SmartEditTask extends \ArrayObject
    {
        public const STATUS_SUCCESS = 'success';
        public const STATUS_PROCESSING = 'processing';
        public static array $saved;

        public static function create(array $row): self
        {
            self::$saved = $row + ['id' => 12];
            return new self(self::$saved);
        }

        public function toArray(): array { return $this->getArrayCopy(); }
    }
}

namespace app\common\model\app\smart_clip {
    final class SmartClipTask extends \ArrayObject {}
}

namespace app\common\service\smart_edit {
    use app\common\model\app\smart_clip\SmartClipTask;
    use app\common\model\smart_edit\SmartEditTask;
    use app\common\service\app\smart_clip\SmartClipService;
    use app\common\service\app\smart_clip\XhadminSmartClipProvider;

    final class SmartEditService
    {
        public const MAX_CLIPS = 20;
        public const DEFAULT_ASPECT_RATIO = '9:16';
        public const OUTPUT_SIZES = ['9:16' => true];

        public static function submitSingleTask(int $tenant, int $user, array $shared, array $clips, array $options): array
        {
            return SmartEditTask::create([
                'title' => $shared['title'], 'params_json' => $shared,
                'status' => 'processing', 'duration' => 38,
            ])->toArray();
        }
    }

    $service = __DIR__ . '/../../app/common/service/';
    require $service . 'smart_edit/SmartEditFailure.php';
    require $service . 'smart_edit/VideoEditService.php';
    foreach (['SmartClipService', 'SmartClipProviderInterface', 'SmartClipGenerateRequest', 'XhadminSmartClipProvider'] as $name) {
        require $service . "app/smart_clip/$name.php";
    }

    function renderPayload(array $task, array $extra = []): array
    {
        $source = $task['params_json']['source_video_url'] ?? 'https://media.example.com/merged.mp4';
        $params = (new \ReflectionMethod(VideoEditService::class, 'templateClipParams'))->invoke(null, $task, $source);
        $normalized = (new \ReflectionMethod(SmartClipService::class, 'normalizeSubmit'))->invoke(null, $params, true);
        $request = (new \ReflectionMethod(SmartClipService::class, 'buildRequest'))->invoke(
            null, new SmartClipTask(['tenant_id' => 1, 'user_id' => 2]),
            ['channel' => [], 'spec' => ['provider_params_json' => ['extra_payload' => $extra]]], $normalized
        );
        return (new \ReflectionMethod(XhadminSmartClipProvider::class, 'buildPayload'))->invoke(new XhadminSmartClipProvider(), $request);
    }

    $video = 'https://media.example.com/one.mp4';
    $base = ['subtitle_mode' => 'AI_FONT_TEMPLATE', 'subtitle_template_id' => 'white-cyan', 'video_duration' => 19];
    foreach ([[$video], [$video, 'https://media.example.com/two.mp4']] as $videos) {
        foreach ([
            ['canvas:node', null, false],
            ['canvas:node', true, false],
            ['canvas:node', false, false],
            ['minidrama:42', false, false],
            ['minidrama:42', null, true],
        ] as [$reference, $flag, $visible]) {
            $input = $base + ['reference_id' => $reference, 'videos' => $videos];
            if ($flag !== null) $input['subtitle_template_show_title'] = $flag;
            VideoEditService::submit(1, 2, $input);
            $task = SmartEditTask::$saved;
            $payload = renderPayload($task);
            $expected = [
                'styleId' => 'white-cyan',
                'videoUrl' => count($videos) === 1 ? $video : 'https://media.example.com/merged.mp4',
            ] + ($visible ? ['title' => '视频剪辑'] : ['packRules' => ['headerSwitch' => false, 'subtitleSwitch' => true]]);
            if ($task['title'] !== '视频剪辑' || $payload !== $expected) {
                throw new \RuntimeException('Unexpected template request: ' . json_encode($payload));
            }
        }
    }
    unset($task['params_json']['font_template']['show_title']);
    $task['title'] = '旧任务标题';
    if (renderPayload($task)['title'] !== '旧任务标题') throw new \RuntimeException('Legacy title lost');
    $task['params_json']['reference_id'] = 'canvas:old';
    $task['params_json']['font_template']['id'] = 'bilingual';
    $payload = renderPayload($task, [
        'title' => '通道标题', 'packRules' => ['headerSwitch' => true, 'subtitleSwitch' => false, 'keywordSwitch' => true],
    ]);
    if (isset($payload['title']) || $payload['styleId'] !== 'bilingual'
        || $payload['packRules'] !== ['headerSwitch' => false, 'subtitleSwitch' => true, 'keywordSwitch' => true]) {
        throw new \RuntimeException('Template defaults overrode caption settings');
    }
    echo "Template title checks passed\n";
}
