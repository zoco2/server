<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\file\UserFileCate;
use app\common\model\minidrama\MiniDramaRole;
use InvalidArgumentException;
use think\db\exception\PDOException;
use think\facade\Db;

/** 个人角色的声音绑定独立于图片、商品和共享角色，项目引用仍由分镜决定。 */
final class MiniDramaRoleVoices
{
    private const TABLE = 'minidrama_role_voice';
    private const FIELDS = [
        'tenant_id', 'user_id', 'role_id', 'file_id', 'duration_ms',
        'source', 'direction', 'audition_text', 'create_time', 'update_time',
    ];

    public static function available(): bool
    {
        $query = Db::name(self::TABLE);
        try {
            $fields = $query->getConnection()->getTableFields($query->getTable());
        } catch (PDOException $error) {
            if (($error->getData()['PDO Error Info']['SQLSTATE'] ?? '') === '42S02') {
                return false;
            }
            throw $error;
        } catch (\PDOException $error) {
            if (($error->errorInfo[0] ?? '') === '42S02') {
                return false;
            }
            throw $error;
        }
        return !array_diff(self::FIELDS, $fields);
    }

    /** 调用方在同一事务内新建或锁定该角色。解绑只删关系，历史分镜仍可使用原文件。 */
    public static function save(int $user, MiniDramaRole $role, array $input): void
    {
        $tenant = (int)(request()->tenantId ?? 0);
        if ($tenant <= 0 || $user <= 0 || (int)$role['tenant_id'] !== $tenant || (int)$role['user_id'] !== $user) {
            throw new InvalidArgumentException('只能编辑自己的角色声音');
        }
        if (!self::available()) {
            throw new InvalidArgumentException('角色声音尚未启用，请先升级服务端');
        }
        $key = ['tenant_id' => $tenant, 'user_id' => $user, 'role_id' => (int)$role['id']];
        $id = MiniDramaLibrary::id($input['voice_file_id']);
        if ($id === null) {
            Db::name(self::TABLE)->where($key)->delete();
            return;
        }

        $file = MiniDramaReferenceMaterials::generationFiles($user, [$id])[0];
        if ((int)$file['type'] !== FileEnum::AUDIO_TYPE ||
            !in_array(strtolower(pathinfo((string)$file['uri'], PATHINFO_EXTENSION)), ['mp3', 'wav'], true)) {
            throw new InvalidArgumentException('角色声音仅支持 MP3 或 WAV 音频');
        }
        $duration = $input['voice_duration'] ?? null;
        if (!is_numeric($duration) || !is_finite((float)$duration) || (float)$duration < 1 || (float)$duration > 15) {
            throw new InvalidArgumentException('角色声音时长须为 1 至 15 秒');
        }
        $source = $input['voice_source'] ?? 'upload';
        if (!in_array($source, ['upload', 'generated'], true)) {
            throw new InvalidArgumentException('角色声音来源无效');
        }
        $values = [
            'file_id' => $id, 'duration_ms' => (int)round((float)$duration * 1000), 'source' => $source,
            'direction' => self::text($input['voice_direction'] ?? '', 300),
            'audition_text' => self::text($input['voice_text'] ?? '', 80),
            'update_time' => time(),
        ];
        if (Db::name(self::TABLE)->where($key)->find()) {
            Db::name(self::TABLE)->where($key)->update($values);
        } else {
            Db::name(self::TABLE)->insert($key + $values + ['create_time' => $values['update_time']]);
        }
    }

    private static function text(mixed $value, int $max): string
    {
        if (!is_string($value) || mb_strlen($value, 'UTF-8') > $max) {
            throw new InvalidArgumentException("请输入 {$max} 字以内的内容");
        }
        return trim($value);
    }

    /** 批量回填；每次通过当前用户的素材库校验权限、过滤已删除文件并重新签发地址。 */
    public static function attach(int $user, array $items): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        $ids = array_column(array_filter($items, static fn(array $item): bool => $item['can_edit']), 'id');
        if (!$ids || $tenant <= 0 || $user <= 0 || !self::available()) {
            return $items;
        }

