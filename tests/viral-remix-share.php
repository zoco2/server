<?php

declare(strict_types=1);

// php tests/viral-remix-share.php — no queue, wallet, database or outbound requests.
namespace app\common\service\power {
    final class MarketGenericImageAppRuntimeService
    {
        public static array $calls = [];
        public static string $error = '';
        public static function platformShareVideo(string $url): string
        {
            self::$calls[] = $url;
            if (self::$error !== '') throw new \RuntimeException(self::$error);
            return 'https://media.example/clip.mp4';
        }
    }
}

namespace app\common\service\open_platform {
    final class OpenSafeHttp
    {
        public static string $path;
        public static string $bytes = "\x00\x00\x00\x18ftypisom\x00\x00\x00\x00isomavc1";
        public static function download(string $url, string $path, int $max, int $timeout): void
        {
            self::$path = $path;
            if ($url !== 'https://media.example/clip.mp4' || $max !== 104857600) {
                throw new \RuntimeException('Unexpected download');
            }
            if (self::$bytes === '') throw new \RuntimeException('private download details');
            file_put_contents($path, self::$bytes);
        }
    }
}

namespace app\common\service {
    final class SubmitLockService
    {
        public static bool $busy = false;
        public static function tryAcquire(string $name, int $tenant, int $user): ?string
        {
            if ($tenant !== 7 || $user !== 99 || self::$busy) return null;
            self::$busy = true;
            return $name;
        }
        public static function release(string $lock): void { self::$busy = false; }
    }
}

namespace app\api\controller {
    use app\common\service\open_platform\OpenSafeHttp as Media;
    use app\common\service\power\MarketGenericImageAppRuntimeService as Parser;
    use app\common\service\SubmitLockService as Lock;

    class BaseApiController
    {
        protected int $userId = 99;
        protected array $userInfo = ['tenant_id' => 7];
        public function __construct(protected object $request) {}
        public function fail(string $message): string { return $message; }
    }

    require dirname(__DIR__) . '/vendor/autoload.php';
    function checkShare(bool $ok, string $case): void
    {
        if (!$ok) throw new \RuntimeException($case);
    }
    $request = new class {
        public int $tenantId = 7;
        public bool $write = true;
        public array $body;
        public function param(string $key): mixed { return $this->body[$key] ?? null; }
        public function post(bool $filter): array { return $this->body; }
        public function isPost(): bool { return $this->write; }
    };
    $controller = new ViralRemixController($request);
    $data = ['tenant_id' => 7, 'owner_id' => 99, 'url' => 'https://v.douyin.com/abc/'];
    foreach (['', null, [], 'https://127.0.0.1/a', 'https://douyin.com.example.org/v',
        'https://evil@douyin.com/a', 'https://v.douyin.com:8888/v', 'https://xhslink.com/',
        'file:///clip.mp4', 'https://v.douyin.com/' . str_repeat('x', 2048)] as $invalid) {
        $request->body = ['url' => $invalid] + $data;
        checkShare(is_string($controller->importShare()), 'invalid URL');
    }
    foreach ([['owner_id' => 98], ['tenant_id' => 8], ['board_id' => 'x'], ['node_id' => 'x']] as $wrong) {
        $request->body = $wrong + $data;
        checkShare(is_string($controller->importShare()), 'scope');
    }
    $request->body = $data;
    $request->write = false;
    checkShare(is_string($controller->importShare()), 'POST only');
    $request->write = true;
    Lock::$busy = true;
    checkShare(is_string($controller->importShare()) && Parser::$calls === [], 'reject before parsing');
    Lock::$busy = false;
    foreach ([$data['url'], 'https://v.kuaishou.com/a', 'https://xhslink.com/a?a=b'] as $url) {
        $request->body['url'] = $url;
        $response = $controller->importShare();
        checkShare($response instanceof \think\Response && !Lock::$busy, 'stream response');
        checkShare($response->getHeader('Content-Type') === 'video/mp4'
            && $response->getHeader('Content-Length') === (string)strlen(Media::$bytes)
            && $response->getHeader('Cache-Control') === 'private, no-store', 'safe headers');
        ob_start();
        $response->send();
        checkShare(ob_get_clean() === Media::$bytes && !is_file(Media::$path), 'MP4 data and cleanup');
        checkShare(Parser::$calls === [$url], 'single call');
        Parser::$calls = [];
    }
    foreach (['<html>not a video</html>', '', 'not used'] as $bytes) {
        Media::$bytes = $bytes;
        Parser::$error = $bytes === 'not used' ? 'private upstream details' : '';
        $error = $controller->importShare();
        checkShare(is_string($error) && !str_contains($error, 'private'), 'sanitized failure');
        checkShare(!Lock::$busy && !is_file(Media::$path), 'cleanup on failure');
    }
    Parser::$error = '未配置平台分享解析服务';
    checkShare(str_contains($controller->importShare(), '平台尚未配置'), 'operator configuration message');
    echo "Remix share import checks passed\n";
}
