<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\api\logic\merchant\KnowledgeLogic;
use think\facade\Db;
use think\db\Query;

final class Library
{
    public function __construct(private Scope $s) {}

    public function run(string $op, array $v): array
    {
        return match ($op) {
            'assets' => $this->listing($v),
            'asset' => $this->inspect(Problem::id($v['id'] ?? null)),
            'image' => $this->image(Problem::id($v['id'] ?? null), $v),
            'clipPart' => $this->clipPart($v),
            'upload' => $this->upload($v),
            'removeAsset' => $this->remove($v),
            'saveAsset' => empty($v['copyFrom']) ? $this->save($v) : $this->duplicate($v),
            'knowledge' => $this->knowledge($v),
            'saveKnowledge' => $this->addKnowledge($v),
            'importCopy' => $this->copies($v),
        };
    }

    private function shared(Query $q): void
    {
        $q->where('visibility', 'brand');
        if ($this->s->storeId) {
            $q->whereOr(function ($qq) {
                $qq->where('visibility', 'store')->where('store_id', $this->s->storeId);
            });
        }
    }

    private function assigned(Query $q): void
    {
        $s = $this->s;
        $q->whereIn('id', function ($sub) use ($s) {
            $sub->name('mobile_attachment')
                ->field('asset_id')
                ->whereIn('task_id', function ($tasks) use ($s) {
                    $tasks
                        ->name('mobile_task')
                        ->field('id')
                        ->where($s->bound)
                        ->where('cancelled_at', 0)
                        ->whereIn('id', function ($rec) use ($s) {
                            $rec->name('mobile_recipient')->field('task_id')->where($s->bound);
                            if ($s->storeId) {
                                $rec->where('store_id', $s->storeId);
                            }
                            if ($s->role === 'employee') {
                                $rec->where('member_id', $s->memberId);
                            }
                        });
                });
        });
    }

    private function proofs(Query $q): void
    {
        $s = $this->s;
        $q->whereIn('id', function ($sub) use ($s) {
            $sub->name('mobile_receipt')
                ->field('asset_id')
                ->where($s->bound)
                ->whereIn('task_id', function ($task) use ($s) {
                    $task->name('mobile_task')->field('id')->where($s->bound)->where('cancelled_at', 0);
                });
            if ($s->storeId) {
                $sub->where('store_id', $s->storeId);
            }
        });
    }

    private function visible(string $tab = 'all'): Query
    {
        $s = $this->s;
        $q = $s->rows('asset')->whereNull('deleted_at');
        if ($tab === 'mine') {
            return $q->where('author', $s->memberId);
        }
        if ($tab === 'drafts') {
            return $q->where(['author' => $s->memberId, 'visibility' => 'private']);
        }
        if ($tab === 'shared') {
            return $q->where(fn($q) => $this->shared($q));
        }
        if ($tab === 'assigned') {
            Problem::allow($s->role === 'employee');
            $this->assigned($q);
            return $q;
        }
        return $q->where(function ($inner) use ($s, $tab) {
            if ($tab === 'detail' && $s->role !== 'employee') {
                $inner->where(fn($proofs) => $this->proofs($proofs))->whereOr('author', $s->memberId);
            } else {
                $inner->where('author', $s->memberId);
            }
            $inner->whereOr(fn($qq) => $this->shared($qq));
            if ($s->storeId || $tab === 'detail') {
                $inner->whereOr(fn($qq) => $this->assigned($qq));
            }
        });
    }

    public function pcKeys(array $ids): array
    {
        return $ids && $this->s->role === 'brand'
            ? $this->s->rows('pc_image')->whereIn('asset_id', $ids)->column('file_key', 'asset_id')
            : [];
    }