        $rows = Db::name(self::TABLE)->where(['tenant_id' => $tenant, 'user_id' => $user])
            ->whereIn('role_id', $ids)->select()->toArray();
        $voices = array_column($rows, null, 'role_id');
        $fileIds = array_values(array_unique(array_column($rows, 'file_id')));
        $files = array_column(MiniDramaReferenceMaterials::describe($user, $fileIds), null, 'id');
        foreach ($items as $index => $item) {
            if (!$item['can_edit']) {
                continue;
            }
            $items[$index]['voice'] = null;
            $voice = $voices[$item['id']] ?? null;
            $file = $voice ? ($files[$voice['file_id']] ?? null) : null;
            if (($file['kind'] ?? null) === 'audio') {
                $items[$index]['voice'] = $file + [
                    'duration' => (int)$voice['duration_ms'] / 1000, 'source' => $voice['source'],
                    'description' => $voice['direction'], 'text' => $voice['audition_text'],
                ];
            }
        }
        return $items;
    }

    /** 兼容旧客户端的「短剧角色声音」分组，只为本批未绑定声音的个人角色查找音频。 */
    public static function attachFolders(int $user, array $items): array
    {
        $missing = [];
        foreach ($items as $i => $item) {
            if ($item['can_edit'] && empty($item['voice'])) $missing[$item['id']] = $i;
        }
        if (!$missing) return $items;
        try {
            return self::folderBindings($user, $items, $missing);
        } catch (PDOException|\PDOException $error) {
            // 未安装旧分组或回收站表的站点只能使用原生绑定，不能跳过可见性检查直接返回音频。
            $state = $error instanceof PDOException
                ? ($error->getData()['PDO Error Info']['SQLSTATE'] ?? '') : ($error->errorInfo[0] ?? '');
            if (in_array($state, ['42S02', '42S22'], true)
                || preg_match('/no such (table|column):/i', $error->getMessage())) {
                return $items;
            }
            throw $error;
        }
    }

    private static function folderBindings(int $user, array $items, array $missing): array
    {
        $scope = ['user_id' => $user, 'type' => FileEnum::AUDIO_TYPE];
        $root = UserFileCate::where($scope + ['pid' => 0, 'name' => '短剧角色声音'])->order('id', 'desc')->value('id');
        if (!$root) return $items;
        $folders = UserFileCate::where($scope + ['pid' => $root])
            ->where(static function ($query) use ($missing): void {
                foreach (array_keys($missing) as $id) {
                    $query->whereOr('name', 'like', "角色{$id}·%");
                }
            })
            ->column('name', 'id');
        if (!$folders) return $items;

        $files = TenantFile::where(['source' => FileEnum::SOURCE_USER, 'source_id' => $user,
            'upload_origin' => 'local', 'type' => FileEnum::AUDIO_TYPE])
            ->whereIn('cid', array_keys($folders))->where('uri', '<>', '')
            ->field('id,cid,name')->order(['create_time' => 'desc', 'id' => 'desc'])->select()->toArray();
        if (!$files) return $items;
        $refs = array_map(static fn($file) => 'upload:result:' . $file['id'], $files);
        $hidden = Db::name('user_asset_state')->where(['tenant_id' => (int)request()->tenantId, 'user_id' => $user])
            ->whereIn('asset_ref', $refs)->whereRaw('(hidden_at > 0 OR trashed_at > 0)')->column('asset_ref');
        $blocked = array_flip($hidden);
        $bindings = [];
        foreach ($files as $file) {
            if (isset($blocked['upload:result:' . $file['id']])
                || !preg_match('/^角色([1-9]\d*)·/u', $folders[$file['cid']], $role)
                || !isset($missing[$role[1]])
                || !preg_match('/[ _]*·[ _]*(AI声音|上传声音)[ _]*·[ _]*(\d+(?:\.\d{1,3})?)秒\.wav$/u', $file['name'], $match)
                || (float)$match[2] < 1 || (float)$match[2] > 15) continue;
            $bindings[$file['id']] = [
                'index' => $missing[$role[1]], 'duration' => (float)$match[2],
                'source' => $match[1] === 'AI声音' ? 'generated' : 'upload',
            ];
            unset($missing[$role[1]]);
        }
        foreach (MiniDramaReferenceMaterials::describe($user, array_keys($bindings)) as $file) {
            if ($file['kind'] !== 'audio' || !$file['url']) continue;
            $binding = $bindings[$file['id']];
            $items[$binding['index']]['voice'] = $file + [
                'binding' => 'folder', 'duration' => $binding['duration'], 'source' => $binding['source'],
            ];
        }
        return $items;
    }
}
