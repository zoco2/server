<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaTemplate;
use app\common\model\minidrama\MiniDramaTemplateCategory;
use InvalidArgumentException;
use think\db\Query;
use think\db\exception\PDOException;
use think\facade\Db;

final class MiniDramaTemplates
{
    public static function list(int $user): array
    {
        $templates = self::readableTemplates($user)->order('update_time', 'desc')->order('id', 'desc')->select();
        $categories = [];
        $categoriesById = [];
        $categoryQuery = MiniDramaTemplateCategory::withoutGlobalScope(['tenantId']);
        foreach (self::readable($categoryQuery, $user)->order('name')->select() as $category) {
            $id = (int)$category['id'];
            $categoriesById[$id] = $category;
            $categories[] = [
                'id' => $id,
                'name' => (string)$category['name'],
                'scope' => self::scope((int)$category['tenant_id'], (int)$category['user_id']),
            ];
        }
        $items = [];
        foreach ($templates as $template) {
            $category = $categoriesById[(int)$template->getData('category_id')] ?? null;
            // 分类必须和模板属于同一个平台、租户或用户。
            if ($category !== null && ((int)$category['tenant_id'] !== (int)$template['tenant_id']
                    || (int)$category['user_id'] !== (int)$template['user_id'])) {
                $category = null;
            }
            $items[] = self::describe($template, $category);
        }
        return ['items' => $items, 'categories' => $categories];
    }

