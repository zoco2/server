<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\service\app\aigc_micro_video\MicroVideoMedia;
use app\common\service\app\aigc_micro_video\MicroVideoSeedVoice as Seed;
use app\common\service\app\aigc_music\AigcMusicAssetService;
use app\common\service\model_hub\ModelHubAudioClient;
use app\common\service\model_hub\ModelHubAudioService;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\smart_edit\SmartEditVoiceConfigService;
use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use Throwable;

/** V1 试音只生成个人音频素材。用户试听后通过 V1 角色保存接口确认绑定。 */
final class MiniDramaVoiceGeneration
{
    public const HUB_MODEL = 'doubao-seed-audio-1-5-261128';
    private const HUB_NAME = 'Seed-Audio 1.5';
    private const TABLE = 'minidrama_voice_generation';
    private const TIMEOUT = 330;
    private const IMAGE_LIMIT = 10485760;
    private const UNKNOWN = '声音请求已发出，结果待核对。请勿重复提交。';

    private static function scope(int $user): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        if ($tenant <= 0 || $user <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return ['tenant_id' => $tenant, 'user_id' => $user];
    }

    public static function config(int $user, bool $preferHub = false): array
    {
        $scope = self::scope($user);
        // 旧客户端未确认过 Hub 的按次费用，继续使用原试音路径。
        $price = $preferHub ? self::hubPrice() : null;
        try {
            if ($price === null) {
                if (!Seed::enabled($scope['tenant_id'], $user)) {
                    return ['enabled' => false];
                }
                Seed::requireTrial($scope['tenant_id'], $user);
            }
            if (!MiniDramaLibrary::supportsRoleVoice()) {
                throw new RuntimeException();
            }
            $query = Db::name(self::TABLE);
            $fields = $query->getConnection()->getTableFields($query->getTable());
            if (array_diff(['id', 'tenant_id', 'user_id', 'role_id', 'asset_id', 'request_key', 'input_hash',
                'status', 'direction', 'text', 'file_id', 'duration', 'error', 'receipt', 'create_time', 'update_time'], $fields)) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            throw new RuntimeException('角色试音服务尚未就绪，请检查声音配置与数据库升级。');
        }
        $model = $price === null ? Seed::MODEL : self::HUB_MODEL;
        return [
            'enabled' => true, 'trial' => $price === null, 'user_charge_points' => $price ?? 0, 'default_text' => Seed::TEXT,
            'option_config' => ['channels' => [[
                'id' => $model, 'value' => $model, 'name' => $price === null ? 'Seed-Audio 1.0' : self::HUB_NAME,
                'app_code' => 'seed_audio', 'enabled' => true, 'available' => true,
                'max_reference_images' => 1, 'durations' => [Seed::SECONDS],
            ]]],
        ];
    }

    private static function hubPrice(): ?float
    {
        if (trim((string)env('model_hub.api_key', '')) === '') {
            return null;
        }
        foreach (ModelHubAudioClient::configured()->models() as $offer) {
            if ($offer['provider'] === 'ark' && $offer['model'] === self::HUB_MODEL && !empty($offer['reference_image'])) {
                return (float)$offer['reserved_points'];
            }
        }
        return null;
    }

