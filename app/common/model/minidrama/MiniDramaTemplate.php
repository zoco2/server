<?php

declare(strict_types=1);

namespace app\common\model\minidrama;

final class MiniDramaTemplate extends MiniDramaModel
{
    protected $name = 'minidrama_template';
    public function formSchema(): array|object
    {
        // 直接读取原 JSON，保留嵌套的对象和列表类型。
        $schema = json_decode((string)$this->getData('form_schema_json'), flags: JSON_THROW_ON_ERROR);
        if (is_object($schema)) {
            unset($schema->legacy_template, $schema->native_template, $schema->published_template, $schema->catalog_media, $schema->catalog_generation);
        }
        return is_array($schema) || is_object($schema) ? $schema : (object)['fields' => []];
    }

    public function nativeTemplate(): array
    {
        $schema = json_decode((string)$this->getData('form_schema_json'), true);
        $metadata = $schema['native_template'] ?? null;
        return is_array($metadata) ? $metadata : [];
    }

    public function legacyTemplate(): array
    {
        $schema = json_decode((string)$this->getData('form_schema_json'), true);
        return $schema['legacy_template'] ?? [];
    }

    public function catalogMedia(): array
    {
        if ((int)$this['tenant_id'] !== 0 && (int)$this['user_id'] !== 0) {
            return [];
        }
        $schema = json_decode((string)$this->getData('form_schema_json'), true);
        return is_array($schema['catalog_media'] ?? null) ? $schema['catalog_media'] : [];
    }
}
