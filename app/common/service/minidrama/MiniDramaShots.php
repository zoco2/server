<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaShot;
use app\common\service\model_hub\ModelHubVideoClient;
use InvalidArgumentException;
use think\facade\Db;

final class MiniDramaShots
{
    public static function list(int $user, int $projectId, bool $lock = false): array
    {
        $project = MiniDramaScripts::describe(MiniDramaScripts::project($user, $projectId, $lock));
        return self::snapshot($project, self::rows($user, $projectId), $user);
    }

    public static function save(int $user, array $input): array
    {
        $projectId = MiniDramaLibrary::id($input['project_id'] ?? null)
            ?? throw new InvalidArgumentException('请选择剧本');
        $items = self::normalizeList($input['items'] ?? null);
        $revision = $input['revision'] ?? null;

        return Db::transaction(static function () use ($user, $projectId, $items, $revision): array {
            // 锁定剧本后比较最新内容，避免不同页面互相覆盖镜头。
            $record = MiniDramaScripts::project($user, $projectId, true);
            $project = MiniDramaScripts::describe($record);
            $existing = self::currentForEdit($user, $project, $revision);
            self::replace($user, $project, $items, $existing);
            $values = (array)$record['form_values_json'];
            unset($values['pending_script']);
            if (isset($project['visual_plan'])) {
                $values['visual_plan'] = MiniDramaVisualPlan::reorder($project['visual_plan'], $existing, $items);
            }
            if (isset($project['draft_config']['shot_ratios'])) {
                $values['draft_config'] = MiniDramaDraftConfig::reorder($project['draft_config'], $existing, $items);
            }
            if ($values !== (array)$record['form_values_json']) {
                $record->save(['form_values_json' => $values]);
                // 重新读取数据库规范化后的 JSON，保证本次返回的版本可直接用于下一次保存。
                return self::list($user, $projectId);
            }
            return self::snapshot($project, self::rows($user, $projectId), $user);
        });
    }

