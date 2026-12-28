<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use think\facade\Db;
use think\db\Query;

/** PC 资料以商家账号为授权边界。店长/员工只能看到明确共享或分派的移动素材。 */
final class PcLibrary
{
    private const FIELDS = [
        'product' => ['minidrama_product', 'name', 'description,selling_points,specification,cover_asset_id'],
        'role' => ['minidrama_role', 'name', 'description,cover_asset_id'],
        'project' => ['minidrama_project', 'name', 'script_text'],
        'photo' => ['tenant_file', 'name', 'uri,storage_scope,storage_engine,storage_domain'],
        'video' => ['tenant_file', 'name', 'uri,storage_scope,storage_engine,storage_domain'],
        'copy' => ['merchant_copy', 'name', 'content'],
        'portrait' => [
            'image_human_avatar',
            'name',
            'image_uri,cover_uri,storage_scope,storage_engine,storage_domain',
        ],
        'talking' => [
            'aigc_pic_lipsync_result',
            'id',
            'task_id,video_uri,storage_scope,storage_engine,storage_domain',
        ],
    ];

    public function __construct(private Scope $s) {}

    public function run(string $op, array $v): array
    {
        Problem::allow($this->s->role === 'brand', '仅品牌账号可以读取这些素材');
        if (in_array($op, ['pcSpeechList', 'pcSpeechPreview'], true)) {
            return $this->speech($op, $v);
        }
        if ($op === 'pcIndex') {
            $counts = [];
            foreach (array_keys(self::FIELDS) as $type) {
                try {
                    $counts[$type] = $this->query($type)->count();
                } catch (\Throwable) {
                    $counts[$type] = null;
                }
            }
            return ['counts' => $counts];
        }
        $type = Problem::text($v, 'kind', 16, '资料分类');
        Problem::need(isset(self::FIELDS[$type]), '不支持此资料分类');
        $search = $op === 'pcBrowse' ? Problem::text($v, 'search', 60, '搜索', false) : '';
        $q = $this->materials($type, $search);
        [, $name, $fields] = self::FIELDS[$type];
        $q->field('id,update_time,' . ($name === 'id' ? '' : $name . ',') . $fields);
        if ($op === 'pcBrowse') {
            $page = max(1, min(10000, (int) ($v['page'] ?? 1)));
            $total = $search !== '' ? (clone $q)->removeOption('field')->count() : null;
            $rows = $q
                ->order('update_time desc,id desc')
                ->limit(($page - 1) * 12, 13)
                ->select()
                ->toArray();
            $result = [
                'list' => $this->present($type, array_slice($rows, 0, 12), false, $search),
                'more' => count($rows) > 12,
            ];
            if ($total !== null) {
                $result['total'] = $total;
            }
            return $result;
        }
        $row = $q->where('id', Problem::id($v['id'] ?? null))->find();
        Problem::allow($row, '素材不存在或无权读取');
        $item = $this->present($type, [$row], true)[0];
        if ($op === 'pcRead') {
            return $item;
        }
        Problem::need((int) ($v['time'] ?? -1) === (int) $row['update_time'], '素材已更新，请重新选择');
        if ($op === 'useMedia') {
            return $this->reference($item);
        }
        Problem::need($op === 'pcCopy', '不支持此操作');
        return $this->copy($item, $v);
    }

    /** 仅本人在图片数字人模块保存的口播。列表不发原件地址，试剪不进入素材库。 */
    private function speech(string $op, array $v): array
    {
        $q = Db::name('aigc_music_asset')
            ->where(
                $this->s->owner + [
                    'asset_type' => 'pic_lipsync_audio',
                    'status' => 1,
                    'delete_time' => 0,
                ],
            )
            ->whereNotIn('auth_status', ['rejected', 'failed', 'blocked', 'denied', 'revoked'])
            ->whereNotIn('audit_status', ['rejected', 'failed', 'blocked', 'denied', 'revoked']);
        if ($op === 'pcSpeechList') {
            $page = max(1, min(10000, (int) ($v['page'] ?? 1)));
            $search = Problem::text($v, 'search', 60, '搜索', false);
            if ($search !== '') {
                $q->whereLike('title', '%' . addcslashes($search, '_%\\') . '%');
            }
            $rows = $q
                ->field('id,title,duration,update_time')
                ->order('update_time desc,id desc')
                ->limit(($page - 1) * 12, 13)
                ->select()
                ->toArray();
            $list = [];
            foreach (array_slice($rows, 0, 12) as $row) {
                $list[] = [
                    'id' => (int) $row['id'],
                    'title' => trim($row['title']) ?: '口播 ' . $row['id'],
                    'duration' => max(0, (float) $row['duration']),
                    'time' => (int) $row['update_time'],
                ];
            }
            return ['list' => $list, 'more' => count($rows) > 12];
        }
        $source = $q->where('id', Problem::id($v['id'] ?? null))->find();
        Problem::allow($source, '该口播已不可用，请返回重选');
        Problem::need(($v['time'] ?? -1) === (int) $source['update_time'], '口播已更新，请返回重选');
        [$from, $span] = Recordings::bounds($v);
        Problem::need(
            !$source['duration'] ||
                (float) $source['duration'] <= 0 ||
                $from + 900 <= (float) $source['duration'] * 1000,
            '起点太靠后，请至少保留 1 秒',
        );
        Problem::need(MovieMedia::ready(), '请先配置服务端媒体处理环境');
        $url = $this->url($source);
        Problem::need($url !== '', '原口播暂不可用，请选择其他录音');
        (new Identity($this->s->tenant))->throttle('pc-speech:' . $this->s->user, 30);
        $dir = MovieMedia::temp($this->s);
        try {
            self::download($url, $dir . '/raw', 24);
            return Recordings::previewSlice($dir, $from, $span);
        } finally {
            MovieMedia::clean($dir);
        }
    }

