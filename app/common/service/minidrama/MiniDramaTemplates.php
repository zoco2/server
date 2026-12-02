<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaTemplate;
use InvalidArgumentException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaTemplates
{
    public static function list(int $user): array
    {
        $items = [];
        foreach (self::owned($user)->where('enabled', 1)->order('update_time', 'desc')->order('id', 'desc')->select() as $template) {
            $items[] = self::describe($template);
        }
        return $items;
    }

    public static function available(int $user, int $id): MiniDramaTemplate
    {
        $template = self::owned($user)->where(['id' => $id, 'enabled' => 1])->findOrEmpty();
        if ($template->isEmpty()) {
            throw new InvalidArgumentException('模板不存在或已停用');
        }
        return $template;
    }

    public static function save(int $user, array $input): array
    {
        $id = MiniDramaLibrary::id($input['id'] ?? null);
        $name = trim(self::text($input['name'] ?? '', 120, '模板名称'));
        if ($name === '') {
            throw new InvalidArgumentException('请填写模板名称');
        }
        $description = trim(self::text($input['description'] ?? '', 500, '模板说明'));
        $category = array_key_exists('category', $input)
            ? trim(self::text($input['category'] ?? '', 60, '模板分类')) : null;
        $script = self::text($input['script_template'] ?? '', 20000, '模板正文');

        $template = Db::transaction(static function () use ($user, $id, $name, $description, $category, $script): MiniDramaTemplate {
            $owned = self::owned($user);
            if ($id === null) {
                $template = new MiniDramaTemplate();
                $template->user_id = $user;
                $template->form_schema_json = '{"fields":[]}';
                $template->shots_json = '[]';
            } else {
                $template = $owned->where('id', $id)->lock(true)->findOrEmpty();
                if ($template->isEmpty()) {
                    throw new InvalidArgumentException('模板不存在');
                }
            }

            if ($category !== null) {
                // 分类使用已有表单元数据，编辑只修改这一项。
                $schema = (object)$template->formSchema();
                if ($category === '') {
                    unset($schema->category);
                } else {
                    $schema->category = $category;
                }
                $template->form_schema_json = json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $template->save(['name' => $name, 'description' => $description, 'script_template' => $script]);
            return $template;
        });

        return self::describe($template);
    }

    private static function owned(int $user): Query
    {
        if ($user <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return MiniDramaTemplate::where('user_id', $user)->whereNull('delete_time');
    }

    private static function describe(MiniDramaTemplate $template): array
    {
        $category = ((object)$template->formSchema())->category ?? '';
        return [
            'id' => (int)$template['id'],
            'name' => (string)$template['name'],
            'description' => (string)$template['description'],
            'category' => is_string($category) && trim($category) !== '' ? $category : '未分类',
            'script_template' => (string)$template['script_template'],
            'update_time' => (int)$template->getData('update_time'),
        ];
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($label . '最多 ' . $limit . ' 字');
        }
        return $value;
    }
}
