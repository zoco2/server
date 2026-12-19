<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_pic_lipsync;

use app\common\model\app\aigc_pic_lipsync\AigcPicLipsyncResult;
use app\common\model\app\aigc_pic_lipsync\AigcPicLipsyncTask;
use app\common\service\AvatarOutputGroupService;
use think\facade\Db;

final class PicLipsyncResultWriter
{
    /** A result and its group membership must be committed together. */
    public static function store(AigcPicLipsyncTask $task, array $videos): bool
    {
        $owner = ['tenant_id' => (int)$task['tenant_id'], 'user_id' => (int)$task['user_id']];
        $taskId = (int)$task['id'];
        return Db::transaction(static function () use ($owner, $taskId, $videos): bool {
            $task = AigcPicLipsyncTask::where($owner + ['id' => $taskId, 'delete_time' => 0])->lock(true)->findOrEmpty();
            if ($task->isEmpty()) {
                return false;
            }
            $scope = $owner + ['task_id' => $taskId];
            $groupId = (int)($task['request_snapshot']['work_group_id'] ?? 0);
            foreach ($videos as $video) {
                if (!is_array($video) || trim((string)($video['video_uri'] ?? '')) === '') {
                    continue;
                }
                $identity = $scope + ['video_uri' => (string)$video['video_uri']];
                if (AigcPicLipsyncResult::where($identity)->count()) {
                    continue;
                }
                $row = AigcPicLipsyncResult::create($identity + [
                    'storage_scope' => (string)($video['storage_scope'] ?? 'tenant'),
                    'storage_engine' => (string)($video['storage_engine'] ?? 'local'),
                    'storage_domain' => (string)($video['storage_domain'] ?? ''),
                    'width' => (int)($video['width'] ?? 0),
                    'height' => (int)($video['height'] ?? 0),
                    'create_time' => time(),
                    'update_time' => time(),
                    'delete_time' => 0,
                ]);
                AvatarOutputGroupService::register($groupId, 'pic_lipsync', $task->toArray(), (int)$row['id']);
            }
            return true;
        });
    }
}
