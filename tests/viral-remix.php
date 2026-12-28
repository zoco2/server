<?php

declare(strict_types=1);

// php tests/viral-remix.php — exercise the real controller without a database or a paid call.
namespace app\common\service\model_hub {
    final class ModelHubCatalogService
    {
        public static int $max = 30;
        public static function cached(): array
        {
            $offer = ['id' => 'test', 'model_metadata' => ['video' => ['limits' => [
                'max_seconds' => self::$max, 'max_reference_video_seconds' => 15, 'max_combined_video_seconds' => 30,
            ]]]];
            return ['synced_at' => time(), 'models' => [
                ['id' => 'test-video', 'providers' => [$offer]],
                ['id' => 'wan3.0-video', 'providers' => [$offer]],
            ]];
        }
    }

    final class ModelHubVideoClient
    {
        public const WAN3 = ['wan3.0-video', 'WAN3.0', 'wan3.0-prime', 'WaN3.0-Video-Prime'];

        public static function configured(): self { return new self(); }
        public function textVideoModels(bool $includeReferenceLimits): array
        {
            $models = [
                ['model' => 'too-short', 'max_seconds' => 29],
                ['model' => 'doubao-seedance-2-5-260628', 'max_seconds' => 30],
                ['model' => 'doubao-seedance-2-5-flash-261115', 'max_seconds' => 30],
                ['model' => 'happywan', 'max_seconds' => 45],
            ];
            foreach (self::WAN3 as $model) {
                $models[] = ['model' => $model, 'max_seconds' => 30];
            }
            return $models;
        }
    }

    final class RemixStoryboardService
    {
        public static function quote(...$args): array { return $args; }
        public static function status(...$args): array { return $args; }
        public static function describe(...$args): array { return $args; }
    }

    final class RemixSpeechService
    {
        public static function quote(...$args): array { return $args; }
        public static function submit(...$args): array { return $args; }
    }

    final class ModelHubVideoService
    {
        public static function refresh(array $call): array { return $call; }
    }

    final class CanvasVideoService
    {
        public static function options(array $body): array { return $body; }

        public static function quote(int $user, array $target, array $options): array
        {
            return [$user, $target, $options];
        }

        public static function submit(int $user, array $target, array $options, array $body): array
        {
            return [$user, $target, $options];
        }

        public static function ownedCall(int $id, int $user, array $target): array
        {
            return ['task_id' => $id, 'owner' => $user, 'target' => $target, 'content_available' => false];
        }

        public static function describe(array $call): array { return $call; }
    }
}

namespace app\api\controller {
    class BaseApiController
    {
        protected int $userId = 99;
        protected array $userInfo = ['tenant_id' => 7];
        public function __construct(protected object $request) {}
        public function data(array $data): array { return $data; }
        public function fail(string $message): string { return $message; }
    }

