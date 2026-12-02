<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaShot;
use InvalidArgumentException;
use think\facade\Db;

final class MiniDramaShots
{
    public static function list(int $user, int $projectId): array
    {
        $project = MiniDramaScripts::describe(MiniDramaScripts::project($user, $projectId));
        return self::snapshot($project, self::rows($user, $projectId));
    }

    public static function save(int $user, array $input): array
    {
        $projectId = MiniDramaLibrary::id($input['project_id'] ?? null)
            ?? throw new InvalidArgumentException('请选择剧本');
        $items = $input['items'] ?? null;
        $revision = $input['revision'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentException('镜头列表无效');
        }
        if (!is_string($revision) || !preg_match('/\A[a-f0-9]{64}\z/', $revision)) {
            throw new InvalidArgumentException('请重新加载镜头后再保存');
        }
        $items = array_map(self::normalize(...), $items);

        return Db::transaction(static function () use ($user, $projectId, $items, $revision): array {
            // 锁定剧本后比较最新内容，避免不同页面互相覆盖镜头。
            $project = MiniDramaScripts::describe(MiniDramaScripts::project($user, $projectId, true));
            $existing = self::rows($user, $projectId);
            if (!hash_equals(self::snapshot($project, $existing)['revision'], $revision)) {
                throw new InvalidArgumentException('剧本或镜头已有更新，请刷新后重试');
            }
            self::verifyReferences($user, $project, $items);

            foreach ($items as $index => $item) {
                $id = $item['id'];
                if ($id !== null && !isset($existing[$id])) {
                    throw new InvalidArgumentException('镜头不存在或已重复提交');
                }
                if ($id === null) {
                    $shot = new MiniDramaShot();
                    $shot->user_id = $user;
                    $shot->project_id = $projectId;
                    $shot->model_options_json = (object)[];
                } else {
                    $shot = $existing[$id];
                    unset($existing[$id]);
                }

                // 保留首帧等已有绑定和模型参数，仅更新手工分镜的两种关联。
                $bindings = (array)($shot['bindings_json'] ?? []);
                $bindings['role_ids'] = $item['role_ids'];
                $bindings['use_product'] = $item['use_product'];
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
            return self::snapshot($project, self::rows($user, $projectId));
        });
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

    private static function snapshot(array $project, array $rows): array
    {
        $items = [];
        $projectRoles = (array)$project['role_ids'];
        foreach ($rows as $shot) {
            $bindings = (array)($shot['bindings_json'] ?? []);
            // 剧本解绑后的引用不再显示，读取时仍保留已保存的其他绑定。
            $roleIds = array_filter((array)($bindings['role_ids'] ?? []),
                static fn($id): bool => in_array($id, $projectRoles, true));
            $items[] = [
                'id' => (int)$shot['id'],
                'name' => (string)$shot['name'],
                'prompt_template' => (string)$shot['prompt_template'],
                'dialogue' => (string)$shot['dialogue'],
                'duration_ms' => (int)$shot['duration_ms'],
                'role_ids' => array_values($roleIds),
                'use_product' => $project['product_id'] !== null && ($bindings['use_product'] ?? false) === true,
            ];
        }
        return [
            'project' => $project,
            'revision' => hash('sha256', json_encode([$project, $items], JSON_THROW_ON_ERROR)),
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
        return [
            'id' => MiniDramaLibrary::id($input['id'] ?? null),
            'name' => trim($name),
            'prompt_template' => self::text($input['prompt_template'] ?? '', '画面描述'),
            'dialogue' => self::text($input['dialogue'] ?? '', '台词'),
            'duration_ms' => $duration,
            'role_ids' => $roles,
            'use_product' => $useProduct,
        ];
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
        foreach ($items as $item) {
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
