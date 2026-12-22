<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaTemplate;
use app\common\service\model_hub\ModelHubImageClient;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use WpOrg\Requests\Exception as RequestException;

final class MiniDramaPublishedTemplates
{
    public static function metadata(MiniDramaTemplate $template): ?array
    {
        $schema = json_decode((string)$template->getData('form_schema_json'), true, flags: JSON_THROW_ON_ERROR);
        $published = $schema['published_template'] ?? null;
        return (int)$template['user_id'] === 0 && ($published['version'] ?? null) === 1 ? $published : null;
    }

    public static function plan(array $row, int $targetTenant): array
    {
        $template = new MiniDramaTemplate($row);
        $native = $template->nativeTemplate();
        if (isset($native['store_id']) || preg_match(MiniDramaMaterialMentions::STORE, (string)($row['script_template'] ?? ''))) {
            throw new InvalidArgumentException('请移除模板中的私人门店资料后再申请共享');
        }
        if ($native === [] && $template->legacyTemplate() !== []) {
            throw new InvalidArgumentException('旧模板素材未独立保存，请从项目创建模板后重新申请');
        }
        MiniDramaProjectTemplates::checkShotBindings(MiniDramaTemplates::shotDefaults($template, true), $native);
        return self::candidate($row, $targetTenant);
    }

