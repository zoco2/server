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
        $result = [];
        foreach (MiniDramaCatalogMaterials::definitions($row) as $key => $item) {
            $settings = $schema['catalog_generation'][$key] ?? [];
            $result[] = ['key' => $key, 'name' => $item['name'], 'model' => $settings['model'] ?? '',
                'prompt_template' => $settings['prompt_template'] ?? ''];
        }
        return $result;
    }

    public static function changes(array $row, array $input, array $media, array $additions = []): array
    {
        $changes = [];
        if (array_key_exists('shot_edits', $input)) {
            $shots = json_decode($row['shots_json'], flags: JSON_THROW_ON_ERROR);
            $byKey = [];
            foreach ((array)$shots as $index => $shot) {
                if (is_object($shot)) {
                    $byKey[is_string($shot->key ?? null) ? $shot->key : 'shot-' . $index] = $shot;
                }
            }
            $known = [];
            if (MiniDramaPublishedTemplates::metadata(new MiniDramaTemplate($row)) !== null) {
                foreach (array_merge(MiniDramaCatalogMaterials::definitions($row), $additions) as $material) {
                    $known[MiniDramaCatalogMaterials::mentionLabel($material)][$material['mention_id']] = true;
                }
            }
            foreach (self::patches($input['shot_edits'], $byKey) as $key => $edit) {
                $shot = $byKey[$key];
                $prompt = self::text($edit['prompt_template'] ?? null, 65535);
                if ($known !== [] && $prompt !== ($shot->prompt_template ?? '')) {
                    self::syncShotReferences($shot, $prompt, $known);
                }
                $shot->prompt_template = $prompt;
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

    private static function syncShotReferences(object $shot, string $prompt, array $known): void
    {
        $read = static function (string $text) use ($known): array {
            $references = ['role_ids' => [], 'reference_file_ids' => [], 'use_product' => []];
            preg_match_all(MiniDramaMaterialMentions::PATTERN, $text, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $label, $id]) {
                if (isset($known[$label][$id])) {
                    $field = match ($label) {
                        '角色' => 'role_ids', '商品' => 'use_product', default => 'reference_file_ids',
                    };
                    $references[$field][$id] = (int)$id;
                }
            }
            return $references;
        };
        $dialogue = "\n" . ($shot->dialogue ?? '');
        $before = $read(($shot->prompt_template ?? '') . $dialogue);
        $after = $read($prompt . $dialogue);
        foreach (['role_ids', 'reference_file_ids'] as $field) {
            if ($before[$field] !== $after[$field]) {
                $unmentioned = array_diff((array)($shot->$field ?? []), $before[$field]);
                $shot->$field = array_values(array_unique(array_merge($unmentioned, $after[$field])));
            }
        }
        if ($before['use_product'] !== $after['use_product']) {
            $shot->use_product = $after['use_product'] !== [];
        }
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