    private function dto(array $a, bool $full = false, array $pc = [], string $term = ''): array
    {
        return [
            'id' => (int) $a['id'],
            'title' => $a['title'],
            'type' => $a['type'],
            'hasImage' => str_ends_with($a['file_key'], '.jpg'),
            'hasVideo' => str_ends_with($a['file_key'], '.mp4'),
            'pcImage' => str_ends_with($a['file_key'], '.jpg') && isset($pc[$a['id']]) && $pc[$a['id']] === $a['file_key'],
            'body' => $full ? $a['body'] : mb_substr($a['body'], 0, 96),
            'visibility' => $a['visibility'],
            'mine' => $a['visibility'] !== 'reference' && (int) $a['author'] === $this->s->memberId,
            'revision' => (int) $a['revision'],
            'time' => (int) $a['updated_at'],
        ] + SearchExcerpt::around((string) $a['body'], $term);
    }

    public function materials(string $type, string $search, bool $pick = false): Query
    {
        $q = $this->visible('all')->where('visibility', '<>', 'reference');
        if ($search !== '') {
            $q->whereLike('title|body', '%' . addcslashes($search, '_%\\') . '%');
        }
        if ($pick && in_array($type, ['image', 'video'], true)) {
            $q->whereLike('file_key', $type === 'image' ? '%.jpg' : '%.mp4');
        } elseif ($pick && $type === 'text') {
            $q->whereRaw("CHAR_LENGTH(TRIM(`body`)) > 0");
        } elseif ($type !== '') {
            $q->where('type', $type);
        }
        return $q;
    }

    public function materialDetails(array $ids, string $term = ''): array
    {
        $rows = $this->materials('', '')->whereIn('id', $ids)->select()->toArray();
        $sources = $this->pcKeys($ids);
        return array_map(fn($a) => $this->dto($a, false, $sources, $term), $rows);
    }

    private function listing(array $v): array
    {
        $tab = (string) ($v['tab'] ?? 'all');
        Problem::need(in_array($tab, ['all', 'mine', 'drafts', 'shared', 'assigned'], true), '请选择有效的内容范围');
        $q = $this->visible($tab)->where('visibility', '<>', 'reference');
        if (!empty($v['forTask'])) {
            $q->where(function ($scope) {
                $scope->where('author', $this->s->memberId)->whereOr('visibility', '<>', 'private');
            });
        }
        if (!empty($v['exclude'])) {
            $q->whereNotIn('id', Tasks::ids($v, 'exclude', 100));
        }
        if (!empty($v['videoOnly'])) {
            $q->whereLike('file_key', '%.mp4');
        }
        $search = Problem::text($v, 'search', 60, '关键词', false);
        if ($search !== '') {
            $q->whereLike('title|body', '%' . addcslashes($search, '_%\\') . '%');
        }
        if (!empty($v['type'])) {
            $q->where('type', Problem::text($v, 'type', 16, '素材类型'));
        }
        if (!empty($v['withText'])) {
            $q->whereRaw("CHAR_LENGTH(TRIM(`body`)) > 0");
        }
        if (!empty($v['mediaOnly'])) {
            $q->where(function ($q) {
                $q->whereLike('file_key', '%.jpg')->whereOr('file_key', 'like', '%.mp4');
            });
        }
        if (!empty($v['imageOnly'])) {
            $q->whereLike('file_key', '%.jpg');
        }
        $page = max(1, (int) ($v['page'] ?? 1));
        $total = (clone $q)->count();
        $rows = $q->order('updated_at desc,id desc')->page($page, 18)->select()->toArray();
        $sources = $this->pcKeys(array_column($rows, 'id'));
        return [
            'list' => array_map(fn($a) => $this->dto($a, false, $sources, $search), $rows),
            'total' => $total,
            'more' => $page * 18 < $total,
        ];
    }

    public function detail(int $id, bool $lock = false): array
    {
        $a = $this->visible('detail')->where('id', $id)->lock($lock)->find();
        Problem::allow($a, '素材不存在或未授权');
        $source = (new PcLibrary($this->s))->assertReference($a);
        if ($source) {
            $a['title'] = mb_substr($source['title'], 0, 80);
            $a['body'] = mb_substr($source['body'], 0, 10000);
        }
        return $this->dto($a, true, $this->pcKeys([$id]));
    }