    public static function planRevision(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function candidate(array $row, ?int $targetTenant): array
    {
        $template = new MiniDramaTemplate($row);
        $native = $template->nativeTemplate();
        $tenant = (int)$row['tenant_id'];
        $owner = (int)$row['user_id'];
        $plan = ['version' => 1, 'ratio' => (string)($native['ratio'] ?? ''), 'roles' => [], 'product' => null,
            'references' => [], 'cover' => null, 'example_video' => null];
        foreach (['cover' => FileEnum::IMAGE_TYPE, 'example_video' => FileEnum::VIDEO_TYPE] as $field => $type) {
            if (!empty($native[$field . '_file_id'])) {
                $plan[$field] = self::source($tenant, $owner, (int)$native[$field . '_file_id'], [$type], $targetTenant);
            }
        }
        if (($native['example_video_storage'] ?? '') === 'smart_edit' && $plan['example_video'] !== null) {
            $plan['example_video']['smart_edit'] = true;
        }
        foreach ($native['reference_file_ids'] ?? [] as $id) {
            $source = self::source($tenant, $owner, (int)$id, array_keys(MiniDramaReferenceMaterials::FILE_KINDS), $targetTenant);
            if ($source !== null) {
                $plan['references'][$id] = $source;
            }
        }
        foreach ($native['role_ids'] ?? [] as $id) {
            $item = self::item('role', (int)$id, $tenant, $owner, $targetTenant);
            if ($item !== null) {
                $plan['roles'][$id] = $item;
            }
        }
        if (!empty($native['product_id'])) {
            $plan['product'] = self::item('product', (int)$native['product_id'], $tenant, $owner, $targetTenant);
        }
        return $plan;
    }

    private static function source(int $tenant, int $user, int $id, array $types, ?int $targetTenant): ?array
    {
        foreach ($types as $type) {
            try {
                return MiniDramaTemplatePublishedMedia::source($tenant, $user, $id, $type);
            } catch (InvalidArgumentException $error) {
                $last = $error;
            }
        }
        return $targetTenant === null ? null : throw $last;
    }

    private static function item(string $kind, int $id, int $tenant, int $user, ?int $targetTenant): ?array
    {
        $table = 'minidrama_' . $kind;
        $row = Db::name($table)->where('id', $id)->whereNull('delete_time')->find();
        if ($row === null || !self::readableItem($row, $tenant, $user)) {
            return $targetTenant === null ? null : throw new InvalidArgumentException('模板关联的角色或商品已不可用，请重新提交');
        }
        $dto = array_intersect_key($row, array_flip(['id', 'name', 'description', 'brand', 'specification',
            'selling_points', 'demo_action']));
        $dto['id'] = $id;
        $owner = (int)$row['user_id'];
        $itemTenant = (int)$row['tenant_id'];
        if ($owner === 0 && $itemTenant !== 0 && $targetTenant === 0) {
            throw new InvalidArgumentException('申请平台公开时，请将租户共享的角色或商品替换为平台共享资料或自己的资料');
        }
        $assets = Db::name('minidrama_asset')->where([
            'tenant_id' => $itemTenant, 'user_id' => $owner, 'target_kind' => $kind, 'target_id' => $id,
        ])->whereNull('delete_time')->order('id', 'desc')->select()->all();
        $byId = array_column($assets, null, 'id');
        $cover = $byId[(int)$row['cover_asset_id']] ?? ($assets[0] ?? null);
        $dto += ['images' => [], 'shared_tenant' => $owner === 0 ? $itemTenant : null];
        if ($cover === null) {
            // Existing text-only roles and products are still usable as text context.
            return $dto;
        }
        if ($owner === 0) {
            $dto['shared_cover_id'] = (int)$cover['file_id'];
            return $dto;
        }
        // The effective role image and product cover come first. Keep the remaining product reference photos.
        $assets = $kind === 'role' ? [$cover] : array_values([(int)$cover['id'] => $cover] + $byId);
        foreach ($assets as $asset) {
            $source = empty($asset['file_id'])
                ? self::generatedImageSource($asset, (string)$dto['name'], $targetTenant)
                : self::source($tenant, $user, (int)$asset['file_id'], [FileEnum::IMAGE_TYPE], $targetTenant);
            if ($source !== null) {
                $dto['images'][] = $source;
            }
        }
        return $dto;
    }

    public static function catalogSharedMaterial(string $kind, int $id, int $tenant, bool $requireImage): array
    {
        $item = self::item($kind, $id, $tenant, 0, null)
            ?? throw new InvalidArgumentException('请选择当前范围可用的共享角色或商品');
        if ($requireImage && self::itemPreview($item)['cover_url'] === '') {
            throw new InvalidArgumentException('请选择有可用图片的共享角色或商品');
        }
        return $item;
    }

    private static function readableItem(array $row, int $tenant, int $user): bool
    {
        $itemTenant = (int)$row['tenant_id'];
        $owner = (int)$row['user_id'];
        return ($itemTenant === 0 && $owner === 0) || ($itemTenant === $tenant && in_array($owner, [0, $user], true));
    }

    private static function generatedImageSource(array $asset, string $name, ?int $targetTenant): ?array
    {
        $tenant = (int)$asset['tenant_id'];
        $user = (int)$asset['user_id'];
        $kind = $asset['target_kind'];
        $job = Db::name('minidrama_job')->where([
            'id' => (int)$asset['job_id'], 'tenant_id' => $tenant, 'user_id' => $user, 'status' => 'completed',
            'action' => $kind === 'product' ? MiniDramaProductImages::ACTION : 'role_image',
            $kind . '_id' => (int)$asset['target_id'],
        ])->find();
        $bill = $job === null ? null : Db::name('model_hub_call')->where([
            'id' => (int)$job['model_hub_call_id'], 'tenant_id' => $tenant, 'user_id' => $user,
            'capability' => 'image', 'status' => 'settled',
        ])->find();
        $result = json_decode($bill['result'] ?? 'null', true);
        $task = (string)($job['gateway_task_id'] ?? '');
        $image = $result['images'][0] ?? [];
        if (!ModelHubImageClient::isTaskId($task) || ($result['image_status'] ?? '') !== 'completed'
            || ($result['gateway_image_task_id'] ?? '') !== $task
            || empty($result['model_hub_request_id'])
            || ($asset['gateway_resource_id'] !== null && ($image['id'] ?? '') !== $asset['gateway_resource_id'])) {
            return $targetTenant === null ? null
                : throw new InvalidArgumentException('模板关联的生成图片未完成结算或已失效，请更换图片后重新提交');
        }
        return ['gateway_task' => $task, 'request_id' => $result['model_hub_request_id'], 'image_id' => $image['id'] ?? '',
            'name' => $name, 'type' => FileEnum::IMAGE_TYPE];
    }

    private static function gatewayImageUrl(array $source): string
    {
        try {
            $receipt = ModelHubImageClient::configured()->status($source['gateway_task']);
        } catch (RequestException $error) {
            throw new InvalidArgumentException('生成图暂时无法读取，请稍后重试', previous: $error);
        }
        $image = $receipt['images'][0] ?? [];
        if (($receipt['image_status'] ?? '') !== 'completed'
            || ($receipt['model_hub_request_id'] ?? '') !== $source['request_id']
            || ($source['image_id'] !== '' && ($image['id'] ?? '') !== $source['image_id'])
            || empty($image['url'])) {
            throw new InvalidArgumentException('模板中的生成图暂时无法读取，请更换图片或稍后重试');
        }
        return $image['url'];
    }

    public static function publish(array $plan, int $tenant): array
    {
        foreach (['cover', 'example_video'] as $field) {
            if ($plan[$field] !== null) {
                $plan[$field] = self::publishMedia($plan[$field], $tenant);
            }
        }
        foreach ($plan['references'] as &$reference) {
            $reference = self::publishMedia($reference, $tenant);
        }
        unset($reference);
        foreach ($plan['roles'] as &$role) {
            $role['images'] = array_map(static fn(array $image): array => self::publishMedia($image, $tenant), $role['images']);
        }
        unset($role);
        if ($plan['product'] !== null) {
            $plan['product']['images'] = array_map(static fn(array $image): array => self::publishMedia($image, $tenant), $plan['product']['images']);
        }
        return $plan;
    }

    private static function publishMedia(array $source, int $tenant): array
    {
        return isset($source['gateway_task'])
            ? MiniDramaTemplatePublishedMedia::copyGatewayImageToScope(self::gatewayImageUrl($source), $tenant, $source['name'])
            : MiniDramaTemplatePublishedMedia::copyToScope($source, $tenant, $source['smart_edit'] ?? false);
    }

    public static function previewCatalog(array $row, bool $detail): array
    {
        $template = new MiniDramaTemplate($row);
        $overrides = self::previewCatalogMedia($template, $detail);
        $published = self::metadata($template);
        if ($published !== null) {
            return $overrides + self::preview($published, $detail);
        }
        $legacy = $template->legacyTemplate();
        $preview = new MiniDramaLegacyTemplateMedia((int)$row['tenant_id'], (int)($legacy['source_owner'] ?? 0));
        $result = $overrides + ['cover_url' => $preview->url($legacy['cover'] ?? null, FileEnum::IMAGE_TYPE),
            'example_video_url' => $detail ? $preview->url($legacy['example_video'] ?? null, FileEnum::VIDEO_TYPE) : ''];
        if (!$detail) {
            return $result;
        }
        $result += ['roles' => [], 'product' => null, 'reference_materials' => []];
        $images = $legacy['reference_images'] ?? [];
        $assigned = [];
        foreach ($legacy['material_slots'] ?? [] as $index => $slot) {
            $kind = $slot['kind'] ?? null;
            if (!in_array($kind, ['role', 'product'], true)) {
                continue;
            }
            $imageIndex = $slot['image_indices'][0] ?? null;
            $binding = MiniDramaCatalogMaterials::legacyBinding($legacy, $index, (int)$row['tenant_id']);
            $item = $binding['id'] > 0 ? self::item($kind, $binding['id'], $binding['tenant_id'], 0, null) : null;
            $description = $item === null ? [
                'id' => $index + 1, 'name' => (string)($legacy['catalog_shared_materials'][$index]['name'] ?? $slot['name'] ?? ''), 'description' => '',
                'cover_url' => $preview->url($images[$imageIndex] ?? null, FileEnum::IMAGE_TYPE),
            ] : self::itemPreview($item);
            if ($kind === 'role') {
                $result['roles'][] = $description;
            } else {
                $result['product'] = $description;
            }
            foreach ($slot['image_indices'] ?? [] as $used) {
                $assigned[$used] = true;
            }
        }
        foreach (MiniDramaCatalogMaterials::legacyReferenceIndices($legacy) as $index) {
            if (isset($assigned[$index])) {
                continue;
            }
            $locator = $images[$index] ?? null;
            $replacement = $legacy['catalog_reference_media'][$index] ?? null;
            $kind = MiniDramaReferenceMaterials::FILE_KINDS[$replacement['type'] ?? FileEnum::IMAGE_TYPE] ?? 'image';
            $result['reference_materials'][] = ['id' => $index + 1, 'kind' => $kind,
                'name' => $replacement['name'] ?? $legacy['source_image_names'][$index] ?? ('参考图 ' . ($index + 1)),
                'url' => $replacement === null ? $preview->url(is_array($locator) ? $locator : null, FileEnum::IMAGE_TYPE) : self::url($replacement)];
        }
        return $result;
    }

    public static function previewCatalogMedia(MiniDramaTemplate $template, bool $video = true): array
    {
        $media = $template->catalogMedia();
        $result = [];
        foreach (['cover', 'example_video'] as $field) {
            if (array_key_exists($field, $media)) {
                $result[$field . '_url'] = ($field === 'cover' || $video) && is_array($media[$field])
                    ? self::url($media[$field]) : '';
            }
        }
        return $result;
    }

    public static function preview(array $plan, bool $detail): array
    {
        $result = self::previewMedia($plan, $detail);
        if (!$detail) {
            return $result;
        }
        $references = [];
        foreach ($plan['references'] as $id => $source) {
            $references[] = ['id' => (int)$id, 'name' => $source['name'],
                'kind' => MiniDramaReferenceMaterials::FILE_KINDS[(int)$source['type']], 'url' => self::url($source)];
        }
        return $result + ['roles' => array_values(array_map(self::itemPreview(...), $plan['roles'])),
            'product' => $plan['product'] === null ? null : self::itemPreview($plan['product']),
            'reference_materials' => $references];
    }

    public static function previewMedia(array $plan, bool $video = true): array
    {
        return ['cover_url' => self::url($plan['cover']),
            'example_video_url' => $video ? self::url($plan['example_video']) : ''];
    }

    private static function url(?array $source): string
    {
        try {
            return match (true) {
                $source === null => '',
                isset($source['gateway_task']) => self::gatewayImageUrl($source),
                default => MiniDramaTemplatePublishedMedia::url($source, $source['smart_edit'] ?? false),
            };
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    private static function itemPreview(array $item): array
    {
        $fileId = (int)($item['shared_cover_id'] ?? 0);
        if ($fileId > 0) {
            $tenant = $item['shared_tenant'];
            if ($tenant === 0 || $tenant === (int)(request()->tenantId ?? 0)) {
                try {
                    $url = MiniDramaLibrary::sharedImageUrl($tenant, $fileId);
                } catch (RuntimeException $error) {
                    if (!in_array($error->getMessage(), ['PRIVATE_MEDIA_URL_INVALID', 'PRIVATE_MEDIA_URL_UNAVAILABLE',
                        '素材存储缺少访问域名，请联系管理员'], true)) {
                        throw $error;
                    }
                    $url = '';
                }
            } else {
                $preview = new MiniDramaLegacyTemplateMedia($tenant, 0);
                $url = $preview->url(['file_id' => $fileId], FileEnum::IMAGE_TYPE);
            }
        } else {
            $url = self::url($item['images'][0] ?? null);
        }
        return array_intersect_key($item, array_flip(['id', 'name', 'description'])) + ['cover_url' => $url];
    }

    public static function prepare(int $user, MiniDramaTemplate $template, array $plan): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        $items = array_values($plan['roles']);
        if ($plan['product'] !== null) {
            $items[] = $plan['product'];
        }
        $prepared = [];
        foreach ($items as $index => $item) {
            $prepared[$index] = array_values(array_unique(array_map(
                static fn(array $source): int => MiniDramaTemplatePublishedMedia::copyToUser($source, $tenant, $user), $item['images'])));
        }
        $files = [];
        foreach ($plan['references'] as $id => $source) {
            $files[$id] = MiniDramaTemplatePublishedMedia::copyToUser($source, $tenant, $user);
        }
        return Db::transaction(static function () use ($template, $tenant, $user, $plan, $items, $prepared, $files): array {
            $locked = Db::name('minidrama_template')->where(['id' => (int)$template['id'],
                'tenant_id' => (int)$template['tenant_id'], 'user_id' => 0, 'enabled' => 1])
                ->whereNull('delete_time')->lock(true)->find();
            if ($locked === null || MiniDramaTemplateApprovals::sourceRevision($locked) !== MiniDramaTemplateApprovals::sourceRevision($template->getData())) {
                throw new InvalidArgumentException('模板已变化，请刷新后重新使用');
            }

            $roles = [];
            $product = null;
            $bindings = [];
            foreach ($items as $index => $item) {
                $kind = $index < count($plan['roles']) ? 'role' : 'product';
                $name = $kind === 'role' ? '角色' : '商品';
                $copy = self::prepareItem($kind, $tenant, $user, $item, $prepared[$index]);
                $bindings[$name][$item['id']] = $copy;
                if ($kind === 'role') {
                    $roles[$item['id']] = $copy['id'];
                } else {
                    $product = $copy['id'];
                }
            }
            MiniDramaLibrary::requireScriptReferences($user, array_values($roles), $product);
            $references = array_column(MiniDramaReferenceMaterials::describe($user, array_values(array_unique($files))), null, 'id');
            foreach ($files as $id => $copy) {
                if (!isset($references[$copy])) {
                    throw new InvalidArgumentException('模板参考素材暂不可用');
                }
                $source = $plan['references'][$id];
                $kind = MiniDramaReferenceMaterials::FILE_KINDS[(int)$source['type']];
                $bindings[MiniDramaMaterialMentions::FILE_LABELS[$kind]][$id] = [
                    'id' => $copy, 'name' => $source['name'] ?? $references[$copy]['name'],
                ];
                $references[$copy]['name'] = $source['name'] ?? $references[$copy]['name'];
            }
            $shots = MiniDramaTemplates::shotDefaults($template, true);
            foreach ($shots as &$shot) {
                $shot['prompt_template'] = self::rewrite($shot['prompt_template'], $bindings);
                $shot['dialogue'] = self::rewrite($shot['dialogue'], $bindings);
                $shot['role_ids'] = self::mapIds($shot['role_ids'], $roles);
                $shot['reference_file_ids'] = self::mapIds($shot['reference_file_ids'], $files);
            }
            unset($shot);
            return ['role_ids' => array_values(array_unique($roles)), 'product_id' => $product,
                'reference_materials' => array_values($references), 'shots' => $shots,
                'script_text' => self::rewrite((string)$template['script_template'], $bindings)];
        });
    }

    private static function prepareItem(string $kind, int $tenant, int $user, array $item, array $files): array
    {
        if ($item['shared_tenant'] !== null) {
            $shared = Db::name('minidrama_' . $kind)->where(['id' => $item['bound_id'] ?? $item['id'],
                'tenant_id' => $item['shared_tenant'], 'user_id' => 0])->whereNull('delete_time')->field('id,name')->find();
            if ($shared === null) {
                throw new InvalidArgumentException('模板关联的共享角色或商品已下架');
            }
            return ['id' => (int)$shared['id'], 'name' => $shared['name']];
        }
        $scope = ['tenant_id' => $tenant, 'user_id' => $user];
        $attributes = array_intersect_key($item, array_flip(['name', 'description', 'brand', 'specification',
            'selling_points', 'demo_action']));
        $candidate = Db::name('minidrama_' . $kind)->where($scope + $attributes)->whereNull('delete_time')->order('id');
        if ($files !== []) {
            $ids = Db::name('minidrama_asset')->where($scope + ['target_kind' => $kind, 'file_id' => $files[0]])
                ->whereNull('delete_time')->column('target_id');
            if ($ids !== []) {
                $existing = $candidate->whereIn('id', $ids)->field('id,name')->find();
            }
        } else {
            $existing = $candidate->whereNull('cover_asset_id')->field('id,name')->find();
        }
        if (isset($existing)) {
            return ['id' => (int)$existing['id'], 'name' => $existing['name']];
        }
        $input = $attributes + ['file_ids' => array_slice($files, 0, $kind === 'role' ? 1 : 20)];
        if ($kind === 'product' && $files !== []) {
            $input['cover_file_id'] = $files[0];
        }
        $copy = MiniDramaLibrary::save($kind, $user, $input);
        foreach (array_chunk(array_slice($files, 20), 20) as $remaining) {
            MiniDramaLibrary::save($kind, $user, $attributes + ['id' => $copy['id'], 'file_ids' => $remaining]);
        }
        return ['id' => $copy['id'], 'name' => $copy['name']];
    }

    private static function mapIds(array $ids, array $copies): array
    {
        return array_values(array_unique(array_map(static fn(int $id): int => $copies[$id], $ids)));
    }

    private static function rewrite(string $text, array $bindings): string
    {
        return preg_replace_callback(MiniDramaMaterialMentions::PATTERN, static function (array $match) use ($bindings): string {
            $target = $bindings[$match[1]][$match[2]] ?? null;
            if ($target === null) {
                return $match[0];
            }
            $name = str_replace(["\r", "\n", '「', '」'], ' ', $target['name']);
            return '@' . $match[1] . '「' . $target['id'] . '·' . $name . '」';
        }, $text) ?? $text;
    }
}
