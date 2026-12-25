<?php

declare(strict_types=1);

namespace app\common\service\point {
    final class PointService {
        public static int $holds = 0;
        public static int $settled = 0;
        public static bool $insufficient = false;
        public static function reserveBusinessAmountsInCurrentTransaction(...$args): void {
            if (self::$insufficient) {
                throw new \RuntimeException('算力不足，请充值');
            }
            ++self::$holds;
        }
        public static function settleReservedBusinessAmountsInCurrentTransaction(...$args): void { ++self::$settled; }
        public static function releaseReservedBusinessAmountsInCurrentTransaction(...$args): void {}
    }
}

namespace WpOrg\Requests {
    use app\common\service\minidrama\MiniDramaVoiceGeneration as Voice;

    final class Requests {
        public static bool $images = false;
        public static bool $bill = false;
        public static bool $interruptBilling = true;
        public static array $sent = [];
        public static function get($url, ...$rest): Response {
            $response = new Response();
            $response->status_code = 200;
            if ($url === 'https://hub.test/v1/billing/catalog') {
                $response->body = json_encode([
                    'models' => [['id' => Voice::HUB_MODEL, 'providers' => [[
                        'id' => 'ark', 'capabilities' => ['audio_generation'],
                        'model_metadata' => ['audio_generation' => ['features' => ['reference_image' => self::$images]]],
                    ]]]],
                    'skus' => [['id' => 'audio-sku', 'version' => 1, 'model' => Voice::HUB_MODEL,
                        'enabled' => true, 'variant' => '', 'capability' => 'audio_generation',
                        'rates' => [['metric' => 'requests', 'price_nano' => '25000000']]]],
                ]);
            } elseif ($url === 'https://hub.test/v1/billing/charges/req_audition') {
                if (self::$interruptBilling) {
                    self::$interruptBilling = false;
                    throw new \RuntimeException('模拟已提交后对账异常');
                }
                $response->body = json_encode(['request_id' => 'req_audition', 'id' => 'req_audition',
                    'status' => self::$bill ? 'settled' : 'pending', 'charged_amount_nano' => '25000000']);
            } else {
                throw new \LogicException('非预期 GET');
            }
            return $response;
        }
        public static function post($url, $headers, $body, $options): Response {
            if ($url !== 'https://hub.test/v1/audio/generations' || $headers['X-Model-Hub-Provider'] !== 'ark') {
                throw new \LogicException('非预期 POST');
            }
            self::$sent[] = json_decode($body, true);
            $response = new Response();
            $response->status_code = 200;
            $response->headers['x-request-id'] = 'req_audition';
            $response->body = json_encode(['model' => Voice::HUB_MODEL, 'output_format' => 'wav',
                'content' => ['audios' => [['url' => 'https://test.invalid/audition.wav']]]]);
            return $response;
        }
    }
}

namespace {
    function env($key, $default = null) {
        return ['model_hub.api_key' => 'fixture', 'model_hub.base_url' => 'https://hub.test'][$key] ?? $default;
    }
}

// 独立进程内重放 V1 试音。使用真实 ThinkPHP 作用域和 SQLite，替换外部网络和媒体存储。
namespace app\common\service\smart_edit {
    final class SmartEditVoiceConfigService {
        public static bool $ready = true;
        public static function requirePlatform(): array {
            if (!self::$ready) throw new \Exception('unavailable');
            return ['api_key' => 'isolated-test'];
        }
    }
}

namespace app\common\service\app\aigc_micro_video {
    use app\common\enum\FileEnum;
    use app\common\model\file\TenantFile;

