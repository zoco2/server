<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaModel;
use app\common\model\minidrama\MiniDramaProduct;
use app\common\model\minidrama\MiniDramaRole;
use InvalidArgumentException;
use RuntimeException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaSharedMaterialAdmin
{
    private const PRODUCT_FIELDS = [
        'brand' => 120,
        'specification' => 200,
        'selling_points' => 2000,
        'demo_action' => 2000,
    ];

    public static function lists(string $kind, int $tenant, array $input): array
    {
        return self::page($kind, $tenant, $input, false);
    }

    public static function choices(string $kind, int $tenant, array $input): array
    {
        return self::page($kind, $tenant, $input, true);
    }

    private static function page(string $kind, int $tenant, array $input, bool $includePlatform): array
    {
        $keyword = self::text($input['keyword'] ?? '', 120, '关键词');
        $matchingItems = static function () use ($kind, $tenant, $keyword, $includePlatform): Query {
            $query = $includePlatform
                ? self::choiceRows(self::model($kind), $tenant)->whereNull('delete_time')
                : self::items($kind, $tenant);
            if ($keyword !== '') {
                $literal = strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $query->whereRaw("name LIKE ? ESCAPE '!'", ['%' . $literal . '%']);
            }
            return $query;
        };

        $page = max(1, (int)($input['page_no'] ?? 1));
        $size = min(100, max(1, (int)($input['page_size'] ?? 20)));
        // 作用域回调绑定当前查询实例，分页统计使用单独的查询。
        $count = $matchingItems()->count();
        $items = $matchingItems()->order('id', 'desc')->page($page, $size)->select()->all();
        $assets = self::activeAssets($kind, $tenant, array_map(
            static fn(MiniDramaModel $item): int => (int)$item['id'],
            $items
        ), $includePlatform);
        $lists = array_map(static fn(MiniDramaModel $item): array =>
            self::describe($kind, $item, $assets[(int)$item['id']] ?? [], false)
            + ($includePlatform ? ['scope' => (int)$item['tenant_id'] === 0 ? 'platform' : 'tenant'] : []), $items);
        return ['lists' => $lists, 'count' => $count, 'page_no' => $page, 'page_size' => $size];
    }

    public static function detail(string $kind, int $tenant, mixed $id): array
    {
        return self::itemDetail($kind, $tenant, self::find($kind, $tenant, self::requiredId($id)));
    }

    /** 平台分镜只引用共享的文字资料，提交事务内不解析或签发图片链接。 */
    public static function platformText(string $kind, int $id): array
    {
        $item = self::find($kind, 0, $id);
        $fields = ['name', 'description'];
        if ($kind === 'product') {
            $fields = array_merge($fields, array_keys(self::PRODUCT_FIELDS));
        }
        $text = [];
        foreach ($fields as $field) {
            $text[$field] = (string)$item[$field];
        }
        return $text;
    }

    public static function add(string $kind, int $tenant, array $input): array
    {
        return self::save($kind, $tenant, null, $input);
    }

    public static function edit(string $kind, int $tenant, array $input): array
    {
        return self::save($kind, $tenant, self::requiredId($input['id'] ?? null), $input);
    }

    private static function save(string $kind, int $tenant, ?int $id, array $input): array
    {
        $model = self::model($kind);
        self::assertTenant($tenant);
        $fileIds = self::fileIds($kind, $input);
        $coverFileId = MiniDramaLibrary::id($input['cover_file_id'] ?? null);

        return Db::transaction(static function () use ($kind, $tenant, $id, $input, $fileIds, $coverFileId, $model): array {
            $item = $id === null ? new $model() : self::find($kind, $tenant, $id, true);
            $name = self::text($input['name'] ?? $item['name'] ?? '', 120, '名称');
            if ($name === '') {
                throw new InvalidArgumentException('请填写名称');
            }
            $changes = ['name' => $name];
            $fields = ['description' => 2000] + ($kind === 'product' ? self::PRODUCT_FIELDS : []);
            foreach ($fields as $field => $limit) {
                if ($id === null || array_key_exists($field, $input)) {
                    $changes[$field] = self::text($input[$field] ?? '', $limit, '资料内容');
                }
            }

            if ($id === null) {
                $item->save($changes + ['tenant_id' => $tenant, 'user_id' => 0]);
                $changes = [];
            }
            if ($fileIds !== null || $coverFileId !== null) {
                $changes['cover_asset_id'] = self::saveImages($kind, $tenant, $item, $fileIds, $coverFileId);
            }
            if ($changes !== []) {
                $changes['update_time'] = time();
                $id = (int)$item['id'];
                self::items($kind, $tenant)->where('id', $id)->update($changes);
                $item = self::find($kind, $tenant, $id);
            }
            return self::itemDetail($kind, $tenant, $item);
        });
    }

    private static function saveImages(string $kind, int $tenant, MiniDramaModel $item, ?array $fileIds, ?int $coverFileId): ?int
    {
        $itemId = (int)$item['id'];
        $assetRows = static fn(): Query => self::fileAssets($kind, $tenant)->where('target_id', $itemId);
        $allAssets = $assetRows()->order('id')->select();
        $byFile = [];
        $active = [];
        foreach ($allAssets as $asset) {
            $byFile[(int)$asset['file_id']] = $asset;
            if ($asset->getData('delete_time') === null) {
                $active[(int)$asset['id']] = $asset;
            }
        }

        $previousCover = self::cover($kind, $item, $active);
        $selectedFiles = $fileIds ?? array_map(static fn(MiniDramaAsset $asset): int => (int)$asset['file_id'], array_values($active));
        if ($coverFileId !== null && !in_array($coverFileId, $selectedFiles, true)) {
            throw new InvalidArgumentException('请选择当前资料已关联的图片作为封面');
        }
        $filesToValidate = $fileIds ?? ($coverFileId === null ? [] : [$coverFileId]);
        foreach ($filesToValidate as $fileId) {
            try {
                if ($tenant === 0) {
                    MiniDramaLegacyTemplateMedia::platformImageSource(['platform_file_id' => $fileId]);
                } else {
                    MiniDramaTemplatePublishedMedia::catalogSource($tenant, $fileId, FileEnum::IMAGE_TYPE);
                }
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException('图片不存在、类型不符或不属于当前共享范围');
            }
        }

        if ($fileIds !== null) {
            foreach ($fileIds as $fileId) {
                $asset = $byFile[$fileId] ?? null;
                if ($asset === null) {
                    $byFile[$fileId] = MiniDramaAsset::create([
                        'tenant_id' => $tenant,
                        'user_id' => 0,
                        'target_kind' => $kind,
                        'target_id' => $itemId,
                        'file_id' => $fileId,
                    ]);
                } elseif ($asset->getData('delete_time') !== null) {
                    // 同一文件的唯一索引包含已移除的关联记录。
                    $assetRows()->where('id', (int)$asset['id'])->update(['delete_time' => null, 'update_time' => time()]);
                }
            }
            foreach ($active as $asset) {
                if (!in_array((int)$asset['file_id'], $fileIds, true)) {
                    $now = time();
                    $assetRows()->where('id', (int)$asset['id'])->update(['delete_time' => $now, 'update_time' => $now]);
                }
            }
        }

        $previousFileId = $previousCover === null ? null : (int)$previousCover['file_id'];
        if ($coverFileId === null && in_array($previousFileId, $selectedFiles, true)) {
            $coverFileId = $previousFileId;
        }
        $coverFileId ??= $selectedFiles[0] ?? null;
        return $coverFileId === null ? null : (int)$byFile[$coverFileId]['id'];
    }

    private static function itemDetail(string $kind, int $tenant, MiniDramaModel $item): array
    {
        $itemId = (int)$item['id'];
        $assets = self::activeAssets($kind, $tenant, [$itemId]);
        return self::describe($kind, $item, $assets[$itemId] ?? [], true);
    }

    private static function describe(string $kind, MiniDramaModel $item, array $assets, bool $detail): array
    {
        $cover = self::cover($kind, $item, $assets);
        $coverUrl = $cover === null ? '' : self::assetUrl($cover);
        $data = [
            'id' => (int)$item['id'],
            'name' => (string)$item['name'],
            'description' => (string)$item['description'],
            'cover_url' => $coverUrl,
            'update_time' => (int)$item->getData('update_time'),
        ];
        if ($kind === 'product') {
            foreach (self::PRODUCT_FIELDS as $field => $_limit) {
                $data[$field] = (string)$item[$field];
            }
        }
        if ($detail) {
            $coverAssetId = $cover === null ? null : (int)$cover['id'];
            if ($kind === 'role') {
                $assets = $cover === null ? [] : [$cover];
            }
            $data['images'] = [];
            foreach ($assets as $asset) {
                $data['images'][] = [
                    'id' => (int)$asset['file_id'],
                    'url' => (int)$asset['id'] === $coverAssetId ? $coverUrl : self::assetUrl($asset),
                ];
            }
            $data['cover_file_id'] = $cover === null ? null : (int)$cover['file_id'];
        }
        return $data;
    }

    private static function assetUrl(MiniDramaAsset $asset): string
    {
        try {
            return MiniDramaLibrary::assetDto($asset)['url'];
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(), ['PRIVATE_MEDIA_URL_INVALID', 'PRIVATE_MEDIA_URL_UNAVAILABLE'], true)) {
                throw $error;
            }
            return '';
        }
    }

    private static function cover(string $kind, MiniDramaModel $item, array $assets): ?MiniDramaAsset
    {
        if ($assets === []) {
            return null;
        }
        // 与 PC 侧资料库一致，角色默认取最新图，商品默认取首图。
        $defaultId = $kind === 'role' ? array_key_last($assets) : array_key_first($assets);
        return $assets[(int)$item['cover_asset_id']] ?? $assets[$defaultId];
    }

    private static function find(string $kind, int $tenant, int $id, bool $lock = false): MiniDramaModel
    {
        $query = self::items($kind, $tenant)->where('id', $id);
        $item = ($lock ? $query->lock(true) : $query)->findOrEmpty();
        if ($item->isEmpty()) {
            throw new InvalidArgumentException('资料不存在或不属于当前共享范围');
        }
        return $item;
    }

    private static function items(string $kind, int $tenant): Query
    {
        $model = self::model($kind);
        return self::sharedRows($model, $tenant)->whereNull('delete_time');
    }

    private static function fileAssets(string $kind, int $tenant): Query
    {
        return self::sharedRows(MiniDramaAsset::class, $tenant)->where('target_kind', $kind)->where('file_id', '>', 0);
    }

    private static function activeAssets(string $kind, int $tenant, array $itemIds, bool $includePlatform = false): array
    {
        if ($itemIds === []) {
            return [];
        }
        $query = $includePlatform
            ? self::choiceRows(MiniDramaAsset::class, $tenant)->where('target_kind', $kind)->where('file_id', '>', 0)
            : self::fileAssets($kind, $tenant);
        $grouped = [];
        foreach ($query->whereIn('target_id', $itemIds)->whereNull('delete_time')->order('id')->select() as $asset) {
            $grouped[(int)$asset['target_id']][(int)$asset['id']] = $asset;
        }
        return $grouped;
    }

    private static function choiceRows(string $model, int $tenant): Query
    {
        self::assertTenant($tenant);
        return $model::withoutGlobalScope(['tenantId'])->where('user_id', 0)
            ->whereIn('tenant_id', $tenant === 0 ? [0] : [0, $tenant]);
    }

    private static function sharedRows(string $model, int $tenant): Query
    {
        self::assertTenant($tenant);
        if ($tenant === 0) {
            // 平台后台可附带租户上下文，公共资料仍应固定在平台范围内。
            return $model::withoutGlobalScope(['tenantId'])->where(['tenant_id' => 0, 'user_id' => 0]);
        }
        return $model::where('user_id', 0);
    }

    private static function assertTenant(int $tenant): void
    {
        $request = request();
        if ($tenant === 0 && AdminTerminalEnum::isPlatform()) {
            return;
        }
        if ($tenant <= 0 || !AdminTerminalEnum::isTenant() || $tenant !== (int)($request->tenantId ?? 0)
            || $request->header('token') === 'null') {
            throw new InvalidArgumentException('当前租户无效');
        }
    }

    private static function model(string $kind): string
    {
        return match ($kind) {
            'role' => MiniDramaRole::class,
            'product' => MiniDramaProduct::class,
            default => throw new InvalidArgumentException('请选择角色或商品'),
        };
    }

    private static function requiredId(mixed $id): int
    {
        return MiniDramaLibrary::id($id) ?? throw new InvalidArgumentException('请选择资料');
    }

    private static function fileIds(string $kind, array $input): ?array
    {
        if (!array_key_exists('file_ids', $input)) {
            return null;
        }
        $files = $input['file_ids'];
        $limit = $kind === 'role' ? 1 : 20;
        if (!is_array($files) || !array_is_list($files) || count($files) > $limit) {
            throw new InvalidArgumentException($kind === 'role' ? '角色最多关联 1 张图片' : '商品最多关联 20 张图片');
        }
        return array_values(array_unique(array_map(static fn($id): int => MiniDramaLibrary::id($id)
            ?? throw new InvalidArgumentException('图片文件 ID 无效'), $files)));
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($label . '最多 ' . $limit . ' 字');
        }
        return trim($value);
    }
}
