<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\ai\ModelHubCall;
use app\common\model\file\TenantFile;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaJob;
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

    /** 新视图代替旧视图封面，上传原照与其他已选封面维持用户选择。 */
    public static function replaceThreeViewCover(MiniDramaAsset $asset): void
    {
        $user = (int)$asset['user_id'];
        $roleId = (int)$asset['target_id'];
        $coverId = (int)self::records('role', $user)->where('id', $roleId)->value('cover_asset_id');
        if ($coverId <= 0 || $coverId >= (int)$asset['id']) {
            return;
        }
        $oldCover = self::assets('role', $user, $roleId)->where('id', $coverId)->findOrEmpty();
        if (!$oldCover->isEmpty() && self::threeViewAssets($user, $roleId, [$oldCover]) !== []) {
            // 只更新同一张旧封面，避免覆盖同时保存的用户选择。
            self::records('role', $user)->where(['id' => $roleId, 'cover_asset_id' => $coverId])
                ->update(['cover_asset_id' => (int)$asset['id']]);
        }
    }

    /** 生成任务记载三视图类型。只读取当前人物所属任务和调用单。 */
    private static function threeViewAssets(int $user, int $roleId, array $assets): array
    {
        $jobIds = [];
        foreach ($assets as $asset) {
            if ((int)$asset['job_id'] > 0) {
                $jobIds[] = (int)$asset['job_id'];
            }
        }
        if ($jobIds === []) {
            return [];
        }
        $callIds = MiniDramaJob::where(['user_id' => $user, 'role_id' => $roleId])->whereIn('id', $jobIds)
            ->column('model_hub_call_id', 'id');
        if ($callIds === []) {
            return [];
        }
        $threeViewCalls = [];
        foreach (ModelHubCall::where(['user_id' => $user, 'capability' => 'image'])->whereIn('id', array_values($callIds))
            ->field('id,result')->select() as $call) {
            if (($call['result']['three_view'] ?? false) === true) {
                $threeViewCalls[(int)$call['id']] = true;
            }
        }
        $views = [];
        foreach ($assets as $asset) {
            $callId = $callIds[(int)$asset['job_id']] ?? 0;
            if (isset($threeViewCalls[$callId])) {
                $views[(int)$asset['id']] = $asset;
            }
        }
        return $views;
    }

    private static function describe(string $kind, int $user, MiniDramaModel $item): array
    {
        $itemId = (int)$item['id'];
        $assets = self::assets($kind, $user, $itemId)->order('id')->select()->all();
        $views = $kind === 'role' ? self::threeViewAssets($user, $itemId, $assets) : [];
        $latestView = null;
        // 旧图仍可通过其任务取回。人物图库只展示最新一张可预览的三视图。
        foreach (array_reverse($views) as $view) {
            $preview = self::assetDto($view);
            if ($preview['url'] !== '') {
                $latestView = $preview + ['three_view' => true];
                break;
            }
        }
        $images = [];
        foreach ($assets as $asset) {
            $assetId = (int)$asset['id'];
            if (!isset($views[$assetId])) {
                $images[] = self::assetDto($asset);
            } elseif ($assetId === ($latestView['id'] ?? null)) {
                $images[] = $latestView;
            }
        }
        $coverId = $item['cover_asset_id'] === null ? null : (int)$item['cover_asset_id'];
        if ($coverId !== null && isset($views[$coverId])) {
            $coverId = $latestView['id'] ?? null;
        }
        $result = [
            'id' => $itemId, 'name' => $item['name'], 'description' => $item['description'],
            'cover_asset_id' => $coverId, 'images' => $images,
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
