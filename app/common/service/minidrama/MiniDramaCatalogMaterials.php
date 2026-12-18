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
                    $items['material:' . $id] = ['kind' => 'material', 'index' => $id,
                        'mention_id' => $id, 'name' => $source['name'], 'type' => $type];
                }
            }
            return $items;
        }

        $legacy = $template->legacyTemplate();
        $mentionIds = self::legacyMentionIds($legacy);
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
                'mention_id' => $mentionIds[$index],
                'item_id' => $binding['id'] ?: null, 'image_backed' => $hasImage];
            foreach ($slot['image_indices'] ?? [] as $imageIndex) {
                $assigned[$imageIndex] = true;
            }
        }
        foreach (self::legacyReferenceIndices($legacy) as $index) {
            if (!isset($assigned[$index])) {
                $source = $legacy['catalog_reference_media'][$index] ?? [];
                $name = $source['name']
                    ?? $legacy['source_image_names'][$index] ?? ('参考图 ' . ($index + 1));
                $items['material:' . ($index + 1)] = ['kind' => 'material', 'index' => $index,
                    'mention_id' => $index + 1, 'name' => $name, 'type' => (int)($source['type'] ?? FileEnum::IMAGE_TYPE)];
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
                'cover_url' => $display['cover_url'] ?? $display['url'] ?? '', 'mention_id' => (int)$item['mention_id']];
            if ($kind === 'material') {
                $slot['media_type'] = MiniDramaReferenceMaterials::FILE_KINDS[$item['type']];
            } else {
                $slot['item_id'] = $item['item_id'];
            }
            $slots[] = $slot;
        }
        return $slots;
    }

    public static function nextMentionId(array $row): int
    {
        $legacy = (new MiniDramaTemplate($row))->legacyTemplate();
        $images = array_keys(($legacy['reference_images'] ?? []) + ($legacy['catalog_reference_media'] ?? []));
        return 1 + max([0, ...array_column(self::definitions($row), 'mention_id'),
            ...array_values($legacy['catalog_mention_ids'] ?? []),
            ...array_map(static fn(int $index): int => $index + 1, array_filter($images, 'is_int'))]);
    }

    public static function stage(array $row, int $tenant, array $input): array
    {
        $allowed = self::definitions($row);
        $replacementInput = self::editList($input, 'material_replacements');
        $additionInput = self::editList($input, 'material_additions');
        $removalInput = self::editList($input, 'material_removals');
        $removed = [];
        foreach ($removalInput as $key) {
            if (!is_string($key) || !isset($allowed[$key]) || isset($removed[$key])) {
                throw new InvalidArgumentException('模板素材条目已变化，请重新打开后编辑');
            }
            $removed[$key] = $allowed[$key];
            unset($allowed[$key]);
        }
        if (count($replacementInput) > count($allowed)) {
            throw new InvalidArgumentException('替换素材列表无效');
        }
        $replacements = [];
        foreach ($replacementInput as $replacement) {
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

        $added = [];
        $minimumId = $additionInput === [] ? 1 : self::nextMentionId($row);
        foreach ($additionInput as $addition) {
            if (!is_array($addition)) {
                throw new InvalidArgumentException('新增素材格式无效');
            }
            $id = self::requiredId($addition['mention_id'] ?? null);
            $kind = $addition['kind'] ?? null;
            if ($id < $minimumId || isset($added[$id]) || !in_array($kind, ['role', 'product', 'material'], true)) {
                throw new InvalidArgumentException('新增素材的引用已变化，请重新打开后编辑');
            }
            $item = ['kind' => $kind, 'mention_id' => $id];
            if ($kind === 'material') {
                $type = array_search($addition['media_type'] ?? null, MiniDramaReferenceMaterials::FILE_KINDS, true);
                if ($type === false || array_key_exists('item_id', $addition)) {
                    throw new InvalidArgumentException('请选择图片、视频或音频文件');
                }
                $item['type'] = $type;
                $item['source'] = MiniDramaTemplatePublishedMedia::catalogSource($tenant,
                    self::requiredId($addition['file_id'] ?? null), $type);
            } else {
                if (array_key_exists('file_id', $addition)) {
                    throw new InvalidArgumentException('请选择共享角色或商品');
                }
                $item['source'] = MiniDramaPublishedTemplates::catalogSharedMaterial($kind,
                    self::requiredId($addition['item_id'] ?? null), $tenant, false);
            }
            $added[$id] = $item;
        }

        if ($added !== [] || $removed !== []) {
            $counts = array_count_values(array_column(array_merge($allowed, $added), 'kind'));
            if (($counts['product'] ?? 0) > 1 || ($counts['material'] ?? 0) > 30) {
                throw new InvalidArgumentException('模板最多关联一个商品和 30 个参考素材');
            }
            if ((new MiniDramaTemplate($row))->legacyTemplate() !== [] && array_sum($counts) > 30) {
                throw new InvalidArgumentException('旧模板最多关联 30 个素材');
            }
        }

        $copy = static function (array $item) use ($tenant): array {
            if ($item['kind'] === 'material') {
                $item['source'] = MiniDramaTemplatePublishedMedia::copyToScope($item['source'], $tenant);
            }
            return $item;
        };
        return ['replacements' => array_map($copy, $replacements), 'additions' => array_map($copy, $added), 'removals' => $removed];
    }

    private static function editList(array $input, string $key): array
    {
        $items = array_key_exists($key, $input) ? $input[$key] : [];
        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentException('素材编辑列表无效');
        }
        return $items;
    }

    public static function changes(array $row, array $edits): array
    {
        ['replacements' => $replacements, 'additions' => $additions, 'removals' => $removed] = $edits;
        if ($replacements === [] && $additions === [] && $removed === []) {
            return [];
        }
        $template = new MiniDramaTemplate($row);
        $schema = (object)json_decode($row['form_schema_json'], flags: JSON_THROW_ON_ERROR);
        $labels = [];
        $imageAliases = [];
        $isPublished = MiniDramaPublishedTemplates::metadata($template) !== null;
        $removedLabels = [];
        foreach ($removed as $item) {
            $removedLabels[self::mentionLabel($item)][$item['mention_id']] = true;
        }
        if ($isPublished) {
            $published = $schema->published_template;
            $roles = (array)$published->roles;
            $references = (array)$published->references;
            foreach ($removed as $item) {
                $index = $item['index'];
                if ($item['kind'] === 'role') {
                    unset($roles[$index]);
                } elseif ($item['kind'] === 'material') {
                    unset($references[$index]);
                } else {
                    $published->product = null;
                }
            }
            foreach (array_merge($replacements, $additions) as $change) {
                $index = $change['index'] ?? $change['mention_id'];
                $source = $change['source'];
                $kind = $change['kind'];
                if ($kind === 'material') {
                    $references[$index] = $source;
                    $label = self::mentionLabel($change);
                    $labels[$label][$index] = $source['name'];
                    continue;
                }
                $id = $change['mention_id'];
                $item = ['id' => $id, 'bound_id' => $source['id']] + $source;
                if ($kind === 'role') {
                    $roles[$index] = $item;
                } else {
                    $published->product = $item;
                }
                $labels[self::mentionLabel($change)][$id] = $source['name'];
            }
            $published->roles = (object)$roles;
            $published->references = (object)$references;
            $schema->published_template = $published;
        } else {
            $legacy = $schema->legacy_template ?? (object)[];
            $originalNames = (array)($legacy->source_image_names ?? []);
            $legacySlots = (array)($legacy->material_slots ?? []);
            if ($removed !== [] || $additions !== []) {
                $legacy->catalog_mention_ids = (object)self::legacyMentionIds($template->legacyTemplate());
                $removedImages = self::removeLegacyMaterials($legacy, $legacySlots, $removed);
                foreach ($removedImages as $index) {
                    $removedLabels['图片'][$index + 1] = true;
                }
                foreach ($additions as $item) {
                    $source = $item['source'];
                    $id = $item['mention_id'];
                    if ($item['kind'] === 'material') {
                        $legacy->catalog_reference_media = (object)array_replace((array)($legacy->catalog_reference_media ?? []), [$id - 1 => $source]);
                        continue;
                    }
                    $index = count($legacySlots);
                    $legacySlots[] = (object)['kind' => $item['kind'], 'name' => $source['name'], 'image_indices' => []];
                    $legacy->catalog_shared_materials = (object)array_replace((array)($legacy->catalog_shared_materials ?? []),
                        [$index => self::legacySource($source)]);
                    $legacy->catalog_mention_ids->{$index} = $id;
                }
                $legacy->material_slots = $legacySlots;
            }
            foreach ($replacements as $replacement) {
                $index = $replacement['index'];
                $source = $replacement['source'];
                if ($replacement['kind'] === 'material') {
                    $existing = (array)($legacy->catalog_reference_media ?? []);
                    $labels[self::mentionLabel($replacement)][$index + 1] = $source['name'];
                    $legacy->catalog_reference_media = (object)array_replace($existing, [$index => $source]);
                    continue;
                }
                $binding = self::legacySource($source);
                $existing = (array)($legacy->catalog_shared_materials ?? []);
                $previous = $existing[$index]->name ?? $replacement['name'];
                $legacy->catalog_shared_materials = (object)array_replace($existing, [$index => $binding]);
                foreach ($legacySlots[$index]->image_indices ?? [] as $imageIndex) {
                    $imageAliases[$imageIndex + 1] = ['previous' => [$originalNames[$imageIndex] ?? '', $previous], 'name' => $source['name']];
                }
                $labels[self::mentionLabel($replacement)][$replacement['mention_id']] = $source['name'];
            }
            $schema->legacy_template = $legacy;
        }

        $changes = [];
        if ($labels !== [] || $imageAliases !== [] || $removedLabels !== []) {
            $rewrite = static fn(string $text): string => self::rewriteMentions($text, $labels, $imageAliases, $removedLabels);
            $changes['script_template'] = $rewrite((string)$row['script_template']);
            $shots = json_decode($row['shots_json'], flags: JSON_THROW_ON_ERROR);
            foreach ((array)$shots as $shot) {
                if (!is_object($shot)) {
                    continue;
                }
                foreach (['prompt_template', 'dialogue'] as $field) {
                    if (is_string($shot->$field ?? null)) {
                        $shot->$field = $rewrite($shot->$field);
                    }
                }
                if ($isPublished && $removedLabels !== []) {
                    if (isset($shot->role_ids)) {
                        $shot->role_ids = array_values(array_diff((array)$shot->role_ids, array_keys($removedLabels['角色'] ?? [])));
                    }
                    if (isset($removedLabels['商品'])) {
                        $productId = $published->product['id'] ?? null;
                        $text = ($shot->prompt_template ?? '') . "\n" . ($shot->dialogue ?? '');
                        $shot->use_product = $productId !== null
                            && preg_match('/@商品\h*「' . (int)$productId . '·/u', $text) === 1;
                    }
                    if (isset($shot->reference_file_ids)) {
                        $files = ($removedLabels['图片'] ?? []) + ($removedLabels['视频'] ?? []) + ($removedLabels['音频'] ?? []);
                        $shot->reference_file_ids = array_values(array_diff((array)$shot->reference_file_ids, array_keys($files)));
                    }
                }
            }
            $changes['shots_json'] = self::encode($shots);
            foreach ((array)($schema->catalog_generation ?? []) as $settings) {
                if (is_string($settings->prompt_template ?? null)) {
                    $settings->prompt_template = $rewrite($settings->prompt_template);
                }
            }
        }
        return $changes + ['form_schema_json' => self::encode($schema)];
    }

    private static function removeLegacyMaterials(object $legacy, array &$slots, array $removed): array
    {
        if ($removed === []) {
            return [];
        }
        $images = [];
        $slotsToRemove = [];
        foreach ($removed as $item) {
            $index = $item['index'];
            if ($item['kind'] === 'material') {
                $images[] = $index;
            } else {
                $slotsToRemove[] = $index;
                array_push($images, ...($slots[$index]->image_indices ?? []));
            }
        }
        foreach ($slots as $index => $slot) {
            if (($slot->kind ?? null) === 'reference' && array_intersect($slot->image_indices, $images) !== []) {
                $slotsToRemove[] = $index;
            }
        }
        $shared = (array)($legacy->catalog_shared_materials ?? []);
        foreach ($slotsToRemove as $index) {
            // Keep the surviving slots at their original indices.
            $slots[$index] = null;
            unset($shared[$index]);
        }
        $legacy->catalog_shared_materials = (object)$shared;
        $locators = (array)($legacy->reference_images ?? []);
        $references = (array)($legacy->catalog_reference_media ?? []);
        foreach ($images as $index) {
            $locators[$index] = null;
            unset($references[$index]);
        }
        $legacy->reference_images = $locators;
        $legacy->catalog_reference_media = (object)$references;
        foreach (['shot_material_slots' => $slotsToRemove, 'shot_image_indices' => $images] as $field => $indices) {
            if (!isset($legacy->$field)) {
                continue;
            }
            $filtered = array_map(static fn($values): array => array_values(array_diff((array)$values, $indices)), (array)$legacy->$field);
            $legacy->$field = is_array($legacy->$field) ? $filtered : (object)$filtered;
        }
        return $images;
    }

    private static function legacySource(array $source): array
    {
        return ['id' => $source['id'], 'tenant_id' => $source['shared_tenant'], 'name' => $source['name']];
    }

    public static function mentionLabel(array $item): string
    {
        return match ($item['kind']) {
            'role' => '角色', 'product' => '商品',
            'material' => MiniDramaMaterialMentions::FILE_LABELS[MiniDramaReferenceMaterials::FILE_KINDS[$item['type']]],
        };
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

    public static function legacyMentionIds(array $legacy): array
    {
        $slots = [];
        $counts = [];
        foreach ($legacy['material_slots'] ?? [] as $index => $slot) {
            $kind = $slot['kind'] ?? '';
            if ($kind !== 'role' && $kind !== 'product') {
                continue;
            }
            $id = (int)($legacy['catalog_mention_ids'][$index] ?? $legacy['shared_material_ids'][$index] ?? 0);
            $slots[$index] = [$kind, $id];
            $counts[$kind][$id] = ($counts[$kind][$id] ?? 0) + 1;
        }

        // Keep identifiers already used in old prompts. Allocate an unused one for each ambiguous slot.
        $next = 1;
        $ids = [];
        foreach ($slots as $index => [$kind, $id]) {
            if ($id <= 0 || $counts[$kind][$id] > 1) {
                while (isset($counts[$kind][$next])) {
                    $next++;
                }
                $id = $next++;
            }
            $ids[$index] = $id;
        }
        return $ids;
    }

    public static function legacyReferenceIndices(array $legacy): array
    {
        $indices = [];
        foreach (array_replace($legacy['reference_images'] ?? [], $legacy['catalog_reference_media'] ?? []) as $index => $locator) {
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
        return ['kind' => $kind, 'index' => $index, 'name' => $item['name'], 'mention_id' => (int)$item['id'],
            'item_id' => ($item['shared_tenant'] ?? null) === null ? null : (int)($item['bound_id'] ?? $item['id']),
            'image_backed' => !empty($item['shared_cover_id']) || !empty($item['images'])];
    }

    private static function requiredId(mixed $id): int
    {
        return MiniDramaLibrary::id($id) ?? throw new InvalidArgumentException('请选择用于替换的素材');
    }

    private static function rewriteMentions(string $text, array $labels, array $imageAliases, array $removed): string
    {
        return preg_replace_callback(MiniDramaMaterialMentions::PATTERN, static function (array $match) use ($labels, $imageAliases, $removed): string {
            if (isset($removed[$match[1]][$match[2]])) {
                return '';
            }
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
