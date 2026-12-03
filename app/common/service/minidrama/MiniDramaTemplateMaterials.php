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
    public static function normalizeSlots(mixed $raw, array $images): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > 30) {
            throw new InvalidArgumentException('模板素材分类格式无效');
        }
        $slots = [];
        $assigned = [];
        $hasProduct = false;
        foreach ($raw as $slot) {
            if (!is_array($slot)) {
                throw new InvalidArgumentException('模板素材分类格式无效');
            }
            $kind = $slot['kind'] ?? '';
            $name = $slot['name'] ?? '';
            $indices = $slot['image_indices'] ?? null;
            if (!in_array($kind, ['role', 'product', 'reference'], true)
                || !is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 120
                || !is_array($indices) || !array_is_list($indices) || $indices === []
                || count($indices) > ($kind === 'product' ? 20 : 1)) {
                throw new InvalidArgumentException('模板素材分类的类型、名称或图片列表无效');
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
            $slots[] = ['kind' => $kind, 'name' => trim($name), 'image_indices' => $indices];
        }
        if ($slots !== [] && array_diff_key(array_filter($images, 'is_array'), $assigned) !== []) {
            throw new InvalidArgumentException('仍有图片未分配到角色、商品或参考素材');
        }
        return $slots;
    }

    public static function supported(MiniDramaTemplate $template): bool
    {
        $metadata = $template->legacyTemplate();
        $images = $metadata['reference_images'] ?? [];
        if (!is_array($images) || empty($metadata['material_slots'])) {
            return false;
        }
        try {
            $slots = self::normalizeSlots($metadata['material_slots'], $images);
        } catch (InvalidArgumentException) {
            return false;
        }
        if ((int)$template['tenant_id'] === 0) {
            foreach (array_filter($images, 'is_array') as $image) {
                if (!isset($image['platform_file_id']) && !isset($image['static_path'])) return false;
            }
        }
        return $slots !== [];
    }

    public static function prepare(int $user, int $templateId): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        $template = MiniDramaTemplates::available($user, $templateId);
        $ownerTenant = (int)$template['tenant_id'];
        $owner = (int)$template['user_id'];
        if ($tenant <= 0 || ($ownerTenant !== 0 && $ownerTenant !== $tenant) || !self::supported($template)) {
            throw new InvalidArgumentException('模板未配置素材分组');
        }
        $metadata = $template->legacyTemplate();
        $slots = self::normalizeSlots($metadata['material_slots'], $metadata['reference_images']);
        $shared = $ownerTenant === 0 || $owner === 0;
        $copiedImages = [];
        foreach ($slots as $slot) {
            if (!$shared || $slot['kind'] === 'reference') {
                foreach ($slot['image_indices'] as $index) {
                    $copiedImages[$index] = $metadata['reference_images'][$index];
                }
            }
        }
        if ($ownerTenant !== 0 && $copiedImages !== []) {
            self::verifiedLegacySource($tenant, $user, $shared, $metadata, $copiedImages);
        }
        $files = self::copyImages($tenant, $user, $templateId, $ownerTenant, (int)($metadata['source_id'] ?? 0), $copiedImages);

        return Db::transaction(static function () use ($user, $tenant, $ownerTenant, $templateId, $template,
            $owner, $metadata, $slots, $files, $shared): array {
            $sourceMedia = $shared && $ownerTenant > 0 && !isset($metadata['shared_material_ids'])
                ? self::verifiedLegacySource($tenant, $user, true, $metadata, $metadata['reference_images'], true)
                : null;
            // 素材复制可能涉及存储请求，在写入用户资料前确认模板仍为同一个版本。
            $locked = Db::name('minidrama_template')->where(['tenant_id' => $ownerTenant,
                'user_id' => $owner, 'id' => $templateId, 'enabled' => 1])
                ->whereNull('delete_time')->lock(true)->find();
            if (!$locked || $locked['shots_json'] !== $template->getData('shots_json')
                || $locked['script_template'] !== $template->getData('script_template')) {
                throw new InvalidArgumentException('模板已变化，请刷新后重新使用');
            }
            $schema = json_decode($locked['form_schema_json'], flags: JSON_THROW_ON_ERROR);
            if ($locked['form_schema_json'] !== $template->getData('form_schema_json')) {
                // 另一个用户可能刚初始化共享资料。重用它，但拒绝其他模板变动。
                $prior = json_decode($template->getData('form_schema_json'), flags: JSON_THROW_ON_ERROR);
                $latestIds = $schema->legacy_template->shared_material_ids ?? null;
                unset($schema->legacy_template->shared_material_ids, $prior->legacy_template->shared_material_ids);
                if (!$shared || $latestIds === null || $schema != $prior) {
                    throw new InvalidArgumentException('模板已变化，请刷新后重新使用');
                }
                $schema->legacy_template->shared_material_ids = $latestIds;
                $metadata['shared_material_ids'] = (array)$latestIds;
            }
            $sharedItems = $shared ? self::sharedItems($ownerTenant, $metadata, $slots, $sourceMedia) : [];
            if ($shared) {
                $sharedIds = array_map(static fn(array $item): int => (int)$item['id'], $sharedItems);
                if (($metadata['shared_material_ids'] ?? null) !== $sharedIds) {
                    $schema->legacy_template->shared_material_ids = $sharedIds;
                    Db::name('minidrama_template')->where('id', $templateId)->update([
                        'form_schema_json' => json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ]);
                }
            }
            $productId = null;
            $roleIds = [];
            $references = [];
            $bindings = [];
            foreach ($slots as $slotIndex => $slot) {
                if ($slot['kind'] === 'reference') {
                    $ids = [$files[$slot['image_indices'][0]]];
                    $contents = MiniDramaReferenceMaterials::describe($user, $ids);
                    if (count($contents) !== 1) throw new InvalidArgumentException('模板参考图不可用');
                    $references[$ids[0]] = array_replace($contents[0], ['name' => $slot['name']]);
                    $binding = ['label' => '图片', 'id' => $ids[0], 'name' => $slot['name']];
                } else {
                    $item = $shared ? $sharedItems[$slotIndex] : self::library($slot['kind'], $user, $tenant, $slot['name'],
                        array_map(static fn(int $index): int => $files[$index], $slot['image_indices']));
                    $id = (int)$item['id'];
                    if ($slot['kind'] === 'product') {
                        $productId = $id;
                    } else {
                        $roleIds[] = $id;
                    }
                    $binding = ['label' => $slot['kind'] === 'product' ? '商品' : '角色', 'id' => $id, 'name' => $item['name']];
                }
                foreach ($slot['image_indices'] as $index) {
                    $bindings[$index] = $binding;
                }
            }

            $names = (array)($metadata['source_image_names'] ?? []);
            $scriptIndices = [];
            $scriptText = self::rewrite((string)$template['script_template'], $bindings, $names, $scriptIndices);
            $shots = [];
            foreach (MiniDramaTemplates::shotDefaults($template) as $shot) {
                $indices = self::originalShotIndices($metadata, $shot['key']);
                $shot['prompt_template'] = self::rewrite((string)$shot['prompt_template'], $bindings, $names, $indices);
                $shot['dialogue'] = self::rewrite((string)$shot['dialogue'], $bindings, $names, $indices);
                $shot['role_ids'] = [];
                $shot['use_product'] = false;
                $shot['reference_file_ids'] = [];
                foreach (array_unique($indices) as $index) {
                    $binding = $bindings[$index] ?? null;
                    if ($binding === null) continue;
                    if ($binding['label'] === '角色') $shot['role_ids'][] = $binding['id'];
                    if ($binding['label'] === '商品') $shot['use_product'] = true;
                    if ($binding['label'] === '图片') $shot['reference_file_ids'][] = $binding['id'];
                }
                $shot['role_ids'] = array_values(array_unique($shot['role_ids']));
                $shot['reference_file_ids'] = array_values(array_unique($shot['reference_file_ids']));
                $shots[] = $shot;
            }
            return ['role_ids' => array_values(array_unique($roleIds)), 'product_id' => $productId,
                'reference_materials' => array_values($references), 'script_text' => $scriptText, 'shots' => $shots];
        });
    }

    private static function verifiedLegacySource(int $tenant, int $user, bool $shared, array $metadata, array $locators,
        bool $lock = false): MiniDramaLegacyTemplateMedia
    {
        $legacy = MicroVideoWorkbenchRecords::owned($tenant, $user, 'template', (int)($metadata['source_id'] ?? 0), lock: $lock);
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
        return $media;
    }

    private static function copyImages(int $tenant, int $user, int $templateId, int $ownerTenant, int $sourceId, array $locators): array
    {
        $files = [];
        foreach ($locators as $index => $locator) {
            if ($ownerTenant === 0 || isset($locator['static_path'])) {
                $copy = MicroVideoWorkbenchAssets::copyPlatformTemplateImage($tenant, $user, $templateId,
                    MiniDramaLegacyTemplateMedia::platformImageSource($locator));
            } else {
                $copy = MicroVideoWorkbenchAssets::importAsset($tenant, $user, ['kind' => 'template',
                    'id' => $sourceId, 'image_index' => $index]);
            }
            $id = (int)Db::name('tenant_file')->where(['tenant_id' => $tenant, 'source_id' => $user,
                'source' => FileEnum::SOURCE_USER, 'type' => FileEnum::IMAGE_TYPE, 'uri' => $copy['uri']])
                ->whereRaw('(delete_time IS NULL OR delete_time=0)')->order('id', 'desc')->value('id');
            if ($id <= 0) throw new InvalidArgumentException('无法取得当前用户可用的模板素材');
            $files[$index] = $id;
        }
        return $files;
    }

    /** The caller holds the template/source lock and writes these bindings with the template. */
    public static function publishShared(int $tenant, array $metadata, array $slots, MiniDramaLegacyTemplateMedia $sourceMedia): array
    {
        return array_map(static fn(array $item): int => (int)$item['id'], self::sharedItems($tenant, $metadata, $slots, $sourceMedia));
    }

    private static function sharedItems(int $tenant, array $metadata, array $slots, ?MiniDramaLegacyTemplateMedia $sourceMedia): array
    {
        $scope = ['tenant_id' => $tenant, 'user_id' => 0];
        $items = [];
        foreach ($slots as $slotIndex => $slot) {
            $kind = $slot['kind'];
            if ($kind === 'reference') {
                continue;
            }
            $table = $kind === 'role' ? 'minidrama_role' : 'minidrama_product';
            $id = $metadata['shared_material_ids'][$slotIndex] ?? null;
            if ($id !== null) {
                $item = Db::name($table)->where($scope + ['id' => MiniDramaLibrary::id($id)])->whereNull('delete_time')
                    ->field('id,name')->find();
                if (!$item) {
                    throw new InvalidArgumentException('模板关联的共享角色或商品不存在');
                }
                $items[$slotIndex] = $item;
                continue;
            }
            $fileIds = array_unique(array_map(static fn(int $index): int =>
                self::sharedImage($tenant, $metadata['reference_images'][$index], $sourceMedia), $slot['image_indices']));
            $items[$slotIndex] = self::createSharedItem($kind, $table, $scope, $slot['name'], $fileIds);
        }
        return $items;
    }

    private static function sharedImage(int $tenant, array $locator, ?MiniDramaLegacyTemplateMedia $sourceMedia): int
    {
        if ($tenant === 0 || isset($locator['static_path'])) {
            $source = MiniDramaLegacyTemplateMedia::platformImageSource($locator);
            return isset($locator['static_path']) ? MiniDramaLegacyTemplateAssetPublisher::publishBundledImage($source['uri'], $tenant)
                : (int)$source['id'];
        }
        if ($sourceMedia === null) {
            throw new InvalidArgumentException('缺少已核对的租户素材来源');
        }
        $source = $sourceMedia->managedSource((int)($locator['file_id'] ?? 0), FileEnum::IMAGE_TYPE);
        return MiniDramaLegacyTemplateAssetPublisher::publishTenantImage($source, $tenant);
    }

    private static function createSharedItem(string $kind, string $table, array $scope, string $name, array $fileIds): array
    {
        $now = time();
        $dates = ['create_time' => $now, 'update_time' => $now];
        $record = $scope + $dates + ['name' => $name, 'description' => ''];
        if ($kind === 'product') {
            $record += ['brand' => '', 'specification' => '', 'selling_points' => '', 'demo_action' => ''];
        }
        $id = (int)Db::name($table)->insertGetId($record);
        $coverId = null;
        foreach ($fileIds as $fileId) {
            $assetId = (int)Db::name('minidrama_asset')->insertGetId($scope + $dates + [
                'target_kind' => $kind, 'target_id' => $id, 'file_id' => $fileId,
            ]);
            $coverId ??= $assetId;
        }
        Db::name($table)->where('id', $id)->update(['cover_asset_id' => $coverId]);
        return ['id' => $id, 'name' => $name];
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

    private static function rewrite(string $text, array $bindings, array $names, array &$indices): string
    {
        return preg_replace_callback('/@图片「([1-9]\d*)·([^」\r\n]+)」/u', static function (array $match) use ($bindings, $names, &$indices): string {
            $index = (int)$match[1] - 1;
            $binding = $bindings[$index] ?? null;
            $original = $names[$index] ?? '';
            if ($binding === null || ($original !== '' ? $original !== $match[2] : !in_array($index, $indices, true))) {
                return $match[0];
            }
            $indices[] = $index;
            $name = str_replace(["\r", "\n", '「', '」'], ' ', $binding['name']);
            return '@' . $binding['label'] . '「' . $binding['id'] . '·' . $name . '」';
        }, $text) ?? $text;
    }
}