    final class MicroVideoMedia {
        public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        public static function cloudReadUrl(string $uri, array $storage, int $tenant): string {
            if ($uri !== 'uploads/own.png' || $storage['storage_engine'] !== 'aliyun'
                || $storage['storage_domain'] !== 'https://test.invalid' || $tenant !== 7) throw new \LogicException();
            return 'https://test.invalid/approved.png';
        }
        public static int $writes = 0;
        public static function persistRoleAudition(int $tenant, int $user, string $wav): array {
            ++self::$writes;
            $duration = unpack('V', $wav, 50)[1] / 16000;
            $uri = 'uploads/aigc_music/' . bin2hex(random_bytes(6)) . '.wav';
            TenantFile::create(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user,
                'type' => FileEnum::FILE_TYPE, 'name' => basename($uri), 'uri' => $uri,
                'storage_engine' => 'local', 'storage_scope' => 'platform', 'storage_domain' => '']);
            return ['uri' => $uri, 'duration' => $duration, 'audio_sha256' => hash('sha256', $wav)];
        }
    }
}

namespace app\common\service\app\aigc_music {
    final class AigcMusicAssetService {
        public static array $writes = [];
        public static function persistGeneratedAudio(string $url, int $tenantId, int $userId): array {
            self::$writes[] = [$url, $tenantId, $userId];
            return ['stored' => true, 'uri' => 'uploads/test.wav', 'duration' => 99];
        }
    }
}

namespace app\common\service\open_platform {
    use app\common\service\app\aigc_micro_video\MicroVideoMedia;
    final class OpenSafeHttp {
        public static bool $ready = false;
        public static function get(string $url, int $limit, int $timeout): array {
            if ($url === 'https://test.invalid/audition.wav') {
                return ['status' => self::$ready ? 200 : 503, 'body' => \app\common\service\minidrama\Transport::wav()];
            }
            if ($url !== 'https://test.invalid/approved.png') throw new \LogicException();
            return ['status' => 200, 'body' => base64_decode(MicroVideoMedia::PNG)];
        }
    }
}

namespace app\common\service\minidrama {
    function public_path(string $path = ''): string {
        return Transport::$root . '/' . $path;
    }
    final class MiniDramaRoleImages {
        public static function hasArchivedImageSource($asset): bool { return $asset['id'] === 52; }
        public static function imageUrl($asset, int $ttl): string { return 'https://test.invalid/approved.png'; }
    }

    final class Transport {
        public static string $root;
        public static int $calls = 0;
        public static string $mode = 'ok';
        public static array $payload = [];
        public static ?string $sample = null;
        public static function wav(int $frames = 33920): string {
            $body = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
                . 'JUNK' . pack('V', 1) . "X\0"
                . 'data' . pack('V', $frames * 2) . str_repeat("\x01\0", $frames);
            return 'RIFF' . pack('V', strlen($body)) . $body;
        }
        public array $options = [];
    }
    function curl_init(string $url): Transport { return new Transport(); }
    function curl_setopt_array(Transport $stream, array $options): bool { $stream->options = $options; return true; }
    function curl_getinfo(Transport $stream, int $option): int { return 200; }
    function curl_exec(Transport $stream): bool {
        ++Transport::$calls;
        Transport::$payload = json_decode($stream->options[CURLOPT_POSTFIELDS], true);
        if (Transport::$mode === 'timeout') return false;
        $stream->options[CURLOPT_WRITEFUNCTION]($stream, json_encode([
            'audio' => base64_encode(Transport::$sample ?? Transport::wav()),
            'subtitle' => ['text' => Transport::$mode === 'mismatch' ? '额外台词' : '你好。'],
            'duration' => 4.24,
        ]));
        return true;
    }
}

namespace {
    use app\common\enum\AdminTerminalEnum;
    use app\common\enum\FileEnum;
    use app\common\service\app\aigc_micro_video\MicroVideoMedia;
    use app\common\service\app\aigc_music\AigcMusicAssetService;
    use app\common\service\minidrama\MiniDramaLibrary;
    use app\common\service\minidrama\MiniDramaReferenceMaterials;
    use app\common\service\minidrama\MiniDramaVoiceGeneration as Voice;
    use app\common\service\minidrama\Transport;
    use app\common\service\smart_edit\SmartEditVoiceConfigService;
    use WpOrg\Requests\Requests;
    use app\common\service\point\PointService;
    use app\common\service\open_platform\OpenSafeHttp;
    use think\App;
    use think\DbManager;
    use think\Request;

