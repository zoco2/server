<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;

/** 试写素材只来自平台公共库或运营手填。历史记录中的素材不随资料库修改。 */
final class MiniDramaPlotTrialMaterials
{
    public static function choices(array $input): array
    {
        $kind = $input['library'];
        if (!in_array($kind, ['product', 'role'], true)) {
            throw new InvalidArgumentException('请选择平台商品或角色库');
        }
        return MiniDramaSharedMaterialAdmin::choices($kind, 0, $input);
    }

    /** 对提交参数和历史快照提取相同的选择信息，重放请求时无需重新查库。 */
    public static function selection(mixed $materials): array
    {
        if ($materials === null) {
            return [];
        }
        if (!is_array($materials) || array_diff(array_keys($materials), ['product', 'roles', 'store'])) {
            throw new InvalidArgumentException('请检查试写素材');
        }
        $roles = $materials['roles'] ?? [];
        if (!is_array($roles) || !array_is_list($roles) || count($roles) > 3) {
            throw new InvalidArgumentException('最多添加 3 个角色');
        }
        $selected = [];
        if (isset($materials['product'])) {
            $selected['product'] = self::item('商品', $materials['product']);
        }
        $seen = [];
        foreach ($roles as $role) {
            $entry = self::item('角色', $role);
            $key = isset($entry['id']) ? 'id:' . $entry['id'] : 'name:' . $entry['name'];
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('请勿重复添加同一角色');
            }
            $seen[$key] = true;
            $selected['roles'][] = $entry;
        }
        if (isset($materials['store'])) {
            $selected['store'] = self::item('门店', $materials['store']);
        }
        return $selected;
    }

    private static function item(string $kind, mixed $input): array
    {
        if (!is_array($input)) {
            throw new InvalidArgumentException("请检查{$kind}资料");
        }
        if (array_key_exists('id', $input)) {
            if ($kind === '门店' || !($id = MiniDramaLibrary::id($input['id']))) {
                throw new InvalidArgumentException("请重新选择{$kind}");
            }
            // 库资料的名称、描述等字段一律由后端读取，运营可补充本次用途。
            return ['id' => $id, 'note' => self::text($input['note'] ?? '', 500, $kind . '补充说明')];
        }
        $name = self::text($input['name'] ?? '', 120, $kind . '名称');
        if (!preg_match('/\S/u', $name)) {
            throw new InvalidArgumentException("请填写{$kind}名称");
        }
        return ['name' => $name, 'description' => self::text($input['description'] ?? '', 1000, $kind . '描述')];
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value), 'UTF-8') > $limit) {
            throw new InvalidArgumentException("请检查{$label}，最多 {$limit} 字");
        }
        return trim($value);
    }

    public static function snapshot(array $selected): ?string
    {
        if (!$selected) {
            return null;
        }
        if (isset($selected['product']['id'])) {
            $selected['product'] += MiniDramaSharedMaterialAdmin::platformText('product', $selected['product']['id']);
        }
        foreach ($selected['roles'] ?? [] as $i => $role) {
            if (isset($role['id'])) {
                $selected['roles'][$i] += MiniDramaSharedMaterialAdmin::platformText('role', $role['id']);
            }
        }
        return json_encode($selected, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function decode(?string $snapshot): array
    {
        return $snapshot === null ? [] : json_decode($snapshot, true, 16, JSON_THROW_ON_ERROR);
    }

    /** 从本环境、本管理员最近使用的门店中取最新描述，不访问租户的商户门店库。 */
    public static function recentStores(int $admin): array
    {
        $recent = MiniDramaPlotTrials::query($admin)
            ->whereRaw("JSON_EXTRACT(materials, '$.store') IS NOT NULL")
            ->order('id', 'desc')->limit(40)
            ->fieldRaw("JSON_EXTRACT(materials, '$.store') AS store_info")->select();
        $stores = [];
        foreach ($recent as $row) {
            $store = self::decode($row['store_info']);
            $stores[$store['name']] ??= $store;
            if (count($stores) >= 10) {
                break;
            }
        }
        return array_values($stores);
    }
}
