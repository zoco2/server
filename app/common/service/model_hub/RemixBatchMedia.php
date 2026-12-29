<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\FileEnum;
use app\common\model\ai\ModelHubCall;
use app\common\model\file\TenantFile;
use app\common\service\minidrama\MiniDramaTailFrame;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\smart_edit\SmartEditBillingService;
use app\common\service\smart_edit\SmartEditImsConfigService;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\smart_edit\VideoEditService;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use OSS\OssClient;
use RuntimeException;
use think\facade\Db;

/** Internal worker entry points. Inputs are local task and material IDs, never media URLs. */
final class RemixBatchMedia
{
    private static function video(int $tenant, int $user, int $task): string
    {
        $call = CanvasVideoService::ownedCall($task, $user, RemixBatchService::TARGET);
        if ($tenant <= 0 || $user <= 0 || (int)$call['tenant_id'] !== $tenant
            || !CanvasVideoService::describe($call)['content_available']) {
            throw new InvalidArgumentException('复刻分段不存在或尚未生成完成');
        }
        return $call['result']['gateway_video_id'];
    }

    public static function tail(int $tenant, int $user, int $previousTaskId): int
    {
        $video = self::video($tenant, $user, $previousTaskId);
        $name = hash('sha256', "remix-tail-v1:$tenant:$user:$previousTaskId:$video") . '.png';
        $folder = 'uploads/viral_remix/tail';
        $owner = ['tenant_id' => $tenant, 'source_id' => $user, 'source' => FileEnum::SOURCE_USER,
            'type' => FileEnum::IMAGE_TYPE, 'uri' => "$folder/$name"];
        $existing = TenantFile::where($owner)->value('id');
        if ($existing) return (int)$existing;
        $dir = self::workspace();
        try {
            ModelHubVideoClient::configured()->downloadForMerge($video, $dir . '/clip');
            $frame = $dir . '/frame.png';
            MiniDramaTailFrame::lastFrame($dir . '/clip', $frame);
            $config = StorageConfigService::getEffectiveConfig($tenant);
            $driver = new Driver($config);
            $driver->setUploadFileByReal($frame, $name);
            if (!$driver->upload($folder)) throw new RuntimeException('保存衔接尾帧失败');
            return Db::transaction(static function () use ($tenant, $user, $previousTaskId, $video, $owner, $config) {
                // Concurrent continuations of the same successful take must resolve to
                // one immutable file ID so the quote and request identity remain stable.
                $call = ModelHubCall::where(['tenant_id' => $tenant, 'user_id' => $user, 'id' => $previousTaskId])
                    ->lock(true)->find();
                if (!$call || ($call['result']['gateway_video_id'] ?? null) !== $video
                    || !CanvasVideoService::describe($call)['content_available']) {
                    throw new InvalidArgumentException('上一段复刻视频已变化');
                }
                $existing = TenantFile::where($owner)->value('id');
                if ($existing) return (int)$existing;
                $saved = TenantFile::create($owner + [
                    'name' => "复刻衔接帧-$previousTaskId.png", 'cid' => 0, 'storage_scope' => $config['scope'],
                    'storage_engine' => $config['default'], 'storage_domain' => StorageConfigService::getStorageDomain($config),
                    'create_time' => time(),
                ]);
                return (int)$saved['id'];
            });
        } finally {
            self::cleanup($dir);
        }
    }