    private function inspect(int $id): array
    {
        $item = $this->detail($id);
        if ($item['mine']) {
            $item['lockReason'] = $this->lockReason($id);
        }
        return $item;
    }

    /** 使用不可变的媒体文件另建一条个人草稿，不改动任务快照，不接受他人的引用或文件路径。 */
    private function duplicate(array $v): array
    {
        $id = Problem::id($v['copyFrom']);
        $revision = Problem::id($v['revision'] ?? 0);
        $key = Problem::requestKey($v);
        return $this->s->once('asset.copy', $key, [$id, $revision], function () use ($id, $revision, $key) {
            $current = $this->visible('mine')->where('id', $id)->lock(true)->find();
            Problem::allow($current && $current['visibility'] !== 'reference', '只能另存自己的内容');
            Problem::need((int) $current['revision'] === $revision, '内容已变更，请重新打开');
            $file = $current['file_key'];
            Problem::need(!$file || is_file($this->mediaFolder() . $file), '原文件已失效，请重新上传');
            $copy = $this->save(
                [
                    'title' => mb_substr($current['title'], 0, 75) . ' · 副本',
                    'body' => $current['body'],
                    'type' => $current['type'],
                    'visibility' => 'private',
                    'key' => $key,
                ],
                $file,
            );
            if ($file && empty($copy['replay']) && $this->s->role === 'brand') {
                $source = $this->s
                    ->rows('pc_image')
                    ->where(['asset_id' => $id, 'file_key' => $file])
                    ->find();
                if ($source) {
                    $source['asset_id'] = $copy['id'];
                    Db::name('mobile_pc_image')->insert($source);
                }
            }
            return $copy;
        });
    }

    private function editable(array $v): array
    {
        $id = Problem::id($v['id'] ?? null);
        $a = $this->visible('detail')->where('id', $id)->lock(true)->find();
        Problem::allow($a && $a['visibility'] !== 'reference' && (int) $a['author'] === $this->s->memberId, '只能修改自己的内容');
        Problem::need((int) ($v['revision'] ?? 0) === (int) $a['revision'], '内容已变更，请重新打开');
        $reason = $this->lockReason($id);
        Problem::need(!$reason, $reason);
        return $a;
    }

    private function lockReason(int $id): string
    {
        $linked = Db::name('mobile_attachment')
            ->where('asset_id', $id)
            ->whereIn('task_id', function ($q) {
                $q->name('mobile_task')->field('id')->where($this->s->bound)->where('cancelled_at', 0);
            })
            ->count();
        if ($this->s->rows('cover')->where('asset_id', $id)->count()) {
            return '已用作门店封面，请先更换封面';
        }
        $used = $this->s
            ->rows('receipt')
            ->where('asset_id', $id)
            ->whereIn('task_id', function ($q) {
                $q->name('mobile_task')->field('id')->where($this->s->bound)->where('cancelled_at', 0);
            })
            ->count();
        if ($used) {
            return '已作为回执凭证留存，不能修改或删除';
        }
        if ($linked) {
            return '该素材已用于任务，原件暂不可修改或删除';
        }
        return '';
    }

    private function remove(array $v): array
    {
        return Db::transaction(function () use ($v) {
            $a = $this->editable($v);
            $this->s
                ->rows('asset')
                ->where('id', $a['id'])
                ->update(['deleted_at' => time()]);
            $this->s->audit('asset.remove', $a['id']);
            return ['ok' => true];
        });
    }