    require __DIR__ . '/../app/common/service/InfiniteCanvasMedia.php';
    require __DIR__ . '/../app/api/controller/InfiniteCanvasController.php';
    require __DIR__ . '/../app/api/controller/ViralRemixController.php';
    foreach (['remixStoryQuote', 'remixStoryDescribe', 'remixStoryStatus', 'remixSpeechQuote', 'remixSpeech'] as $action) {
        if (method_exists(InfiniteCanvasController::class, $action)) throw new \RuntimeException("Canvas exposes $action");
    }
    if (method_exists(ViralRemixController::class, 'save')) throw new \RuntimeException("Remix exposes board storage");
    $request = new class {
        public int $tenantId = 7;
        public array $body;
        public function param(string $key): mixed { return $this->body[$key] ?? null; }
        public bool $write = true;
        public function isPost(): bool { return $this->write; }
        public function isGet(): bool { return !$this->write; }
        public function post(bool|string $filter): mixed { return $filter === false ? $this->body : $this->body['quote_key']; }
    };
    $controller = new ViralRemixController($request);
    $target = ['board_id' => 'tool-viral-remix', 'node_id' => 'remix'];
    $owner = ['owner_id' => 99, 'tenant_id' => 7];
    $spec = $owner + ['model' => 'test-video', 'provider' => 'test'];
    $valid = $spec + ['reference_video_file_ids' => [101]];
    $legacy = ['board_id' => 'tool:viral-remix'] + $target;
    $file = $owner + ['file_id' => 11, 'task_id'=>123, 'shots' => [['start'=>0,'end'=>19600]], 'quote_key' => 'key'];
    foreach ([
        'remixStoryQuote' => [7, 99, 11, $file],
        'remixStoryStatus' => [7, 99, 11, 123],
        'remixStoryDescribe' => [7, 99, 11, $file],
        'remixSpeechQuote' => [7, 99, 11],
        'remixSpeech' => [7, 99, 11, 'key'],
    ] as $action => $expected) {
        $request->body = $file;
        if ($controller->$action() !== $expected) throw new \RuntimeException("Wrong $action inputs");
        foreach ([['owner_id'=>98], ['tenant_id'=>8], ['file_id'=>0], $target] as $invalid) {
            $request->body = $invalid + $file;
            if (!is_string($controller->$action())) throw new \RuntimeException("Invalid scope on $action");
        }
        $request->write = false;
        $request->body = $file;
        if (!is_string($controller->$action())) throw new \RuntimeException("Accepted GET $action");
        $request->write = true;
    }
    $request->write = false;
    $request->body = $owner;
    if (array_column($controller->videoModels()['models'], 'model') !== [
        'doubao-seedance-2-5-260628', 'doubao-seedance-2-5-flash-261115', 'happywan',
    ]) {
        throw new \RuntimeException("Unexpected remix model list");
    }
    foreach ([$target, $legacy] as $old => $expected) {
        $request->body = $owner + ['task_id' => 7, 'legacy' => $old];
        if ($controller->videoStatus()['target'] !== $expected) throw new \RuntimeException('History scope');
    }
    $request->write = true;
    foreach (['videoQuote', 'videoSubmit'] as $action) {
        $request->body = $valid;
        \app\common\service\model_hub\ModelHubCatalogService::$max = 29;
        if (!is_string($controller->$action())) throw new \RuntimeException("Accepted 29s $action");
        \app\common\service\model_hub\ModelHubCatalogService::$max = 30;
        if ($controller->$action() !== [99, $target, $valid]) {
            throw new \RuntimeException("Unexpected $action target");
        }
        $request->body = $valid + ['reference_video_seconds' => 45.01];
        if ($controller->$action() !== '超过 45 秒的原片请使用分段复刻') {
            throw new \RuntimeException("Expected segmented mode guidance for $action");
        }
        $story = $spec + ['owner_id' => 99, 'tenant_id' => 7, 'remix_storyboard' => 1];
        foreach (\app\common\service\model_hub\ModelHubVideoClient::WAN3 as $model) {
            foreach ([$valid, $story] as $body) {
                $request->body = ['model' => $model] + $body;
                if ($controller->$action() !== '爆款复刻已不支持 Wan 3.0，请重新选择模型') {
                    throw new \RuntimeException("Expected $action to reject $model");
                }
            }
        }
        foreach ([[], ['reference_file_ids' => [201]]] as $images) {
            $request->body = $story + $images;
            if ($controller->$action() !== [99, $target, $request->body]) {
                throw new \RuntimeException("Unexpected storyboard $action target");
            }
        }
        foreach ([$legacy, ['seconds'=>31], ['reference_audio_file_ids'=>[23]],
            ['reference_video_seconds'=>3], ['remix_frame_count'=>2], ['remix_storyboard'=>'1']] as $invalid) {
            $request->body = $invalid + $story;
            if (!is_string($controller->$action())) throw new \RuntimeException("Unexpected storyboard $action");
        }
        $clip = $story + ['seconds' => 15, 'reference_video_file_ids' => [101]];
        $timing = ['reference_video_seconds' => 15];
        foreach ([[], ['reference_file_ids' => [201, 202]]] as $images) {
            $request->body = $clip + $images + ($action === 'videoQuote' ? $timing : []);
            if ($controller->$action() !== [99, $target, $request->body]) {
                throw new \RuntimeException("Unexpected clip $action parameters");
            }
        }
        if ($action === 'videoQuote') {
            $request->body = $clip;
            if (!is_string($controller->$action())) throw new \RuntimeException('Quoted clip without duration');
        }
        foreach ([
            ['reference_video_file_ids' => [101, 102]], ['reference_video_file_ids' => 101],
            ['reference_audio_file_ids' => [203]], ['remix_frame_count' => 2], ['reference_task_type' => 'edit'],
            ['reference_video_seconds' => 15.01], ['seconds' => 16], ['tenant_id' => 8], ['owner_id' => 98],
        ] as $invalid) {
            $request->body = $invalid + $clip + $timing;
            if (!is_string($controller->$action())) throw new \RuntimeException("Invalid clip accepted for $action");
        }
        \app\common\service\model_hub\ModelHubCatalogService::$max = 45;
        $request->body = $story + ['seconds' => 45];
        if ($controller->$action() !== [99, $target, $request->body]) {
            throw new \RuntimeException("Expected 45s storyboard $action for 45s model");
        }
        $request->body = $story + ['seconds' => 46];
        if (!is_string($controller->$action())) {
            throw new \RuntimeException("Accepted 46s storyboard $action for 45s model");
        }
        \app\common\service\model_hub\ModelHubCatalogService::$max = 30;
        $frames = $spec + [
            'owner_id' => 99, 'tenant_id' => 7, 'seconds' => 30,
            'remix_frame_count' => 5, 'reference_file_ids' => [203, 301, 302, 303, 304, 305],
        ];
        $request->body = $frames;
        if ($controller->$action() !== [99, $target, $frames]) {
            throw new \RuntimeException("Unexpected keyframe $action target");
        }
        foreach ([
            ['owner_id' => 98], ['tenant_id' => 8], $legacy, ['reference_video_file_ids' => [101]],
            ['reference_file_ids' => [1, 2]], ['remix_frame_count' => 1], ['remix_frame_count' => 6],
            ['remix_frame_count' => '5'], ['remix_frame_count' => null],
        ] as $invalid) {
            $request->body = $invalid + $frames;
            if (!is_string($controller->$action())) {
                throw new \RuntimeException("Expected keyframe $action rejection for " . json_encode($invalid));
            }
        }
        foreach ([
            $target, $legacy, ['owner_id' => 98], ['tenant_id' => 8], ['node_id' => 'other'],
            ['board_id' => 'first'], ['board_id' => 'other:viral-remix'], ['reference_video_file_ids' => []],
            ['reference_video_file_ids' => [101, 102]],
        ] as $invalid) {
            $request->body = $invalid + $valid;
            if (!is_string($controller->$action())) {
                throw new \RuntimeException("Expected $action rejection for " . json_encode($invalid));
            }
        }
    }
    echo "Viral remix controller checks passed\n";
}
