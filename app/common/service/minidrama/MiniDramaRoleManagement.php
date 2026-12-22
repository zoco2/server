<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaRole;
use InvalidArgumentException;
use think\db\exception\PDOException;
use think\facade\Db;

/** 私有角色的版本及隐藏状态不改变原角色、项目和生成任务的归属。 */
final class MiniDramaRoleManagement
{
    private const STATE = 'minidrama_role_management';
    private const VERSION = 'minidrama_role_version';

    public static function available(): bool
    {
        $schema = [
            self::STATE => ['tenant_id', 'user_id', 'role_id', 'archived', 'copy_asset_id', 'source_asset_id', 'update_time'],
            self::VERSION => ['id', 'tenant_id', 'user_id', 'role_id', 'name', 'description', 'asset_id',
                'voice_json', 'snapshot_hash', 'create_time'],
        ];
        try {
            foreach ($schema as $table => $required) {
                $query = Db::name($table);
                if (array_diff($required, $query->getConnection()->getTableFields($query->getTable()))) {
                    return false;
                }
            }
        } catch (PDOException $error) {
            if (($error->getData()['PDO Error Info']['SQLSTATE'] ?? '') !== '42S02') {
                throw $error;
            }
            return false;
        } catch (\PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') {
                throw $error;
            }
            return false;
        }
        return true;
    }

    private static function owned(int $user, mixed $id, bool $lock = false): MiniDramaRole
    {
        if (!self::available()) {
            throw new InvalidArgumentException('角色管理尚未启用，请先升级服务端');
        }
        $roleId = MiniDramaLibrary::id($id) ?? throw new InvalidArgumentException('请选择自己的角色');
        return MiniDramaLibrary::role($user, $roleId, $lock);
    }

    private static function key(MiniDramaRole $role): array
    {
        return ['tenant_id' => (int)$role['tenant_id'], 'user_id' => (int)$role['user_id'], 'role_id' => (int)$role['id']];
    }

    public static function attach(int $user, array $items): array
    {
        if (!$items || !self::available()) {
            return $items;
        }
        $hidden = Db::name(self::STATE)->where(['tenant_id' => (int)request()->tenantId, 'user_id' => $user, 'archived' => 1])
            ->whereIn('role_id', array_column($items, 'id'))->column('role_id');
        $lookup = array_flip($hidden);
        foreach ($items as &$item) {
            $item['archived'] = $item['can_edit'] && isset($lookup[$item['id']]);
        }
        return $items;
    }

    public static function archive(int $user, array $input): array
    {
        $archived = $input['archived'] ?? null;
        if (!is_bool($archived)) {
            throw new InvalidArgumentException('请选择移出或恢复角色');
        }
        return Db::transaction(static function () use ($user, $input, $archived): array {
            $key = self::key(self::owned($user, $input['id'] ?? null, true));
            $values = ['archived' => (int)$archived, 'update_time' => time()];
            if (Db::name(self::STATE)->where($key)->find()) {
                Db::name(self::STATE)->where($key)->update($values);
            } elseif ($archived) {
                Db::name(self::STATE)->insert($key + $values);
            }
            return ['id' => $key['role_id'], 'archived' => $archived];
        });
    }

    private static function snapshot(MiniDramaRole $role): array
    {
        $audio = MiniDramaRoleVoices::available()
            ? Db::name('minidrama_role_voice')->where(self::key($role))->find() : null;
        $voice = $audio ? [
            'voice_file_id' => (int)$audio['file_id'], 'voice_duration' => (int)$audio['duration_ms'] / 1000,
            'voice_source' => $audio['source'], 'voice_direction' => $audio['direction'], 'voice_text' => $audio['audition_text'],
        ] : null;
        $asset = MiniDramaLibrary::currentRoleAsset($role);
        return [
            'name' => (string)$role['name'], 'description' => (string)$role['description'],
            'asset_id' => $asset->isEmpty() ? null : (int)$asset['id'],
            'voice_json' => $voice === null ? null : json_encode($voice, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
    }

    /** 在原角色的写事务内记录。首次修改保留升级前资料，相邻相同版本只记一次。 */
    public static function record(MiniDramaRole $role, bool $beforeEdit = false): void
    {
        if (!self::available()) {
            return;
        }
        $key = self::key($role);
        $last = Db::name(self::VERSION)->where($key)->order('id', 'desc')->value('snapshot_hash');
        if ($beforeEdit && $last) {
            return;
        }
        $snapshot = self::snapshot($role);
        $hash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
        if ($hash !== $last) {
            $created = $beforeEdit ? (int)($role->getData()['update_time'] ?? 0) : 0;
            Db::name(self::VERSION)->insert($key + $snapshot + ['snapshot_hash' => $hash, 'create_time' => $created ?: time()]);
        }
    }

    private static function voice(array $version): ?array
    {
        return $version['voice_json'] === null ? null : json_decode($version['voice_json'], true, 8, JSON_THROW_ON_ERROR);
    }

    public static function versions(int $user, mixed $id): array
    {
        $role = self::owned($user, $id);
        $rows = Db::name(self::VERSION)->where(self::key($role))->order('id', 'desc')->select()->toArray();
        if (!$rows) {
            return [];
        }
        $assets = [];
        $imageIds = array_filter(array_column($rows, 'asset_id'));
        if ($imageIds) {
            foreach (MiniDramaLibrary::assets('role', $user, (int)$role['id'])->whereIn('id', $imageIds)->select() as $asset) {
                $assets[(int)$asset['id']] = $asset;
            }
        }
        $voices = array_map(self::voice(...), $rows);
        $ids = array_values(array_unique(array_column(array_filter($voices), 'voice_file_id')));
        $files = array_column(MiniDramaReferenceMaterials::describe($user, $ids), null, 'id');
        $items = [];
        $images = [];
        foreach ($rows as $index => $row) {
            $imageId = $row['asset_id'];
            if (isset($assets[$imageId])) {
                $images[$imageId] ??= [MiniDramaLibrary::roleImageDto($assets[$imageId], true)];
            }
            $voice = $voices[$index];
            $file = $files[$voice['voice_file_id'] ?? 0] ?? null;
            $items[] = [
                'id' => (int)$row['id'], 'name' => $row['name'], 'description' => $row['description'],
                'create_time' => (int)$row['create_time'], 'images' => $images[$imageId] ?? [],
                'cover_asset_id' => isset($assets[$imageId]) ? (int)$imageId : null,
                'voice' => ($file['kind'] ?? '') === 'audio' ? $file + [
                    'duration' => $voice['voice_duration'], 'source' => $voice['voice_source'],
                    'description' => $voice['voice_direction'], 'text' => $voice['voice_text'],
                ] : null,
            ];
        }
        return $items;
    }

    public static function copy(int $user, array $input): array
    {
        $name = $input['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name, 'UTF-8') > 120) {
            throw new InvalidArgumentException('请填写 120 字以内的副本名称');
        }
        $versionId = MiniDramaLibrary::id($input['version_id'] ?? null);
        $copy = Db::transaction(static function () use ($user, $input, $name, $versionId): MiniDramaRole {
            $role = self::owned($user, $input['id'] ?? null, true);
            $snapshot = $versionId === null ? self::snapshot($role)
                : Db::name(self::VERSION)->where(self::key($role) + ['id' => $versionId])->find();
            if (!$snapshot) {
                throw new InvalidArgumentException('角色版本不存在，请刷新后重试');
            }
            $copy = MiniDramaRole::create([
                'user_id' => $user, 'name' => trim($name), 'description' => $snapshot['description'],
            ]);
            if ($snapshot['asset_id'] !== null) {
                $asset = MiniDramaLibrary::assets('role', $user, (int)$role['id'])
                    ->where('id', (int)$snapshot['asset_id'])->findOrEmpty();
                $copy->save(['cover_asset_id' => self::copyImage($copy, $asset)]);
            }
            $voice = self::voice($snapshot);
            if ($voice !== null) {
                try {
                    MiniDramaRoleVoices::save($user, $copy, $voice);
                } catch (InvalidArgumentException $error) {
                    throw new InvalidArgumentException('原角色声音已不可用，无法另存副本', 0, $error);
                }
            }
            self::record($copy);
            return $copy;
        });
        return MiniDramaLibrary::roleDto($copy);
    }

    private static function copyImage(MiniDramaRole $role, MiniDramaAsset $asset): int
    {
        $user = (int)$role['user_id'];
        $target = ['target_kind' => 'role', 'target_id' => (int)$role['id'], 'user_id' => $user];
        if ($asset->isEmpty()) {
            throw new InvalidArgumentException('原角色图片已失效，无法另存副本');
        }
        if ((int)$asset['file_id'] > 0) {
            $id = (int)$asset['file_id'];
            try {
                $file = MiniDramaReferenceMaterials::generationFiles($user, [$id])[0];
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException('原角色照片已失效，无法另存副本', 0, $error);
            }
            if ((int)$file['type'] !== FileEnum::IMAGE_TYPE) {
                throw new InvalidArgumentException('原角色照片已失效，无法另存副本');
            }
            return (int)MiniDramaAsset::create($target + ['file_id' => $id])['id'];
        }
        $original = self::originalAsset($asset);
        if (!MiniDramaLibrary::reusableRoleImage($original)) {
            throw new InvalidArgumentException('此形象没有可复用的归档图片，请重新上传照片后另存副本');
        }
        $image = MiniDramaAsset::create($target + ['gateway_resource_id' => $original['gateway_resource_id']]);
        Db::name(self::STATE)->insert(self::key($role) + [
            'copy_asset_id' => (int)$image['id'], 'source_asset_id' => (int)$original['id'], 'update_time' => time(),
        ]);
        return (int)$image['id'];
    }

    /** 副本保留独立的素材 ID。只为同租户同用户的同一归档资源读取原任务，禁止递归跟随。 */
    public static function originalAsset(MiniDramaAsset $asset): MiniDramaAsset
    {
        if ((int)$asset['job_id'] > 0 || (int)$asset['file_id'] > 0 || $asset['target_kind'] !== 'role'
            || empty($asset['gateway_resource_id']) || (int)$asset['user_id'] <= 0
            || (int)$asset['tenant_id'] !== (int)request()->tenantId || !self::available()) {
            return $asset;
        }
        $scope = ['tenant_id' => (int)$asset['tenant_id'], 'user_id' => (int)$asset['user_id']];
        $source = Db::name(self::STATE)->where($scope + [
            'role_id' => (int)$asset['target_id'], 'copy_asset_id' => (int)$asset['id'],
        ])->value('source_asset_id');
        if (!$source) {
            return $asset;
        }
        $original = MiniDramaAsset::where($scope + [
            'id' => (int)$source, 'target_kind' => 'role', 'gateway_resource_id' => $asset['gateway_resource_id'],
        ])->where('job_id', '>', 0)->whereNull('delete_time')->findOrEmpty();
        if ($original->isEmpty() || !MiniDramaRole::where($scope + ['id' => (int)$original['target_id']])
            ->whereNull('delete_time')->find()) {
            return $asset;
        }
        return $original;
    }
}
