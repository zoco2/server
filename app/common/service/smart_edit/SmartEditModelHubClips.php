<?php

declare(strict_types=1);

namespace app\common\service\smart_edit;

use app\common\model\smart_edit\SmartEditTask;
use app\common\service\model_hub\ModelHubVideoClient;
use OSS\OssClient;
use RuntimeException;

final class SmartEditModelHubClips
{
    public static function objectKey(int $tenant, int $user, string $videoId): string
    {
        if (!ModelHubVideoClient::isVideoId($videoId)) {
            throw new RuntimeException('分镜视频任务号无效');
        }
        return 'smart-edit-generated/minidrama/' . hash('sha256', "$tenant:$user:$videoId") . '.mp4';
    }

    public static function stage(array $config, string $key, string $videoId, string &$stage = ''): void
    {
        $stage = 'oss_config';
        $storage = SmartEditImsConfigService::originClient($config);
        $storage->setConnectTimeout(5);
        $storage->setTimeout(120);
        $bucket = $config['bucket'];
        $stage = 'oss_head';
        if ($storage->doesObjectExist($bucket, $key)) {
            return;
        }

        $stage = 'clip_temp';
        $filename = tempnam(sys_get_temp_dir(), 'smart-edit-clip-');
        if ($filename === false) {
            throw new RuntimeException('无法创建分镜视频临时文件');
        }
        try {
            $stage = 'clip_download';
            $type = ModelHubVideoClient::configured()->downloadForMerge($videoId, $filename);
            $stage = 'oss_put';
            $storage->uploadFile($bucket, $key, $filename, [OssClient::OSS_CONTENT_TYPE => $type]);
        } finally {
            unlink($filename);
        }
    }

    public static function checkConfig(SmartEditTask $task, array $config): void
    {
        if ($task['storage_domain'] !== $config['domain'] || $task['region'] !== $config['region']
            || ($task['params_json']['model_hub_clip_bucket'] ?? '') !== $config['bucket']) {
            throw new RuntimeException('智能剪辑存储已更新，请重新合并');
        }
    }
}