    public function save(array $v, string $file = ''): array
    {
        $title = Problem::text($v, 'title', 80, '标题');
        $body = Problem::text($v, 'body', 10000, '正文', false);
        $visibility = $v['visibility'] ?? 'private';
        $s = $this->s;
        $type = $v['type'] ?? 'text';
        Problem::need(
            in_array($type, ['text', 'script', 'poster', 'image', 'seed', 'video'], true),
            '请选择内容类型',
        );
        Problem::allow(
            $visibility === 'private' ||
                ($s->role === 'brand' && $visibility === 'brand') ||
                ($s->role === 'manager' && $visibility === 'store'),
            '无权共享到该范围',
        );
        return Db::transaction(function () use ($v, $file, $title, $body, $visibility, $type, $s) {
            $fields = [
                'title' => $title,
                'body' => $body,
                'visibility' => $visibility,
                'type' => $type,
                'updated_at' => time(),
            ];
            if (!empty($v['id'])) {
                $a = $this->editable($v);
                Problem::need($body !== '' || $a['file_key'] !== '' || $file !== '', '请输入内容', 'body');
                Problem::need(
                    ($type === 'video') === str_ends_with($file ?: $a['file_key'], '.mp4'),
                    '请选择有效视频',
                );
                $id = (int) $a['id'];
                if ($file !== '') {
                    $fields['file_key'] = $file;
                }
                $s->rows('asset')
                    ->where('id', $id)
                    ->update($fields + ['revision' => $a['revision'] + 1]);
            } else {
                Problem::need($body !== '' || $file !== '', '请输入内容', 'body');
                Problem::need(($type === 'video') === str_ends_with($file, '.mp4'), '请选择有效视频');
                Problem::need($type !== 'image' || str_ends_with($file, '.jpg'), '请选择有效图片');
                $key = Problem::requestKey($v);
                $old = $s
                    ->rows('asset')
                    ->where(['author' => $s->memberId, 'request_key' => $key])
                    ->lock(true)
                    ->find();
                if ($old) {
                    Problem::need(
                        !$old['deleted_at'] &&
                            $old['title'] === $title &&
                            $old['body'] === $body &&
                            $old['type'] === $type &&
                            $old['visibility'] === $visibility &&
                            (bool) $old['file_key'] === (bool) $file &&
                            (!$file ||
                                hash_file('sha256', $this->mediaFolder() . $file) ===
                                    hash_file('sha256', $this->mediaFolder() . $old['file_key'])),
                        '操作编号已占用，请重新保存',
                    );
                    return ['id' => (int) $old['id'], 'replay' => true];
                }
                $id = (int) Db::name('mobile_asset')->insertGetId(
                    $s->bound +
                        $fields + [
                            'store_id' => $s->storeId,
                            'author' => $s->memberId,
                            'file_key' => $file,
                            'request_key' => $key,
                            'created_at' => time(),
                        ],
                );
            }
            $s->audit($visibility === 'private' ? 'asset.save' : 'asset.share', $id);
            return ['id' => $id];
        });
    }

    /** 仅供服务端合成或单素材临时凭据使用，客户端不接收存储路径。 */
    public function media(int $id, int $revision = 0): array
    {
        $row = $this->visible('all')->where('id', $id)->find();
        Problem::allow($row, '素材已删除或无权访问，请重新选择');
        (new PcLibrary($this->s))->assertReference($row);
        Problem::need(!$revision || (int) $row['revision'] === $revision, '素材已变更，请重新选择');
        $file = $row['file_key'];
        Problem::need(
            preg_match('/^[a-f0-9]{48}\.(jpg|mp4)$/D', $file) && is_file($this->mediaFolder() . $file),
            '请选择可读取的图片或视频',
        );
        return [
            'id' => $id,
            'revision' => (int) $row['revision'],
            'title' => $row['title'],
            'video' => str_ends_with($file, '.mp4'),
            'path' => $this->mediaFolder() . $file,
        ];
    }

    public function mediaFolder(): string
    {
        $root = rtrim((string) env('mobile_ops.storage_path', ''), '/') ?: root_path() . 'storage/mobile-ops';
        return $root . '/' . $this->s->tenant . '/';
    }

