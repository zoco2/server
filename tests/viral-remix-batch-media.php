<?php
declare(strict_types=1);

// No network, wallet or cloud services. FFmpeg/FFprobe decode and compose the actual fixtures.
namespace app\common\service {
    final class ConfigService {
        public static function getPlatform(...$args): array {
            return ['region' => 'test', 'domain' => 'https://test.example', 'bucket' => 'test',
                'private_access' => false, 'access_key' => 'fixture', 'secret_key' => 'fixture'];
        }
    }
    final class WorkspaceAssetService {
        public static function isVisible(...$args): bool { return true; }
    }
}
namespace app\common\service\storage {
    final class StorageConfigService {
        public static function getEffectiveConfig(int $id): array { return ['scope' => 'tenant', 'default' => 'fixture']; }
        public static function getStorageDomain(array $config): string { return 'https://test.example'; }
    }
    final class Driver {
        public static string $frame = '';
        public function setUploadFileByReal(string $file, string $name): void { self::$frame = file_get_contents($file); }
        public function upload(string $folder): bool { return true; }
    }
}
namespace app\common\service\model_hub {
    final class ModelHubVideoClient {
        public static array $files = [];
        public static int $reads = 0;
        public static function configured(): self { return new self(); }
        public static function isVideoId($id): bool { return isset(self::$files[$id]); }
        public function downloadForMerge($id, $target): void { self::$reads++; copy(self::$files[$id], $target); }
    }
    final class RemixStoryboardService {
        public static function videoUrl(array $file): string { return 'https://test.example/' . $file['uri']; }
    }
}
namespace app\common\service\open_platform {
    final class OpenSafeHttp {
        public static string $source;
        public static function download(string $url, string $path, ...$args): void { copy(self::$source, $path); }
    }
}
namespace app\common\service\mq {
    final class LightMqService {
        public function dispatchJob(...$args): void { throw new \RuntimeException('worker queue should be disabled in this test'); }
    }
}
namespace app\common\service\smart_edit {
    final class ImsClient {
        public static int $calls = 0;
        public function submit(array $timeline, ...$args): string {
            $clip = $timeline['VideoTracks'][0]['VideoTrackClips'][0];
            \check(str_ends_with($clip['MediaURL'], '?signed=1'), 'sign private media at dispatch time');
            return 'submitted-' . ++self::$calls;
        }
    }
    final class SmartEditBillingService {
        public static int $reserves = 0;
        public static function quote($pricing): int { return $pricing['expected_unit_points']; }
        public static function attempt(...$args): int { return 1; }
        public static function reserve(...$args): void { self::$reserves++; }
        public static function withCurrentTask($task, $callback): void { $callback($task); }
    }
}
namespace OSS {
    final class OssClient {
        public const OSS_CONTENT_TYPE = 'type', OSS_HEADERS = 'headers', OSS_OBJECT_ACL = 'acl', OSS_ACL_TYPE_PRIVATE = 'private', OSS_HTTP_GET = 'GET';
        public static string $out;
        public function setConnectTimeout(...$args): void {}
        public function setTimeout(...$args): void {}
        public function signUrl(string $bucket, string $key, ...$args): string { return 'https://test.example/' . $key . '?signed=1'; }
        public function multiuploadFile($bucket, $key, $path, $opts): void {
            \check($opts['headers']['acl'] === 'private', 'staged file must remain private');
            copy($path, self::$out);
        }
    }
}
namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\service\smart_edit\ImsClient;
    use app\common\service\model_hub\ModelHubVideoClient;
    use app\common\service\model_hub\RemixBatchMedia;
    use app\common\service\model_hub\RemixBatchRender;
    use app\common\service\open_platform\OpenSafeHttp;
    use app\common\service\smart_edit\SmartEditBillingService;
    use app\common\service\storage\Driver;
    use app\Request;
    use OSS\OssClient;
    use think\App;
    use think\DbManager;

    function check(bool $ok, string $label): void {
        if (!$ok) throw new RuntimeException($label);
    }
    function reject(callable $run): void {
        try { $run(); } catch (InvalidArgumentException) { return; }
        throw new RuntimeException('invalid combination accepted');
    }
    function run(array $args): string {
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open([$GLOBALS['ffmpeg'], '-loglevel', 'error', '-nostdin', '-y', ...$args],
            [['file', $null, 'r'], ['pipe', 'w'], STDERR], $pipes);
        $data = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($process) === 0, 'fixture failed');
        return $data;
    }
    function fixture(string $file, string $color, float $duration, int $hz): void {
        run(['-f', 'lavfi', '-i', "color=$color:s=160x90:r=25", ...($hz ? ['-f', 'lavfi', '-i', "sine=frequency=$hz"] : []),
            '-c:v', 'libx264', '-threads', '1', '-pix_fmt', 'yuv420p', '-t', (string)$duration, $file]);
    }
    function checkTone(float $at, int $hz): void {
        $pcm = unpack('v*', run(['-ss', (string)$at, '-i', OssClient::$out, '-t', '0.2', '-ac', '1',
            '-ar', '8000', '-map', '0:a:0', '-f', 's16le', 'pipe:1']));
        $crossings = 0;
        foreach ($pcm as $i => $point) if ($i > 1 && $pcm[$i - 1] >= 32768 && $point < 32768) $crossings++;
        check(abs(5 * $crossings - $hz) < 10, 'unexpected soundtrack at ' . $at);
    }
    $root = dirname(__DIR__);
    $vendor = $argv[1] ?? $root . '/vendor';
    $loader = require $vendor . '/autoload.php';
    $loader->setPsr4('app\\', $root . '/app');
    require_once $vendor . '/topthink/framework/src/helper.php';
    $app = new App($root);
    $app->config->set(['channels' => ['mns' => ['type' => 'File']]], 'log');
    $app->config->set(['endpoint' => '', 'remix_inline' => false], 'mns');
    \think\facade\Env::set(['mns' => ['remix_inline' => true], 'model_hub' => ['base_url' => 'http://127.0.0.1:18090']]);
    putenv('REMIX_WORKER_INLINE=1');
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
    $db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, tactics INTEGER, sn TEXT, delete_time INTEGER)');
    $db->execute("INSERT INTO la_tenant VALUES (7,0,'test',NULL)");
    $db->execute('CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, capability TEXT,
        status TEXT, result TEXT, reason TEXT, reserved_points INTEGER, charged_points INTEGER)');
    $db->execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source_id INTEGER, source INTEGER,
        type INTEGER, uri TEXT, name TEXT, cid INTEGER, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, upload_origin TEXT,
        create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_smart_edit_task (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, task_no TEXT UNIQUE,
        edit_type TEXT, title TEXT, batch_no TEXT, combo_index INTEGER, params_json TEXT, timeline_json TEXT, provider TEXT,
        region TEXT, provider_job_id TEXT, output_target TEXT, output_uri TEXT, cover_uri TEXT, storage_scope TEXT, storage_engine TEXT,
        storage_domain TEXT, input_duration INTEGER, status TEXT, next_poll_time INTEGER, error_code TEXT, error_message TEXT,
        create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_smart_edit_task_item (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, task_id INTEGER,
        item_type TEXT, sort INTEGER, source_uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, in_sec REAL,
        out_sec REAL, duration REAL, raw_meta TEXT, create_time INTEGER)');
    $db->execute("INSERT INTO la_tenant_file (id,tenant_id,source_id,source,type,uri,storage_engine,upload_origin)
        VALUES (1,7,17,1,20,'uploads/fixture.mp4','fixture','local')");
    $dir = sys_get_temp_dir() . '/remix-media-test-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $ffmpeg = getenv('MICRO_VIDEO_FFMPEG') ?: getenv('FFMPEG_BINARY') ?: '/usr/bin/ffmpeg';
    try {
        OpenSafeHttp::$source = "$dir/source.mp4";
        OssClient::$out = "$dir/output.mp4";
        fixture(OpenSafeHttp::$source, 'orange', 3, 440);
        foreach ([1 => 'red', 2 => 'green', 3 => 'blue'] as $n => $color) {
            $file = "$dir/$n.mp4";
            fixture($file, $color, 1, $n === 2 ? 0 : 880);
            ModelHubVideoClient::$files["vid_$n"] = $file;
            $db->name('model_hub_call')->insert(['id' => $n, 'tenant_id' => 7, 'user_id' => 17, 'capability' => 'video',
                'status' => 'settled', 'result' => json_encode(['board_id' => 'tool-viral-remix', 'node_id' => 'remix',
                    'video_status' => 'completed', 'infinite_canvas_video' => true, 'gateway_video_id' => "vid_$n"])]);
        }
        $parts = [['task_id' => 1, 'start' => 0, 'end' => 0.77], ['task_id' => 2, 'start' => 0.77, 'end' => 2.27],
            ['task_id' => 3, 'start' => 2.27, 'end' => 3]];
        $merge = static fn($mode, $captions, $id = 0, $style = []) => RemixBatchMedia::merge(7, 17, $parts, 1, $mode, '16:9', 5,
            'viral-remix:merge:12345678-1234-1234-1234-123456789ab' . $id, $captions, $style);
        $style = ['font'=>'KaiTi', 'font_size'=>48, 'y_percent'=>65,
            'options'=>['font_color'=>'#FFDA39', 'outline'=>3, 'outline_color'=>'#101020', 'bold'=>true]];
        reject(fn() => $merge('generated', false, 0, $style));
        reject(fn() => $merge('mute', true));
        reject(fn() => RemixBatchMedia::tail(7, 16, 1));
        reject(fn() => RemixBatchMedia::tail(8, 17, 1));
        $db->name('tenant_file')->where('id', 1)->update(['source_id' => 18]);
        reject(fn() => $merge('original', false));
        $db->name('tenant_file')->where('id', 1)->update(['source_id' => 17]);
        check(!ModelHubVideoClient::$reads, 'ownership before any downloads');
        $tail = RemixBatchMedia::tail(7, 17, 1);
        check($tail > 1 && getimagesizefromstring(Driver::$frame)[2] === IMAGETYPE_PNG, 'real tail saved');
        check(RemixBatchMedia::tail(7, 17, 1) === $tail && ModelHubVideoClient::$reads === 1, 'cached tail');
        $db->name('model_hub_call')->where('id', 1)->update(['status' => 'refunded']);
        reject(fn() => RemixBatchMedia::tail(7, 17, 1));
        reject(fn() => $merge('original', true));
        $db->name('model_hub_call')->where('id', 1)->update(['status' => 'settled']);
        $edit = $merge('original', true);
        check($edit['status'] === 'processing' && $edit['subtitle_mode'] === 'AI_ASR' && $edit['audio_mode'] === 'original', 'one full-track ASR submission');
        $timeline = json_decode($db->name('smart_edit_task')->where('id', $edit['id'])->value('timeline_json'), true);
        check(count($timeline['VideoTracks'][0]['VideoTrackClips']) === 1
            && $timeline['VideoTracks'][0]['VideoTrackClips'][0]['Effects'][0]['Type'] === 'AI_ASR', 'uninterrupted ASR timeline');
        foreach ([0.1, 0.67, 1.25, 2.17, 2.7] as $at) checkTone($at, 440);
        $pixel = run(['-ss', '0.86', '-i', OssClient::$out, '-vframes', '1', '-vf', 'scale=1:1', '-pix_fmt', 'rgb24', '-f', 'rawvideo', 'pipe:1']);
        check(ord($pixel[1]) > 100 && ord($pixel[0]) < 50, 'first cut retimed to original frame');
        check($merge('original', true)['id'] === $edit['id'] && SmartEditBillingService::$reserves === 1
            && ImsClient::$calls === 1 && ModelHubVideoClient::$reads === 4, 'replay without repeat charge/render');
        reject(fn() => $merge('generated', true));
        reject(fn() => $merge('original', true, 0, $style));
        $custom = $merge('original', true, 4, $style);
        $timeline = json_decode($db->name('smart_edit_task')->where('id', $custom['id'])->value('timeline_json'), true);
        $effect = $timeline['VideoTracks'][0]['VideoTrackClips'][0]['Effects'][0];
        check($effect['Type'] === 'AI_ASR' && $effect['Font'] === 'KaiTi' && $effect['Y'] === 0.65
            && $effect['FontColor'] === '#FFDA39' && $effect['Outline'] === 3 && $effect['OutlineColour'] === '#101020'
            && $effect['FontFace']['Bold'] && $effect['FontSize'] === 48, 'custom ASR effect on 1080p timeline');
        check($merge('original', true, 4, $style)['id'] === $custom['id'], 'styled merge replay');
        reject(fn() => $merge('original', true, 4, ['font_size'=>49]+$style));
        check($merge('generated', false, 1)['audio_mode'] === 'generated', 'generated mode');
        checkTone(0.3, 880);
        checkTone(2.3, 880);
        check($merge('mute', false, 2)['audio_mode'] === 'mute', 'muted');
        fixture(OpenSafeHttp::$source, 'orange', 3, 0);
        $silent = $merge('original', true, 3, $style);
        check($silent['audio_mode'] === 'mute' && $silent['audio_note'] && !$silent['subtitle_mode'], 'silent source fallback');
        $ranges = [];
        mkdir("$dir/long", 0700);
        try {
            $start = 0.0;
            for ($i = 0; $i < 20; $i++) {
                copy(ModelHubVideoClient::$files['vid_' . (1 + $i % 3)], "$dir/long/$i");
                $end = $start + 3.129 + $i * 0.005;
                $ranges[] = compact('start', 'end');
                $start = $end;
            }
            check(RemixBatchRender::render("$dir/long", $ranges, 'mute', '9:16')['audio_mode'] === 'mute',
                'twenty fractional cuts maintain frame alignment over one minute');
        } finally {
            foreach (glob($dir . '/long/*') as $file) @unlink($file);
            @rmdir($dir . '/long');
        }
        echo "Remix batch tail, ownership, timeline alignment, soundtrack, captions, silence and replay passed.\n";
    } finally {
        foreach (glob($dir . '/*') as $file) @unlink($file);
        @rmdir($dir);
    }
}