    public static function movieKey(int $tenant, int $user, string $referenceId): string
    {
        if ($tenant <= 0 || $user <= 0 || !preg_match('/\Aviral-remix:merge:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $referenceId)) {
            throw new InvalidArgumentException('复刻拼接任务标识无效');
        }
        return 'smart-edit-generated/viral-remix/' . hash('sha256', "$tenant:$user:$referenceId") . '.mp4';
    }

    /** @param list<array{start:float,end:float,task_id:int}> $parts */
    public static function merge(int $tenant, int $user, array $parts, int $sourceFileId, string $audioMode,
        string $ratio, int $expectedPoints, string $referenceId, bool $captions = false, array $style = []): array
    {
        $key = self::movieKey($tenant, $user, $referenceId);
        if (!array_is_list($parts) || count($parts) < 2 || count($parts) > SmartEditService::MAX_CLIPS
            || !isset(SmartEditService::OUTPUT_SIZES[$ratio]) || !in_array($audioMode, ['original', 'generated', 'mute'], true)
            || ($captions && $audioMode === 'mute') || (!$captions && $style) || $sourceFileId <= 0 || $expectedPoints < 0) {
            throw new InvalidArgumentException('分段、音频或字幕设置无效');
        }
        $last = 0.0;
        $cuts = [];
        foreach ($parts as $part) {
            $start = (float)($part['start'] ?? -1);
            $end = (float)($part['end'] ?? -1);
            if (!is_finite($start) || !is_finite($end) || abs($start - $last) > 0.0001
                || $end - $start < 1 / 30 || $end - $start > 45.001 || (int)($part['task_id'] ?? 0) <= 0) {
                throw new InvalidArgumentException('分镜时间轴不完整，请检查切点后再试');
            }
            $cuts[] = ['start' => $start, 'end' => $end, 'task_id' => (int)$part['task_id']];
            $last = $end;
        }
        $identity = [$sourceFileId, $audioMode, $ratio, $captions, $cuts];
        if ($style) $identity[] = $style;
        $signature = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        $shared = ['reference_id' => $referenceId, 'aspect_ratio' => $ratio, 'title' => '爆款复刻 · 长视频'];
        $existing = SmartEditService::existingRemixMerge($tenant, $user, $shared);
        if ($existing) return self::status($tenant, $user, $existing->toArray(), $signature);

        $pricing = ['expected_unit_points' => $expectedPoints];
        SmartEditBillingService::quote($pricing);
        $config = SmartEditImsConfigService::requirePlatform();
        RemixLibraryService::sourceMaterial($tenant, $user, $sourceFileId);
        $ids = array_map(static fn($part) => self::video($tenant, $user, $part['task_id']), $cuts);
        $dir = self::workspace();
        try {
            if ($audioMode === 'original') self::source($tenant, $user, $sourceFileId, $dir . '/source');
            $client = ModelHubVideoClient::configured();
            foreach ($ids as $i => $id) $client->downloadForMerge($id, $dir . "/$i");
            $metadata = RemixBatchRender::render($dir, $cuts, $audioMode, $ratio);
            try {
                $oss = SmartEditImsConfigService::originClient($config);
                $oss->setConnectTimeout(5);
                $oss->setTimeout(180);
                $oss->multiuploadFile($config['bucket'], $key, $dir . '/movie.mp4', [
                    OssClient::OSS_CONTENT_TYPE => 'video/mp4',
                    OssClient::OSS_HEADERS => [OssClient::OSS_OBJECT_ACL => OssClient::OSS_ACL_TYPE_PRIVATE],
                ]);
            } catch (\Throwable) {
                throw new RuntimeException('转存复刻全片失败，请检查智能剪辑存储');
            }
        } finally {
            self::cleanup($dir);
        }

        // Only a single, private staging object goes to IMS. One audio track gives
        // the existing ASR effect a single timeline and allows speech across cuts.
        $shared['remix_media'] = $metadata + ['signature' => $signature, 'bucket' => $config['bucket'], 'uri' => $key];
        $shared['subtitle_mode'] = $captions && $metadata['audio_mode'] !== 'mute' ? 'AI_ASR' : '';
        if ($shared['subtitle_mode'] && $style) $shared['auto_subtitle_style'] = $style;
        $task = SmartEditService::submitSingleTask($tenant, $user, $shared, [
            ['url' => SmartEditImsConfigService::joinUrl($config['domain'], $key)],
        ], $pricing);
        return self::status($tenant, $user, $task, $signature);
    }

    private static function status(int $tenant, int $user, array $task, string $signature): array
    {
        $meta = $task['params_json']['remix_media'] ?? [];
        if (($meta['signature'] ?? null) !== $signature) throw new InvalidArgumentException('拼接任务与当前分镜不匹配');
        return VideoEditService::status($tenant, $user, (int)$task['id']) + [
            'audio_mode' => $meta['audio_mode'], 'audio_note' => $meta['audio_note'],
        ];
    }

    private static function source(int $tenant, int $user, int $sourceFileId, string $path): void
    {
        $file = TenantFile::where(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user,
            'id' => $sourceFileId, 'upload_origin' => 'local'])->find();
        if (!$file) throw new InvalidArgumentException('原片不存在或已被移除');
        $limit = 256 * 1024 * 1024;
        if ($file['storage_engine'] !== 'local') {
            OpenSafeHttp::download(RemixStoryboardService::videoUrl($file->getData()), $path, $limit, 120);
            return;
        }
        $root = realpath(public_path() . 'uploads');
        $source = realpath(public_path() . ltrim((string)$file['uri'], '/'));
        if (!$root || !$source || !str_starts_with($source, $root . DIRECTORY_SEPARATOR) || !is_file($source)
            || filesize($source) > $limit || !copy($source, $path)) {
            throw new RuntimeException('无法读取原片音轨，请检查原片和存储');
        }
    }

    private static function workspace(): string
    {
        $dir = sys_get_temp_dir() . '/remix-' . bin2hex(random_bytes(16));
        if (!@mkdir($dir, 0700)) throw new RuntimeException('无法创建复刻临时目录');
        return $dir;
    }

    private static function cleanup(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) @unlink($file);
        @rmdir($dir);
    }
}
