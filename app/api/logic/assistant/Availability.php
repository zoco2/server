<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use think\facade\Db;

/** 只向客户端返回当前身份是否可见，不公开允许使用的租户名单和服务配置。 */
final class Availability
{
    public static function flag(string $key, bool $default = true): bool
    {
        return filter_var(env('assistant.' . $key, $default), FILTER_VALIDATE_BOOLEAN);
    }

    public static function enabled(int $tenant): bool
    {
        if ($tenant < 1) {
            return false;
        }
        $allowed = trim((string)env('assistant.tenants', ''));
        if ($allowed !== '' && !in_array((string)$tenant, preg_split('/[\s,，]+/u', $allowed), true)) {
            return false;
        }
        if (env('assistant.enabled', 'auto') !== 'auto') {
            return self::flag('enabled');
        }
        // 灰度部署先发 PHP 时，尚未迁移的库不会出现无效入口。显式启用后不再执行探测。
        try {
            $tables = [];
            foreach (['thread', 'turn', 'audit', 'rate'] as $name) {
                $tables[] = Db::name('assistant_' . $name)->getTable();
            }
            Db::query('SELECT 1 FROM ' . implode(', ', $tables) . ' WHERE 1=0');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
