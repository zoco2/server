<?php

declare(strict_types=1);

namespace app\common\service {
    final class ConfigService
    {
        public static function getPlatform(...$args): array
        {
            return ['region' => 'test', 'domain' => 'https://storage.test', 'bucket' => 'test',
                'private_access' => false, 'access_key' => 'test', 'secret_key' => 'test'];
        }
    }
}

namespace OSS {
    final class OssClient
    {
        public const OSS_HEADERS = 'headers';
        public const OSS_OBJECT_ACL = 'x-oss-object-acl';
        public const OSS_ACL_TYPE_PRIVATE = 'private';
        public const OSS_CONTENT_TYPE = 'Content-Type';
        public const OSS_HTTP_GET = 'GET';
        public static array $objects = [];
        public static int $reads = 0;
        public static bool $fail = false;
        public static bool $race = false;
        public static bool $badUrl = false;
        public function setConnectTimeout(int $seconds): void {}
        public function setTimeout(int $seconds): void {}
        public function doesObjectExist(string $bucket, string $key): bool
        {
            ++self::$reads;
            return isset(self::$objects[$key]);
        }
        public function uploadFile(string $bucket, string $key, string $file, array $options): void
        {
            if (self::$fail) {
                throw new \RuntimeException('internal storage diagnostic');
            }
            self::$objects[$key] = ['data' => file_get_contents($file), 'options' => $options];
            if (self::$race) {
                throw new \RuntimeException('already exists');
            }
        }
        public function signUrl(string $bucket, string $key, int $ttl, string $method): string
        {
            return self::$badUrl ? 'https://other.test/' . $key : 'https://storage.test/' . $key . '?ttl=' . $ttl;
        }
    }
}

namespace WpOrg\Requests {
    final class Requests
    {
        public static string $video = '';
        public static array $paths = [];
        public static array $calls = [];
        public static function get(string $url, array $headers, array $options): Response
        {
            self::$calls[] = [$url, $options['follow_redirects'], $options['max_bytes']];
            self::$paths[] = $options['filename'];
            file_put_contents($options['filename'], self::$video);
            $response = new Response();
            $response->status_code = 200;
            $response->headers = new Response\Headers();
            $response->headers['Content-Type'] = 'video/webm';
            return $response;
        }
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\service\minidrama\MiniDramaTailFrame;
    use app\Request;
    use OSS\OssClient;
    use think\App;
    use think\DbManager;
    use think\facade\Env;
    use WpOrg\Requests\Requests;

    $root = dirname(__DIR__, 2);
    $vendor = $argv[1] ?? $root . '/vendor';
    $loader = require $vendor . '/autoload.php';
    $loader->setPsr4('app\\', $root . '/app');
    require_once $vendor . '/topthink/framework/src/helper.php';

    function check(bool $value, string $message): void
    {
        if (!$value) {
            throw new RuntimeException($message);
        }
    }

    function reject(callable $run, string $label): void
    {
        try {
            $run();
        } catch (RuntimeException | InvalidArgumentException $e) {
            check(!str_contains($e->getMessage(), 'diagnostic'), '不暴露存储错误详情');
            return;
        }
        throw new RuntimeException($label);
    }

