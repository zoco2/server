<?php

declare(strict_types=1);

// php -d memory_limit=128M tests/minidrama/video-content-stream.php
namespace WpOrg\Requests {
    // 保留真实控制器、查询、Model Hub 客户端及 ThinkPHP 响应，仅替换网关 HTTP 传输。
    final class Requests
    {
        public const SIZE = 160 * 1024 * 1024 + 7;
        public const MARK = 32 * 1024 * 1024 - 2;
        public static string $path = '';
        public static string $mode = 'ok';

        public static function get(string $url, array $headers, array $options): Response
        {
            check($url === 'https://hub.test/v1/videos/vid_stream/content', 'unexpected gateway request');
            check($options['follow_redirects'] === false, 'gateway must not follow redirects');
            check(!empty($options['filename']) && $options['max_bytes'] > self::SIZE, 'expected file transport');
            self::$path = $options['filename'];
            $size = self::$mode === 'oversize' ? $options['max_bytes'] : self::SIZE;
            // 稀疏文件只写头部、原 32 MiB 边界及尾部，避免造数据时占用整段内存。
            $file = fopen(self::$path, 'wb');
            try {
                fwrite($file, "\0\0\0\x18ftyp");
                fseek($file, self::MARK);
                fwrite($file, 'seek');
                fseek($file, $size - 7);
                fwrite($file, 'trailer');
                if (self::$mode === 'empty') {
                    ftruncate($file, 0);
                    $size = 0;
                }
            } finally {
                fclose($file);
            }

            if (self::$mode === 'network') {
                throw new Exception('fixture transfer interrupted', 'curlerror');
            }
            $response = new Response();
            $response->status_code = self::$mode === 'partial' ? 206 : 200;
            $response->headers = new Response\Headers();
            $response->headers['Content-Type'] = self::$mode === 'html' ? 'text/html' : 'application/octet-stream';
            $response->headers['Content-Length'] = (string)($size + (int)(self::$mode === 'truncated'));
            if (self::$mode === 'wrong-range') {
                $response->headers['Content-Range'] = 'bytes 10-19/100';
            }
            return $response;
        }
    }
}

namespace {
    use app\api\controller\v1\MinidramaController;
    use app\common\service\minidrama\MiniDramaPlotStream;
    use app\common\service\minidrama\MiniDramaVideoPlayback;
    use think\App;
    use think\DbManager;
    use think\Response;
    use WpOrg\Requests\Requests as Gateway;

    function env($key, $default = null)
    {
        return match ($key) {
            'model_hub.api_key' => 'fixture',
            'model_hub.base_url' => 'https://hub.test',
            default => $default,
        };
    }

    function check(bool $passed, string $message): void
    {
        if (!$passed) {
            throw new LogicException($message);
        }
    }

    function checkBody(Response $response, int $size, string $digest, bool $temporary = true): void
    {
        check((int)$response->getHeader('Content-Length') === $size, 'incorrect Content-Length');
        $received = 0;
        $hash = hash_init('sha256');
        // 校验实际 send() 字节。不能用 ob_get_clean() 把整段视频重新装入内存。
        ob_start(static function (string $chunk) use (&$received, $hash): string {
            $received += strlen($chunk);
            hash_update($hash, $chunk);
            return '';
        }, 8192);
        try {
            $response->send();
        } finally {
            ob_end_flush();
        }
        check($received === $size && hash_final($hash) === $digest, 'incorrect response bytes');
        if ($temporary) {
            clearstatcache(true, Gateway::$path);
            check(!file_exists(Gateway::$path), 'temporary video leaked after send');
        }
    }