    /** 图片在站点私有目录内，读取时重新检查授权。重编码去除元数据。 */
    private function upload(array $v): array
    {
        (new Identity($this->s->tenant))->throttle('file:' . $this->s->memberId, 80);
        $f = request()->file('photo');
        if (($v['type'] ?? '') === 'video') {
            (new Identity($this->s->tenant))->throttle('clip:' . $this->s->user . ':' . $this->s->memberId, 12);
            Problem::need($f && !is_array($f) && $f->isValid(), '请选择有效视频', 'photo');
            $name = Clip::store($f->getPathname(), $this->mediaFolder());
            return $this->saveFile($v, $name);
        }
        Problem::need(
            $f && !is_array($f) && $f->isValid() && $f->getSize() <= 8 * 1024 * 1024,
            '请上传 8 MB 内的图片',
            'photo',
        );
        return $this->fromPath($v, $f->getPathname());
    }

    public function fromPath(array $v, string $path): array
    {
        return $this->saveFile($v, $this->prepareMedia(($v['type'] ?? '') === 'video', $path));
    }

    /** 转码放在短事务之外。调用方在写入失败或并发命中时清理暂存的文件。 */
    public function prepareMedia(bool $video, string $path): string
    {
        if ($video) {
            return Clip::store($path, $this->mediaFolder());
        }
        Problem::need(is_file($path) && filesize($path) <= 8 * 1024 * 1024, '图片超过 8 MB，无法导入');
        $info = @getimagesize($path);
        Problem::need(
            $info &&
                in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) &&
                $info[0] * $info[1] <= 18000000 &&
                max($info[0], $info[1]) <= 9000,
            '请使用 1800 万像素内的 JPG、PNG 或 WebP 图片',
            'photo',
        );
        $src = @imagecreatefromstring(file_get_contents($path));
        Problem::need($src, '图片读取失败', 'photo');
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (@exif_read_data($path))['Orientation'] ?? 1;
            $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
            if ($angle) {
                $src = imagerotate($src, $angle, 0);
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, 1800 / max($w, $h));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($tw, $th);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
        $base = $this->mediaFolder();
        if (!is_dir($base) && !@mkdir($base, 0750, true) && !is_dir($base)) {
            throw new Problem('图片存储目录不可用');
        }
        $name = bin2hex(random_bytes(24)) . '.jpg';
        Problem::need(imagejpeg($dst, $base . $name, 89), '图片保存失败');
        return $name;
    }

    private function saveFile(array $v, string $name): array
    {
        $base = $this->mediaFolder();
        try {
            $result = $this->save($v, $name);
            if (isset($result['replay'])) {
                @unlink($base . $name);
            }
            return $result;
        } catch (\Throwable $e) {
            @unlink($base . $name);
            throw $e;
        }
    }

    /** 每一段都重新检查登录、归属和任务授权，不把私有视频地址塞进外链。 */
    private function clipPart(array $v): array
    {
        $a = $this->visible('detail')->where('id', Problem::id($v['id'] ?? null))->find();
        Problem::allow($a && preg_match('/^[a-f0-9]{48}\.mp4$/D', $a['file_key']));
        Problem::need((int) $a['revision'] === (int) ($v['revision'] ?? 0), '视频已更新，请重新进入');
        (new PcLibrary($this->s))->assertReference($a);
        $path = $this->mediaFolder() . $a['file_key'];
        $offset = (int) ($v['offset'] ?? 0);
        Problem::need(is_file($path) && $offset >= 0 && $offset < filesize($path), '视频暂不可用，请重新进入');
        $data = file_get_contents($path, false, null, $offset, 768 * 1024);
        Problem::need($data !== false && $data !== '', '读取视频失败，请重试');
        return ['data' => base64_encode($data), 'end' => $offset + strlen($data), 'size' => filesize($path)];
    }

    private function image(int $id, array $input): array
    {
        $a = $this->visible('detail')->where('id', $id)->find();
        if (!empty($input['poster']) && !empty($input['thumb'])) {
            Problem::allow($a && str_ends_with($a['file_key'], '.mp4'));
            if (!empty($input['revision'])) {
                Problem::need((int)$input['revision'] === (int)$a['revision'], '视频已更新，请刷新列表');
            }
            (new PcLibrary($this->s))->assertReference($a);
            return ClipCover::read($this->s, $a['file_key']);
        }
        Problem::allow($a && preg_match('/^[a-f0-9]{48}\.jpg$/D', $a['file_key']));
        if (!empty($input['revision'])) {
            Problem::need((int)$input['revision'] === (int)$a['revision'], '图片已更新，请重新选择');
        }
        (new PcLibrary($this->s))->assertReference($a);
        $path = $this->mediaFolder() . $a['file_key'];
        Problem::need(is_file($path), '图片文件暂不可用');
        if (request()->post('thumb')) {
            $src = imagecreatefromjpeg($path);
            $thumb = imagescale($src, min(420, imagesx($src)));
            ob_start();
            imagejpeg($thumb, null, 82);
            $bytes = ob_get_clean();
        } else {
            $bytes = file_get_contents($path);
        }
        return ['jpg' => base64_encode($bytes)];
    }

    private function knowledge(array $v): array
    {
        Problem::allow($this->s->role === 'brand');
        $q = $this->s->merchant('brand_knowledge_article')->where('brand_id', $this->s->brand);
        if (!empty($v['id'])) {
            $row = $q->where('id', Problem::id($v['id']))->field('id,title,content_text')->find();
            Problem::allow($row);
            return ['id' => $row['id'], 'title' => $row['title'], 'body' => $row['content_text']];
        }
        $search = Problem::text($v, 'search', 60, '搜索', false);
        if ($search !== '') {
            $q->whereLike('title|content_text', '%' . addcslashes($search, '_%\\') . '%');
        }
        $total = (clone $q)->count();
        $rows = $q
            ->field('id,title,summary')
            ->order('id desc')
            ->page(max(1, (int) ($v['page'] ?? 1)), 24)
            ->select()
            ->toArray();
        return ['list' => $rows, 'total' => $total, 'more' => max(1, (int) ($v['page'] ?? 1)) * 24 < $total];
    }

    private function addKnowledge(array $v): array
    {
        Problem::allow($this->s->role === 'brand');
        $title = Problem::text($v, 'title', 80, '标题');
        $body = Problem::text($v, 'body', 8000, '正文');
        $create = function () use ($title, $body) {
            $ok = KnowledgeLogic::addArticle([
                'brand_id' => $this->s->brand,
                'title' => $title,
                'content_html' =>
                    '<p>' . nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>',
            ]);
            Problem::need($ok, KnowledgeLogic::getError() ?: '资料保存失败');
            $id = (int) $this->s
                ->merchant('brand_knowledge_article')
                ->where(['brand_id' => $this->s->brand, 'title' => $title])
                ->order('id desc')
                ->value('id');
            Problem::need($id > 0, '新资料未能校验，请刷新列表');
            $this->s->audit('knowledge.add', $id);
            return ['id' => $id, 'ok' => true];
        };
        // 兼容旧客户端，同时让本版在网络超时重试时只新增一份资料。
        $result = isset($v['key'])
            ? $this->s->once('knowledge', Problem::requestKey($v), [$title, $body], $create)
            : Db::transaction($create);
        return $result + ['ok' => true];
    }

    private function copies(array $v): array
    {
        Problem::allow($this->s->role === 'brand');
        // PC 文案没有 brand_id，只有已验证的商家本人能主动选择并复制入本品牌。
        $q = Db::name(Scope::table($this->s->tenant, 'merchant_copy'))->where($this->s->owner);
        $term = Problem::text($v, 'search', 60, '关键词', false);
        if ($term !== '') {
            $q->whereLike('name|content', '%' . addcslashes($term, '_%\\') . '%');
        }
        $total = (clone $q)->count();
        $rows = $q
            ->field('id,name,content')
            ->order('id desc')
            ->page(max(1, (int) ($v['page'] ?? 1)), 20)
            ->select()
            ->toArray();
        return ['list' => $rows, 'total' => $total, 'more' => max(1, (int) ($v['page'] ?? 1)) * 20 < $total];
    }
}