    // 仅使用测试生成的纯色帧。输入和输出都保留实际时间戳，验证可变结尾，不用网络媒体。
    function fixture(array $colors): string
    {
        $target = tempnam(sys_get_temp_dir(), 'tail-fixture-');
        try {
            $process = proc_open([
                getenv('FFMPEG_BINARY') ?: '/usr/bin/ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
                '-f', 'image2pipe', '-vcodec', 'mjpeg', '-r', '10', '-i', 'pipe:0',
                '-c:v', 'libvpx', '-pix_fmt', 'yuv420p', '-threads', '1', '-f', 'webm', $target,
            ], [['pipe', 'r'], ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w'], STDERR], $pipes);
            check(is_resource($process), '请设置 FFMPEG_BINARY');
            $image = imagecreatetruecolor(96, 64);
            foreach ($colors as [$rgb, $count]) {
                imagefill($image, 0, 0, $rgb);
                ob_start();
                imagejpeg($image, null, 92);
                $bytes = ob_get_clean();
                for ($i = 0; $i < $count; ++$i) {
                    fwrite($pipes[0], $bytes);
                }
            }
            fclose($pipes[0]);
            check(proc_close($process) === 0, '无法创建测试短片');
            return file_get_contents($target);
        } finally {
            @unlink($target);
        }
    }

    $app = new App($root);
    $db = new DbManager();
    $app->instance(DbManager::class, $db);
    $db->setConfig(['default' => 'test', 'connections' => ['test' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_strict' => true,
    ]]]);
    $request = new Request();
    $app->instance('request', $request);
    $request->source = AdminTerminalEnum::USER;
    $request->tenantId = 7;
    $request->userId = 17;
    Env::set(['model_hub' => ['base_url' => 'https://hub.test', 'api_key' => 'fixture']]);
    $db->execute('CREATE TABLE la_minidrama_project (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_minidrama_shot (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, project_id INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_minidrama_job (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, project_id INTEGER,
        shot_id INTEGER, action TEXT, status TEXT, model_hub_call_id INTEGER)');
    $db->execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, target_kind TEXT,
        target_id INTEGER, media_kind TEXT, output_no INTEGER, job_id INTEGER, gateway_resource_id TEXT, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, capability TEXT,
        status TEXT, result TEXT)');
    $db->execute('INSERT INTO la_minidrama_project VALUES (1,7,17,NULL)');
    $db->execute('INSERT INTO la_minidrama_shot VALUES (2,7,17,1,NULL)');
    $db->execute("INSERT INTO la_minidrama_job VALUES (3,7,17,1,2,'shot_video','completed',4)");
    $db->execute("INSERT INTO la_model_hub_call VALUES (4,7,17,'video','settled','{}')");
    $db->execute("INSERT INTO la_minidrama_asset VALUES (5,7,17,'shot',2,'video',1,3,'',NULL)");
    $selectSource = static function (string $resource) use ($db): void {
        $db->name('minidrama_asset')->where('id', 5)->update(['gateway_resource_id' => $resource]);
        $db->name('model_hub_call')->where('id', 4)->update(['result' => json_encode([
            'minidrama_shot_video' => true, 'gateway_video_id' => $resource,
        ], JSON_THROW_ON_ERROR)]);
    };
    $selectSource('vid_previous');
    $url = static fn() => MiniDramaTailFrame::url(17, 1, 2, 3);
    foreach ([[18, 1, 2, 3], [17, 9, 2, 3], [17, 1, 9, 3], [17, 1, 2, 9]] as $args) {
        reject(fn() => MiniDramaTailFrame::url(...$args), '拒绝无权任务');
    }
    $request->tenantId = 8;
    reject($url, '拒绝其他租户');
    $request->tenantId = 7;
    foreach ([
        ['minidrama_project', 'delete_time', 1], ['minidrama_shot', 'delete_time', 1],
        ['minidrama_job', 'status', 'in_progress'], ['minidrama_job', 'action', 'role_image'],
        ['model_hub_call', 'status', 'running'], ['model_hub_call', 'user_id', 18],
        ['model_hub_call', 'tenant_id', 8], ['minidrama_asset', 'delete_time', 1],
        ['minidrama_asset', 'target_id', 9], ['minidrama_asset', 'gateway_resource_id', 'vid_other'],
    ] as [$table, $field, $value]) {
        $original = $db->name($table)->value($field);
        $db->name($table)->where('id', '>', 0)->update([$field => $value]);
        reject($url, '拒绝无效来源 ' . $table . '.' . $field);
        $db->name($table)->where('id', '>', 0)->update([$field => $original]);
    }
    $selectSource('https://example.test/video');
    reject($url, '不接受任意地址');
    check(!Requests::$calls && !OssClient::$reads, '不合法来源在访问存储和网关前拒绝');
    $selectSource('vid_previous');
    Requests::$video = fixture([[0xdc0000, 19], [0x00b400, 1]]);
    $first = $url();
    check(str_starts_with($first, 'https://storage.test/smart-edit-generated/minidrama-tail/')
        && str_ends_with($first, '?ttl=3600'), '只签发一小时');
    $stored = array_values(OssClient::$objects)[0];
    $image = imagecreatefromstring($stored['data']);
    $pixel = imagecolorat($image, 32, 32);
    check((($pixel >> 8) & 255) > 140 && ($pixel >> 16) < 30, '应提取最后的绿色单帧，而非红色起始帧');
    check($stored['options']['headers']['x-oss-object-acl'] === 'private'
        && $stored['options']['headers']['x-oss-forbid-overwrite'] === 'true', '私有只写一次');
    check($url() === $first && Requests::$calls === [['https://hub.test/v1/videos/vid_previous/content', false, 268435457]],
        '再次提交命中同一缓存，不重新下载视频，下载时禁止重定向');
    OssClient::$badUrl = true;
    reject($url, '不可返回错误来源或未签名地址');
    OssClient::$badUrl = false;
    $db->name('model_hub_call')->where('id', 4)->update(['status' => 'refunded']);
    reject($url, '已缓存仍需每次检查结算状态');
    $db->name('model_hub_call')->where('id', 4)->update(['status' => 'settled']);

    foreach ([0x000000, 0xffffff] as $color) {
        $selectSource('vid_fade_' . $color);
        Requests::$video = fixture([[0xd00000, 10], [0x0000ce, 8], [$color, 2]]);
        $next = $url();
        $image = imagecreatefromstring(array_values(OssClient::$objects)[count(OssClient::$objects) - 1]['data']);
        $pixel = imagecolorat($image, 32, 32);
        check($next !== $first && ($pixel & 255) > 150 && ($pixel >> 16) < 30,
            '末尾黑场或过曝时优先选择临近的蓝色帧，资源变化使用不同缓存');
        $selectSource('vid_blank_' . $color);
        Requests::$video = fixture([[$color, 12]]);
        reject($url, '黑屏或过曝的整段视频不作为衔接画面');
    }
    $selectSource('vid_broken');
    foreach (['', '#EXTM3U', "\x1a\x45\xdf\xa3invalid"] as $invalid) {
        Requests::$video = $invalid;
        reject($url, '拒绝空视频、播放列表及损坏的容器');
    }
    check(count(OssClient::$objects) === 3, '无效来源不产生缓存对象');
    $selectSource('vid_storage');
    Requests::$video = fixture([[0xe08222, 12]]);
    OssClient::$fail = true;
    reject($url, '上传不可用时不签发空地址');
    OssClient::$fail = false;
    OssClient::$race = true;
    check($url() !== $first && count(OssClient::$objects) === 4, '并发已保存时使用同一键上的对象');
    foreach (Requests::$paths as $path) {
        check(!file_exists($path) && !is_dir(dirname($path)), '成功和失败都清理下载文件、尾帧和私有临时目录');
    }
    echo "MiniDrama tail frame ownership, last-frame selection, quality, private storage, reuse and cleanup passed.\n";
}