    /** 内容页和创作选择器共用授权与搜索条件。 */
    public function materials(string $type, string $search): Query
    {
        Problem::allow($this->s->role === 'brand' && isset(self::FIELDS[$type]));
        $q = $this->query($type);
        [, $name] = self::FIELDS[$type];
        if ($search !== '') {
            if ($name === 'id') {
                $q->where(function ($match) use ($search) {
                    $match->whereIn('task_id', function ($task) use ($search) {
                        $this->liveAvatars($task)->whereLike('title', '%' . addcslashes($search, '_%\\') . '%');
                    });
                    if (preg_match('/^[1-9][0-9]{0,15}$/D', $search)) {
                        $match->whereOr('id', (int) $search);
                    }
                });
            } else {
                $columns = match ($type) {
                    'product' => 'name|description|selling_points|specification',
                    'role' => 'name|description',
                    'project' => 'name|script_text',
                    'copy' => 'name|content',
                    default => $name,
                };
                $q->whereLike($columns, '%' . addcslashes($search, '_%\\') . '%');
            }
        }
        return $q;
    }

    public function materialDetails(string $type, array $ids, string $term = ''): array
    {
        $q = $this->materials($type, '');
        [, $name, $fields] = self::FIELDS[$type];
        $rows = $q->field('id,update_time,' . ($name === 'id' ? '' : $name . ',') . $fields)
            ->whereIn('id', $ids)->select()->toArray();
        return $this->present($type, $rows, false, $term);
    }

    private function query(string $type): Query
    {
        $table = self::FIELDS[$type][0];
        if ($type === 'copy') {
            $removed = Db::name('work_item')->where($this->s->owner + ['type' => 'copy'])
                ->whereNotNull('delete_time')->field('source_ref')->buildSql();
            return Db::name(Scope::table($this->s->tenant, $table))->where($this->s->owner)
                ->whereRaw("CONCAT('merchant_copy:', id) NOT IN " . $removed);
        }
        if ($table === 'tenant_file') {
            return $this->files($type)->whereIn('upload_origin', ['local', 'finished']);
        }
        // 图片数字人的两张业务表用 0 表示在用，短剧与素材表才使用 NULL。
        $owned = Db::name($table)->where($this->s->owner);
        if ($type === 'portrait') {
            return $owned->where([
                'delete_time' => 0,
                'status' => 'ready',
                'source' => 'mine',
                'media_type' => 'image',
            ]);
        }
        if ($type === 'talking') {
            return $owned->where('delete_time', 0)
                ->whereRaw("CONCAT('pic_lipsync:result:', id) NOT IN " . $this->excludedAssets())
                ->whereIn('task_id', fn($task) => $this->liveAvatars($task));
        }
        return $owned->whereNull('delete_time');
    }

    private function excludedAssets(): string
    {
        return Db::name('user_asset_state')->where($this->s->owner)
            ->whereRaw('(trashed_at > 0 OR hidden_at > 0)')->field('asset_ref')->buildSql();
    }

    private function files(string $type): Query
    {
        return Db::name(Scope::table($this->s->tenant, 'tenant_file'))
                ->whereRaw("CONCAT('upload:result:', id) NOT IN " . $this->excludedAssets())
                ->where([
                    'tenant_id' => $this->s->tenant,
                    'source_id' => $this->s->user,
                    'source' => FileEnum::SOURCE_USER,
                    'type' => $type === 'photo' ? FileEnum::IMAGE_TYPE : FileEnum::VIDEO_TYPE,
                ])
                ->whereNull('delete_time');
    }

