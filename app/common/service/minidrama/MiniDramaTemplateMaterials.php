<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaTemplate;
use app\common\service\app\aigc_micro_video\MicroVideoWorkbenchAssets;
use app\common\service\app\aigc_micro_video\MicroVideoWorkbenchRecords;
use InvalidArgumentException;
use think\facade\Db;

final class MiniDramaTemplateMaterials
{
    private static function normalizeSlots(mixed $raw, array $images, ?array $sharedIds): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count(array_filter($raw, static fn($slot): bool => $slot !== null)) > 30) {
            throw new InvalidArgumentException('模板素材分类格式无效');
        }
        $slots = [];
        $assigned = [];
        $hasProduct = false;
        foreach ($raw as $slotIndex => $slot) {
            if ($slot === null && $sharedIds !== null) {
                continue;
            }
            if (!is_array($slot)) {
                throw new InvalidArgumentException('模板素材分类格式无效');
            }
            $kind = $slot['kind'] ?? '';
            $name = $slot['name'] ?? '';
            $indices = $slot['image_indices'] ?? null;
            $prebound = $sharedIds !== null && $kind !== 'reference';
            if (!in_array($kind, ['role', 'product', 'reference'], true)
                || !is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 120
                || !is_array($indices) || !array_is_list($indices) || (!$prebound && $indices === [])
                || count($indices) > ($kind === 'product' ? 20 : 1)) {
                throw new InvalidArgumentException('模板素材分类的类型、名称或图片列表无效');
            }
            if ($prebound && (!is_int($sharedIds[$slotIndex] ?? null) || $sharedIds[$slotIndex] <= 0)) {
                throw new InvalidArgumentException('模板未绑定共享角色或商品');
            }
            if ($kind === 'product') {
                if ($hasProduct) throw new InvalidArgumentException('一个模板只能设置一个商品');
                $hasProduct = true;
            }
            foreach ($indices as $index) {
                if (!is_int($index) || $index < 0 || !is_array($images[$index] ?? null) || isset($assigned[$index])) {
                    throw new InvalidArgumentException('模板素材序号无效或已被分配');
                }
                $assigned[$index] = true;
            }
            $slots[$slotIndex] = ['kind' => $kind, 'name' => trim($name), 'image_indices' => $indices];
        }
        if ($slots !== [] && array_diff_key(array_filter($images, 'is_array'), $assigned) !== []) {
            throw new InvalidArgumentException('仍有图片未分配到角色、商品或参考素材');
        }
        return $slots;
    }

    public static function supported(MiniDramaTemplate $template): bool
    {
        try {
            return self::slots($template, $template->legacyTemplate()) !== [];
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function slots(MiniDramaTemplate $template, array $metadata): array
    {
        $images = $metadata['reference_images'] ?? [];
        $sharedIds = $metadata['shared_material_ids'] ?? [];
        if (!is_array($images) || !is_array($sharedIds)) {
            throw new InvalidArgumentException('模板素材配置无效');
        }
        if ((int)$template['tenant_id'] === 0) {
            foreach (array_filter($images, 'is_array') as $image) {
                if (!isset($image['platform_file_id']) && !isset($image['static_path'])) {
                    throw new InvalidArgumentException('平台模板素材归属无效');
                }
            }
        }
        $shared = (int)$template['tenant_id'] === 0 || (int)$template['user_id'] === 0;
        $slots = $metadata['material_slots'] ?? [];
        if ($shared && is_array($slots) && array_is_list($slots)) {
            $tenant = (int)$template['tenant_id'];
            foreach ($metadata['catalog_shared_materials'] ?? [] as $index => $binding) {
                if (isset($slots[$index])) {
                    $sharedIds[$index] = MiniDramaCatalogMaterials::legacyBinding($metadata, $index, $tenant)['id'];
                }
            }
            $images = array_replace($images, $metadata['catalog_reference_media'] ?? []);
            $assigned = [];
            foreach ($slots as $slot) {
                foreach ($slot['image_indices'] ?? [] as $index) {
                    $assigned[$index] = true;
                }
            }
            foreach ($images as $index => $locator) {
                if (is_array($locator) && !isset($assigned[$index])) {
                    $name = MiniDramaMaterialMentions::name((string)($metadata['source_image_names'][$index] ?? ''));
                    $name = $name === '' ? ('参考图 ' . ($index + 1)) : mb_substr($name, 0, 120);
                    $slots[] = ['kind' => 'reference', 'name' => $name, 'image_indices' => [$index]];
                }
            }
        }
        return self::normalizeSlots($slots, $images, $shared ? $sharedIds : null);
    }

    public static function prepare(int $user, int $templateId): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        $template = MiniDramaTemplates::available($user, $templateId);
        $published = MiniDramaPublishedTemplates::metadata($template);
        if ($published !== null) {
            return MiniDramaPublishedTemplates::prepare($user, $template, $published);
        }
        $native = MiniDramaProjectTemplates::ownedMetadata($user, $template);
        if (isset($native['source_project_id'])) {
            return MiniDramaProjectTemplates::prepare($user, $template, $native);
        }
        $ownerTenant = (int)$template['tenant_id'];
        $owner = (int)$template['user_id'];
        $metadata = $template->legacyTemplate();
        $slots = self::slots($template, $metadata);
        if ($tenant <= 0 || ($ownerTenant !== 0 && $ownerTenant !== $tenant) || $slots === []) {
            throw new InvalidArgumentException('模板未配置素材分组');
        }
        $shared = $ownerTenant === 0 || $owner === 0;
        $copiedImages = [];
        foreach ($slots as $slot) {
            if (!$shared || $slot['kind'] === 'reference') {
                foreach ($slot['image_indices'] as $index) {
                    $copiedImages[$index] = $metadata['reference_images'][$index] ?? null;
                }
            }
        }
        $archived = $shared ? ($metadata['catalog_reference_media'] ?? []) : [];
        $legacyImages = array_diff_key($copiedImages, $archived);
        if ($ownerTenant !== 0 && $legacyImages !== []) {
            self::verifiedLegacySource($tenant, $user, $shared, $metadata, $legacyImages);
        }
        $files = self::copyImages($tenant, $user, $templateId, $ownerTenant, (int)($metadata['source_id'] ?? 0), $legacyImages);
        foreach (array_intersect_key($archived, $copiedImages) as $index => $source) {
            $files[$index] = MiniDramaTemplatePublishedMedia::copyToUser($source, $tenant, $user);
        }

        return Db::transaction(static function () use ($user, $tenant, $ownerTenant, $templateId, $template,
            $owner, $metadata, $slots, $files, $shared): array {
            // 素材复制可能涉及存储请求，在写入用户资料前确认模板仍为同一个版本。
            $locked = Db::name('minidrama_template')->where(['tenant_id' => $ownerTenant,
                'user_id' => $owner, 'id' => $templateId, 'enabled' => 1])
                ->whereNull('delete_time')->lock(true)->find();
            if (!$locked || $locked['form_schema_json'] !== $template->getData('form_schema_json')
                || $locked['shots_json'] !== $template->getData('shots_json')
                || $locked['script_template'] !== $template->getData('script_template')) {
                throw new InvalidArgumentException('模板已变化，请刷新后重新使用');
            }
            $productId = null;
            $roleIds = [];
            $references = [];
            $bindings = [];
            $slotBindings = [];
            $typedSlots = [];
            $mentionIds = $shared ? MiniDramaCatalogMaterials::legacyMentionIds($metadata) : [];
            $names = (array)($metadata['source_image_names'] ?? []);
            foreach ($slots as $slotIndex => $slot) {
                if ($slot['kind'] === 'reference') {
                    $imageIndex = $slot['image_indices'][0];
                    $id = $files[$imageIndex];
                    $name = ($shared ? ($metadata['catalog_reference_media'][$imageIndex]['name'] ?? null) : null) ?? $slot['name'];
                    $contents = MiniDramaReferenceMaterials::describe($user, [$id]);
                    if (count($contents) !== 1) throw new InvalidArgumentException('模板参考图不可用');
                    $references[$id] = array_replace($contents[0], ['name' => $name]);
                    $binding = ['label' => MiniDramaMaterialMentions::FILE_LABELS[$contents[0]['kind']], 'id' => $id, 'name' => $name];
                } else {
                    if ($shared) {
                        $chosen = MiniDramaCatalogMaterials::legacyBinding($metadata, $slotIndex, $ownerTenant);
                        $item = self::sharedItem($slot['kind'], $chosen['tenant_id'], $chosen['id']);
                    } else {
                        $item = self::library($slot['kind'], $user, $tenant, $slot['name'],
                            array_map(static fn(int $index): int => $files[$index], $slot['image_indices']));
                    }
                    $id = (int)$item['id'];
                    if ($slot['kind'] === 'product') {
                        $productId = $id;
                    } else {
                        $roleIds[] = $id;
                    }
                    $binding = ['label' => $slot['kind'] === 'product' ? '商品' : '角色', 'id' => $id, 'name' => $item['name']];
                    if (isset($mentionIds[$slotIndex])) {
                        $typedSlots[$binding['label']][$mentionIds[$slotIndex]] = $slotIndex;
                    }
                }
                foreach ($slot['image_indices'] as $index) {
                    $bindings[$index] = $binding;
                    if ($shared) {
                        $isReference = $slot['kind'] === 'reference';
                        if ($isReference || isset($metadata['catalog_shared_materials'][$slotIndex])) {
                            $names[$index] = ['original' => $names[$index] ?? '',
                                'replacement' => MiniDramaMaterialMentions::name($binding['name']), 'reference' => $isReference];
                        }
                    }
                }
                $slotBindings[$slotIndex] = $binding;
            }
            $scriptIndices = [];
            $scriptSlots = [];
            $scriptText = self::rewrite((string)$template['script_template'], $bindings, $names, $scriptIndices, $typedSlots, $slotBindings, $scriptSlots);
            $shots = [];
            foreach (MiniDramaTemplates::shotDefaults($template) as $shot) {
                $indices = self::originalShotIndices($metadata, $shot['key']);
                $mentionedSlots = [];
                $shot['prompt_template'] = self::rewrite((string)$shot['prompt_template'], $bindings, $names, $indices, $typedSlots, $slotBindings, $mentionedSlots);
                $shot['dialogue'] = self::rewrite((string)$shot['dialogue'], $bindings, $names, $indices, $typedSlots, $slotBindings, $mentionedSlots);
                $shot['role_ids'] = [];
                $shot['use_product'] = false;
                $shot['reference_file_ids'] = [];
                $shotBindings = self::shotSlotBindings($metadata, $shot['key'], $slotBindings);
                foreach (array_unique($mentionedSlots) as $slotIndex) {
                    $shotBindings[] = $slotBindings[$slotIndex];
                }
                foreach (array_unique($indices) as $index) {
                    if (isset($bindings[$index])) {
                        $shotBindings[] = $bindings[$index];
                    }
                }
                foreach ($shotBindings as $binding) {
                    if ($binding['label'] === '角色') $shot['role_ids'][] = $binding['id'];
                    if ($binding['label'] === '商品') $shot['use_product'] = true;
                    if (in_array($binding['label'], MiniDramaMaterialMentions::FILE_LABELS, true)) $shot['reference_file_ids'][] = $binding['id'];
                }
                $shot['role_ids'] = array_values(array_unique($shot['role_ids']));
                $shot['reference_file_ids'] = array_values(array_unique($shot['reference_file_ids']));
                $shots[] = $shot;
            }
            return ['role_ids' => array_values(array_unique($roleIds)), 'product_id' => $productId,
                'reference_materials' => array_values($references), 'script_text' => $scriptText, 'shots' => $shots];
        });
    }

    private static function verifiedLegacySource(int $tenant, int $user, bool $shared, array $metadata, array $locators): void
    {
        $legacy = MicroVideoWorkbenchRecords::owned($tenant, $user, 'template', (int)($metadata['source_id'] ?? 0));
        if ($shared && ($legacy['visibility'] !== 'tenant' || (int)$legacy['status'] !== 1)) {
            throw new InvalidArgumentException('原模板已停止租户共享，请重新核对素材');
        }
        $images = json_decode($legacy['body_json'], true, flags: JSON_THROW_ON_ERROR)['images'] ?? [];
        $media = new MiniDramaLegacyTemplateMedia($tenant, (int)$legacy['user_id']);
        foreach (array_filter($locators, 'is_array') as $index => $locator) {
            $image = $images[$index] ?? '';
            $value = is_array($image) ? (($image['uri'] ?? '') ?: ($image['url'] ?? '')) : $image;
            $current = $media->locator((string)$value, FileEnum::IMAGE_TYPE);
            if ($current !== $locator) {
                throw new InvalidArgumentException('旧模板素材已变化，请核对后重新迁移');
            }
        }
    }

    private static function copyImages(int $tenant, int $user, int $templateId, int $ownerTenant, int $sourceId, array $locators): array
    {
        $files = [];
        foreach ($locators as $index => $locator) {
            if ($ownerTenant === 0 || isset($locator['static_path'])) {
                $files[$index] = MiniDramaTemplateReferenceCopies::copy($tenant, $user, $templateId, $locator);
                continue;
            }
            $copy = MicroVideoWorkbenchAssets::importAsset($tenant, $user, ['kind' => 'template',
                'id' => $sourceId, 'image_index' => $index]);
            $id = (int)Db::name('tenant_file')->where(['tenant_id' => $tenant, 'source_id' => $user,
                'source' => FileEnum::SOURCE_USER, 'type' => FileEnum::IMAGE_TYPE, 'uri' => $copy['uri']])
                ->whereRaw('(delete_time IS NULL OR delete_time=0)')->order('id', 'desc')->value('id');
            if ($id <= 0) throw new InvalidArgumentException('无法取得当前用户可用的模板素材');
            $files[$index] = $id;
        }
        return $files;
    }

    private static function sharedItem(string $kind, int $tenant, int $id): array
    {
        $table = $kind === 'role' ? 'minidrama_role' : 'minidrama_product';
        $item = Db::name($table)->where(['tenant_id' => $tenant, 'user_id' => 0, 'id' => $id])
            ->whereNull('delete_time')->field('id,name')->find();
        if (!$item) {
            throw new InvalidArgumentException('模板关联的共享角色或商品不存在');
        }
        return $item;
    }

    private static function shotSlotBindings(array $metadata, string $key, array $bindings): array
    {
        $indices = $metadata['shot_material_slots'][$key] ?? [];
        if (!is_array($indices) || !array_is_list($indices)) {
            throw new InvalidArgumentException('分镜素材列表无效');
        }
        $items = [];
        foreach ($indices as $index) {
            if (!is_int($index) || !isset($bindings[$index])) {
                throw new InvalidArgumentException('分镜引用的模板素材不存在');
            }
            $items[] = $bindings[$index];
        }
        return $items;
    }

    private static function originalShotIndices(array $metadata, string $key): array
    {
        $original = (array)($metadata['shot_image_indices'] ?? []);
        if (isset($original[$key])) {
            return array_map('intval', (array)$original[$key]);
        }
        if (!array_is_list($original) || !preg_match('/\Alegacy-([1-9]\d*)\z/', $key, $matches)) {
            return [];
        }
        return array_map('intval', (array)($original[(int)$matches[1] - 1] ?? []));
    }

    private static function library(string $kind, int $user, int $tenant, string $name, array $files): array
    {
        $condition = ['tenant_id' => $tenant, 'user_id' => $user];
        $items = Db::name('minidrama_asset')->where($condition + ['target_kind' => $kind, 'file_id' => $files[0]])
            ->whereNull('delete_time')->column('target_id');
        $existing = $items === [] ? null : Db::name('minidrama_' . $kind)->where($condition)
            ->whereIn('id', $items)->whereNull('delete_time')->order('id', 'asc')->field('id,name,description')->find();
        if (!$existing) {
            return MiniDramaLibrary::save($kind, $user, ['name' => $name, 'file_ids' => array_values(array_unique($files))]);
        }
        if ($kind === 'product') {
            $present = MiniDramaLibrary::assets($kind, $user, (int)$existing['id'])->column('file_id');
            $missing = array_values(array_diff($files, $present));
            if ($missing !== []) return MiniDramaLibrary::save($kind, $user, $existing + ['file_ids' => $missing]);
        }
        return $existing;
    }

    private static function rewrite(
        string $text,
        array $bindings,
        array $names,
        array &$indices,
        array $typedSlots,
        array $slotBindings,
        array &$mentionedSlots
    ): string {
        return preg_replace_callback(MiniDramaMaterialMentions::PATTERN, static function (array $match) use (
            $bindings, $names, &$indices, $typedSlots, $slotBindings, &$mentionedSlots
        ): string {
            if ($match[1] === '角色' || $match[1] === '商品') {
                $slot = $typedSlots[$match[1]][$match[2]] ?? null;
                if ($slot === null) {
                    return $match[0];
                }
                $mentionedSlots[] = $slot;
                $binding = $slotBindings[$slot];
            } else {
                $index = (int)$match[2] - 1;
                $binding = $bindings[$index] ?? null;
                $aliases = $names[$index] ?? '';
                $original = is_array($aliases) ? $aliases['original'] : $aliases;
                $matchesOriginal = $original !== '' ? $original === $match[3] : in_array($index, $indices, true);
                $matchesReplacement = is_array($aliases) && $aliases['replacement'] === MiniDramaMaterialMentions::name($match[3]);
                $matchesReference = !empty($aliases['reference']) && $binding !== null && $binding['label'] === $match[1];
                $matchesLegacyImage = $binding !== null && $match[1] === '图片' && ($matchesOriginal || $matchesReplacement)
                    && in_array($binding['label'], ['角色', '商品', '图片'], true);
                if ($binding === null || (!$matchesReference && !$matchesLegacyImage)) {
                    return $match[0];
                }
                $indices[] = $index;
            }
            return MiniDramaMaterialMentions::token($binding['label'], $binding['id'], $binding['name']);
        }, $text) ?? $text;
    }
}
