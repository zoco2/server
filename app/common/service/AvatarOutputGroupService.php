<?php

declare(strict_types=1);

namespace app\common\service;

use InvalidArgumentException;
use think\facade\Db;

final class AvatarOutputGroupService
{
    public static function validate(int $tenant, int $user, mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false) {
            throw new InvalidArgumentException('成片组无效');
        }
        if ($id > 0 && !self::group($tenant, $user, $id)->find()) {
            throw new InvalidArgumentException('所选成片组不存在或不可用');
        }
        return $id;
    }

    /** Called in the same transaction that creates the result. */
    public static function register(int $group, string $source, array $task, int $resultId): void
    {
        if ($group === 0) {
            return;
        }
        $tenant = (int)$task['tenant_id'];
        $user = (int)$task['user_id'];
        // A group removed during generation falls back to the default group.
        if (!self::group($tenant, $user, $group)->lock(true)->find()) {
            return;
        }
        $now = time();
        Db::name('work_item')->insert([
            'tenant_id' => $tenant,
            'user_id' => $user,
            'type' => 'video',
            'group_id' => $group,
            'source_ref' => $source . ':result:' . $resultId,
            'title' => (string)$task['title'],
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }

    public static function retryGroup(int $tenant, int $user, int $id): int
    {
        return $id > 0 && self::group($tenant, $user, $id)->find() ? $id : 0;
    }

    private static function group(int $tenant, int $user, int $id)
    {
        return Db::name('work_group')->where([
            'id' => $id, 'tenant_id' => $tenant, 'user_id' => $user, 'type' => 'video',
        ])->whereNull('delete_time');
    }
}