    public static function available(int $user, int $id): MiniDramaTemplate
    {
        $template = self::readableTemplates($user)->where('id', $id)->findOrEmpty();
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
        $categoryId = MiniDramaLibrary::id($input['category_id'] ?? null);
        $categoryName = trim(self::text($input['category'] ?? '', 60, '模板分类'));
        $changeCategory = array_key_exists('category_id', $input) || array_key_exists('category', $input);
        $script = self::text($input['script_template'] ?? '', 20000, '模板正文');
        $shots = array_key_exists('shots', $input) ? self::normalizeShots($input['shots']) : null;

        return Db::transaction(static function () use (
            $user, $id, $name, $description, $categoryId, $categoryName, $changeCategory, $script, $shots
        ): array {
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

            $category = $changeCategory
                ? self::resolveCategory($user, $categoryId, $categoryName)
                : self::findCategory($user, $template->getData()['category_id'] ?? null);
            $template->category_id = $category['id'] ?? null;
            if ($shots !== null) {
                // 已有分镜按稳定 key 保留表单绑定、画布和模型默认值等未在这里编辑的属性。
                $previous = self::storedShots($template);
                $merged = array_map(static function (array $shot) use ($previous): array {
                    $prior = $previous[$shot['key']] ?? [];
                    if (array_key_exists('model_options', $shot)) {
                        $options = (array)($prior['model_options'] ?? []);
                        unset($options['provider'], $options['size']);
                        $shot['model_options'] = ($shot['model_options'] ?? []) + $options ?: null;
                    }
                    return array_replace($prior, $shot);
                }, $shots);
                $template->shots_json = json_encode($merged, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $template->save(['name' => $name, 'description' => $description, 'script_template' => $script]);
            return self::describe($template, $category);
        });
    }

    private static function readableTemplates(int $user): Query
    {
        return self::readable(MiniDramaTemplate::withoutGlobalScope(['tenantId']), $user)
            ->whereNull('delete_time')->where('enabled', 1);
    }

    private static function readable(Query $query, int $user): Query
    {
        $tenantId = self::tenantId($user);
        // 平台记录跨租户可见；其余只读当前租户共享或当前用户自己的记录。
        return $query->where(static function (Query $scope) use ($tenantId, $user): void {
            $scope->where('tenant_id', 0)->whereOr(static function (Query $tenant) use ($tenantId, $user): void {
                $tenant->where('tenant_id', $tenantId)->whereIn('user_id', [0, $user]);
            });
        });
    }

    private static function scope(int $tenantId, int $owner): string
    {
        if ($tenantId === 0) {
            return 'platform';
        }
        return $owner === 0 ? 'tenant' : 'user';
    }

    private static function tenantId(int $user): int
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        if ($user <= 0 || $tenantId <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return $tenantId;
    }

    private static function owned(int $user): Query
    {
        self::tenantId($user);
        return MiniDramaTemplate::where('user_id', $user)->whereNull('delete_time');
    }

    private static function ownedCategories(int $user): Query
    {
        return MiniDramaTemplateCategory::where('user_id', $user);
    }

    private static function findCategory(int $user, int|string|null $id): ?MiniDramaTemplateCategory
    {
        if ($id === null) {
            return null;
        }
        $category = self::ownedCategories($user)->where('id', $id)->findOrEmpty();
        return $category->isEmpty() ? null : $category;
    }

    private static function resolveCategory(int $user, ?int $id, string $name): ?MiniDramaTemplateCategory
    {
        if ($id !== null) {
            return self::findCategory($user, $id) ?? throw new InvalidArgumentException('模板分类不存在');
        }
        if ($name === '') {
            return null;
        }

        $category = self::ownedCategories($user)->where('name', $name)->findOrEmpty();
        if ($category->isEmpty()) {
            try {
                $category = MiniDramaTemplateCategory::create(['user_id' => $user, 'name' => $name]);
            } catch (PDOException $error) {
                if ((int)($error->getData()['PDO Error Info']['Driver Error Code'] ?? 0) !== 1062) {
                    throw $error;
                }
                // 若同名分类被另一请求抢先创建，锁读取得对方已提交的记录。
                $category = self::ownedCategories($user)->where('name', $name)->lock(true)->findOrEmpty();
                if ($category->isEmpty()) {
                    throw $error;
                }
            }
        }
        return $category;
    }

    private static function describe(MiniDramaTemplate $template, ?MiniDramaTemplateCategory $category): array
    {
        $metadata = $template->legacyTemplate();
        $preview = $metadata ? new MiniDramaLegacyTemplateMedia((int)$template['tenant_id'], (int)($metadata['source_owner'] ?? 0)) : null;
        return [
            'id' => (int)$template['id'],
            'name' => (string)$template['name'],
            'description' => (string)$template['description'],
            'scope' => self::scope((int)$template['tenant_id'], (int)$template['user_id']),
            'category_id' => $category === null ? null : (int)$category['id'],
            'category' => $category['name'] ?? '未分类',
            'script_template' => (string)$template['script_template'],
            'shots' => self::shotDefaults($template),
            'ratio' => $metadata['ratio'] ?? '',
            'cover_url' => $preview?->url($metadata['cover'] ?? null, FileEnum::IMAGE_TYPE) ?? '',
            'example_video_url' => $preview?->url($metadata['example_video'] ?? null, FileEnum::VIDEO_TYPE) ?? '',
            'has_imported_materials' => MiniDramaTemplateMaterials::supported($template),
            'update_time' => (int)$template->getData('update_time'),
        ];
    }

    public static function shotDefaults(MiniDramaTemplate $template): array
    {
        return array_values(array_map(static fn(array $shot): array => [
            'key' => $shot['key'],
            'name' => (string)($shot['name'] ?? ''),
            'prompt_template' => (string)($shot['prompt_template'] ?? ''),
            'dialogue' => (string)($shot['dialogue'] ?? ''),
            'duration_ms' => (int)($shot['duration_ms'] ?? 3000),
            'use_product' => ($shot['use_product'] ?? false) === true,
        ] + MiniDramaShots::modelSettings($shot['model'] ?? null, $shot['model_options']['provider'] ?? null,
            $shot['model_options']['size'] ?? null), self::storedShots($template)));
    }

    private static function storedShots(MiniDramaTemplate $template): array
    {
        $stored = json_decode((string)$template->getData('shots_json'), true, flags: JSON_THROW_ON_ERROR);
        $shots = [];
        foreach (is_array($stored) ? $stored : [] as $index => $shot) {
            if (is_array($shot)) {
                $key = is_string($shot['key'] ?? null) ? $shot['key'] : 'shot-' . $index;
                $shots[$key] = ['key' => $key] + $shot;
            }
        }
        return $shots;
    }

    private static function normalizeShots(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw new InvalidArgumentException('模板分镜列表无效');
        }
        $keys = [];
        $items = [];
        foreach ($input as $shot) {
            if (!is_array($shot)) {
                throw new InvalidArgumentException('模板分镜资料无效');
            }
            $key = $shot['key'] ?? bin2hex(random_bytes(12));
            if (!is_string($key) || !preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/', $key) || isset($keys[$key])) {
                throw new InvalidArgumentException('模板分镜标识无效或重复');
            }
            $keys[$key] = true;
            unset($shot['reference_file_ids']);
            $items[] = ['role_ids' => [], 'id' => null] + $shot;
        }
        return array_map(static function (array $shot, string $key): array {
            unset($shot['id'], $shot['role_ids']);
            return ['key' => $key] + $shot;
        }, MiniDramaShots::normalizeList($items), array_keys($keys));
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($label . '最多 ' . $limit . ' 字');
        }
        return $value;
    }
}
