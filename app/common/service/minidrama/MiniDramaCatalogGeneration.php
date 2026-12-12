<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaTemplate;
use InvalidArgumentException;

final class MiniDramaCatalogGeneration
{
    public static function items(array $row): array
    {
        $schema = json_decode($row['form_schema_json'], true, flags: JSON_THROW_ON_ERROR);
        $plan = MiniDramaPublishedTemplates::metadata(new MiniDramaTemplate($row));
        $items = [];
        if ($plan !== null) {
            foreach ($plan['roles'] as $role) {
                $items['role:' . $role['id']] = $role['name'];
            }
            if ($plan['product'] !== null) {
                $items['product:' . $plan['product']['id']] = $plan['product']['name'];
            }
            foreach ($plan['references'] as $id => $source) {
                $items['material:' . $id] = $source['name'];
            }
        } else {
            $legacy = $schema['legacy_template'] ?? [];
            $assigned = [];
            foreach ($legacy['material_slots'] ?? [] as $index => $slot) {
                $kind = $slot['kind'] ?? '';
                if (in_array($kind, ['role', 'product'], true)) {
                    $items[$kind . ':' . ($index + 1)] = $slot['name'] ?? '';
                    foreach ($slot['image_indices'] ?? [] as $imageIndex) {
                        $assigned[$imageIndex] = true;
                    }
                }
            }
            foreach ($legacy['reference_images'] ?? [] as $index => $locator) {
                if (!isset($assigned[$index]) && is_array($locator)) {
                    $items['material:' . ($index + 1)] = $legacy['source_image_names'][$index] ?? ('参考图 ' . ($index + 1));
                }
            }
        }
        $result = [];
        foreach ($items as $key => $name) {
            $settings = $schema['catalog_generation'][$key] ?? [];
            $result[] = ['key' => $key, 'name' => $name, 'model' => $settings['model'] ?? '',
                'prompt_template' => $settings['prompt_template'] ?? ''];
        }
        return $result;
    }

    public static function changes(array $row, array $input, array $media): array
    {
        $changes = [];
        if (array_key_exists('shot_edits', $input)) {
            $isPlatformTemplate = (int)$row['tenant_id'] === 0;
            $shots = json_decode($row['shots_json'], flags: JSON_THROW_ON_ERROR);
            $byKey = [];
            foreach ((array)$shots as $index => $shot) {
                if (is_object($shot)) {
                    $byKey[is_string($shot->key ?? null) ? $shot->key : 'shot-' . $index] = $shot;
                }
            }
            foreach (self::patches($input['shot_edits'], $byKey) as $key => $edit) {
                $shot = $byKey[$key];
                $shot->prompt_template = self::text($edit['prompt_template'] ?? null, 65535);
                if ($isPlatformTemplate && array_key_exists('duration_ms', $edit)) {
                    $duration = MiniDramaLibrary::id($edit['duration_ms']);
                    if ($duration === null || $duration > 4294967295) {
                        throw new InvalidArgumentException('分镜时长必须是有效的正毫秒数');
                    }
                    $shot->duration_ms = $duration;
                }
                if ($isPlatformTemplate && array_key_exists('reference_file_ids', $edit)) {
                    $plan = MiniDramaPublishedTemplates::metadata(new MiniDramaTemplate($row));
                    $ids = MiniDramaReferenceMaterials::normalizeIds($edit['reference_file_ids']);
                    if ($plan === null || array_diff($ids, array_keys($plan['references'])) !== []) {
                        throw new InvalidArgumentException('请选择模板已关联的参考素材');
                    }
                    $shot->reference_file_ids = $ids;
                }
                if (!array_key_exists('model', $edit)) {
                    continue;
                }
                $model = self::text($edit['model'], 255);
                $provider = self::text($edit['provider'] ?? null, 255);
                $size = self::text($edit['size'] ?? null, 32);
                if ($model !== '' || $provider !== '' || $size !== '') {
                    $settings = MiniDramaShots::modelSettings($model, $provider, $size);
                    if ($settings['model'] === null) {
                        throw new InvalidArgumentException('请填写有效的分镜模型、供应商和分辨率，或全部留空');
                    }
                }
                $options = (array)($shot->model_options ?? []);
                unset($options['provider'], $options['size']);
                $shot->model = $model === '' ? null : $model;
                $shot->model_options = $model === '' ? ($options === [] ? null : (object)$options)
                    : (object)(['provider' => $provider, 'size' => $size] + $options);
            }
            $changes['shots_json'] = self::encode($shots);
        }

        if ($media !== [] || array_key_exists('generation_edits', $input)) {
            $schema = (object)json_decode($row['form_schema_json'], flags: JSON_THROW_ON_ERROR);
            if ($media !== []) {
                $schema->catalog_media = (object)array_replace((array)($schema->catalog_media ?? []), $media);
            }
            if (array_key_exists('generation_edits', $input)) {
                $allowed = array_column(self::items($row), 'name', 'key');
                $settings = (array)($schema->catalog_generation ?? []);
                foreach (self::patches($input['generation_edits'], $allowed) as $key => $edit) {
                    $settings[$key] = ['model' => self::text($edit['model'] ?? null, 255),
                        'prompt_template' => self::text($edit['prompt_template'] ?? null, 65535)];
                }
                $schema->catalog_generation = (object)$settings;
            }
            $changes['form_schema_json'] = self::encode($schema);
        }
        return $changes;
    }

    private static function patches(mixed $input, array $allowed): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > count($allowed)) {
            throw new InvalidArgumentException('模板编辑条目无效');
        }
        $result = [];
        foreach ($input as $item) {
            $key = is_array($item) ? ($item['key'] ?? null) : null;
            if (!is_string($key) || !array_key_exists($key, $allowed) || isset($result[$key])) {
                throw new InvalidArgumentException('模板条目已变化，请重新打开后编辑');
            }
            $result[$key] = $item;
        }
        return $result;
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || strlen($value) > $limit) {
            throw new InvalidArgumentException('模型或提示词格式无效或过长');
        }
        return $value;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
