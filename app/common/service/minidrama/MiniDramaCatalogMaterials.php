<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaTemplate;
use InvalidArgumentException;

final class MiniDramaCatalogMaterials
{
    /** Keys identify the original bindings even after the selected material changes. */
    public static function definitions(array $row): array
    {
        $template = new MiniDramaTemplate($row);
        $published = MiniDramaPublishedTemplates::metadata($template);
        $items = [];
        if ($published !== null) {
            foreach ($published['roles'] as $index => $item) {
                $items['role:' . $item['id']] = self::publishedItem('role', $index, $item);
            }
            if ($published['product'] !== null) {
                $item = $published['product'];
                $items['product:' . $item['id']] = self::publishedItem('product', null, $item);
            }
            foreach ($published['references'] as $id => $source) {
                $type = (int)$source['type'];
                if (isset(MiniDramaReferenceMaterials::FILE_KINDS[$type])) {
                    $items['material:' . $id] = ['kind' => 'material', 'index' => $id, 'name' => $source['name'], 'type' => $type];
                }
            }
            return $items;
        }

        $legacy = $template->legacyTemplate();
        $tenant = (int)$row['tenant_id'];
        $assigned = [];
        foreach ($legacy['material_slots'] ?? [] as $index => $slot) {
            $kind = $slot['kind'] ?? '';
            if (!in_array($kind, ['role', 'product'], true)) {
                continue;
            }
            $binding = self::legacyBinding($legacy, $index, $tenant);
            $slotImages = $slot['image_indices'] ?? [];
            $hasImage = array_filter($slotImages, static fn($imageIndex): bool =>
                is_int($imageIndex) && is_array($legacy['reference_images'][$imageIndex] ?? null)) !== [];
            $items[$kind . ':' . ($index + 1)] = ['kind' => $kind, 'index' => $index,
                'name' => (string)($legacy['catalog_shared_materials'][$index]['name'] ?? $slot['name'] ?? ''),
                'id_before_replacement' => (int)($legacy['shared_material_ids'][$index] ?? 0),
                'item_id' => $binding['id'] ?: null, 'image_backed' => $hasImage];
            foreach ($slot['image_indices'] ?? [] as $imageIndex) {
                $assigned[$imageIndex] = true;
            }
        }
        foreach (self::legacyReferenceIndices($legacy) as $index) {
            if (!isset($assigned[$index])) {
                $name = $legacy['catalog_reference_media'][$index]['name']
                    ?? $legacy['source_image_names'][$index] ?? ('参考图 ' . ($index + 1));
                $items['material:' . ($index + 1)] = ['kind' => 'material', 'index' => $index,
                    'name' => $name, 'type' => FileEnum::IMAGE_TYPE];
            }
        }
        return $items;
    }

    public static function slots(array $row, array $preview): array
    {
        $slots = [];
        $roles = $preview['roles'] ?? [];
        $references = array_column($preview['reference_materials'] ?? [], null, 'id');
        foreach (self::definitions($row) as $key => $item) {
            $kind = $item['kind'];
            $display = match ($kind) {
                'role' => array_shift($roles),
                'product' => $preview['product'] ?? null,
                'material' => $references[(int)substr($key, strlen('material:'))] ?? null,
            };
            $slot = ['key' => $key, 'kind' => $kind, 'name' => $display['name'] ?? $item['name'],
                'cover_url' => $display['cover_url'] ?? $display['url'] ?? ''];
            if ($kind === 'material') {
                $slot['media_type'] = MiniDramaReferenceMaterials::FILE_KINDS[$item['type']];
            } else {
                $slot['item_id'] = $item['item_id'];
            }
            $slots[] = $slot;
        }
        return $slots;
    }

