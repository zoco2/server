<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaTemplate;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;

/** 私有模板保留可编辑画布。剧本、分镜、角色和参考文件始终以 V1 来源项目为准。 */
final class MiniDramaCanvasTemplates
{
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const TRANSIENT = [
        'assetId', 'preview', 'remoteUri', 'remoteUrl', 'uri', 'url', 'projectShot', 'miniDrama',
        'generationHistory', 'generationTaskId', 'activeVersionId', 'textSessionId', 'segmentRetake',
        'projectId', 'taskId', 'workGroupId', 'jobId', 'sourceMeta', 'token', 'authorization',
    ];

    public static function available(): bool
    {
        $query = Db::name('minidrama_template');
        return in_array('canvas_layout_json', $query->getConnection()->getTableFields($query->getTable()), true);
    }

    public static function stored(array $record): ?array
    {
        $layout = json_decode((string)($record['canvas_layout_json'] ?? ''), true);
        return ($layout['source_type'] ?? null) === 'canvas' && ($layout['schema_version'] ?? null) === 1
            && ($layout['canvas_meta']['mode'] ?? null) === 'multi_shot'
            && isset($layout['canvas_graph']['nodes'], $layout['canvas_meta']['material_bindings']) ? $layout : null;
    }

    public static function requested(array $input): bool
    {
        return ($input['source_type'] ?? '') === 'canvas' || array_key_exists('canvas_graph', $input)
            || array_key_exists('canvas_meta', $input) || array_key_exists('canvas_slots', $input);
    }

    /** 在模板行锁内比较完整持久化内容，包括同一秒内的改动，不比较临时签名。 */
    public static function checkUpdate(MiniDramaTemplate $template, array $input): void
    {
        $record = $template->getData();
        $editing = self::requested($input);
        $stored = self::stored($record) !== null;
        if (!$editing && !$stored && !array_key_exists('template_revision', $input)) {
            return;
        }
        $revision = $input['template_revision'] ?? null;
        if (!is_string($revision) || !hash_equals(MiniDramaTemplateApprovals::sourceRevision($record), $revision)) {
            throw new InvalidArgumentException('模板已有更新，请刷新后再发布，或另存为新模板');
        }
        if ($stored && !$editing) {
            throw new InvalidArgumentException('请从无限画布更新此模板，避免丢失画布设置');
        }
    }

    private static function check(bool $valid, string $message = '画布模板结构无效'): void
    {
        if (!$valid) {
            throw new InvalidArgumentException($message);
        }
    }