    public static function submit(int $user, array $data): array
    {
        $scope = self::scope($user);
        $hub = ($data['model_id'] ?? null) === self::HUB_MODEL;
        if (!$hub && ($data['model_id'] ?? Seed::MODEL) !== Seed::MODEL) {
            throw new InvalidArgumentException('请重新选择试音模型');
        }
        if (!$hub && !self::config($user)['enabled']) {
            throw new InvalidArgumentException('当前账号未开放 Seed-Audio 测试');
        }
        $roleId = MiniDramaLibrary::id($data['role_id'] ?? null) ?? throw new InvalidArgumentException('请选择已保存的角色');
        $assetId = MiniDramaLibrary::id($data['asset_id'] ?? null);
        $request = $data['request_id'] ?? null;
        $price = $data['expected_points'] ?? null;
        if (!is_string($request) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $request)
            || !is_string($data['text'] ?? null) || !is_string($data['direction'] ?? '')
            || !in_array($data['duration'] ?? null, [Seed::SECONDS, (string)Seed::SECONDS], true)
            || ($hub ? (!$assetId || !is_numeric($price) || !is_finite((float)$price) || (float)$price < 0)
                : !in_array($price, [0, 0.0, '0', '0.00'], true))) {
            throw new InvalidArgumentException('试音参数或报价无效，请重新确认');
        }
        $voice = $hub ? ['text' => trim($data['text']), 'direction' => trim($data['direction'] ?? '')]
            : Seed::prepare($scope['tenant_id'], $user, [
                'text' => $data['text'], 'direction' => $data['direction'] ?? '',
                'request' => ['duration' => Seed::SECONDS, 'expected_points' => 0],
            ]);
        if (mb_strlen($voice['text']) > Seed::MAX_TEXT || mb_strlen($voice['direction']) > 300) {
            throw new InvalidArgumentException('请填写80字以内的试音台词和300字以内的声音要求');
        }
        if (self::spokenText($voice['text']) === '') {
            throw new InvalidArgumentException('请填写有效的试音台词');
        }
        $key = hash('sha256', $request);
        $identity = [$roleId, $assetId, $voice['text'], $voice['direction']];
        if ($hub) {
            $identity[] = self::HUB_MODEL;
            $identity[] = (float)$price;
        }
        $fingerprint = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        [$id, $asset] = Db::transaction(static function () use ($scope, $user, $roleId, $assetId, $voice, $key, $fingerprint): array {
            // 先按私有角色加锁，禁止公共角色及并发请求绕过任务检查。
            MiniDramaLibrary::role($user, $roleId, true);
            $previous = Db::name(self::TABLE)->where($scope + ['request_key' => $key])->lock(true)->find();
            if ($previous) {
                if ($previous['input_hash'] !== $fingerprint) {
                    throw new InvalidArgumentException('请求号已用于另一项试音，请重新确认');
                }
                return [(int)$previous['id'], null];
            }
            $running = Db::name(self::TABLE)->where($scope + ['role_id' => $roleId, 'status' => 'running'])
                ->where('create_time', '>', time() - self::TIMEOUT)->find();
            if ($running) {
                throw new InvalidArgumentException('此角色有正在生成的声音，请等待当前任务完成');
            }
            $asset = MiniDramaLibrary::videoCovers($user, [$roleId], null)['role:' . $roleId]['asset'];
            if ((int)$asset['user_id'] !== $user || (int)$asset['tenant_id'] !== $scope['tenant_id']
                || ($assetId !== null && $assetId !== (int)$asset['id'])) {
                throw new InvalidArgumentException('角色形象已有更新，请刷新后再试音');
            }
            $id = Db::name(self::TABLE)->insertGetId($scope + [
                'role_id' => $roleId, 'asset_id' => (int)$asset['id'], 'request_key' => $key,
                'input_hash' => $fingerprint, 'status' => 'running', 'text' => $voice['text'],
                'direction' => $voice['direction'], 'create_time' => time(), 'update_time' => time(),
            ]);
            return [(int)$id, $asset];
        });
        if ($asset !== null && $hub) {
            self::submitHub($scope + ['id' => $id], $asset, $voice, (float)$price);
        } elseif ($asset !== null) {
            self::generate($scope + ['id' => $id], $asset, $voice);
        }
        // 先交付本地任务号，账单核对和媒体下载失败时前端能继续查原单。
        if ($hub) {
            return ['id' => $id, 'status' => Db::name(self::TABLE)->where($scope + ['id' => $id])->value('status')];
        }
        return self::status($user, $id);
    }

    public static function status(int $user, int $id): array
    {
        $job = Db::name(self::TABLE)->where(self::scope($user) + ['id' => $id])->find();
        if (!$job) {
            throw new InvalidArgumentException('声音任务不存在');
        }
        MiniDramaLibrary::role($user, (int)$job['role_id']);
        $receipt = json_decode((string)($job['receipt'] ?? ''), true);
        $hub = ($receipt['model'] ?? '') === self::HUB_MODEL;
        if ($hub && $job['status'] === 'running' && !empty($receipt['call_id'])) {
            $key = self::scope($user) + ['id' => $id];
            self::collectHub($key, $receipt);
            $job = Db::name(self::TABLE)->where($key)->find();
        }
        $response = ['id' => $id, 'status' => $job['status'], 'error' => $job['error']];
        if ($job['status'] === 'running' && (int)$job['create_time'] <= time() - self::TIMEOUT) {
            return ['id' => $id, 'status' => 'unknown', 'error' => self::UNKNOWN];
        }
        if ($job['status'] !== 'success') {
            return $response;
        }
        $file = MiniDramaReferenceMaterials::describe($user, [(int)$job['file_id']])[0] ?? null;
        if (($file['kind'] ?? '') !== 'audio') {
            return ['id' => $id, 'status' => 'failed', 'error' => '生成的声音素材已不可用'];
        }
        if (!$file['url']) {
            throw new RuntimeException('声音已生成，暂时无法获取试听地址，请稍后重试查询');
        }
        $response['result']['voice'] = $file + [
            'uri' => $file['url'], 'source' => 'generated', 'duration' => (float)$job['duration'],
            'description' => $job['direction'], 'text' => $job['text'], 'model' => $hub ? self::HUB_NAME : 'Seed-Audio 1.0',
        ];
        return $response;
    }

    private static function imageBytes(array $job, MiniDramaAsset $asset): string
    {
        if ((int)$asset['file_id'] > 0) {
            // TenantFile 的租户作用域负责分表。用同一份已授权的记录取图，不再按路径反查主表。
            $file = MiniDramaReferenceMaterials::generationFiles($job['user_id'], [(int)$asset['file_id']])[0];
            if ((int)$file['type'] !== FileEnum::IMAGE_TYPE || (int)$file['tenant_id'] !== $job['tenant_id']) {
                throw new RuntimeException();
            }
            $bytes = self::uploadedImage($file);
        } else {
            // 生成图只接受本角色资产在网关的签名地址。
            $bytes = self::downloadImage(MiniDramaRoleImages::imageUrl($asset, 60));
        }
        if ($bytes === '' || strlen($bytes) > self::IMAGE_LIMIT
            || !in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), ['image/jpeg', 'image/png', 'image/webp'], true)
            || !@getimagesizefromstring($bytes)) {
            throw new RuntimeException();
        }
        return $bytes;
    }

    private static function uploadedImage(TenantFile $file): string
    {
        $uri = (string)$file['uri'];
        if (!str_starts_with($uri, 'uploads/') || str_contains($uri, '\\')
            || preg_match('~[\x00-\x20\x7f%?#]|(?:^|/)\.{1,2}(?:/|$)~', $uri)) {
            throw new RuntimeException();
        }
        $tenant = (int)$file['tenant_id'];
        $scope = (string)$file['storage_scope'];
        $engine = (string)$file['storage_engine'];
        if ($scope === '' || $engine === '') {
            $config = StorageConfigService::getStoredFileConfig($tenant, $scope, $engine);
            $scope = $scope ?: $config['scope'];
            $engine = $engine ?: $config['default'];
        }
        if (!in_array($scope, ['tenant', 'platform'], true)) {
            throw new RuntimeException();
        }
        if ($engine !== 'local') {
            return self::downloadImage(MicroVideoMedia::cloudReadUrl($uri, [
                'storage_scope' => $scope, 'storage_engine' => $engine, 'storage_domain' => $file['storage_domain'],
            ], $tenant));
        }
        $root = realpath(public_path('uploads'));
        $path = realpath(public_path() . $uri);
        if (!$root || !$path || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new RuntimeException();
        }
        return file_get_contents($path, false, null, 0, self::IMAGE_LIMIT + 1) ?: '';
    }

    private static function downloadImage(string $url): string
    {
        $download = OpenSafeHttp::get($url, self::IMAGE_LIMIT, 30);
        return (int)$download['status'] === 200 ? $download['body'] : '';
    }

    private static function spokenText(string $text): string
    {
        return preg_replace('/[\p{P}\p{Z}\s]+/u', '', $text) ?? '';
    }

    private static function submitHub(array $job, MiniDramaAsset $asset, array $voice, float $price): void
    {
        $receipt = ['model' => self::HUB_MODEL, 'trial' => false, 'user_charge_points' => $price];
        $error = '角色形象无法读取，请检查图片格式、大小与访问权限';
        try {
            $image = self::imageBytes($job, $asset);
            [$w, $h, $type] = getimagesizefromstring($image);
            if (min($w, $h) < 300 || max($w, $h) > 6000 || $w / $h < 0.4 || $w / $h > 2.5) {
                throw new InvalidArgumentException('试音图片宽高须为 300–6000 像素，宽高比须为 0.4–2.5');
            }
            if (!MiniDramaLibrary::supportsRoleVoice() || !MiniDramaLibrary::isCurrentRoleImage($asset)) {
                throw new InvalidArgumentException('角色形象或声音配置已变化，请刷新后重试');
            }
            $options = ModelHubAudioClient::generationOptions(['extra_body' => [
                'output_format' => 'wav',
                'reference_image' => 'data:' . image_type_to_mime_type($type) . ';base64,' . base64_encode($image),
            ]]);
            $receipt['request_id'] = 'v1-role-' . $job['id'] . '-' . bin2hex(random_bytes(12));
            $receipt['image_sha256'] = hash('sha256', $image);
            self::update($job, $receipt);
            $prompt = Seed::prompt($voice['text'], $voice['direction']);
        } catch (Throwable $e) {
            self::update($job, $receipt, ['status' => 'failed',
                'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : $error]);
            return;
        }

        $args = [$job['user_id'], $receipt['request_id'], 'ark', self::HUB_MODEL, $prompt, $options];
        try {
            $call = ModelHubAudioService::submit(...$args, expectedPoints: $price);
        } catch (Throwable $e) {
            // 调用单和预占同事务入库。只有确认没有调用单时才允许重新生成。
            try {
                $call = ModelHubAudioService::findSubmitted(...$args);
            } catch (Throwable) {
                self::update($job, $receipt, ['status' => 'unknown', 'error' => self::UNKNOWN]);
                return;
            }
            if ($call === null) {
                $message = str_contains($e->getMessage(), '不足') ? '算力不足，试音未提交。' : '试音未提交，请重新获取报价后再试。';
                self::update($job, $receipt, ['status' => 'failed',
                    'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : $message]);
                return;
            }
        }
        $receipt['call_id'] = (int)$call['id'];
        self::update($job, $receipt);
    }

    /** 只查询同一调用单。未结算或下载失败时保留任务，继续获取不会再次调用生成。 */
    private static function collectHub(array $job, array $receipt): void
    {
        $call = ModelHubAudioService::status($job['user_id'], (int)$receipt['call_id']);
        $result = ModelHubAudioService::describe($call);
        if ($result['request_id'] !== $receipt['request_id'] || $result['provider'] !== 'ark'
            || $result['model'] !== self::HUB_MODEL) {
            throw new RuntimeException('试音任务与调用单不匹配');
        }
        if (!in_array($result['status'], ['settled', 'refunded'], true)) {
            return;
        }
        $receipt['charged_points'] = $result['charged_points'];
        $wav = null;
        if ($result['status'] === 'settled' && $result['audio_status'] === 'success' && $result['output_format'] === 'wav') {
            try {
                $audio = OpenSafeHttp::get($result['audio_url'], 30 * 1024 * 1024, 30);
                if ((int)$audio['status'] !== 200) {
                    throw new RuntimeException();
                }
                $wav = $audio['body'];
            } catch (Throwable) {
                throw new RuntimeException('试音已生成，暂时无法读取，请继续获取结果。');
            }
        }
        Db::transaction(static function () use ($job, $receipt, $wav): void {
            $row = Db::name(self::TABLE)->where($job)->lock(true)->find();
            if (!$row || $row['status'] !== 'running') {
                return;
            }
            if (!is_string($wav) || !self::validAudition($wav)) {
                $error = $wav === null ? '声音生成失败' : '试音文件无效或时长超出 1–15 秒';
                self::update($job, $receipt, ['status' => 'failed', 'error' => $error . '，实扣 ' . $receipt['charged_points'] . ' 点。']);
                return;
            }
            self::saveAudio($job, $wav, $receipt);
        });
    }

    private static function generate(array $job, MiniDramaAsset $asset, array $voice): void
    {
        $uncertain = false;
        $error = '角色形象无法读取，请检查图片格式、大小与访问权限';
        $receipt = ['model' => Seed::MODEL, 'trial' => true, 'user_charge_points' => 0, 'requested_seconds' => Seed::SECONDS];
        try {
            $image = self::imageBytes($job, $asset);
            $error = '试音配置或角色形象已变化，请刷新后重试';
            Seed::requireTrial($job['tenant_id'], $job['user_id']);
            $config = SmartEditVoiceConfigService::requirePlatform();
            if (!MiniDramaLibrary::isCurrentRoleImage($asset)) {
                throw new RuntimeException();
            }
            $receipt['image_sha256'] = hash('sha256', $image);
            $receipt['request_id'] = 'v1-role-seed-' . $job['tenant_id'] . '-' . $job['user_id'] . '-' . $job['id'];
            $receipt['submitted_at'] = time();
            self::update($job, $receipt);
            $uncertain = true;
            $result = self::request($config['api_key'], $voice['request']['prompt'], $image, $receipt);
            $uncertain = false;
            $error = '试音服务未返回有效人声，请检查声音要求';
            if ($receipt['http_status'] !== 200 || !is_string($result['audio'] ?? null)) {
                throw new RuntimeException();
            }
            $receipt['original_duration'] = (float)($result['original_duration'] ?? $result['duration'] ?? 0);
            $receipt['estimated_official_rmb'] = round($receipt['original_duration'] / 60, 6);
            $spoken = $result['subtitle']['text'] ?? '';
            $error = '试音台词与返回内容不一致，请调整台词';
            if (!is_string($spoken) || self::spokenText($spoken) !== self::spokenText($voice['text'])) {
                throw new RuntimeException();
            }
            $error = '试音文件无效或保存失败，声音须在 1–15 秒内';
            $wav = base64_decode($result['audio'], true);
            if (!is_string($wav) || !self::validAudition($wav)) {
                throw new RuntimeException();
            }
            self::saveAudio($job, $wav, $receipt);
            return;
        } catch (Throwable) {
            // 网络断开后不可再次发送同一任务。只返回可展示的信息，不暴露签名 URL、密钥或上游原文。
            self::update($job, $receipt, ['status' => $uncertain ? 'unknown' : 'failed', 'error' => $uncertain ? self::UNKNOWN : $error]);
        }
    }

    private static function request(string $key, string $prompt, string $image, array &$receipt): array
    {
        $body = json_encode([
            'model' => Seed::MODEL, 'text_prompt' => $prompt,
            'references' => [['image_data' => base64_encode($image)]],
            'audio_config' => ['format' => 'wav', 'sample_rate' => 48000, 'speech_rate' => 0,
                'pitch_rate' => 0, 'loudness_rate' => 0, 'enable_subtitle' => true],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $raw = '';
        $ch = curl_init('https://openspeech.bytedance.com/api/v3/tts/create');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 240,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Api-Key: ' . $key, 'X-Api-Request-Id: ' . $receipt['request_id']],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$raw): int {
                if (strlen($raw) + strlen($chunk) > 35 * 1024 * 1024) {
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$receipt): int {
                if (stripos($line, 'X-Tt-Logid:') === 0) {
                    $receipt['provider_log_id'] = substr(trim(explode(':', $line, 2)[1]), 0, 128);
                }
                return strlen($line);
            },
        ]);
        if (!curl_exec($ch)) {
            throw new RuntimeException();
        }
        $receipt['http_status'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    }

    private static function update(array $job, array $receipt, array $changes = []): void
    {
        $changed = Db::name(self::TABLE)->where($job)->update($changes + [
            'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR), 'update_time' => time(),
        ]);
        if (!$changed) {
            throw new RuntimeException('试音任务状态无法更新，请稍后查询');
        }
    }

    private static function validAudition(string $wav): bool
    {
        $seconds = self::auditionDuration($wav);
        return $seconds !== null && $seconds >= 1 && $seconds <= 15;
    }

    /** 短剧离线试音只对已确认的整型 PCM 直接计帧，其他编码沿用媒体探测。 */
    public static function persistOfflineAudition(int $tenantId, int $userId, string $wav): array
    {
        if ($tenantId <= 0 || $userId <= 0 || strlen($wav) > 30 * 1024 * 1024) {
            throw new InvalidArgumentException('角色试音文件或归属无效');
        }
        $seconds = self::auditionDuration($wav, true);
        if ($seconds === null) {
            return MicroVideoMedia::persistRoleAudition($tenantId, $userId, $wav);
        }
        // 调用方将无效试音标记为未完成，避免写入不可绑定的素材。
        if ($seconds < 1 || $seconds > 15) {
            return ['duration' => $seconds];
        }
        $stored = AigcMusicAssetService::persistGeneratedAudio('data:audio/wav;base64,' . base64_encode($wav), $tenantId, $userId);
        if (empty($stored['stored']) || empty($stored['uri'])) {
            throw new RuntimeException('角色声音保存失败');
        }
        return ['uri' => $stored['uri'], 'duration' => $seconds];
    }

    /** 跳过带填充的附加块。损坏的文件返回 0，仅在需要原媒体探测时返回 null。 */
    private static function auditionDuration(string $wav, bool $pcmOnly = false): ?float
    {
        $end = strlen($wav);
        if ($end < 44 || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 4) !== 'WAVE'
            || !in_array(unpack('V', $wav, 4)[1], [$end - 8, 0xffffffff], true)) {
            return 0.0;
        }
        $format = null;
        $data = null;
        $offset = 12;
        for ($i = 0; $offset + 8 <= $end && $i < 128; ++$i) {
            $kind = substr($wav, $offset, 4);
            $size = unpack('V', $wav, $offset + 4)[1];
            $offset += 8;
            if ($kind === 'data' && $size === 0xffffffff) {
                $size = $end - $offset;
            }
            if ($size > $end - $offset) {
                return 0.0;
            }
            if ($kind === 'fmt ') {
                if ($format !== null || $size < 16) {
                    return 0.0;
                }
                $format = unpack('vtag/vchannels/Vrate/Vbytes/valign/vbits', $wav, $offset);
                if ($pcmOnly && ($format['tag'] !== 1 || !in_array($format['bits'], [8, 16, 24, 32], true))) {
                    return null;
                }
                if ($format['tag'] === 0xfffe && $size >= 40) {
                    $format['tag'] = unpack('V', $wav, $offset + 24)[1];
                }
            } elseif ($kind === 'data') {
                if ($data !== null) {
                    return 0.0;
                }
                $data = $size;
            }
            $offset += $size + ($size % 2);
        }
        if ($offset !== $end || !$format || !$data || !in_array($format['tag'], [1, 3], true)
            || $format['align'] <= 0 || $format['align'] !== $format['channels'] * intdiv($format['bits'] + 7, 8)
            || $format['bytes'] <= 0 || $format['bytes'] !== $format['rate'] * $format['align'] || $data % $format['align'] !== 0) {
            return 0.0;
        }
        return $data / $format['bytes'];
    }

    private static function saveAudio(array $job, string $wav, array $receipt): void
    {
        $saved = MicroVideoMedia::persistRoleAudition($job['tenant_id'], $job['user_id'], $wav);
        if ($saved['duration'] < 1 || $saved['duration'] > 15) {
            throw new RuntimeException();
        }
        Db::transaction(static function () use ($job, $saved, $receipt): void {
            // 通用音乐存储按普通文件登记。只把本次新生成且归本人所有的 WAV 标为 V1 可用音频。
            $owned = [
                'tenant_id' => $job['tenant_id'], 'source_id' => $job['user_id'], 'source' => FileEnum::SOURCE_USER,
                'uri' => $saved['uri'], 'type' => FileEnum::FILE_TYPE,
            ];
            $file = TenantFile::where($owned)->lock(true)->order('id', 'desc')->findOrEmpty();
            // 模型实例 save 会跳过分表作用域。重新使用带租户范围的查询并核验更新行数。
            if ($file->isEmpty() || TenantFile::where($owned + ['id' => (int)$file['id']])->update([
                'type' => FileEnum::AUDIO_TYPE, 'name' => '角色试音-' . $job['id'] . '.wav',
            ]) !== 1) {
                throw new RuntimeException();
            }
            self::update($job, $receipt + ['audio_sha256' => $saved['audio_sha256']], [
                'status' => 'success', 'file_id' => (int)$file['id'], 'duration' => $saved['duration'],
            ]);
        });
    }
}