    public static function stage(array $row, int $tenant, mixed $input): array
    {
        $allowed = self::definitions($row);
        if (!is_array($input) || !array_is_list($input) || count($input) > count($allowed)) {
            throw new InvalidArgumentException('替换素材列表无效');
        }
        $replacements = [];
        foreach ($input as $replacement) {
            $key = is_array($replacement) ? ($replacement['key'] ?? null) : null;
            if (!is_string($key) || !isset($allowed[$key]) || isset($replacements[$key])) {
                throw new InvalidArgumentException('模板素材条目已变化，请重新打开后编辑');
            }
            $definition = $allowed[$key];
            $kind = $definition['kind'];
            if ($kind === 'material') {
                if (array_key_exists('item_id', $replacement)) {
                    throw new InvalidArgumentException('请选择与原素材类型相同的上传文件');
                }
                $file = self::requiredId($replacement['file_id'] ?? null);
                $source = MiniDramaTemplatePublishedMedia::catalogSource($tenant, $file, $definition['type']);
            } else {
                if (array_key_exists('file_id', $replacement)) {
                    throw new InvalidArgumentException('请选择共享角色或商品');
                }
                $id = self::requiredId($replacement['item_id'] ?? null);
                $source = MiniDramaPublishedTemplates::catalogSharedMaterial($kind, $id, $tenant, $definition['image_backed']);
            }
            $replacements[$key] = $definition + ['source' => $source];
        }
        foreach ($replacements as $key => $replacement) {
            if ($replacement['kind'] === 'material') {
                $replacements[$key]['source'] = MiniDramaTemplatePublishedMedia::copyToScope($replacement['source'], $tenant);
            }
        }
        return $replacements;
    }

    public static function changes(array $row, array $replacements): array
    {
        if ($replacements === []) {
            return [];
        }
        $template = new MiniDramaTemplate($row);
        $schema = (object)json_decode($row['form_schema_json'], flags: JSON_THROW_ON_ERROR);
        $labels = [];
        $imageAliases = [];
        if (MiniDramaPublishedTemplates::metadata($template) !== null) {
            $published = $schema->published_template;
            foreach ($replacements as $replacement) {
                $index = $replacement['index'];
                $source = $replacement['source'];
                $kind = $replacement['kind'];
                if ($kind === 'material') {
                    $published->references = (object)array_replace((array)$published->references, [$index => $source]);
                    $label = MiniDramaMaterialMentions::FILE_LABELS[MiniDramaReferenceMaterials::FILE_KINDS[$replacement['type']]];
                    $labels[$label][$index] = $source['name'];
                    continue;
                }
                $id = $replacement['original_id'];
                $item = ['id' => $id, 'bound_id' => $source['id']] + $source;
                if ($kind === 'role') {
                    $published->roles = (object)array_replace((array)$published->roles, [$index => $item]);
                } else {
                    $published->product = $item;
                }
                $labels[$kind === 'role' ? '角色' : '商品'][$id] = $source['name'];
            }
            $schema->published_template = $published;
        } else {
            $legacy = $schema->legacy_template;
            $originalNames = (array)($legacy->source_image_names ?? []);
            $legacySlots = (array)($legacy->material_slots ?? []);
            $typedCounts = [];
            foreach (self::definitions($row) as $item) {
                $original = $item['id_before_replacement'] ?? 0;
                if ($original > 0) {
                    $kind = $item['kind'];
                    $typedCounts[$kind][$original] = ($typedCounts[$kind][$original] ?? 0) + 1;
                }
            }
            foreach ($replacements as $replacement) {
                $index = $replacement['index'];
                $source = $replacement['source'];
                if ($replacement['kind'] === 'material') {
                    $existing = (array)($legacy->catalog_reference_media ?? []);
                    $previous = $existing[$index]->name ?? $replacement['name'];
                    $imageAliases[$index + 1] = ['previous' => [$originalNames[$index] ?? '', $previous], 'name' => $source['name']];
                    $legacy->catalog_reference_media = (object)array_replace($existing, [$index => $source]);
                    continue;
                }
                $binding = ['id' => $source['id'], 'tenant_id' => $source['shared_tenant'], 'name' => $source['name']];
                $existing = (array)($legacy->catalog_shared_materials ?? []);
                $previous = $existing[$index]->name ?? $replacement['name'];
                $legacy->catalog_shared_materials = (object)array_replace($existing, [$index => $binding]);
                foreach ($legacySlots[$index]->image_indices ?? [] as $imageIndex) {
                    $imageAliases[$imageIndex + 1] = ['previous' => [$originalNames[$imageIndex] ?? '', $previous], 'name' => $source['name']];
                }
                $original = $replacement['id_before_replacement'];
                $kind = $replacement['kind'];
                if (($typedCounts[$kind][$original] ?? 0) === 1) {
                    $labels[$kind === 'role' ? '角色' : '商品'][$original] = $source['name'];
                }
            }
            $schema->legacy_template = $legacy;
        }

        $changes = [];
        if ($labels !== [] || $imageAliases !== []) {
            $changes['script_template'] = self::rewriteNames((string)$row['script_template'], $labels, $imageAliases);
            $shots = json_decode($row['shots_json'], flags: JSON_THROW_ON_ERROR);
            foreach ((array)$shots as $shot) {
                if (!is_object($shot)) {
                    continue;
                }
                foreach (['prompt_template', 'dialogue'] as $field) {
                    if (is_string($shot->$field ?? null)) {
                        $shot->$field = self::rewriteNames($shot->$field, $labels, $imageAliases);
                    }
                }
            }
            $changes['shots_json'] = self::encode($shots);
            foreach ((array)($schema->catalog_generation ?? []) as $settings) {
                if (is_string($settings->prompt_template ?? null)) {
                    $settings->prompt_template = self::rewriteNames($settings->prompt_template, $labels, $imageAliases);
                }
            }
        }
        return $changes + ['form_schema_json' => self::encode($schema)];
    }