    $root = dirname(__DIR__, 2);
    $loader = require $root . '/vendor/autoload.php';
    $loader->setPsr4('app\\', $root . '/app');
    require_once $root . '/vendor/topthink/framework/src/helper.php';
    check(ini_set('memory_limit', '128M') !== false, 'cannot set memory limit');
    $app = new App($root);
    $db = new DbManager();
    $app->instance(DbManager::class, $db);
    $db->setConfig(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_',
    ]]]);
    $common = 'id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, delete_time INTEGER';
    $db->execute("CREATE TABLE la_minidrama_project ($common)");
    $db->execute("CREATE TABLE la_minidrama_shot ($common, project_id INTEGER)");
    $db->execute("CREATE TABLE la_minidrama_job ($common, project_id INTEGER, shot_id INTEGER, action TEXT, status TEXT)");
    $db->execute("CREATE TABLE la_minidrama_asset ($common, target_kind TEXT, target_id INTEGER, job_id INTEGER,
        media_kind TEXT, output_no INTEGER, gateway_resource_id TEXT)");
    $db->execute("INSERT INTO la_minidrama_project VALUES (1, 7, 8, NULL)");
    $db->execute("INSERT INTO la_minidrama_shot VALUES (2, 7, 8, NULL, 1)");
    $db->execute("INSERT INTO la_minidrama_job VALUES (3, 7, 8, NULL, 1, 2, 'shot_video', 'completed')");
    $db->execute("INSERT INTO la_minidrama_asset VALUES (4, 7, 8, NULL, 'shot', 2, 3, 'video', 1, 'vid_stream')");

    $fetch = static function (string $range = '', bool $download = false, int $user = 8) use ($app): Response {
        $request = new \app\Request();
        $request->tenantId = 7;
        $request->userId = $user;
        $request->userInfo = ['tenant_id' => 7, 'user_id' => $user];
        $request->setMethod('GET')->withHeader(['range' => $range]);
        $app->instance('request', $request);
        $controller = new MinidramaController($app);
        if ($download) {
            $url = MiniDramaVideoPlayback::url(7, 8, 1, 2, 3, 'vid_stream');
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $request->withGet($query + ['download' => '1']);
            return $controller->shotVideoPlayback();
        }
        $request->withGet(['project_id' => 1, 'shot_id' => 2, 'job_id' => 3]);
        return $controller->shotVideoContent();
    };

    check($fetch(user: 9)->getCode() === 404 && Gateway::$path === '', 'another user must not reach the gateway');
    $size = Gateway::SIZE;
    $cancelled = $fetch();
    check($cancelled->getCode() === 200 && is_file(Gateway::$path), 'missing file before send');
    unset($cancelled);
    clearstatcache(true, Gateway::$path);
    check(!file_exists(Gateway::$path), 'discarding an unsent response must release its temporary file');

    $full = $fetch();
    check($full->getCode() === 200 && $full->getHeader('Content-Type') === 'video/mp4'
        && $full->getHeader('Accept-Ranges') === 'bytes', 'full video headers');
    checkBody($full, $size, hash_file('sha256', Gateway::$path));

    foreach ([
        ['bytes=4-7', 4, 'ftyp'],
        ['bytes=' . Gateway::MARK . '-' . (Gateway::MARK + 3), Gateway::MARK, 'seek'],
        ['bytes=-7', $size - 7, 'trailer'],
        ['bytes=' . ($size - 3) . '-', $size - 3, 'ler'],
        ['bytes=' . ($size - 1) . '-' . ($size + 9), $size - 1, 'r'],
    ] as [$range, $start, $expected]) {
        $part = $fetch($range, $range === 'bytes=-7');
        $end = $start + strlen($expected) - 1;
        check($part->getCode() === 206 && $part->getHeader('Content-Range') === "bytes $start-$end/$size", $range);
        if ($range === 'bytes=-7') {
            check($part->getHeader('Content-Disposition') === 'attachment; filename="video-3.mp4"', 'download filename');
        }
        checkBody($part, strlen($expected), hash('sha256', $expected));
    }
    foreach (["bytes=$size-", 'bytes=9-2', 'bytes=-0'] as $range) {
        $invalid = $fetch($range);
        check($invalid->getCode() === 416 && $invalid->getHeader('Content-Range') === "bytes */$size", $range);
        checkBody($invalid, 0, hash('sha256', ''));
    }
    // 复用同一流式响应的剧情素材预览按路径读取，发送后仍须保留原片。
    $source = tmpfile();
    try {
        fwrite($source, 'preview');
        fflush($source);
        $path = stream_get_meta_data($source)['uri'];
        $preview = MiniDramaPlotStream::file($path, 'video/mp4', 'bytes=3-6', false);
        checkBody($preview, 4, hash('sha256', 'view'), temporary: false);
        check(file_get_contents($path) === 'preview', 'permanent media removed or altered');
    } finally {
        fclose($source);
    }

    foreach (['network', 'html', 'partial', 'truncated', 'oversize', 'empty', 'wrong-range'] as $mode) {
        Gateway::$mode = $mode;
        check($fetch()->getCode() === 502, "invalid gateway response accepted: $mode");
        clearstatcache(true, Gateway::$path);
        check(!file_exists(Gateway::$path), "temporary video leaked: $mode");
    }
    $peak = memory_get_peak_usage(true);
    check($peak < 32 * 1024 * 1024, 'unexpected whole-video buffering');
    printf("PASS 200/206/416/502, video %d bytes, PHP peak %d bytes\n", $size, $peak);
}
