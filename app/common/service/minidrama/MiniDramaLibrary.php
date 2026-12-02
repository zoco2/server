<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaModel;
use app\common\model\minidrama\MiniDramaProduct;
use app\common\model\minidrama\MiniDramaRole;
use app\common\service\FileService;
use InvalidArgumentException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaLibrary
{
    private static function records(string $kind, int $user): Query
    {
        if ($user <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $model = match ($kind) {
            'role' => MiniDramaRole::class,
            'product' => MiniDramaProduct::class,
            default => throw new InvalidArgumentException('请选择人物或商品'),
        };
        return $model::where('user_id', $user)->whereNull('delete_time');
    }

    public static function role(int $user, int $roleId, bool $lock = false): MiniDramaRole
    {
        $query = self::records('role', $user)->where('id', $roleId);
        $role = ($lock ? $query->lock(true) : $query)->findOrEmpty();
        if ($role->isEmpty()) {
            throw new InvalidArgumentException('人物不存在');
        }
        return $role;
    }

    public static function list(string $kind, int $user): array
    {
        $items = [];
        foreach (self::records($kind, $user)->order('id', 'desc')->select() as $item) {
            $items[] = self::describe($kind, $user, $item);
        }
        return $items;
    }

    /** 剧本只能关联当前租户、当前用户的有效资料。 */
    public static function requireScriptReferences(int $user, array $roleIds, ?int $productId): void
    {
        if ($roleIds !== [] && (int)self::records('role', $user)->whereIn('id', $roleIds)->count() !== count($roleIds)) {
            throw new InvalidArgumentException('请选择自己的人物资料');
        }
        if ($productId !== null && !self::records('product', $user)->where('id', $productId)->find()) {
            throw new InvalidArgumentException('请选择自己的商品资料');
        }
    }

    public static function save(string $kind, int $user, array $input): array
    {
        self::records($kind, $user);
        $id = self::id($input['id'] ?? null);
        $name = self::text($input['name'] ?? '', 120);
        if ($name === '') {
            throw new InvalidArgumentException('请填写名称');
        }
        $data = ['name' => $name, 'description' => self::text($input['description'] ?? '', 2000)];
        if ($kind === 'product') {
            foreach (['brand' => 120, 'specification' => 200, 'selling_points' => 2000, 'demo_action' => 2000] as $name => $limit) {
                if (array_key_exists($name, $input)) {
                    $data[$name] = self::text($input[$name], $limit);
                }
            }
            if ($id === null) {
                $data += ['selling_points' => '', 'demo_action' => ''];
            }
        }

        $files = $input['file_ids'] ?? [];
        if (!is_array($files) || !array_is_list($files) || count($files) > 20) {
            throw new InvalidArgumentException('单次最多关联 20 张图片');
        }
        $files = array_values(array_unique(array_map(static function ($file): int {
            return self::id($file) ?? throw new InvalidArgumentException('图片文件 ID 无效');
        }, $files)));
        $coverId = self::id($input['cover_asset_id'] ?? null);
        $coverFile = self::id($input['cover_file_id'] ?? null);
        if ($coverId !== null && $coverFile !== null) {
            throw new InvalidArgumentException('只能指定一张封面');
        }

        $item = Db::transaction(static function () use ($kind, $user, $id, $data, $files, $coverId, $coverFile) {
            if ($id !== null) {
                $item = self::records($kind, $user)->where('id', $id)->lock(true)->findOrEmpty();
                if ($item->isEmpty()) {
                    throw new InvalidArgumentException('资料不存在');
                }
            } else {
                $item = $kind === 'role' ? new MiniDramaRole() : new MiniDramaProduct();
                $item->save($data + ['user_id' => $user]);
            }
            $itemId = (int)$item['id'];
            $firstUpload = null;
            foreach ($files as $fileId) {
                self::file($user, $fileId);
                $asset = self::assets($kind, $user, $itemId)->where('file_id', $fileId)->findOrEmpty();
                if ($asset->isEmpty()) {
                    $asset = MiniDramaAsset::create(['user_id' => $user, 'target_kind' => $kind,
                        'target_id' => $itemId, 'file_id' => $fileId]);
                }
                $firstUpload ??= (int)$asset['id'];
            }
            if ($coverFile !== null || $coverId !== null) {
                // 封面只能选当前资料下的素材，文件 ID 也须先上传关联。
                $selected = self::assets($kind, $user, $itemId)
                    ->where($coverId === null ? 'file_id' : 'id', $coverId ?? $coverFile)->findOrEmpty();
                if ($selected->isEmpty()) {
                    throw new InvalidArgumentException('请选择当前资料已有的图片');
                }
                $data['cover_asset_id'] = (int)$selected['id'];
            } elseif (empty($item['cover_asset_id']) && $firstUpload !== null) {
                $data['cover_asset_id'] = $firstUpload;
            }
            $item->save($data);
            return $item;
        });
        return self::describe($kind, $user, $item);
    }

    public static function assets(string $kind, int $user, int $itemId): Query
    {
        return MiniDramaAsset::where(['target_kind' => $kind, 'target_id' => $itemId, 'user_id' => $user])->whereNull('delete_time');
    }

    public static function assetDto(MiniDramaAsset $asset, ?string $currentUrl = null, ?int $signedUrlTtlSeconds = null): array
    {
        $fileId = (int)$asset['file_id'];
        if ($fileId > 0) {
            // 文件归属取上传回执，预览地址由存储配置生成。
            $file = self::file((int)$asset['user_id'], $fileId, false);
            $url = $file->isEmpty() ? '' : FileService::getFileUrlByStorage(
                $file['uri'], $file['storage_scope'] ?? '', $file['storage_engine'] ?? '', $file['storage_domain'] ?? '',
                $signedUrlTtlSeconds
            );
            return ['id' => (int)$asset['id'], 'file_id' => $fileId, 'url' => $url];
        }
        return ['id' => (int)$asset['id'], 'url' => $currentUrl ?? MiniDramaRoleImages::imageUrl($asset)];
    }

    private static function describe(string $kind, int $user, MiniDramaModel $item): array
    {
        $images = [];
        foreach (self::assets($kind, $user, (int)$item['id'])->order('id')->select() as $asset) {
            $images[] = self::assetDto($asset);
        }
        $result = [
            'id' => (int)$item['id'], 'name' => $item['name'], 'description' => $item['description'],
            'cover_asset_id' => $item['cover_asset_id'] === null ? null : (int)$item['cover_asset_id'],
            'images' => $images,
        ];
        if ($kind === 'product') {
            foreach (['brand', 'specification', 'selling_points', 'demo_action'] as $name) {
                $result[$name] = (string)$item[$name];
            }
        }
        return $result;
    }

    private static function file(int $user, int $id, bool $required = true): TenantFile
    {
        $file = TenantFile::where(['id' => $id, 'source_id' => $user, 'source' => FileEnum::SOURCE_USER,
            'type' => FileEnum::IMAGE_TYPE])->findOrEmpty();
        if ($required && $file->isEmpty()) {
            throw new InvalidArgumentException('图片不存在或无权使用');
        }
        return $file;
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException("请输入 {$limit} 字以内的内容");
        }
        return trim($value);
    }

    public static function id(mixed $id): ?int
    {
        if ($id === null) {
            return null;
        }
        $normalized = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($normalized === false || is_bool($id) || is_float($id)) {
            throw new InvalidArgumentException('ID 无效');
        }
        return $normalized;
    }
}
