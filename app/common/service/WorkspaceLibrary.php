<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\enum\FileEnum;
use app\common\model\app\App;
use app\common\model\file\TenantFile;
use app\common\model\file\UserFileCate;
use app\common\model\geo\GeoArticle;
use InvalidArgumentException;
use think\facade\Db;

/** 将已有的用户文件、稿件和生成结果投影为工作台列表，不复制原始资料。 */
final class WorkspaceLibrary
{
    private const FILE_TYPES = [
        'image' => FileEnum::IMAGE_TYPE, 'video' => FileEnum::VIDEO_TYPE, 'file' => FileEnum::FILE_TYPE,
        'audio' => FileEnum::AUDIO_TYPE, 'voiceover' => FileEnum::AUDIO_TYPE,
    ];

    private static function paging(array $params): array
    {
        $page = filter_var($params['page_no'] ?? $params['page'] ?? 1, FILTER_VALIDATE_INT);
        $size = filter_var($params['page_size'] ?? 24, FILTER_VALIDATE_INT);
        $keyword = $params['keyword'] ?? '';
        if ($page < 1 || $page > 10000 || $size < 1 || $size > 100 || !is_string($keyword)
            || mb_strlen($keyword) > 200) {
            throw new InvalidArgumentException('分页或搜索参数无效');
        }
        return [$page, $size, trim($keyword)];
    }

    private static function hidden(int $tenant, int $user): string
    {
        return Db::name('user_asset_state')->where(['tenant_id' => $tenant, 'user_id' => $user])
            ->whereRaw('(trashed_at > 0 OR hidden_at > 0)')->field('asset_ref')->buildSql();
    }

    private static function uploads(int $tenant, int $user, int $type, string $origin = 'local')
    {
        $hidden = self::hidden($tenant, $user);
        return TenantFile::where([
            'tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user,
            'upload_origin' => $origin, 'type' => $type,
        ])->whereRaw("CONCAT('upload:result:', id) NOT IN {$hidden}");
    }

