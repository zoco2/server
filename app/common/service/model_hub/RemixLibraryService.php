<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\enum\FileEnum;
use app\common\model\ai\ModelHubCall;
use app\common\model\file\TenantFile;
use app\common\model\smart_edit\SmartEditTask;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use app\common\service\WorkspaceAssetService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;

final class RemixLibraryService
{
    private static function owner(int $tenant, int $user): array
    {
        return ['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user];
    }

    /** 原视频在导入时已进入素材库，直接读取现有文件的分组。 */
    public static function sourceMaterial(int $tenant, int $user, int $id): array
    {
        $file = self::source(self::owner($tenant, $user), $id);
        return ['file_id' => (int)$file['id'], 'cid' => (int)$file['cid'], 'type' => (int)$file['type']];
    }

    /** null 只查归档状态。分组 0 是成片库的默认分组。 */
    public static function video(int $tenant, int $user, string $kind, int $id, ?int $groupId = null, string $videoId = ''): array
    {
        $scope = ['tenant_id' => $tenant, 'user_id' => $user, 'type' => 'video'];
        if ($kind === 'merge') {
            // 成片库直接读取成功的智能剪辑任务，无需再上传一个副本。
            $task = SmartEditTask::where(['id' => $id, 'tenant_id' => $tenant, 'user_id' => $user])
                ->field('id,params_json')->find();
            $ref = $task['params_json']['reference_id'] ?? '';
            if (!preg_match('/\Aviral-remix:merge:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', (string)$ref)) {
                throw new InvalidArgumentException('找不到这条复刻拼接任务');
            }
            return self::entry($scope, 'smart_edit:task:' . $id);
        }

        $owner = self::owner($tenant, $user);
        $finished = $owner + ['upload_origin' => 'finished'];
        if ($kind === 'source') {
            $source = self::source($owner, $id);
            $storage = array_intersect_key($source, array_flip(['uri', 'storage_scope', 'storage_engine', 'storage_domain']));
            $lookup = $finished + $storage;
            $file = $storage + ['type' => $source['type'], 'name' => mb_substr('原视频 · ' . $source['name'], 0, 255)];
        } elseif ($kind === 'result' && ModelHubVideoClient::isVideoId($videoId)) {
            // 网关播放地址会过期。用平台视频编号派生稳定对象键，不接收客户端传入的 URL。
            $key = 'uploads/viral_remix/' . hash('sha256', "$tenant:$user:$videoId");
            $lookup = $finished + [['uri', 'in', [$key . '.mp4', $key . '.mov', $key . '.webm']]];
        } else {
            throw new InvalidArgumentException('复刻视频类型无效');
        }

        $existing = TenantFile::where($lookup)->value('id');
        if ($existing) return self::entry($scope, 'upload:result:' . $existing);
        if ($groupId === null) return ['ref' => '', 'group_id' => 0];
        if ($groupId !== 0 && !Db::name('work_group')->where($scope + ['id' => $groupId])->whereNull('delete_time')->find()) {
            throw new InvalidArgumentException('所选成片组不存在或不可用');
        }
        if ($kind === 'result') {
            $file = self::archive($tenant, $videoId, $key, $id);
        }

        // 只在落库时加锁。其他页面同时保存或重试时，复用先完成的记录，保留其分组。
        return Db::transaction(static function () use ($tenant, $user, $id, $kind, $owner, $lookup, $file, $finished, $scope, $groupId, $videoId) {
            if ($kind === 'source') {
                $current = self::source($owner, $id, true);
                if ($current['uri'] !== $file['uri']) throw new InvalidArgumentException('原视频已变更，请刷新后重试');
            } else {
                $call = ModelHubCall::where(['tenant_id' => $tenant, 'user_id' => $user, 'id' => $id])->lock(true)->find();
                if (($call['result']['gateway_video_id'] ?? '') !== $videoId || !CanvasVideoService::describe($call)['content_available']) {
                    throw new InvalidArgumentException('复刻成片已变更，请刷新后重试');
                }
            }
            $existing = TenantFile::where($lookup)->value('id');
            if ($existing) return self::entry($scope, 'upload:result:' . $existing);
            $saved = WorkspaceAssetService::storeFinishedUpload($tenant, $user, 'video', $groupId, static fn() =>
                TenantFile::create($finished + $file + ['cid' => 0, 'create_time' => time()])->toArray()
            );
            return ['ref' => 'upload:result:' . $saved['id'], 'group_id' => $groupId];
        });
    }

    private static function source(array $owner, int $id, bool $lock = false): array
    {
        $query = TenantFile::where($owner + ['id' => $id, 'upload_origin' => 'local']);
        if ($lock) $query->lock(true);
        $file = $query->find();
        if (!$file || empty($file['uri']) || ((int)$file['type'] !== FileEnum::VIDEO_TYPE
            && !((int)$file['type'] === FileEnum::FILE_TYPE && str_ends_with(strtolower($file['uri']), '.webm')))
            || !WorkspaceAssetService::isVisible($owner['tenant_id'], $owner['source_id'], 'upload:result:' . $id)) {
            throw new InvalidArgumentException('原视频不存在或已移除，请重新导入');
        }
        return $file->getData();
    }

    private static function entry(array $scope, string $ref): array
    {
        $item = Db::name('work_item')->where($scope + ['source_ref' => $ref])->find();
        if (($item['delete_time'] ?? null) !== null ||
            !WorkspaceAssetService::visibleGroupVideo($scope['tenant_id'], $scope['user_id'], $ref)) {
            throw new InvalidArgumentException('成片不可用，请检查成片库回收站');
        }
        return ['ref' => $ref, 'group_id' => (int)($item['group_id'] ?? 0)];
    }

    private static function archive(int $tenant, string $videoId, string $key, int $id): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'remix-library-');
        if ($tmp === false) throw new RuntimeException('无法创建临时文件');
        try {
            $type = ModelHubVideoClient::configured()->downloadForMerge($videoId, $tmp);
            $ext = match ($type) {
                'video/webm' => '.webm', 'video/quicktime' => '.mov', default => '.mp4',
            };
            if (!rename($tmp, $tmp . $ext)) throw new RuntimeException('无法准备复刻视频');
            $tmp .= $ext;
            $config = StorageConfigService::getEffectiveConfig($tenant);
            $driver = new Driver($config);
            $driver->setUploadFileByReal($tmp, basename($key) . $ext);
            if (!$driver->upload(dirname($key))) throw new RuntimeException('成片转存失败');
            return [
                'type' => FileEnum::VIDEO_TYPE, 'name' => '复刻成片 · ' . $id . $ext, 'uri' => $key . $ext,
                'storage_scope' => $config['scope'], 'storage_engine' => $config['default'],
                'storage_domain' => StorageConfigService::getStorageDomain($config),
            ];
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }
}