    private function liveAvatars(Query $task): Query
    {
        return $task
            ->name('aigc_pic_lipsync_task')
            ->field('id')
            ->where($this->s->owner + ['delete_time' => 0, 'status' => 'success']);
    }

    private function covers(string $type, array $rows): array
    {
        if (!in_array($type, ['role', 'product'], true) || !$rows) {
            return [];
        }
        $assets = Db::name('minidrama_asset')
            ->where($this->s->owner + ['target_kind' => $type, 'media_kind' => 'image'])
            ->whereNull('delete_time')
            ->whereIn('id', array_column($rows, 'cover_asset_id'))
            ->select()
            ->toArray();
        if (!$assets) {
            return [];
        }
        $files = $this->files('photo')->whereIn('id', array_column($assets, 'file_id'))->select()->toArray();
        $files = array_column($files, null, 'id');
        $covers = [];
        foreach ($assets as $asset) {
            $covers[$asset['target_id']][$asset['id']] = $files[$asset['file_id']] ?? null;
        }
        return $covers;
    }

    private function present(string $type, array $rows, bool $full, string $term = ''): array
    {
        $covers = $this->covers($type, $rows);
        $tasks = [];
        $posters = [];
        if ($type === 'talking' && $rows) {
            $tasks = Db::name('aigc_pic_lipsync_task')
                ->where($this->s->owner + ['delete_time' => 0, 'status' => 'success'])
                ->whereIn('id', array_column($rows, 'task_id'))
                ->column('id,title,avatar_id', 'id');
            // 标出作品来源形象。形象删除或不再可见时只保留成片本身。
            $ids = array_filter(array_unique(array_column($tasks, 'avatar_id')));
            if ($ids) {
                $images = $this->query('portrait')
                    ->whereIn('id', $ids)
                    ->field('id,cover_uri,image_uri,storage_scope,storage_engine,storage_domain')
                    ->select()
                    ->toArray();
                foreach ($images as $image) {
                    $uri = $image['cover_uri'] ?: $image['image_uri'];
                    if ($uri !== '') {
                        $posters[$image['id']] = $this->url($image + ['uri' => $uri]);
                    }
                }
            }
        }
        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $task = $tasks[$row['task_id'] ?? 0] ?? [];
            $title =
                trim($row['name'] ?? ($task['title'] ?? '')) ?:
                ($type === 'talking' ? '图片数字人成片 ' : '未命名资料 ') . $id;
            $body = match ($type) {
                'product' => implode(
                    "\n",
                    array_filter(array_unique([$row['selling_points'], $row['description'], $row['specification']])),
                ),
                'role' => $row['description'],
                'project' => $row['script_text'],
                'copy' => $row['content'],
                default => '',
            };
            $file = match ($type) {
                'product', 'role' => $covers[$id][$row['cover_asset_id']] ?? null,
                'photo', 'video' => $row,
                'portrait' => $row + ['uri' => $row['image_uri'] ?: $row['cover_uri']],
                'talking' => $row + ['uri' => $row['video_uri']],
                default => null,
            };
            $video = in_array($type, ['video', 'talking'], true);
            $media = '';
            if ($file && !empty($file['uri']) && ($full || !$video)) {
                $media = $this->url($file);
            }
            $result[] = [
                'id' => $id,
                'kind' => $type,
                'title' => $title,
                'body' => mb_substr((string) $body, 0, $full ? 30000 : 90),
                'length' => mb_strlen((string) $body),
                'preview' => $media,
                'portrait' => $posters[$task['avatar_id'] ?? 0] ?? '',
                'hasFile' => !empty($file['uri']),
                'video' => $video,
                'time' => (int) $row['update_time'],
            ] + SearchExcerpt::around((string) $body, $term);
        }
        return $result;
    }

    public function importedVideo(array $result): string
    {
        Problem::allow(
            (int) $result['tenant_id'] === $this->s->tenant && (int) $result['user_id'] === $this->s->user,
        );
        $url = $this->url($result + ['uri' => $result['video_uri']]);
        Problem::need($url !== '', '剪辑成片暂时无法读取');
        $dir = MovieMedia::temp($this->s);
        try {
            self::download($url, $dir . '/input.media', 64);
            return MovieMedia::import($this->s, $dir, 'video/mp4');
        } finally {
            MovieMedia::clean($dir);
        }
    }

    private function url(array $file): string
    {
        try {
            $uri = $file['uri'];
            if (
                str_contains($uri, '://') ||
                str_contains($uri, '..') ||
                !in_array($file['storage_engine'], ['aliyun', 'qcloud', 'qiniu'], true)
            ) {
                return '';
            }
            $url = FileService::getFileUrlByStorage(
                $uri,
                $file['storage_scope'],
                $file['storage_engine'],
                $file['storage_domain'],
                600,
            );
            $p = parse_url($url);
            $host = $p['host'] ?? '';
            $domain = parse_url((string) $file['storage_domain'], PHP_URL_HOST);
            if (
                ($p['scheme'] ?? null) !== 'https' ||
                !$host ||
                !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
                isset($p['user']) ||
                isset($p['pass']) ||
                isset($p['port']) ||
                isset($p['fragment'])
            ) {
                return '';
            }
            if ($host !== $domain && !preg_match('/\.(aliyuncs\.com|myqcloud\.com|qiniucdn\.com)$/iD', $host)) {
                return '';
            }
            return $url;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 原始记录仍是唯一可浏览的素材。渲染器只接受通过校验的本地媒体，
     * 同一来源版本复用一个私有渲染引用，不能成为草稿、分享内容或编辑目标。
     */
    private function reference(array $item): array
    {
        Problem::need($item['preview'] !== '', '素材没有可用原文件，请重新选择');
        $version = [$item['kind'], $item['id'], $item['time']];
        $key = 'src_' . hash('sha256', json_encode($version, JSON_THROW_ON_ERROR));
        $lib = new Library($this->s);
        $id = (int) $this->s->rows('submission')->where([
            'actor' => $this->s->memberId, 'action' => 'media.reference', 'request_key' => $key,
        ])->value('result_id');
        if (!$id) {
            $id = $this->prepareReference($item, $version, $key, $lib);
        }
        $row = $lib->detail($id);
        Problem::need($row['visibility'] === 'reference', '素材已变更，请重新选择');
        return $row;
    }

    private function prepareReference(array $item, array $version, string $key, Library $lib): int
    {
        (new Identity($this->s->tenant))->throttle('pc-file:' . $this->s->user, 50);
        $dir = MovieMedia::temp($this->s);
        $file = '';
        try {
            // 先完成耗时的下载与转码，再抢占当前版本。并发输家释放临时文件。
            self::download($item['preview'], $dir . '/import', $item['video'] ? 30 : 8);
            $digest = hash_file('sha256', $dir . '/import');
            $file = $lib->prepareMedia($item['video'], $dir . '/import');
            $save = function () use ($item, $file, $digest) {
                $source = $this->run('pcRead', ['kind' => $item['kind'], 'id' => $item['id']]);
                Problem::need($source['time'] === $item['time'] && $source['preview'], '原素材已更新，请重新选择');
                $id = (int) Db::name('mobile_asset')->insertGetId($this->s->bound + [
                    'author' => 0, 'type' => $item['video'] ? 'video' : 'image',
                    'title' => mb_substr($item['title'], 0, 80), 'body' => '',
                    'visibility' => 'reference', 'file_key' => $file,
                    'created_at' => time(), 'updated_at' => time(),
                ]);
                $this->link($item, $id, $file, $digest);
                return ['id' => $id];
            };
            $saved = $this->s->once('media.reference', $key, $version, $save);
            if (empty($saved['replay'])) {
                $file = '';
            }
            return $saved['id'];
        } finally {
            if ($file !== '') {
                @unlink($lib->mediaFolder() . $file);
            }
            MovieMedia::clean($dir);
        }
    }

    private function link(array $item, int $id, string $file, string $digest): void
    {
        Db::name('mobile_pc_image')->insert($this->s->bound + [
            'asset_id' => $id, 'file_key' => $file, 'source_kind' => $item['kind'],
            'source_id' => $item['id'], 'source_updated' => $item['time'], 'original_hash' => $digest,
        ]);
    }

    public function assertReference(array $row): ?array
    {
        if ($row['visibility'] !== 'reference') {
            return null;
        }
        Problem::allow($this->s->role === 'brand' && !$row['author']);
        $link = $this->s->rows('pc_image')->where(['asset_id' => $row['id'], 'file_key' => $row['file_key']])->find();
        Problem::allow($link, '原素材已不可用，请重新选择');
        $source = $this->run('pcRead', ['kind' => $link['source_kind'], 'id' => $link['source_id']]);
        Problem::need($source['preview'] !== '' && $source['time'] === (int)$link['source_updated'],
            '原素材已更新，请重新选择');
        return $source;
    }

    private function copy(array $item, array $v): array
    {
        $library = new Library($this->s);
        $type = $item['kind'];
        $textOnly = ($v['textOnly'] ?? false) === true;
        $key = Problem::requestKey($v);
        $payload = [
            'title' => mb_substr($item['title'], 0, 80),
            'body' => mb_substr($item['body'], 0, 10000),
            'visibility' => 'private',
            'key' => $key,
            'type' => $type === 'project' ? 'script' : 'text',
        ];
        if ($textOnly || in_array($type, ['copy', 'project'], true)) {
            Problem::need($item['length'] <= 10000, '内容超过一万字，请选取需要的片段再保存');
            return $library->detail($library->save($payload)['id']);
        }
        Problem::need($item['preview'] !== '', '此资料没有可用的原文件，可改用其他素材');
        (new Identity($this->s->tenant))->throttle('pc-file:' . $this->s->user, 50);
        $dir = MovieMedia::temp($this->s);
        try {
            $payload['type'] = $item['video'] ? 'video' : 'image';
            if (in_array($type, ['photo', 'video', 'talking'], true)) {
                $payload['body'] = '';
            }
            self::download($item['preview'], $dir . '/import', $item['video'] ? 30 : 8);
            return Db::transaction(function () use ($library, $payload, $dir, $item) {
                $saved = $library->fromPath($payload, $dir . '/import');
                $id = (int) $saved['id'];
                if (!$item['video'] && empty($saved['replay'])) {
                    $file = $this->s->rows('asset')->where(['id' => $id, 'author' => 0])->value('file_key');
                    $this->link($item, $id, $file, hash_file('sha256', $dir . '/import'));
                }
                return $library->detail($id);
            });
        } finally {
            MovieMedia::clean($dir);
        }
    }

    /** 仅品牌本人可以将已选 PC 原图交给视频模型。重新校验可见性和源文件，不接收客户端传入的地址。 */
    public function modelImages(array $d, bool $verifyBytes): array
    {
        Problem::allow($this->s->role === 'brand', '仅品牌账号可以使用素材原图');
        Problem::need(!$d['recording'], '本站尚未开放模型读取录音，可改用口播文案或照片配音');
        $rows = $this->s->rows('pc_image')->whereIn('asset_id', array_column($d['clips'], 'id'))->select()->toArray();
        $index = array_column($rows, null, 'asset_id');
        $urls = [];
        $library = new Library($this->s);
        foreach ($d['clips'] as $c) {
            $source = $index[$c['id']] ?? null;
            $local = $library->media($c['id'], $c['revision']);
            Problem::need(
                $source && basename($local['path']) === $source['file_key'],
                '本站的 AI 视频需使用内容库中的原图，请更换图片',
            );
            $ref = $this->run('pcRead', ['kind' => $source['source_kind'], 'id' => $source['source_id']]);
            Problem::need(
                $ref['preview'] && !$ref['video'] && (int) $source['source_updated'] === $ref['time'],
                '原图信息已变化，请重新选择素材',
            );
            if ($verifyBytes) {
                $dir = MovieMedia::temp($this->s);
                try {
                    self::download($ref['preview'], $dir . '/original', 8);
                    Problem::need(
                        hash_equals($source['original_hash'], hash_file('sha256', $dir . '/original')),
                        '原图已经更换，请重新选择',
                    );
                } finally {
                    MovieMedia::clean($dir);
                }
            }
            $urls[] = $ref['preview'];
        }
        return $urls;
    }

    /** 只从当前用户已入库文件的 HTTPS 地址取回，固定已校验的公网解析结果，不跟随跳转。 */
    private static function download(string $url, string $path, int $limit): void
    {
        $host = parse_url($url, PHP_URL_HOST);
        $ip = gethostbyname($host);
        Problem::need(
            filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ),
            '原文件地址暂不可访问，请检查存储配置',
        );
        $f = fopen($path, 'wb');
        Problem::need($f, '暂时无法存储文件');
        $ch = curl_init($url);
        $bytes = 0;
        $max = $limit * 1024 * 1024;
        try {
            curl_setopt_array($ch, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => ["$host:443:$ip"],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 24,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use ($f, $max, &$bytes) {
                    $bytes += strlen($chunk);
                    return $bytes > $max ? 0 : fwrite($f, $chunk);
                },
            ]);
            $ok = curl_exec($ch);
            Problem::need($bytes <= $max, '此文件超过 ' . $limit . ' MB，请先压缩后再使用');
            Problem::need(
                $ok && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && $bytes > 0,
                '原文件暂不可用，请检查文件权限或更换素材',
            );
        } finally {
            fclose($f);
        }
    }
}