    public static function folders(int $tenant, int $user, array $params): array
    {
        $kind = $params['kind'] ?? 'video';
        if (!is_string($kind) || !isset(self::FILE_TYPES[$kind])) {
            throw new InvalidArgumentException('请选择正确的素材类型');
        }
        $type = self::FILE_TYPES[$kind];
        $rows = UserFileCate::where(['tenant_id' => $tenant, 'user_id' => $user, 'type' => $type])
            ->field('id,name,pid,max_uses')->order('id', 'desc')->select()->toArray();
        $counts = self::uploads($tenant, $user, $type)->fieldRaw('cid, COUNT(*) AS total')
            ->group('cid')->select()->toArray();
        $byFolder = array_column($counts, 'total', 'cid');
        $lists = [];
        $total = array_sum($byFolder);
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $lists[] = [
                'id' => $id, 'parent_id' => (int)$row['pid'], 'name' => $row['name'], 'kind' => $kind,
                'max_uses' => (int)$row['max_uses'], 'sort' => $id, 'count' => (int)($byFolder[$id] ?? 0),
            ];
            unset($byFolder[$id]);
        }
        return [
            'library_mode' => 'workspace', 'lists' => $lists, 'count' => count($lists),
            'total' => $total, 'unfiled' => array_sum($byFolder),
        ];
    }

    /** 独立图片成品与生成任务分别计数，查询同一个成品文件表，避免重复统计。 */
    public static function library(int $tenant, int $user, array $params): array
    {
        [$page, $size, $keyword] = self::paging($params);
        $kind = $params['kind'] ?? '';
        $finished = $kind === 'finished_image';
        if (!is_string($kind) || (!$finished && !isset(self::FILE_TYPES[$kind]))) {
            throw new InvalidArgumentException('素材类型无效');
        }
        $type = $finished ? FileEnum::IMAGE_TYPE : self::FILE_TYPES[$kind];
        $query = self::uploads($tenant, $user, $type, $finished ? 'finished' : 'local');
        if (($params['folder_id'] ?? '') !== '') {
            $folder = filter_var($params['folder_id'], FILTER_VALIDATE_INT);
            if ($folder === false || $folder < 0) {
                throw new InvalidArgumentException('素材分组无效');
            }
            $query->where('cid', $folder);
        }
        if ($keyword !== '') {
            $query->whereLike('name', '%' . $keyword . '%');
        }
        $count = (clone $query)->count();
        $rows = $query->field('id,cid,name,uri,storage_scope,storage_engine,storage_domain,create_time')
            ->order('id', 'desc')->page($page, $size)->select()->toArray();
        $lists = [];
        foreach ($rows as $row) {
            $entry = self::present($row + [
                'source' => 'upload', 'media_type' => $finished ? 'image' : $kind,
                'tool' => $finished ? '图片作品' : '上传素材', 'title' => $row['name'],
            ]);
            $lists[] = $entry + [
                'kind' => $kind, 'name' => $row['name'], 'folder_id' => (int)$row['cid'],
                'files' => [['id' => $entry['id'], 'name' => $entry['title'], 'url' => $entry['url']]],
            ];
        }
        return ['lists' => $lists, 'count' => $count, 'page' => $page, 'page_size' => $size];
    }

    public static function articles(int $tenant, int $user, array $params): array
    {
        [$page, $size, $keyword] = self::paging($params);
        $query = GeoArticle::where(['tenant_id' => $tenant, 'user_id' => $user]);
        if ($keyword !== '') {
            $query->whereLike('title|digest', '%' . $keyword . '%');
        }
        $count = (clone $query)->count();
        $rows = $query->field('id,title,digest,status,source,create_time,update_time')
            ->order('id', 'desc')->page($page, $size)->select()->toArray();
        foreach ($rows as &$row) {
            $row['ref'] = 'article:' . (int)$row['id'];
            $row['type'] = 'text';
            $row['content'] = $row['digest'];
        }
        return ['lists' => $rows, 'count' => $count, 'page' => $page, 'page_size' => $size];
    }

    public static function feed(int $tenant, int $user, array $params): array
    {
        [$page, $size, $keyword] = self::paging($params);
        $type = $params['type'] ?? '';
        $source = $params['source'] ?? '';
        if (!in_array($type, ['', 'image', 'video', 'audio', 'file'], true)
            || !is_string($source) || !preg_match('/\A[a-z0-9_]{0,64}\z/', $source)) {
            throw new InvalidArgumentException('作品筛选条件无效');
        }
        $result = [
            'page' => $page, 'page_size' => $size, 'library_mode' => 'workspace',
            'tools' => [], 'lists' => [], 'count' => 0,
        ];
        if ($type === 'file') {
            return self::files($tenant, $user, $keyword, $result);
        }
        $sources = WorkspaceAssetService::resultSources($tenant, $user);
        if ($source !== '') {
            $sources = array_intersect_key($sources, [$source => true]);
        }
        if (!$sources) {
            return $result;
        }
        $hidden = self::hidden($tenant, $user);
        $tables = array_fill_keys(Db::connect()->getTables(), true);
        $branches = [];
        foreach ($sources as $code => $spec) {
            if ($type !== '' && $spec['kind'] !== 'mixed' && $spec['kind'] !== $type) {
                continue;
            }
            $sql = self::resultQuery($code, $spec, $tenant, $user, $hidden, $tables);
            if ($sql !== null) {
                $branches[] = $sql;
            }
        }
        if (!$branches) {
            return $result;
        }
        // 跨来源统一排序和分页，禁止把某一页的条数用作全部作品的总数。
        $query = Db::table(['(' . implode(' UNION ALL ', $branches) . ')' => 'assets']);
        if ($type !== '') {
            $query->where('media_type', $type);
        }
        if ($keyword !== '') {
            $query->whereLike('title', '%' . $keyword . '%');
        }
        $names = App::whereIn('code', array_column($sources, 'app'))->column('name', 'code');
        $counts = (clone $query)->fieldRaw('source, media_type, COUNT(*) AS total')
            ->group('source, media_type')->select()->toArray();
        foreach ($counts as $group) {
            $code = $group['source'];
            $result['tools'][] = [
                'source' => $code, 'name' => $names[$sources[$code]['app']] ?? $code,
                'type' => $group['media_type'], 'count' => (int)$group['total'],
            ];
            $result['count'] += (int)$group['total'];
        }
        if ($result['count'] > ($page - 1) * $size) {
            $rows = $query->order('create_time desc, id desc, source asc')->page($page, $size)->select()->toArray();
            foreach ($rows as $row) {
                $row['tool'] = $names[$sources[$row['source']]['app']] ?? $row['source'];
                $result['lists'][] = self::present($row);
            }
        }
        return $result;
    }

    /** 所有标识符和字段表达式来自固定来源映射，不使用请求参数拼接 SQL。 */
    private static function resultQuery(
        string $code, array $spec, int $tenant, int $user, string $hidden, array $tables
    ): ?string {
        $mixed = $spec['kind'] === 'mixed';
        $model = Db::name($spec['app'] . ($mixed ? '_asset' : '_result'));
        $task = Db::name($spec['app'] . '_task');
        if (!isset($tables[$model->getTable()]) || (!$mixed && !isset($tables[$task->getTable()]))) {
            return null;
        }
        $fields = $model->getTableFields();
        $query = $model->alias('r')->where(['r.tenant_id' => $tenant, 'r.user_id' => $user, 'r.delete_time' => 0])
            ->whereRaw("CONCAT('{$code}:result:', r.id) NOT IN {$hidden}");
        if ($mixed) {
            $uri = 'r.uri';
            $type = "CASE WHEN r.mime_type LIKE 'video/%' OR r.asset_type LIKE '%video%' THEN 'video'
                WHEN r.mime_type LIKE 'audio/%' OR r.asset_type LIKE '%audio%' THEN 'audio' ELSE 'image' END";
            $query->whereIn('r.status', ['ready', 'success', 'completed']);
            if ($code === 'short_drama') {
                $query->whereIn('r.asset_type', ['subject_image', 'three_view', 'scene_image', 'shot_image',
                    'shot_video', 'bgm_audio', 'final_video', 'reference_image']);
            }
            $title = 'r.title';
        } else {
            $uri = 'r.' . $spec['kind'] . '_uri';
            $type = "'" . $spec['kind'] . "'";
            $query->join([$task->getTable() => 't'],
                't.id = r.task_id AND t.tenant_id = r.tenant_id AND t.user_id = r.user_id')
                ->where('t.delete_time', 0)->whereIn('t.status', ['success', 'completed', 'ready']);
            $taskFields = $task->getTableFields();
            $titles = [];
            if (in_array('title', $fields, true)) {
                $titles[] = "NULLIF(r.title, '')";
            }
            foreach (['title', 'prompt', 'script_text'] as $field) {
                if (in_array($field, $taskFields, true)) {
                    $titles[] = "NULLIF(LEFT(t.{$field}, 120), '')";
                }
            }
            $title = $titles ? 'COALESCE(' . implode(',', $titles) . ", '')" : "''";
        }
        $cover = in_array('cover_uri', $fields, true) ? 'r.cover_uri' : "''";
        $duration = in_array('duration', $fields, true) ? 'r.duration' : '0';
        return $query->where($uri, '<>', '')->fieldRaw(
            "r.id, r.create_time, r.storage_scope, r.storage_engine, r.storage_domain, '{$code}' AS source,
            {$title} AS title, {$uri} AS uri, {$type} AS media_type, {$cover} AS cover, {$duration} AS duration"
        )->buildSql(false);
    }

    private static function files(int $tenant, int $user, string $keyword, array $result): array
    {
        $query = self::uploads($tenant, $user, FileEnum::FILE_TYPE);
        if ($keyword !== '') {
            $query->whereLike('name', '%' . $keyword . '%');
        }
        $result['count'] = (clone $query)->count();
        $rows = $query->field('id,name,uri,storage_scope,storage_engine,storage_domain,create_time')
            ->order('id', 'desc')->page($result['page'], $result['page_size'])->select()->toArray();
        foreach ($rows as $row) {
            $result['lists'][] = self::present($row + [
                'source' => 'upload', 'media_type' => 'file', 'tool' => '上传文件', 'title' => $row['name'],
            ]);
        }
        return $result;
    }

    private static function present(array $row): array
    {
        $url = static fn(string $uri) => $uri === '' ? '' : FileService::getFileUrlByStorage(
            $uri, $row['storage_scope'] ?? '', $row['storage_engine'] ?? '', $row['storage_domain'] ?? ''
        );
        $media = $url((string)$row['uri']);
        $type = $row['media_type'];
        return [
            'id' => (int)$row['id'], 'ref' => $row['source'] . ':result:' . (int)$row['id'],
            'source' => $row['source'], 'type' => $type, 'tool' => $row['tool'],
            'title' => trim((string)$row['title']) ?: $row['tool'], 'url' => $media,
            'cover_url' => $type === 'image' ? $media : $url((string)($row['cover'] ?? '')),
            'video_url' => $type === 'video' ? $media : '', 'film' => $type === 'video',
            'status' => 'completed', 'create_time' => (int)$row['create_time'],
            'duration' => (float)($row['duration'] ?? 0),
        ];
    }
}
