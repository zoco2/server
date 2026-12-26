<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;
use think\facade\Db;

/** 平台预设授权与管理员最近一次成功保存的定向名单。 */
final class MiniDramaPlotAudience
{
    private const RECIPIENT = 'minidrama_plot_recipient';
    private const RECENT = 'minidrama_plot_recent';
    private const LIMIT = 500;

    public static function scope($query, int $tenant, int $user, bool $mine = true): void
    {
        if (!MiniDramaPlotSkills::hasOwnerColumns()) {
            return;
        }
        $known = $tenant > 0 && $user > 0;
        $public = '(tenant_id = 0 AND user_id = 0';
        $args = [];
        if (MiniDramaPlotSkills::hasAudience()) {
            $public .= " AND (audience='all'";
            if ($known) {
                $table = Db::name(self::RECIPIENT)->getTable();
                $public .= " OR (audience='selected' AND id IN (SELECT skill_id FROM $table WHERE tenant_id=? AND user_id=?))";
                $args = [$tenant, $user];
            }
            $public .= ')';
        }
        $public .= ')';
        if ($known && $mine) {
            $public .= ' OR (tenant_id=? AND user_id=?)';
            array_push($args, $tenant, $user);
        }
        $query->whereRaw('(' . $public . ')', $args);
    }

    private static function users()
    {
        return Db::name('user')->alias('u')->join('tenant t', 't.id=u.tenant_id')
            ->whereNull('u.delete_time')->where('u.is_disable', 0)
            ->whereRaw('COALESCE(t.delete_time,0)=0 AND COALESCE(t.disable,0)=0')
            ->field('u.id AS user_id,u.tenant_id,u.sn,u.nickname,t.name AS tenant_name');
    }

    public static function search(array $input, int $admin): array
    {
        $q = self::users();
        $key = trim((string)($input['keyword'] ?? ''));
        if ($key !== '') {
            $q->whereRaw('(INSTR(u.nickname,?)>0 OR INSTR(t.name,?)>0 OR u.sn=? OR u.account=? OR u.mobile=?)',
                [$key, $key, ctype_digit($key) ? $key : '0', $key, $key]);
        }
        $page = max(1, (int)($input['page_no'] ?? 1));
        $count = (int)(clone $q)->count();
        $rows = $q->order('u.id', 'desc')->page($page, 20)->select()->toArray();
        $recent = Db::name(self::RECENT)->where('admin_id', $admin)->value('recipients');
        $pairs = is_string($recent) ? json_decode($recent, true) : $recent;
        return ['items' => $rows, 'count' => $count, 'recent' => self::resolve($pairs ?: [])];
    }

    private static function resolve(array $pairs): array
    {
        if (!$pairs) {
            return [];
        }
        $byId = array_column($pairs, 'tenant_id', 'user_id');
        $rows = self::users()->whereIn('u.id', array_keys($byId))->order('u.id', 'desc')->select()->toArray();
        return array_values(array_filter($rows, static fn($row) =>
            (int)$row['tenant_id'] === (int)($byId[$row['user_id']] ?? 0)));
    }

    public static function validate(mixed $input): array
    {
        if (!is_array($input) || !$input || count($input) > self::LIMIT) {
            throw new InvalidArgumentException('请选择 1 至 500 位开放用户');
        }
        $pairs = [];
        foreach ($input as $pair) {
            $tenant = MiniDramaLibrary::id($pair['tenant_id'] ?? null);
            $user = MiniDramaLibrary::id($pair['user_id'] ?? null);
            if (!$tenant || !$user || isset($pairs[$user])) {
                throw new InvalidArgumentException('开放名单存在无效或重复用户');
            }
            $pairs[$user] = ['tenant_id' => $tenant, 'user_id' => $user];
        }
        if (count(self::resolve($pairs)) !== count($pairs)) {
            throw new InvalidArgumentException('部分账号已停用、移除或租户已变化，请重新选择');
        }
        return array_values($pairs);
    }

    public static function detail(int $id): array
    {
        $pairs = Db::name(self::RECIPIENT)->where('skill_id', $id)->select()->toArray();
        return self::resolve($pairs);
    }

    public static function replace(int $id, array $pairs, int $admin): void
    {
        Db::name(self::RECIPIENT)->where('skill_id', $id)->delete();
        if (!$pairs) {
            return;
        }
        Db::name(self::RECIPIENT)->insertAll(array_map(static fn($p) => ['skill_id' => $id] + $p, $pairs));
        if ($admin > 0) {
            Db::name(self::RECENT)->replace()->insert([
                'admin_id' => $admin, 'recipients' => json_encode($pairs, JSON_THROW_ON_ERROR), 'update_time' => time(),
            ]);
        }
    }
}
