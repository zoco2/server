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

    /**
     * 仅从已鉴权的网关取本次提交用的归档地址。地址不进入任务参数、队列或持久化 Timeline。
     * @return array<string, string> videoId => HTTPS URL
     */
    public static function directUrls(array $videoIds): array
    {
        if ($videoIds === []) {
            return [];
        }
        $urls = [];
        try {
            $client = ModelHubVideoClient::configured();
            // 重新向网关取签，避免复用预览时的短效链接。临近失效时只再刷新一次。
            for ($round = 0; $round < 2 && $videoIds !== []; $round++) {
                $links = $client->playbackUrls($videoIds);
                $videoIds = [];
                foreach ($links as $id => $link) {
                    if ($link['expires_at'] !== 0 && $link['expires_at'] <= time() + 900) {
                        $videoIds[] = $id;
                        continue;
                    }
                    $parts = parse_url($link['url']);
                    if (isset($parts['port'])
                        || !preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\.oss-[a-z0-9-]+\.aliyuncs\.com\z/', $parts['host'] ?? '')
                        || rawurldecode($parts['path'] ?? '') !== '/' . $link['object_key']
                        || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $link['object_key'])) {
                        continue;
                    }
                    $urls[$id] = $link['url'];
                }
            }
        } catch (\Throwable $error) {
            // 旧网关、未归档或查询失败均兼容原下载转存路径；保留首轮有效素材。
            SmartEditFailure::report('clip_playback', 'model_hub', $error);
        }
        return $urls;
    }

    /** 旧任务按顺序逐段转存；新版跳过直链，所以额外保留已经转存的紧凑下标。 */
    public static function stagedIndexes(array $params): array
    {
        $cursor = (int)($params['next_model_hub_clip'] ?? 0);
        return $cursor === 0 ? [] : ($params['model_hub_staged_indexes'] ?? range(0, $cursor - 1));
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
