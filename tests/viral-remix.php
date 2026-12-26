<?php

declare(strict_types=1);

// php tests/viral-remix.php — exercise the real controller without a database or a paid call.
namespace app\common\service\model_hub {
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

        public static function describe(array $call): array { return $call; }
    }
}

namespace think\facade {
    final class Db
    {
        public static function name(string $table): self { return new self(); }
        public function where(...$conditions): self { return $this; }
        public function value(string $column): ?string { return null; }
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
    $request = new class {
        public int $tenantId = 7;
        public array $body;
        public function param(string $key): mixed { return $this->body[$key] ?? null; }
        public function isPost(): bool { return true; }
        public function post(bool $filter): array { return $this->body; }
    };
    $controller = new InfiniteCanvasController($request);
    $target = ['board_id' => 'tool-viral-remix', 'node_id' => 'remix'];
    $valid = $target + ['owner_id' => 99, 'tenant_id' => 7, 'reference_video_file_ids' => [101]];
    foreach (['videoQuote', 'videoSubmit'] as $action) {
        $request->body = $valid;
        if ($controller->$action() !== [99, $target, $valid]) {
            throw new \RuntimeException("Unexpected $action target");
        }
        $legacy = ['board_id' => 'tool:viral-remix'] + $target;
        $request->body = $legacy + $valid;
        if ($controller->$action() !== [99, $legacy, $request->body]) {
            throw new \RuntimeException("Unexpected legacy $action target");
        }
        $frames = $target + [
            'owner_id' => 99, 'tenant_id' => 7, 'model' => 'wan3.0-video', 'seconds' => 30,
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
            ['owner_id' => 98], ['tenant_id' => 8], ['node_id' => 'other'],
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