    private static function id(mixed $value): string
    {
        self::check(is_string($value) && preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $value)
            && !in_array($value, ['__proto__', 'constructor', 'prototype'], true), '画布节点标识无效');
        return $value;
    }

    private static function items(mixed $items): array
    {
        self::check(is_array($items) && array_is_list($items));
        return $items;
    }

    private static function clean(array $value, int $depth = 0): array
    {
        self::check($depth <= 24);
        foreach ($value as $key => $item) {
            self::check(!in_array($key, ['__proto__', 'constructor', 'prototype'], true));
            if (in_array($key, self::TRANSIENT, true)) {
                unset($value[$key]);
            } elseif (is_array($item)) {
                $value[$key] = self::clean($item, $depth + 1);
            } elseif (is_string($item)) {
                self::check(!preg_match('~(?:^blob:|^data:[^,]*;base64,|[?&](?:x-oss-signature|x-amz-signature|signature|access_token)=)~i', $item),
                    '画布不能保存临时链接或内嵌文件，请使用素材绑定');
            }
        }
        return $value;
    }

    public static function ratio(mixed $value): string
    {
        self::check(is_string($value) && (in_array($value, ['adaptive', 'auto'], true) || preg_match('/\A[1-9]\d{0,3}:[1-9]\d{0,3}\z/', $value)),
            '请选择有效的模板画幅');
        return $value;
    }

    public static function encode(int $user, array $input, array &$metadata, array $shots): string
    {
        self::check(self::available(), '当前服务端暂不支持保存画布模板');
        self::check(isset($input['source_project_id'], $metadata['source_project_id']) && !isset($input['shots']),
            '请先保存全部分镜，再从来源项目发布画布模板');
        $graph = $input['canvas_graph'] ?? null;
        $meta = $input['canvas_meta'] ?? null;
        self::check(($input['source_type'] ?? null) === 'canvas' && ($input['schema_version'] ?? null) === 1
            && is_array($graph) && is_array($meta) && is_string($graph['name'] ?? null) && is_array($graph['viewport'] ?? null));
        self::check(($meta['mode'] ?? 'multi_shot') === 'multi_shot', '请选择多分镜画布模板');
        $nodes = self::validateGraph($graph);
        $outputs = self::items($meta['output_node_ids'] ?? null);
        self::check($outputs && count($outputs) === count($shots), '输出视频节点与来源项目分镜数量不一致');
        $seen = [];
        $ratios = self::items($meta['shot_ratios'] ?? []);
        self::check(!$ratios || count($ratios) === count($outputs), '分镜画幅数量与输出节点不一致');
        self::check(!isset($meta['draft_prompt']) || (is_string($meta['draft_prompt']) && mb_strlen($meta['draft_prompt'], 'UTF-8') <= 6000),
            '起草提示词最多 6000 字');
        foreach ($outputs as $index => $output) {
            $node = $nodes[self::id($output)] ?? [];
            self::check(($node['kind'] ?? null) === 'video' && !isset($node['studio']) && !isset($seen[$output]),
                '请选择不重复的普通视频输出节点');
            self::check(is_string($node['generationDraft']['prompt'] ?? null)
                && is_array($node['generationDraft']['referenceIds'] ?? null), '分镜输出节点缺少生成设置');
            $seen[$output] = true;
            $ratios[$index] = self::ratio($ratios[$index] ?? $node['generationDraft']['ratio'] ?? $input['ratio'] ?? '9:16');
        }
        $meta['shot_ratios'] = $ratios;
        $metadata['ratio'] = $ratios[0];
        if (isset($meta['brief_node_id'])) {
            self::check(($nodes[self::id($meta['brief_node_id'])]['kind'] ?? null) === 'text', '剧本节点无效');
        }
        $bindings = self::bindings($user, $nodes, $meta, $metadata);
        $meta['material_bindings'] = array_values($bindings);
        $meta['mode'] = 'multi_shot';
        $slots = self::items($input['canvas_slots'] ?? []);
        foreach ($slots as $slot) {
            $binding = $slot['binding'] ?? null;
            self::check(is_array($binding) && is_array($slot['default_value'] ?? []), '模板变量缺少绑定');
            if (($binding['target'] ?? null) === 'node_media') {
                self::check(isset($bindings[self::id($binding['node_id'] ?? null)]), '模板素材变量未绑定可用节点');
            } else {
                self::check(($binding['target'] ?? null) === 'prompt_var', '模板变量类型无效');
                self::references($binding['node_ids'] ?? null, $nodes);
            }
        }
        $layout = self::clean([
            'source_type' => 'canvas', 'schema_version' => 1, 'canvas_meta' => $meta, 'canvas_slots' => $slots,
            'canvas_graph' => array_intersect_key($graph, array_flip(['name', 'nodes', 'edges', 'groups', 'viewport', 'boardFormatVersion'])),
        ]);
        $json = json_encode($layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::check(strlen($json) <= self::MAX_BYTES, '画布模板不能超过 8 MB');
        return $json;
    }

    private static function references(mixed $ids, array $nodes): void
    {
        foreach (self::items($ids) as $id) {
            self::check(isset($nodes[self::id($id)]), '画布引用的节点不存在');
        }
    }

    private static function validateGraph(array $graph): array
    {
        $nodes = [];
        foreach (self::items($graph['nodes'] ?? null) as $node) {
            $id = self::id($node['id'] ?? null);
            self::check(!isset($nodes[$id]) && in_array($node['kind'] ?? null, ['image', 'audio', 'video', 'text'], true)
                && is_numeric($node['x'] ?? null) && is_numeric($node['y'] ?? null), '画布节点重复或格式无效');
            $nodes[$id] = $node;
        }
        $edges = [];
        foreach (self::items($graph['edges'] ?? null) as $edge) {
            $id = self::id($edge['id'] ?? null);
            self::check(!isset($edges[$id]), '画布连线标识重复');
            self::references([$edge['source'] ?? null, $edge['target'] ?? null], $nodes);
            $edges[$id] = true;
        }
        foreach (self::items($graph['groups'] ?? []) as $group) {
            self::references($group['nodeIds'] ?? null, $nodes);
        }
        foreach ($nodes as $node) {
            self::references($node['generationDraft']['referenceIds'] ?? [], $nodes);
            self::references($node['studio']['sourceOrder'] ?? [], $nodes);
        }
        foreach (['x', 'y', 'zoom'] as $field) {
            self::check(is_numeric($graph['viewport'][$field] ?? null), '画布视口无效');
        }
        return $nodes;
    }

    private static function bindings(int $user, array $nodes, array $meta, array $metadata): array
    {
        $allowed = array_fill_keys($metadata['role_ids'] ?? [], true);
        $files = array_column(MiniDramaReferenceMaterials::mentionDetails($user, $metadata['reference_file_ids'] ?? []), 'kind', 'id');
        $bindings = [];
        foreach (self::items($meta['material_bindings'] ?? []) as $binding) {
            $node = self::id($binding['node_id'] ?? null);
            $kind = $binding['kind'] ?? null;
            $id = MiniDramaLibrary::id($binding['id'] ?? null);
            $source = match ($kind) {
                'role' => isset($allowed[$id]),
                'product' => ($metadata['product_id'] ?? null) === $id,
                'image', 'audio', 'video' => ($files[$id] ?? null) === $kind,
                default => false,
            };
            $type = $kind === 'role' || $kind === 'product' ? 'image' : $kind;
            self::check($id !== null && $source && !isset($bindings[$node]) && ($nodes[$node]['kind'] ?? null) === $type,
                '画布素材与来源项目、文件类型或节点不匹配');
            $bindings[$node] = ['node_id' => $node, 'kind' => $kind, 'id' => $id];
        }
        return $bindings;
    }

    public static function settings(MiniDramaTemplate $template, array $metadata): array
    {
        $layout = self::stored($template->getData());
        if ($layout === null) {
            return [];
        }
        return [
            'draft_prompt' => $layout['canvas_meta']['draft_prompt'] ?? '',
            'ratio' => $metadata['ratio'] ?? '',
            'shot_ratios' => $layout['canvas_meta']['shot_ratios'] ?? [],
        ];
    }

    /** 不从画布请求读取路径；模板每次打开都重新检查当前项目快照中的可用素材。 */
    public static function describe(int $user, MiniDramaTemplate $template, array $bindings): array
    {
        if ((int)$template['user_id'] !== $user || (int)$template['tenant_id'] !== (int)request()->tenantId) {
            return [];
        }
        $record = $template->getData();
        $revision = ['template_revision' => MiniDramaTemplateApprovals::sourceRevision($record)];
        $layout = self::stored($record);
        if ($layout === null) {
            return $revision;
        }
        $files = array_column($bindings['reference_materials'] ?? [], null, 'id');
        $references = [];
        $resolved = [];
        foreach ($layout['canvas_meta']['material_bindings'] as $binding) {
            $key = $binding['kind'] . ':' . $binding['id'];
            $resolved[$key] ??= self::resolve($user, $binding, $bindings, $files);
            $references[$binding['node_id']] = $resolved[$key];
        }
        foreach ($layout['canvas_graph']['nodes'] as &$node) {
            $node += $references[$node['id']] ?? [];
        }
        unset($node);
        foreach ($layout['canvas_slots'] as &$slot) {
            $ref = $references[$slot['binding']['node_id'] ?? ''] ?? null;
            if (!empty($ref['remoteUrl'])) {
                $slot['default_value'] = ['url' => $ref['remoteUrl'], 'uri' => $ref['remoteUri']] + ($slot['default_value'] ?? []);
            }
        }
        return $revision + $layout;
    }

    private static function resolve(int $user, array $binding, array $metadata, array $files): array
    {
        $kind = $binding['kind'];
        $id = $binding['id'];
        if ($kind !== 'role' && $kind !== 'product') {
            $file = $files[$id] ?? [];
            if (($file['kind'] ?? null) !== $kind || empty($file['url'])) {
                return [];
            }
            return ['remoteUrl' => $file['url'], 'remoteUri' => $file['url']];
        }
        if ($kind === 'role' ? !in_array($id, $metadata['role_ids'] ?? [], true) : ($metadata['product_id'] ?? null) !== $id) {
            return [];
        }
        try {
            $covers = MiniDramaLibrary::videoCovers($user, $kind === 'role' ? [$id] : [], $kind === 'product' ? $id : null);
            $cover = $covers[$kind . ':' . $id];
            $image = MiniDramaLibrary::assetDto($cover['asset'], includeUploadUri: true);
        } catch (InvalidArgumentException | RuntimeException) {
            // 原素材已移除或预览地址暂不可用，不影响其余模板及分镜。
            return [];
        }
        return [
            'sourceMeta' => ['kind' => $kind, 'id' => $id, 'label' => $cover['name']],
            'remoteUrl' => $image['url'], 'remoteUri' => $image['uri'] ?? $image['url'],
        ];
    }
}
