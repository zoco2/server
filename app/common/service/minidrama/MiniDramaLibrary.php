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
    private static function records(string $kind, int $user, bool $includeShared = false): Query
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        if ($user <= 0 || $tenantId <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $model = match ($kind) {
            'role' => MiniDramaRole::class,
            'product' => MiniDramaProduct::class,
            default => throw new InvalidArgumentException('请选择人物或商品'),
        };
        if (!$includeShared) {
            return $model::where('user_id', $user)->whereNull('delete_time');
        }
        return $model::withoutGlobalScope(['tenantId'])->whereNull('delete_time')
            ->where(static function (Query $scope) use ($tenantId, $user): void {
                $scope->where(static function (Query $tenant) use ($tenantId, $user): void {
                    $tenant->where('tenant_id', $tenantId)->whereIn('user_id', [0, $user]);
                })->whereOr(static function (Query $platform): void {
                    $platform->where(['tenant_id' => 0, 'user_id' => 0]);
                });
            });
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

    public static function product(int $user, int $productId, bool $lock = false): MiniDramaProduct
    {
        $query = self::records('product', $user)->where('id', $productId);
        $product = ($lock ? $query->lock(true) : $query)->findOrEmpty();
        if ($product->isEmpty()) {
            throw new InvalidArgumentException('商品不存在');
        }
        return $product;
    }

    public static function list(string $kind, int $user): array
    {
        $items = [];
        foreach (self::records($kind, $user, true)->order('id', 'desc')->select() as $item) {
            $items[] = self::describe($kind, $item);
        }
        return $kind === 'role' ? self::roleItems($user, $items) : $items;
    }

    /** 旧资料管理页仍使用完整列表。编辑器只查指定编号，选择器按游标查询。 */
    public static function catalog(string $kind, int $user, array $params): array
    {
        $view = $params['view'] ?? (array_key_exists('ids', $params) ? 'selected' : 'all');
        if ($view === 'all' && !array_key_exists('ids', $params)) {
            return ['items' => self::list($kind, $user)];
        }
        $query = self::records($kind, $user, true)->order('id', 'desc');
        $next = null;
        if ($view === 'picker') {
            [$records, $next] = self::pickerPage($query, $params);
        } elseif (in_array($view, ['selected', 'covers'], true)) {
            $raw = $params['ids'] ?? '';
            if (!is_string($raw) || $raw === '' || substr_count($raw, ',') >= 100) {
                throw new InvalidArgumentException('请指定 1 至 100 个素材编号');
            }
            $ids = array_unique(array_map(self::id(...), explode(',', $raw)));
            $records = $query->whereIn('id', $ids)->select()->all();
        } elseif ($view === 'photo' && $kind === 'product') {
            $file = self::id($params['file_id'] ?? null) ?? throw new InvalidArgumentException('请选择商品图');
            $owners = self::photoOwners($user, [$file]);
            $owner = $owners[$file] ?? null;
            $records = $owner ? $query->where('id', $owner)->select()->all() : [];
            if (!$records && array_key_exists($file, $owners)) {
                return ['items' => [], 'ambiguous' => true];
            }
        } else {
            throw new InvalidArgumentException('无效的素材查询');
        }
        $items = array_map(static fn($item) => self::describe($kind, $item, $view), $records);
        if ($view === 'covers') {
            return ['items' => $items];
        }
        $items = $kind === 'role'
            ? MiniDramaRoleVoices::attachFolders($user, self::roleItems($user, $items))
            : self::markAmbiguousPhotos($user, $items);
        return ['items' => $items, 'next_before_id' => $next];
    }

    private static function pickerPage(Query $query, array $params): array
    {
        $keyword = $params['keyword'] ?? '';
        if (!is_string($keyword) || mb_strlen($keyword) > 100) {
            throw new InvalidArgumentException('请输入 100 字以内的名称');
        }
        if (trim($keyword) !== '') {
            $literal = strtr(trim($keyword), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", ['%' . $literal . '%']);
        }
        $before = self::id($params['before_id'] ?? null);
        if ($before !== null) {
            $query->where('id', '<', $before);
        }
        $size = min(60, self::id($params['page_size'] ?? 24));
        $records = $query->limit($size + 1)->select()->all();
        if (count($records) <= $size) {
            return [$records, null];
        }
        array_pop($records);
        return [$records, (int)end($records)['id']];
    }

    /** 图片可能同时属于本页和其他页的商品，不能仅按已加载的几项判断归属。 */
    private static function markAmbiguousPhotos(int $user, array $items): array
    {
        $fileIds = [];
        foreach ($items as $item) {
            if ($item['can_edit']) {
                array_push($fileIds, ...array_column($item['images'], 'file_id'));
            }
        }
        $owners = self::photoOwners($user, $fileIds);
        foreach ($items as $index => $item) {
            if (!$item['can_edit']) continue;
            foreach ($item['images'] as $i => $image) {
                $fileId = $image['file_id'] ?? null;
                if ($fileId && array_key_exists($fileId, $owners) && $owners[$fileId] === null) {
                    $items[$index]['images'][$i]['ambiguous_product'] = true;
                }
            }
        }
        return $items;
    }

    /** @return array<int, int|null> 只解析当前用户的商品图片，多个归属时保留歧义。 */
    private static function photoOwners(int $user, array $files): array
    {
        $files = array_unique(array_filter($files));
        if (!$files) return [];
        $assets = MiniDramaAsset::where(['user_id' => $user, 'target_kind' => 'product'])
            ->whereNull('delete_time')->whereIn('file_id', $files)
            ->field('file_id,target_id')->select()->toArray();
        if (!$assets) return [];
        $products = self::records('product', $user)->whereIn('id', array_unique(array_column($assets, 'target_id')))
            ->column('id');
        $allowed = array_flip($products);
        $owners = [];
        foreach ($assets as $asset) {
            $id = (int)$asset['target_id'];
            if (!isset($allowed[$id])) continue;
            $file = (int)$asset['file_id'];
            $owners[$file] = !array_key_exists($file, $owners) || $owners[$file] === $id ? $id : null;
        }
        return $owners;
    }

    public static function companionIds(int $user, array $project): array
    {
        $files = [];
        foreach ($project['reference_materials'] ?? [] as $file) {
            if ($file['kind'] === 'image') $files[] = $file['id'];
        }
        $owners = self::photoOwners($user, $files);
        return array_values(array_unique(array_filter($owners, static fn($id) =>
            $id && $id !== ($project['product_id'] ?? null))));
    }

    private static function roleItems(int $user, array $items): array
    {
        return MiniDramaRoleManagement::attach($user, MiniDramaRoleVoices::attach($user, $items));
    }

    public static function roleDto(MiniDramaRole $role): array
    {
        return self::roleItems((int)$role['user_id'], [self::describe('role', $role)])[0];
    }

    public static function supportsRoleVoice(): bool
    {
        return MiniDramaRoleVoices::available();
    }

    /** 剧本可关联平台、本租户共享及当前用户的有效资料。 */
    public static function requireScriptReferences(int $user, array $roleIds, ?int $productId): void
    {
        if ($roleIds !== [] && (int)self::records('role', $user, true)->whereIn('id', $roleIds)->count() !== count($roleIds)) {
            throw new InvalidArgumentException('请选择可用的人物资料');
        }
        if ($productId !== null && !self::records('product', $user, true)->where('id', $productId)->find()) {
            throw new InvalidArgumentException('请选择可用的商品资料');
        }
    }

    /** 校验生图提示词对应的角色图，封面变更后不能把旧提示词绑定到新图。 */
    public static function requireRoleCovers(int $user, array $covers): void
    {
        foreach (self::records('role', $user, true)->whereIn('id', array_keys($covers))->select() as $role) {
            $id = (int)$role['id'];
            if ((int)(self::currentRoleAsset($role)['id'] ?? 0) === $covers[$id]) {
                unset($covers[$id]);
            }
        }
        if ($covers) {
            throw new InvalidArgumentException('角色图片已有变化，请刷新角色资料后重试');
        }
    }

    /** 视频读取人物当前图和商品封面，权限与剧本关联一致。 */
    public static function videoCovers(int $user, array $roleIds, ?int $productId): array
    {
        $roles = [];
        if ($roleIds !== []) {
            foreach (self::records('role', $user, true)->whereIn('id', $roleIds)->select() as $role) {
                $roles[(int)$role['id']] = $role;
            }
        }
        $sources = [];
        foreach ($roleIds as $roleId) {
            if (!isset($roles[$roleId])) {
                throw new InvalidArgumentException('分镜关联的人物不存在或无权使用');
            }
            $role = $roles[$roleId];
            $cover = self::currentRoleAsset($role);
            if ($cover->isEmpty() || !self::hasVideoCoverSource($cover)) {
                throw new InvalidArgumentException('分镜关联的人物缺少参考图片');
            }
            $sources['role:' . $roleId] = ['name' => (string)$role['name'], 'asset' => $cover];
        }
        if ($productId !== null) {
            $product = self::records('product', $user, true)->where('id', $productId)->findOrEmpty();
            if ($product->isEmpty()) {
                throw new InvalidArgumentException('分镜关联的商品不存在或无权使用');
            }
            $assets = self::itemAssets('product', $product);
            if ((int)$product['user_id'] === 0) {
                $assets->where('file_id', '>', 0);
            }
            $cover = (clone $assets)->where('id', (int)$product['cover_asset_id'])->findOrEmpty();
            if ($cover->isEmpty()) {
                $cover = $assets->order('id')->findOrEmpty();
            }
            if ($cover->isEmpty() || !self::hasVideoCoverSource($cover)) {
                throw new InvalidArgumentException('分镜关联的商品缺少参考图片');
            }
            $sources['product:' . $productId] = ['name' => (string)$product['name'], 'asset' => $cover];
        }
        return $sources;
    }

    /** 预估只检查有权读取的素材记录，实际提交时再签发 URL。 */
    private static function hasVideoCoverSource(MiniDramaAsset $asset): bool
    {
        $fileId = (int)$asset['file_id'];
        $owner = (int)$asset['user_id'];
        $tenant = (int)$asset['tenant_id'];
        if ($fileId <= 0) {
            return $owner > 0 && MiniDramaRoleImages::hasArchivedImageSource($asset);
        }
        if ($owner === 0 && $tenant === 0) {
            try {
                MiniDramaLegacyTemplateMedia::platformImageSource(['platform_file_id' => $fileId]);
                return true;
            } catch (InvalidArgumentException) {
                return false;
            }
        }
        $file = $owner > 0 ? self::file($owner, $fileId, false) : self::sharedTenantImage($tenant, $fileId);
        return !$file->isEmpty() && (string)$file['uri'] !== '';
    }

    /** 所选资料提供文字背景，只有明确引用的角色和商品才附带形象图。 */
    public static function scriptReferenceDetails(int $user, array $roleIds, ?int $productId, array $mentions = []): array
    {
        $roles = $roleIds === [] ? [] : self::records('role', $user, true)
            ->whereIn('id', $roleIds)->field('id,tenant_id,user_id,cover_asset_id,name,description')->order('id')->select()->all();
        if (count($roles) !== count($roleIds)) {
            throw new InvalidArgumentException('请选择可用的人物资料');
        }
        $product = $productId === null ? null : self::records('product', $user, true)->where('id', $productId)
            ->field('id,tenant_id,user_id,cover_asset_id,name,description,brand,specification,selling_points,demo_action')->findOrEmpty();
        if ($product !== null && $product->isEmpty()) {
            throw new InvalidArgumentException('请选择可用的商品资料');
        }

        $images = [];
        foreach ($roles as $role) {
            $key = 'role:' . $role['id'];
            if (isset($mentions[$key])) {
                $asset = self::currentRoleAsset($role);
                if (!$asset->isEmpty()) {
                    $images[$key] = self::assetDto($asset)['url'];
                }
            }
        }
        if ($product !== null && isset($mentions['product:' . $productId])) {
            $assets = self::itemAssets('product', $product);
            if ((int)$product['user_id'] === 0) {
                $assets->where('file_id', '>', 0);
            }
            $coverId = (int)$product['cover_asset_id'];
            if ($coverId > 0) {
                $cover = (clone $assets)->where('id', $coverId)->findOrEmpty();
                if (!$cover->isEmpty()) {
                    $images['product:' . $productId] = self::assetDto($cover)['url'];
                }
            }
            if (empty($images['product:' . $productId])) {
                foreach ($assets->order('id')->select() as $asset) {
                    $url = self::assetDto($asset)['url'];
                    $images['product:' . $productId] = $url;
                    if ($url !== '') {
                        break;
                    }
                }
            }
        }

        $roleFields = array_flip(['name', 'description']);
        $productFields = $roleFields + array_flip(['brand', 'specification', 'selling_points', 'demo_action']);
        $roleReferences = [];
        foreach ($roles as $role) {
            $roleReferences[(int)$role['id']] = array_intersect_key($role->toArray(), $roleFields);
        }
        return [
            'roles' => array_values($roleReferences),
            'role_references' => $roleReferences,
            'product' => $product === null ? null : array_intersect_key($product->toArray(), $productFields),
            'images' => $images,
        ];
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
        $maxFiles = $kind === 'role' ? 1 : 20;
        if (!is_array($files) || !array_is_list($files) || count($files) > $maxFiles) {
            throw new InvalidArgumentException($kind === 'role' ? '人物每次只能上传一张图片' : '单次最多关联 20 张图片');
        }
        $files = array_values(array_unique(array_map(static function ($file): int {
            return self::id($file) ?? throw new InvalidArgumentException('图片文件 ID 无效');
        }, $files)));
        $coverId = self::id($input['cover_asset_id'] ?? null);
        $coverFile = self::id($input['cover_file_id'] ?? null);
        if ($coverId !== null && $coverFile !== null) {
            throw new InvalidArgumentException('只能指定一张封面');
        }

        $item = Db::transaction(static function () use ($kind, $user, $id, $data, $files, $coverId, $coverFile, $input) {
            if ($id !== null) {
                $item = self::records($kind, $user)->where('id', $id)->lock(true)->findOrEmpty();
                if ($item->isEmpty()) {
                    throw new InvalidArgumentException('资料不存在');
                }
                if ($item instanceof MiniDramaRole) {
                    MiniDramaRoleManagement::record($item, true);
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
                if ($kind === 'product') {
                    $data['cover_asset_id'] = (int)$selected['id'];
                }
            }
            if ($firstUpload !== null && ($kind === 'role' || !isset($data['cover_asset_id']) && empty($item['cover_asset_id']))) {
                // 人物上传即替换当前图；旧客户端保存资料所带的封面 ID 无法恢复历史图。
                $data['cover_asset_id'] = $firstUpload;
            }
            $item->save($data);
            if ($kind === 'role' && array_key_exists('voice_file_id', $input)) {
                MiniDramaRoleVoices::save($user, $item, $input);
            }
            if ($item instanceof MiniDramaRole) {
                MiniDramaRoleManagement::record($item);
            }
            return $item;
        });
        return $item instanceof MiniDramaRole ? self::roleDto($item) : self::describe($kind, $item);
    }

    public static function assets(string $kind, int $user, int $itemId): Query
    {
        return MiniDramaAsset::where(['target_kind' => $kind, 'target_id' => $itemId, 'user_id' => $user])->whereNull('delete_time');
    }

    private static function itemAssets(string $kind, MiniDramaModel $item): Query
    {
        return MiniDramaAsset::withoutGlobalScope(['tenantId'])->where([
            'tenant_id' => (int)$item['tenant_id'], 'user_id' => (int)$item['user_id'],
            'target_kind' => $kind, 'target_id' => (int)$item['id'],
        ])->whereNull('delete_time');
    }

    public static function assetDto(
        MiniDramaAsset $asset, ?string $currentUrl = null, ?int $signedUrlTtlSeconds = null, bool $includeUploadUri = false
    ): array {
        $fileId = (int)$asset['file_id'];
        $owner = (int)$asset['user_id'];
        if ($owner === 0) {
            return ['id' => (int)$asset['id'], 'file_id' => $fileId,
                'url' => $fileId > 0 ? self::sharedImageUrl((int)$asset['tenant_id'], $fileId, $signedUrlTtlSeconds) : ''];
        }
        if ($fileId > 0) {
            // 文件归属取上传回执，预览地址由存储配置生成。
            $file = self::file($owner, $fileId, false);
            $url = $file->isEmpty() ? '' : FileService::getFileUrlByStorage(
                $file['uri'], $file['storage_scope'] ?? '', $file['storage_engine'] ?? '', $file['storage_domain'] ?? '',
                $signedUrlTtlSeconds
            );
            $dto = ['id' => (int)$asset['id'], 'file_id' => $fileId, 'url' => $url];
            if ($includeUploadUri && !$file->isEmpty() && str_starts_with((string)$file['uri'], 'uploads/')) {
                $dto['uri'] = (string)$file['uri'];
            }
            return $dto;
        }
        return ['id' => (int)$asset['id'], 'url' => $currentUrl ?? MiniDramaRoleImages::imageUrl(
            $asset, $signedUrlTtlSeconds === null ? null : min(300, $signedUrlTtlSeconds)
        )];
    }

    /** 回调只替换任务提交时看到的图片，后续上传的图片优先。 */
    public static function replaceRoleImage(MiniDramaAsset $asset, ?int $expectedId): void
    {
        $role = self::records('role', (int)$asset['user_id'])->where('id', (int)$asset['target_id']);
        if ($expectedId === null) {
            $role->whereNull('cover_asset_id');
        } else {
            $role->where('cover_asset_id', $expectedId);
        }
        if ($role->update(['cover_asset_id' => (int)$asset['id']]) && MiniDramaRoleManagement::available()) {
            MiniDramaRoleManagement::record(self::role((int)$asset['user_id'], (int)$asset['target_id']));
        }
    }

    public static function isCurrentRoleImage(MiniDramaAsset $asset): bool
    {
        $role = self::records('role', (int)$asset['user_id'])->where('id', (int)$asset['target_id'])->findOrEmpty();
        if ($role->isEmpty()) {
            return false;
        }
        $current = self::currentRoleAsset($role);
        return !$current->isEmpty() && (int)$current['id'] === (int)$asset['id'];
    }

    /** 旧版生成图排在商品首位。等待生成期间主动切换的封面继续生效。 */
    public static function setGeneratedProductCover(MiniDramaAsset $asset, ?int $expectedCover): void
    {
        $product = self::records('product', (int)$asset['user_id'])->where('id', (int)$asset['target_id']);
        if ($expectedCover === null) {
            $product->whereNull('cover_asset_id');
        } else {
            $product->where('cover_asset_id', $expectedCover);
        }
        $product->update(['cover_asset_id' => (int)$asset['id']]);
    }

    public static function isProductCover(MiniDramaAsset $asset): bool
    {
        return (int)self::records('product', (int)$asset['user_id'])
            ->where('id', (int)$asset['target_id'])->value('cover_asset_id') === (int)$asset['id'];
    }

    public static function currentRoleAsset(MiniDramaRole $role): MiniDramaAsset
    {
        $assets = self::itemAssets('role', $role);
        $shared = (int)$role['user_id'] === 0;
        if ($shared) {
            $assets->where('file_id', '>', 0);
        }
        $latest = (clone $assets)->order('id', 'desc')->findOrEmpty();
        $coverId = (int)$role['cover_asset_id'];
        if ($coverId === 0 || $coverId === (int)($latest['id'] ?? 0)) {
            return $latest;
        }
        $chosen = $assets->where('id', $coverId)->findOrEmpty();
        if ($chosen->isEmpty()) {
            return $latest;
        }
        if (!$shared && (int)($latest['id'] ?? 0) > $coverId) {
            $result = self::roleImageResult($latest);
            // 旧版本未把参考照换成生成图。只找回确实由当前参考照生成的产物。
            if (!array_key_exists('role_image_before', $result) && (int)($result['reference_asset_id'] ?? 0) === $coverId) {
                return $latest;
            }
        }
        return $chosen;
    }

    public static function reusableRoleImage(MiniDramaAsset $asset): bool
    {
        $resource = (string)($asset['gateway_resource_id'] ?? '');
        return (int)$asset['job_id'] > 0 && preg_match('/\Aimg_[a-zA-Z0-9_-]{1,76}\z/', $resource)
            && MiniDramaRoleImages::hasArchivedImageSource($asset)
            && (self::roleImageResult($asset)['images'][0]['id'] ?? null) === $resource;
    }

    private static function roleImageResult(MiniDramaAsset $asset): array
    {
        $asset = MiniDramaRoleManagement::originalAsset($asset);
        $jobId = (int)$asset['job_id'];
        if ($jobId <= 0) {
            return [];
        }
        $user = (int)$asset['user_id'];
        $callId = MiniDramaJob::where(['id' => $jobId, 'user_id' => $user, 'role_id' => (int)$asset['target_id']])
            ->value('model_hub_call_id');
        if (!$callId) {
            return [];
        }
        $call = ModelHubCall::where(['id' => $callId, 'user_id' => $user, 'capability' => 'image'])->field('result')->findOrEmpty();
        return (array)($call['result'] ?? []);
    }

    public static function roleImageDto(MiniDramaAsset $asset, bool $editable): array
    {
        $threeView = $editable && (self::roleImageResult($asset)['three_view'] ?? false) === true;
        return self::assetDto($asset, includeUploadUri: $editable) + ($threeView ? ['three_view' => true] : []);
    }

    private static function describe(string $kind, MiniDramaModel $item, string $view = 'all'): array
    {
        $coversOnly = $view === 'covers';
        $includeJob = $view === 'all';
        $itemId = (int)$item['id'];
        $owner = (int)$item['user_id'];
        $scope = (int)$item['tenant_id'] === 0 ? 'platform' : ($owner === 0 ? 'tenant' : 'user');
        $editable = $scope === 'user';
        $coverId = $item['cover_asset_id'] === null ? null : (int)$item['cover_asset_id'];
        $images = [];
        if ($item instanceof MiniDramaRole) {
            $current = self::currentRoleAsset($item);
            $coverId = $current->isEmpty() ? null : (int)$current['id'];
            if ($coverId !== null) {
                $images[] = $coversOnly ? self::assetDto($current) : self::roleImageDto($current, $editable);
            }
        } else {
            $query = self::itemAssets('product', $item);
            if (!$editable) {
                $query->where('file_id', '>', 0);
            }
            $assets = $query->order('id')->select()->all();
            $jobIds = $editable && $includeJob
                ? array_filter(array_map(static fn(MiniDramaAsset $asset): int => (int)$asset['job_id'], $assets)) : [];
            $productImageJobs = $jobIds === [] ? [] : array_flip(
                MiniDramaProductImages::jobs($owner, $itemId)->whereIn('id', $jobIds)->column('id')
            );
            foreach ($assets as $asset) {
                $images[] = self::assetDto($asset) + (isset($productImageJobs[(int)$asset['job_id']]) ? ['four_view' => true] : []);
            }
        }
        $result = [
            'id' => $itemId, 'name' => $item['name'], 'description' => $item['description'],
            'cover_asset_id' => $coverId, 'images' => $images, 'scope' => $scope, 'can_edit' => $editable,
        ];
        if ($coversOnly) {
            $result['description'] = '';
        } elseif ($kind === 'product') {
            foreach (['brand', 'specification', 'selling_points', 'demo_action'] as $name) {
                $result[$name] = (string)$item[$name];
            }
            if ($includeJob) {
                $result['image_job'] = $editable ? MiniDramaProductImages::latestSummary($owner, $itemId) : null;
            }
        }
        return $result;
    }

    public static function sharedImageUrl(int $tenantId, int $fileId, ?int $signedUrlTtlSeconds = null): string
    {
        if ($tenantId === 0) {
            return (new MiniDramaLegacyTemplateMedia(0, 0))->url(['platform_file_id' => $fileId], FileEnum::IMAGE_TYPE, $signedUrlTtlSeconds);
        }
        if ($tenantId !== (int)(request()->tenantId ?? 0)) {
            return '';
        }
        $file = self::sharedTenantImage($tenantId, $fileId);
        return $file->isEmpty() ? '' : FileService::getFileUrlByStorage(
            $file['uri'], $file['storage_scope'] ?? '', $file['storage_engine'] ?? '', $file['storage_domain'] ?? '', $signedUrlTtlSeconds
        );
    }

    private static function sharedTenantImage(int $tenantId, int $fileId): TenantFile
    {
        return TenantFile::where(['id' => $fileId, 'tenant_id' => $tenantId, 'source' => FileEnum::SOURCE_ADMIN,
            'type' => FileEnum::IMAGE_TYPE])->findOrEmpty();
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