    public static function normalizeList(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentException('镜头列表无效');
        }
        return array_map(self::normalize(...), $items);
    }

    /** 调用方已锁定项目，先校验编辑时读取的快照，再保存剧本和分镜。 */
    public static function currentForEdit(int $user, array $project, mixed $revision): array
    {
        if (!is_string($revision) || !preg_match('/\A[a-f0-9]{64}\z/', $revision)) {
            throw new InvalidArgumentException('请重新加载镜头后再保存');
        }
        $existing = self::rows($user, $project['id']);
        if (!hash_equals(self::snapshot($project, $existing)['revision'], $revision)) {
            throw new InvalidArgumentException('剧本或镜头已有更新，请刷新后重试');
        }
        return $existing;
    }

    /** 保存事务内复用原分镜行，保留与已有视频任务的关联。 */
    public static function replace(int $user, array $project, array $items, array $existing = []): void
    {
        self::verifyReferences($user, $project, $items);
        foreach ($items as $index => $item) {
            $id = $item['id'];
            if ($id !== null && !isset($existing[$id])) {
                throw new InvalidArgumentException('镜头不存在或已重复提交');
            }
            if ($id === null) {
                $shot = new MiniDramaShot();
                $shot->user_id = $user;
                $shot->project_id = $project['id'];
                $shot->model_options_json = (object)[];
            } else {
                $shot = $existing[$id];
                unset($existing[$id]);
            }

            // 未提交模型配置时保留原值。提交时只更新当前编辑器管理的供应商、模型和分辨率。
            if (array_key_exists('model', $item)) {
                $settings = $item['model_options'];
                $modelOptions = (array)($shot['model_options_json'] ?? []);
                if ($settings === null) {
                    unset($modelOptions['size']);
                } else {
                    $modelOptions['size'] = $settings['size'];
                }
                $shot->provider = $settings['provider'] ?? null;
                $shot->model = $item['model'];
                $shot->model_options_json = (object)$modelOptions;
            }

            // 保留首帧等已有绑定，旧客户端未提交参考素材时沿用已保存的关联。
            $bindings = (array)($shot['bindings_json'] ?? []);
            $bindings['role_ids'] = $item['role_ids'];
            $bindings['use_product'] = $item['use_product'];
            if (!empty($project['store_id']) && ($item['use_store'] ?? $bindings['use_store'] ?? false)) {
                $bindings['use_store'] = true;
            } else {
                unset($bindings['use_store']);
            }
            if (array_key_exists('reference_file_ids', $item)) {
                $bindings['reference_file_ids'] = $item['reference_file_ids'];
            }
            $shot->save([
                'sort_no' => $index + 1,
                'name' => $item['name'],
                'prompt_template' => $item['prompt_template'],
                'dialogue' => $item['dialogue'],
                'duration_ms' => $item['duration_ms'],
                'bindings_json' => $bindings,
            ]);
        }
        foreach ($existing as $removed) {
            $removed->save(['delete_time' => time()]);
        }
    }

    /** 调用方已锁定项目。项目移除素材时清除分镜绑定，重新添加后不会还原旧关联。 */
    public static function unlinkReferenceFiles(int $user, int $projectId, array $removed, ?array $rows): void
    {
        foreach ($rows ?? self::rows($user, $projectId) as $shot) {
            $bindings = (array)($shot['bindings_json'] ?? []);
            $ids = $bindings['reference_file_ids'] ?? [];
            $remaining = array_values(array_diff($ids, $removed));
            if ($remaining !== $ids) {
                $bindings['reference_file_ids'] = $remaining;
                $shot->save(['bindings_json' => $bindings]);
            }
        }
    }

    public static function unlinkStore(int $user, int $projectId, int $storeId): void
    {
        foreach (self::rows($user, $projectId) as $shot) {
            $bindings = (array)($shot['bindings_json'] ?? []);
            $changes = [];
            if (isset($bindings['use_store'])) {
                unset($bindings['use_store']);
                $changes['bindings_json'] = $bindings;
            }
            foreach (['prompt_template', 'dialogue'] as $field) {
                $text = (string)$shot[$field];
                $plain = MiniDramaMaterialMentions::detachStore($text, $storeId);
                if ($plain !== $text) {
                    $changes[$field] = $plain;
                }
            }
            if ($changes) {
                $shot->save($changes);
            }
        }
    }

    /** @return array<int, MiniDramaShot> */
    private static function rows(int $user, int $projectId): array
    {
        $rows = [];
        foreach (MiniDramaShot::where('user_id', $user)->where('project_id', $projectId)->whereNull('delete_time')
            ->order('sort_no', 'asc')->order('id', 'asc')->select() as $shot) {
            $rows[(int)$shot['id']] = $shot;
        }
        return $rows;
    }

    private static function snapshot(array $project, array $rows, ?int $user = null): array
    {
        $items = [];
        $revisionItems = [];
        $projectRoles = (array)$project['role_ids'];
        $projectFileIds = array_column($project['reference_materials'], 'id');
        $revisionProject = $project;
        // 签名链接会过期重签，快照只比较关联的素材 ID。旧项目没有素材时沿用原摘要。
        unset($revisionProject['reference_materials'], $revisionProject['source_template_id'], $revisionProject['store']);
        if (empty($revisionProject['store_id'])) {
            unset($revisionProject['store_id']);
        }
        if ($projectFileIds !== []) {
            $revisionProject['reference_file_ids'] = $projectFileIds;
        }
        foreach ($rows as $shot) {
            $bindings = (array)($shot['bindings_json'] ?? []);
            // 剧本解绑后的引用不再显示，读取时仍保留已保存的其他绑定。
            $roleIds = array_filter((array)($bindings['role_ids'] ?? []),
                static fn($id): bool => in_array($id, $projectRoles, true));
            $item = [
                'id' => (int)$shot['id'],
                'name' => (string)$shot['name'],
                'prompt_template' => (string)$shot['prompt_template'],
                'dialogue' => (string)$shot['dialogue'],
                'duration_ms' => (int)$shot['duration_ms'],
                'role_ids' => array_values($roleIds),
                'use_product' => $project['product_id'] !== null && ($bindings['use_product'] ?? false) === true,
                'use_store' => !empty($project['store_id']) && ($bindings['use_store'] ?? false) === true,
            ];
            $settings = self::modelSettings($shot['model'] ?? null, $shot['provider'] ?? null,
                $shot['model_options_json']['size'] ?? null);
            $referenceIds = array_values(array_intersect($bindings['reference_file_ids'] ?? [], $projectFileIds));
            $items[] = $item + $settings + ['reference_file_ids' => $referenceIds];
            $revisionItem = $settings['model'] === null ? $item : $item + $settings;
            if (!$item['use_store']) {
                unset($revisionItem['use_store']);
            }
            if ($referenceIds !== []) {
                $revisionItem['reference_file_ids'] = $referenceIds;
            }
            $revisionItems[] = $revisionItem;
        }
        // 未确认的图片只在项目详情中按当前所有者重新签名，临时地址不参与版本比较。
        $pending = array_values(array_unique(array_column($project['visual_plan']['rows'] ?? [], 'file_id')));
        return [
            'project' => $project,
            'supports_generation_progress' => true,
            'supports_visual_plan' => true,
            'supports_draft_config' => true,
            'visual_files' => $pending && $user !== null ? MiniDramaReferenceMaterials::describe($user, $pending) : [],
            'revision' => hash('sha256', json_encode([$revisionProject, $revisionItems], JSON_THROW_ON_ERROR)),
            'items' => $items,
        ];
    }

    private static function normalize(mixed $input): array
    {
        if (!is_array($input)) {
            throw new InvalidArgumentException('镜头资料无效');
        }
        $name = $input['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name, 'UTF-8') > 120) {
            throw new InvalidArgumentException('请填写 120 字以内的镜头名称');
        }
        $duration = MiniDramaLibrary::id($input['duration_ms'] ?? null);
        if ($duration === null || $duration > 4294967295) {
            throw new InvalidArgumentException('镜头时长必须是有效的正毫秒数');
        }
        $roles = $input['role_ids'] ?? null;
        $useProduct = $input['use_product'] ?? null;
        if (!is_array($roles) || !array_is_list($roles) || !is_bool($useProduct)) {
            throw new InvalidArgumentException('镜头人物或商品选择无效');
        }
        $roles = array_values(array_unique(array_map(static fn($id): int =>
            MiniDramaLibrary::id($id) ?? throw new InvalidArgumentException('人物 ID 无效'), $roles)));
        $item = [
            'id' => MiniDramaLibrary::id($input['id'] ?? null),
            'name' => trim($name),
            'prompt_template' => self::text($input['prompt_template'] ?? '', '画面描述'),
            'dialogue' => self::text($input['dialogue'] ?? '', '台词'),
            'duration_ms' => $duration,
            'role_ids' => $roles,
            'use_product' => $useProduct,
        ] + self::normalizeModelSettings($input);
        if (array_key_exists('use_store', $input)) {
            if (!is_bool($input['use_store'])) {
                throw new InvalidArgumentException('镜头门店选择无效');
            }
            $item['use_store'] = $input['use_store'];
        }
        if (preg_match(MiniDramaMaterialMentions::STORE, $item['prompt_template'] . "\n" . $item['dialogue'])) {
            $item['use_store'] = true;
        }
        if (array_key_exists('reference_file_ids', $input)) {
            $item['reference_file_ids'] = MiniDramaReferenceMaterials::normalizeIds($input['reference_file_ids']);
        }
        return $item;
    }

    /** @return array{model:?string,model_options:?array{provider:string,size:string}} */
    public static function modelSettings(mixed $model, mixed $provider, mixed $size): array
    {
        if (!ModelHubVideoClient::isRoute($provider, $model) || !ModelHubVideoClient::isSize($size)) {
            return ['model' => null, 'model_options' => null];
        }
        return ['model' => $model, 'model_options' => ['provider' => $provider, 'size' => $size]];
    }

    private static function normalizeModelSettings(array $input): array
    {
        if (!array_key_exists('model', $input) && !array_key_exists('model_options', $input)) {
            return [];
        }
        $model = $input['model'] ?? null;
        $options = $input['model_options'] ?? null;
        if (array_key_exists('model', $input) && $model === null && ($options === null || $options === [])) {
            return ['model' => null, 'model_options' => null];
        }
        if (!is_array($options)) {
            throw new InvalidArgumentException('分镜视频生成选项格式无效');
        }
        $settings = self::modelSettings($model, $options['provider'] ?? null, $options['size'] ?? null);
        if ($settings['model'] === null) {
            throw new InvalidArgumentException('请选择分镜的视频模型、供应商和分辨率');
        }
        return $settings;
    }

    private static function text(mixed $value, string $label): string
    {
        if (!is_string($value) || strlen($value) > 65535) {
            throw new InvalidArgumentException($label . '内容无效或过长');
        }
        return $value;
    }

    private static function verifyReferences(int $user, array $project, array $items): void
    {
        $roles = [];
        $productId = null;
        $projectFileIds = array_column($project['reference_materials'], 'id');
        foreach ($items as $item) {
            MiniDramaMaterialMentions::storeToken($item['prompt_template'] . "\n" . $item['dialogue'], $project['store_id'] ?? null);
            if (!empty($item['use_store']) && empty($project['store'])) {
                throw new InvalidArgumentException('请先为剧本关联可用的门店');
            }
            if (array_diff($item['reference_file_ids'] ?? [], $projectFileIds) !== []) {
                throw new InvalidArgumentException('请选择剧本已关联的参考素材');
            }
            foreach ($item['role_ids'] as $roleId) {
                if (!in_array($roleId, $project['role_ids'], true)) {
                    throw new InvalidArgumentException('请选择剧本已关联的人物');
                }
                $roles[$roleId] = $roleId;
            }
            if ($item['use_product']) {
                $productId = $project['product_id'] ?? throw new InvalidArgumentException('请先为剧本关联商品');
            }
        }
        MiniDramaLibrary::requireScriptReferences($user, array_values($roles), $productId);
    }
}