    function verify(bool $ok, string $action): void {
        if (!$ok) throw new LogicException($action);
    }
    function reject(callable $action, string $reason): void {
        try {
            $action();
        } catch (InvalidArgumentException | RuntimeException $error) {
            verify(str_contains($error->getMessage(), $reason), $error->getMessage());
            return;
        }
        throw new LogicException('应当拒绝：' . $reason);
    }
    $root = dirname(__DIR__, 2);
    $vendor = $argv[1] ?? $root . '/vendor';
    $loader = require $vendor . '/autoload.php';
    $loader->setPsr4('app\\', $root . '/app');
    require_once $vendor . '/topthink/framework/src/helper.php';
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

    $tmp = Transport::$root = sys_get_temp_dir() . '/v1-voice-' . bin2hex(random_bytes(8));
    mkdir($tmp . '/uploads', 0700, true);
    register_shutdown_function(static function () use ($tmp): void {
        foreach (['uploads/own.png', 'uploads/link.png', 'outside.png'] as $name) {
            if (is_link($tmp . '/' . $name) || is_file($tmp . '/' . $name)) unlink($tmp . '/' . $name);
        }
        rmdir($tmp . '/uploads');
        rmdir($tmp);
    });
    file_put_contents($tmp . '/uploads/own.png', base64_decode(MicroVideoMedia::PNG));
    $db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
    $db->name('tenant')->insertAll([['id' => 7, 'sn' => 'test', 'tactics' => 0], ['id' => 8, 'sn' => 'other', 'tactics' => 0]]);
    $db->execute('CREATE TABLE la_tenant_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT)');
    $db->name('tenant_config')->insert(['tenant_id' => 7, 'type' => 'aigc_micro_video', 'name' => 'seed_audio_trial',
        'value' => json_encode(['enabled' => true, 'user_ids' => [17]])]);
    $db->execute('CREATE TABLE la_minidrama_role (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, name TEXT,
        description TEXT, cover_asset_id INTEGER, create_time INTEGER, update_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_minidrama_asset (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        target_kind TEXT, target_id INTEGER, file_id INTEGER, job_id INTEGER, create_time INTEGER,
        update_time INTEGER, delete_time INTEGER)');
    $db->execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source_id INTEGER, source INTEGER,
        type INTEGER, uri TEXT, name TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
    $db->name('tenant_file')->insert(['tenant_id' => 7, 'source_id' => 17, 'source' => FileEnum::SOURCE_USER,
        'type' => FileEnum::IMAGE_TYPE, 'uri' => 'uploads/own.png', 'id' => 11, 'storage_engine' => 'local',
        'storage_scope' => 'platform', 'storage_domain' => '']);
    function upgrade(DbManager $db, string $suffix): void {
        global $root;
        $migration = '20261221_minidrama_' . $suffix . '.sql';
        $sql = file_get_contents($root . '/upgrade/' . $migration);
        verify($sql === file_get_contents($root . '/public/upgrade/' . $migration), '两个升级目录内容一致');
        $sql = preg_replace(["/ COMMENT '[^']*'/", '/,\n  KEY [^\n]*/', '/ ENGINE=.*/',
            '/bigint unsigned NOT NULL AUTO_INCREMENT/', '/  PRIMARY KEY \(`id`\),\n/', '/ UNIQUE KEY [^ ]+ /', '/decimal\\(10,4\\) unsigned/'],
            ['', '', '', 'INTEGER PRIMARY KEY AUTOINCREMENT', '', ' UNIQUE ', 'NUMERIC'], $sql);
        $db->execute($sql);
        $db->execute($sql);
        $db->connect()->getSchemaInfo('la_minidrama_' . $suffix, true);
    }
    verify(Voice::config(18) === ['enabled' => false], '普通用户不进入试用');
    reject(fn() => Voice::submit(18, []), '未开放');
    upgrade($db, 'role_voice');
    reject(fn() => Voice::config(17), '尚未就绪');
    upgrade($db, 'voice_generation');
    SmartEditVoiceConfigService::$ready = false;
    reject(fn() => Voice::config(17), '尚未就绪');
    SmartEditVoiceConfigService::$ready = true;
    verify(Voice::config(17)['user_charge_points'] === 0, '白名单试用');
    foreach ([21 => 17, 22 => 18, 23 => 0, 24 => 17] as $role => $owner) {
        $db->name('minidrama_role')->insert(['id' => $role, 'name' => '角色', 'tenant_id' => 7, 'user_id' => $owner,
            'cover_asset_id' => $role === 24 ? 52 : 51]);
    }
    foreach ([51 => 21, 52 => 24] as $asset => $role) {
        $db->name('minidrama_asset')->insert(['id' => $asset, 'target_id' => $role, 'target_kind' => 'role',
            'file_id' => $asset === 51 ? 11 : 0, 'tenant_id' => 7, 'user_id' => 17]);
    }
    $input = ['role_id' => 21, 'asset_id' => 51, 'request_id' => 'test01', 'direction' => '自然',
        'text' => '你好', 'duration' => 4, 'expected_points' => 0, 'image' => ['uri' => 'https://test.invalid/not-allowed']];
    reject(fn() => Voice::submit(17, ['role_id' => 22] + $input), '人物不存在');
    reject(fn() => Voice::submit(17, ['role_id' => 23] + $input), '人物不存在');
    reject(fn() => Voice::submit(17, ['expected_points' => 1] + $input), '报价无效');
    reject(fn() => Voice::submit(17, ['text' => str_repeat('a', 81)] + $input), '试音台词');
    reject(fn() => Voice::submit(17, ['text' => '，，！'] + $input), '试音台词');
    reject(fn() => Voice::submit(17, ['asset_id' => 52] + $input), '形象已有更新');
    verify(Transport::$calls === 0, '非法请求不发起生成');
    $first = Voice::submit(17, $input);
    verify($first['status'] === 'success', json_encode($first, JSON_UNESCAPED_UNICODE));
    $voice = $first['result']['voice'];
    verify($voice['duration'] === 4.24 && $voice['kind'] === 'audio' && $voice['id'] > 0, '返回真实音频文件');
    verify(str_contains(Transport::$payload['text_prompt'], '自然') && str_contains(Transport::$payload['text_prompt'], '你好'),
        '使用服务端声音模板');
    verify($db->name('minidrama_role_voice')->count() === 0, '不自动覆盖角色旧声音');
    verify(Voice::submit(17, $input)['id'] === $first['id'] && Transport::$calls === 1, '重试不重复生成');
    reject(fn() => Voice::submit(17, ['text' => '变更'] + $input), '请求号');
    reject(fn() => Voice::status(18, $first['id']), '不存在');
    $request->tenantId = 8;
    reject(fn() => Voice::status(17, $first['id']), '不存在');
    $request->tenantId = 7;

    $saved = MiniDramaLibrary::save('role', 17, ['id' => 21, 'name' => '角色', 'voice_file_id' => $voice['id'],
        'voice_source' => 'generated', 'voice_duration' => $voice['duration'], 'voice_text' => '你好']);
    verify($saved['voice']['id'] === $voice['id'], '确认后可将语音绑定到角色');
    MiniDramaReferenceMaterials::requireOwned(17, [$voice['id']]);
    $ai = Voice::submit(17, ['role_id' => 24, 'asset_id' => 52, 'request_id' => 'ai'] + $input);
    verify($ai['status'] === 'success', 'AI 生成图片使用已授权的网关资产');
    Transport::$mode = 'mismatch';
    $mismatch = Voice::submit(17, ['request_id' => 'bad'] + $input);
    verify($mismatch['status'] === 'failed' && str_contains($mismatch['error'], '台词'), '试音内容不符不得保存');
    Transport::$mode = 'timeout';
    $retry = ['request_id' => 'unknown'] + $input;
    verify(Voice::submit(17, $retry)['status'] === 'unknown', '断线待核对');
    $unknown = Voice::submit(17, $retry);
    verify($unknown['status'] === 'unknown' && Transport::$calls === 4, '断线后不能重复发任务');
    $job = $db->name('minidrama_voice_generation')->where('id', $unknown['id']);
    $job->update(['status' => 'running']);
    reject(fn() => Voice::submit(17, ['request_id' => 'new'] + $input), '正在生成');
    $db->name('minidrama_voice_generation')->where('id', $unknown['id'])->update(['create_time' => time() - 400]);
    verify(Voice::status(17, $unknown['id'])['status'] === 'unknown' && Transport::$calls === 4, '进程意外中断不补发');
    $db->name('tenant_file')->where('id', $voice['id'])->update(['delete_time' => 1]);
    verify(Voice::status(17, $first['id'])['status'] === 'failed', '失效素材不下发');
    // 模拟网关与记账接口，使用真实 V1 角色、调用单、报价、幂等和音频归档逻辑。
    $db->execute('CREATE TABLE la_model_hub_call (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER,
        call_key TEXT UNIQUE, request_hash TEXT, capability TEXT, model TEXT, unit_price NUMERIC,
        estimated_units INTEGER, actual_units INTEGER, reserved_points NUMERIC, charged_points NUMERIC,
        status TEXT, reason TEXT, result TEXT, create_time INTEGER, update_time INTEGER)');
    verify(Voice::config(18, true) === ['enabled' => false], '纯文本模型不用于参考图生成');
    Requests::$images = true;
    $config = Voice::config(18, true);
    verify($config['user_charge_points'] === 2.5 && !$config['trial']
        && $config['option_config']['channels'][0]['id'] === Voice::HUB_MODEL, '非试用账号从模型目录获取图片试音价格');
    $hubInput = ['model_id' => Voice::HUB_MODEL, 'expected_points' => 2.5, 'request_id' => 'hub'] + $input;
    reject(fn() => Voice::submit(18, $hubInput), '人物不存在');
    reject(fn() => Voice::submit(17, ['asset_id' => 52] + $hubInput), '形象已有更新');
    $bad = Voice::submit(17, ['request_id' => 'small'] + $hubInput);
    verify($bad['status'] === 'failed' && PointService::$holds === 0, '小于 300 像素的参考图不送出');
    $png = imagecreatetruecolor(320, 320);
    imagepng($png, $tmp . '/uploads/own.png');
    $bad = Voice::submit(17, ['request_id' => 'requote', 'expected_points' => 0] + $hubInput);
    verify($bad['status'] === 'failed' && PointService::$holds === 0 && !Requests::$sent, '报价改变时不预占也不生成');
    Requests::$images = false;
    $bad = Voice::submit(17, ['request_id' => 'noimage'] + $hubInput);
    verify($bad['status'] === 'failed' && PointService::$holds === 0 && !Requests::$sent, '图片能力下架不可静默变为文生音频');
    Requests::$images = true;
    PointService::$insufficient = true;
    $bad = Voice::submit(17, ['request_id' => 'lowbalance'] + $hubInput);
    verify($bad['status'] === 'failed' && str_contains(Voice::status(17, $bad['id'])['error'], '算力不足')
        && PointService::$holds === 0 && !Requests::$sent, '余额不足时允许重新估价，不误报任务已提交');
    PointService::$insufficient = false;
    $hub = Voice::submit(17, $hubInput);
    verify(!Requests::$interruptBilling && $hub['status'] === 'running', '首次对账异常时按原请求找回调用单');
    $task = Voice::status(17, $hub['id']);
    verify($task['status'] === 'running' && PointService::$holds === 1 && count(Requests::$sent) === 1, '等待账单后再下载');
    verify(Voice::submit(17, $hubInput)['id'] === $hub['id'], '同一请求重试返回原任务');
    reject(fn() => Voice::submit(17, ['text' => '另一句'] + $hubInput), '请求号');
    $sent = Requests::$sent[0];
    verify($sent['model'] === Voice::HUB_MODEL && $sent['reference_image'] ===
        'data:image/png;base64,' . base64_encode(file_get_contents($tmp . '/uploads/own.png'))
        && $sent['output_format'] === 'wav' && str_contains($sent['prompt'], '自然') && str_contains($sent['prompt'], '你好')
        && !isset($sent['role_id']) && !isset($sent['expected_points']), '仅传入当前角色已授权照片及试音内容');
    Requests::$bill = true;
    reject(fn() => Voice::status(17, $hub['id']), '继续获取');
    $savedBefore = MicroVideoMedia::$writes;
    OpenSafeHttp::$ready = true;
    $done = Voice::status(17, $hub['id']);
    verify($done['status'] === 'success' && $done['result']['voice']['model'] === 'Seed-Audio 1.5'
        && $done['result']['voice']['duration'] === 4.24, '保留原始 WAV 和真实时长');
    verify(Voice::status(17, $hub['id']) === $done && count(Requests::$sent) === 1
        && PointService::$settled === 1 && MicroVideoMedia::$writes === $savedBefore + 1, '断线重查不重复扣费或保存');
    $receipt = $db->name('minidrama_voice_generation')->where('id', $hub['id'])->value('receipt');
    verify(!str_contains($receipt, 'base64') && !str_contains($receipt, 'https://'), '试音回执不保存原图或签名地址');
    file_put_contents($tmp . '/uploads/own.png', base64_decode(MicroVideoMedia::PNG));

    // 分表租户的用户文件和授权名单只在对应分表中存在。主表不可用作回退。
    $db->execute('CREATE TABLE la_tenant_config_test AS SELECT * FROM la_tenant_config');
    $db->execute('CREATE TABLE la_tenant_file_test (id INTEGER PRIMARY KEY, tenant_id INTEGER, source_id INTEGER, source INTEGER,
        type INTEGER, uri TEXT, name TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
    $db->execute('INSERT INTO la_tenant_file_test SELECT * FROM la_tenant_file WHERE id = 11');
    $db->execute('DELETE FROM la_tenant_config');
    $db->execute('DELETE FROM la_tenant_file');
    // 主表里放一个即将与音频分表主键冲突的异租户文件，排除模型实例按裸 ID 更新的风险。
    $db->name('tenant_file')->insert(['id' => 12, 'tenant_id' => 8, 'source_id' => 17,
        'source' => FileEnum::SOURCE_USER, 'uri' => 'uploads/foreign.png', 'type' => FileEnum::IMAGE_TYPE]);
    $db->name('tenant')->where('id', 7)->update(['tactics' => 1]);
    Transport::$mode = 'ok';
    $sharded = Voice::submit(17, ['request_id' => 'sharded'] + $input);
    verify($sharded['status'] === 'success', '分表租户的本地角色图可生成声音');
    verify($db->name('tenant_file')->count() === 1 && $db->name('tenant_file_test')->where('type', FileEnum::AUDIO_TYPE)->count() === 1,
        '生成声音只写入租户文件分表');
    verify($sharded['result']['voice']['id'] === 12 && $db->name('tenant_file')->where('id', 12)->value('type') === FileEnum::IMAGE_TYPE,
        '新生成的声音不可改动其他租户的同号素材');
    $bound = MiniDramaLibrary::save('role', 17, ['id' => 21, 'name' => '角色', 'voice_file_id' => 12,
        'voice_source' => 'generated', 'voice_duration' => $sharded['result']['voice']['duration']]);
    verify($bound['voice']['id'] === 12 && $bound['voice']['kind'] === 'audio', '角色保存读取分表的已生成声音');
    $db->name('tenant_file_test')->where('id', 11)->update(['storage_engine' => 'aliyun', 'storage_domain' => 'https://test.invalid']);
    verify(Voice::submit(17, ['request_id' => 'cloud'] + $input)['status'] === 'success', '分表云端图片使用本租户签名');
    $writes = MicroVideoMedia::$writes;
    $files = $db->name('tenant_file_test')->count();
    foreach ([Transport::wav(7999), Transport::wav(120001), substr(Transport::wav(), 0, -2), 'RIFF0000WAVE'] as $i => $badWav) {
        // 上游声称的时长仍为 4.24 秒。短一帧、长一帧、截断或无采样数据均不得写入素材库。
        Transport::$sample = $badWav;
        $failed = Voice::submit(17, ['request_id' => 'bad-wav-' . $i] + $input);
        verify($failed['status'] === 'failed' && str_contains($failed['error'], '1–15'), '拒绝无效试音');
    }
    verify(MicroVideoMedia::$writes === $writes && $db->name('tenant_file_test')->count() === $files, '无效试音未提交存储');
    foreach ([1, 15] as $seconds) {
        Transport::$sample = Transport::wav($seconds * 8000);
        $ok = Voice::submit(17, ['request_id' => 'valid-wav-' . $seconds] + $input);
        verify($ok['status'] === 'success' && $ok['result']['voice']['duration'] === (float)$seconds, '允许时长边界');
        $receipt = $db->name('minidrama_voice_generation')->where('id', $ok['id'])->value('receipt');
        verify(json_decode($receipt, true)['audio_sha256'] === hash('sha256', Transport::$sample), '保留原始 WAV 字节');
    }
    Transport::$sample = null;
    $calls = Transport::$calls;
    file_put_contents($tmp . '/outside.png', base64_decode(MicroVideoMedia::PNG));
    $bad = ['uploads/../outside.png', 'uploads/%2e%2e/outside.png', 'https://test.invalid/approved.png'];
    if (@symlink($tmp . '/outside.png', $tmp . '/uploads/link.png')) $bad[] = 'uploads/link.png';
    foreach ($bad as $i => $uri) {
        $db->name('tenant_file_test')->where('id', 11)->update(['uri' => $uri, 'storage_engine' => 'local']);
        verify(Voice::submit(17, ['request_id' => 'bad-local-' . $i] + $input)['status'] === 'failed', '本地图片不可越界读取');
    }
    verify(Transport::$calls === $calls, '越界路径在发出试音前即被拒绝');
    $writes = MicroVideoMedia::$writes;
    foreach ([8000, 33920, 120000] as $frames) {
        $sample = Transport::wav($frames);
        $offline = Voice::persistOfflineAudition(7, 17, $sample);
        verify($offline['duration'] === $frames / 8000.0 && $offline['uri'] === 'uploads/test.wav'
            && array_pop(AigcMusicAssetService::$writes) === ['data:audio/wav;base64,' . base64_encode($sample), 7, 17],
            '离线试音按实际帧数计时，忽略带填充的 JUNK 块并保留原始字节和归属');
    }
    $sample = Transport::wav();
    foreach ([Transport::wav(7999), Transport::wav(120001), substr($sample, 0, -2),
        substr_replace($sample, pack('V', 0), 28, 4), substr_replace($sample, pack('v', 3), 32, 2)] as $badWav) {
        $invalid = Voice::persistOfflineAudition(7, 17, $badWav);
        verify(!isset($invalid['uri']) && ($invalid['duration'] < 1 || $invalid['duration'] > 15),
            '离线试音拒绝越界时长、截断、错误字节率和错误帧对齐');
    }
    verify(!AigcMusicAssetService::$writes && MicroVideoMedia::$writes === $writes, 'PCM 无需 ffprobe，无效文件未送入存储');
    Voice::persistOfflineAudition(7, 17, substr_replace($sample, pack('v', 3), 20, 2));
    verify(!AigcMusicAssetService::$writes && MicroVideoMedia::$writes === $writes + 1, '非整型 PCM 仍交给原媒体探测流程');
    echo "V1 Seed voice generation OK (SQLite, no external service)\n";
}