    public static function legacyBinding(array $legacy, int $index, int $tenant): array
    {
        $selected = $legacy['catalog_shared_materials'][$index] ?? [];
        $effectiveTenant = (int)($selected['tenant_id'] ?? $tenant);
        if (!in_array($effectiveTenant, [0, $tenant], true)) {
            throw new InvalidArgumentException('模板关联的共享角色或商品范围无效');
        }
        return ['id' => (int)($selected['id'] ?? $legacy['shared_material_ids'][$index] ?? 0), 'tenant_id' => $effectiveTenant];
    }

    public static function legacyReferenceIndices(array $legacy): array
    {
        $indices = [];
        foreach ($legacy['reference_images'] ?? [] as $index => $locator) {
            if (is_int($index) && $index >= 0 && is_array($locator)) {
                $indices[$index] = true;
            }
        }
        foreach ($legacy['material_slots'] ?? [] as $slot) {
            if (($slot['kind'] ?? '') !== 'reference') {
                continue;
            }
            foreach ($slot['image_indices'] ?? [] as $index) {
                if (is_int($index) && $index >= 0) {
                    $indices[$index] = true;
                }
            }
        }
        ksort($indices);
        return array_keys($indices);
    }

    private static function publishedItem(string $kind, int|string|null $index, array $item): array
    {
        return ['kind' => $kind, 'index' => $index, 'name' => $item['name'], 'original_id' => (int)$item['id'],
            'item_id' => ($item['shared_tenant'] ?? null) === null ? null : (int)($item['bound_id'] ?? $item['id']),
            'image_backed' => !empty($item['shared_cover_id']) || !empty($item['images'])];
    }

    private static function requiredId(mixed $id): int
    {
        return MiniDramaLibrary::id($id) ?? throw new InvalidArgumentException('请选择用于替换的素材');
    }

    private static function rewriteNames(string $text, array $labels, array $imageAliases): string
    {
        return preg_replace_callback(MiniDramaMaterialMentions::PATTERN, static function (array $match) use ($labels, $imageAliases): string {
            $name = $labels[$match[1]][$match[2]] ?? null;
            $alias = $match[1] === '图片' ? ($imageAliases[$match[2]] ?? null) : null;
            if ($alias !== null && $match[3] !== '') {
                $previous = array_map(static fn($value): string => MiniDramaMaterialMentions::name((string)$value), $alias['previous']);
                if (in_array(MiniDramaMaterialMentions::name($match[3]), $previous, true)) {
                    $name = $alias['name'];
                }
            }
            return $name === null ? $match[0] : MiniDramaMaterialMentions::token($match[1], (int)$match[2], $name);
        }, $text) ?? $text;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
