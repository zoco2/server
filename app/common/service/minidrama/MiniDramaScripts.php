<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaProject;
use InvalidArgumentException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaScripts
{
    public static function list(int $user): array
    {
        $items = [];
        foreach (self::owned($user)->order('update_time', 'desc')->order('id', 'desc')->select() as $project) {
            $items[] = self::describe($project);
        }
        return $items;
    }

    public static function project(int $user, int $projectId, bool $lock = false): MiniDramaProject
    {
        $query = self::owned($user)->where('id', $projectId);
        $project = ($lock ? $query->lock(true) : $query)->findOrEmpty();
        if ($project->isEmpty()) {
            throw new InvalidArgumentException('剧本不存在');
        }
        return $project;
    }

    public static function save(int $user, array $input): array
    {
        $id = MiniDramaLibrary::id($input['id'] ?? null);
        $templateId = $id === null ? MiniDramaLibrary::id($input['template_id'] ?? null) : null;
        $name = $input['name'] ?? '';
        if (!is_string($name) || trim($name) === '' || mb_strlen($name, 'UTF-8') > 120) {
            throw new InvalidArgumentException('请填写 120 字以内的剧本名称');
        }
        $script = $input['script_text'] ?? '';
        if (!is_string($script) || mb_strlen($script, 'UTF-8') > 20000) {
            throw new InvalidArgumentException('剧本正文最多 20000 字');
        }

        $roleIds = self::roleIds($input['role_ids'] ?? []);
        $productId = MiniDramaLibrary::id($input['product_id'] ?? null);
        $referenceIds = array_key_exists('reference_file_ids', $input)
            ? MiniDramaReferenceMaterials::normalizeIds($input['reference_file_ids']) : null;
        $shots = array_key_exists('shots', $input) ? MiniDramaShots::normalizeList($input['shots']) : null;
        $revision = $input['revision'] ?? null;

        return Db::transaction(static function () use (
            $user, $id, $templateId, $name, $script, $roleIds, $productId, $referenceIds, $shots, $revision, $input
        ): array {
            $existing = null;
            if ($id === null) {
                self::owned($user);
                $project = new MiniDramaProject();
                $project->user_id = $user;
                // 套用模板时保存定义副本，剧本仍使用编辑器提交的正文和资料关联。
                $project->form_schema_json = ['fields' => []];
                if ($templateId !== null) {
                    $template = MiniDramaTemplates::available($user, $templateId);
                    $project->template_id = $templateId;
                    $project->form_schema_json = $template->formSchema();
                    $metadata = MiniDramaProjectTemplates::ownedMetadata($user, $template);
                    $projectTemplate = isset($metadata['source_project_id']);
                    if ($projectTemplate) {
                        $script = array_key_exists('script_text', $input) ? $script : (string)$template['script_template'];
                        $roleIds = array_key_exists('role_ids', $input) ? $roleIds : ($metadata['role_ids'] ?? []);
                        $productId = array_key_exists('product_id', $input) ? $productId : ($metadata['product_id'] ?? null);
                        $referenceIds ??= $metadata['reference_file_ids'] ?? [];
                    }
                    if ($shots === null) {
                        $defaults = MiniDramaTemplates::shotDefaults($template, $projectTemplate);
                        foreach ($defaults as &$shot) {
                            $shot['role_ids'] = array_values(array_intersect($shot['role_ids'] ?? [], $roleIds));
                            $shot['use_product'] = $productId !== null && $shot['use_product'];
                            if ($projectTemplate) {
                                $shot['reference_file_ids'] = array_values(array_intersect($shot['reference_file_ids'], $referenceIds));
                            }
                        }
                        unset($shot);
                        $shots = MiniDramaShots::normalizeList($defaults);
                    }
                }
            } else {
                $project = self::project($user, $id, true);
                if ($shots !== null) {
                    $existing = MiniDramaShots::currentForEdit($user, self::describe($project), $revision);
                }
            }

            MiniDramaLibrary::requireScriptReferences($user, $roleIds, $productId);
            // 只合并本页管理的关联字段，保留模板或画布已保存的其他数据。
            $values = (array)($project['form_values_json'] ?? []);
            $values['role_ids'] = $roleIds;
            $values['product_id'] = $productId;
            if ($referenceIds !== null) {
                MiniDramaReferenceMaterials::requireOwned($user, $referenceIds);
                $removed = array_diff($values['reference_file_ids'] ?? [], $referenceIds);
                if ($id !== null && $removed !== []) {
                    MiniDramaShots::unlinkReferenceFiles($user, $id, $removed, $existing);
                }
                $values['reference_file_ids'] = $referenceIds;
            }
            $project->save(['name' => trim($name), 'script_text' => $script, 'form_values_json' => $values]);
            $result = self::describe($project);
            if ($shots !== null) {
                MiniDramaShots::replace($user, $result, $shots, $existing ?? []);
            }
            return $result;
        });
    }

    /** @return list<int> */
    public static function roleIds(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentException('人物选择无效');
        }
        return array_values(array_unique(array_map(static fn($value): int =>
            MiniDramaLibrary::id($value) ?? throw new InvalidArgumentException('人物 ID 无效'), $values)));
    }

    private static function owned(int $user): Query
    {
        if ($user <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return MiniDramaProject::where('user_id', $user)->whereNull('delete_time');
    }

    public static function describe(MiniDramaProject $project): array
    {
        $values = (array)($project['form_values_json'] ?? []);
        $sourceTemplate = MiniDramaLibrary::id($project['template_id'] ?? null);
        return [
            'id' => (int)$project['id'],
            'name' => (string)$project['name'],
            'script_text' => (string)$project['script_text'],
            'role_ids' => $values['role_ids'] ?? [],
            'product_id' => $values['product_id'] ?? null,
            'update_time' => (int)$project->getData('update_time'),
            'reference_materials' => MiniDramaReferenceMaterials::describe(
                (int)$project['user_id'], $values['reference_file_ids'] ?? []
            ),
        ] + ($sourceTemplate === null ? [] : ['source_template_id' => $sourceTemplate]);
    }
}
