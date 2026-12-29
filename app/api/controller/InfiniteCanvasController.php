<?php

namespace app\api\controller;

use app\common\service\model_hub\CanvasVideoService;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\model_hub\ModelHubVideoService;
use app\common\service\InfiniteCanvasMedia;
use app\common\service\InfiniteCanvasLibrary;
use app\common\service\InfiniteCanvasLibraryImage;
use InvalidArgumentException;
use think\Response;
use think\facade\Db;

class InfiniteCanvasController extends BaseApiController
{
    private const CHUNK_BYTES = InfiniteCanvasMedia::CHUNK_BYTES;
    private const MAX_PARTS = 200;
    // 新入口使用普通画布也能校验的编号，同时兼容旧客户端和已有任务。
    private const REMIX_BOARD_IDS = ['tool-viral-remix', 'tool:viral-remix'];

    public function lists()
    {
        return $this->respond(function () {
            if ((int)$this->request->param('library', 0) !== 1) {
                return $this->boards()->field('board_id AS id,name')->order('id')->select()->toArray();
            }
            // Keep the simple list used by migration and history unchanged.
            $results = [];
            $this->boards()->field('id,board_id,name,document')->chunk(12, static function ($rows) use (&$results) {
                foreach ($rows as $row) {
                    $results[] = ['id' => $row['board_id'], 'name' => $row['name']]
                        + InfiniteCanvasLibrary::summary($row['document']);
                }
            }, 'id', 'desc');
            return $results;
        });
    }

    public function libraryImage()
    {
        return $this->respond(function () {
            return InfiniteCanvasLibraryImage::copy(
                $this->userId,
                $this->request->post('kind'),
                $this->integer('id', 1, PHP_INT_MAX),
                $this->request->post('path', null, null)
            );
        }, true);
    }

    public function thumbnail()
    {
        return $this->respond(function () {
            $board = $this->key('board_id');
            $asset = $this->key('asset_id');
            $index = $this->asset($board, $asset);
            if ($index) {
                $urls = InfiniteCanvasMedia::publicUrls([$index]);
                if (isset($urls[$asset])) {
                    return ['url' => $urls[$asset]];
                }
            }
            // Only try a bounded local image. Never download full remote media to build a card.
            $first = $this->media($board, $asset)->where('part', 0)->field('mime,parts')->find();
            if (!$first || !str_starts_with($first['mime'], 'image/') || $first['parts'] > 16) {
                return ['url' => null];
            }
            $parts = $this->media($board, $asset)->order('part')->limit(16)->column('content');
            return ['url' => count($parts) === (int)$first['parts']
                ? InfiniteCanvasLibrary::thumbnail(implode('', $parts)) : null];
        });
    }

    public function detail()
    {
        return $this->respond(function () {
            $record = $this->boards()->where('board_id', $this->key('board_id'))->find();
            if (!$record) {
                return ['board' => null];
            }
            $doc = json_decode($record['document'], false, 512, JSON_THROW_ON_ERROR);
            $board = [
                'doc' => $doc,
                'revision' => (int)$record['revision'],
                'writer' => $record['writer'],
            ];
            if ((int)$this->request->param('include_media', 1) === 1) {
                $board['media_urls'] = (object)$this->mediaUrls($record['board_id'], (array)($doc->nodes ?? []));
            }
            return ['board' => $board];
        });
    }

    private function mediaUrls(string $board, array $nodes): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            foreach ([$node, ...(array)($node->generationHistory ?? [])] as $item) {
                if (is_string($item->assetId ?? null) && $item->assetId !== '') {
                    $ids[$item->assetId] = true;
                }
            }
        }
        if (!$ids) {
            return [];
        }
        $rows = Db::name('infinite_canvas_asset')->where($this->owner())->where('board_id', $board)
            ->whereIn('asset_id', array_map('strval', array_keys($ids)))
            ->field('tenant_id,user_id,board_id,asset_id,storage_scope,storage_engine,bucket,uri,object_acl')
            ->select()->toArray();
        return InfiniteCanvasMedia::publicUrls($rows);
    }

    public function save()
    {
        return $this->respond(function () {
            $id = $this->key('board_id');
            $expected = $this->integer('revision', 0, 4294967294);
            $document = $this->request->post('document', null, null);
            $writer = $this->request->post('writer', '', null);
            if (!is_string($document) || strlen($document) > 8 * 1024 * 1024) {
                throw new InvalidArgumentException('画布文档无效或超过 8 MB');
            }
            $doc = json_decode($document, true);
            if (!is_array($doc) || !is_string($doc['name'] ?? null) || strlen($doc['name']) > 4096
                || !is_array($doc['nodes'] ?? null) || !is_array($doc['edges'] ?? null)
                || !is_array($doc['viewport'] ?? null) || !is_string($writer) || strlen($writer) > 128) {
                throw new InvalidArgumentException('画布格式无效');
            }
            $assetIds = [];
            foreach ($doc['nodes'] as $node) {
                if (!is_array($node) || !is_array($node['generationHistory'] ?? [])) {
                    throw new InvalidArgumentException('画布节点格式无效');
                }
                foreach ([$node, ...($node['generationHistory'] ?? [])] as $item) {
                    if (!is_array($item)) {
                        throw new InvalidArgumentException('画布生成记录格式无效');
                    }
                    if (isset($item['assetId']) && $item['assetId'] !== '') {
                        $assetIds[$this->validateKey($item['assetId'])] = true;
                    }
                }
            }
            if ($assetIds) {
                $indexed = Db::name('infinite_canvas_asset')->where($this->owner())->where('board_id', $id)
                    ->whereIn('asset_id', array_map('strval', array_keys($assetIds)))->column('asset_id');
                foreach ($indexed as $assetId) {
                    unset($assetIds[$assetId]);
                }
            }
            foreach (array_keys($assetIds) as $assetId) {
                $parts = $this->media($id, (string)$assetId)->where('part', 0)->value('parts');
                if (!$parts || (int)$this->media($id, (string)$assetId)->count() !== (int)$parts) {
                    throw new InvalidArgumentException('画布素材上传尚未完成');
                }
            }

            $values = ['name' => $doc['name'], 'document' => $document, 'writer' => $writer, 'revision' => $expected + 1];
            if ($expected === 0) {
                $updated = Db::name('infinite_canvas_board')->extra('IGNORE')->insert(
                    $this->owner() + ['board_id' => $id] + $values
                );
            } else {
                $updated = $this->boards()->where('board_id', $id)->where('revision', $expected)->update($values);
            }
            return $updated ? ['revision' => $expected + 1] : ['conflict' => true];
        }, true);
    }

    public function mediaDetail()
    {
        return $this->respond(function () {
            $board = $this->key('board_id');
            $asset = $this->key('asset_id');
            $part = $this->integer('part', 0, self::MAX_PARTS - 1);
            $index = $this->asset($board, $asset);
            if ($index) {
                try {
                    return ['chunk' => InfiniteCanvasMedia::read($index, $part)];
                } catch (\Throwable $error) {
                    // Only migrated objects have a matching legacy copy.
                    if ($index['source'] !== 'legacy') {
                        throw $error;
                    }
                    \think\facade\Log::warning('Canvas OSS fallback: ' . get_class($error));
                }
            }
            $record = $this->media($board, $asset)->where('part', $part)->find();
            return ['chunk' => $record ? [
                'parts' => (int)$record['parts'],
                'mime' => $record['mime'],
                'content' => base64_encode($record['content']),
            ] : null];
        });
    }

    public function uploadMedia()
    {
        return $this->respond(function () {
            $board = $this->key('board_id');
            $asset = $this->key('asset_id');
            $parts = $this->integer('parts', 1, self::MAX_PARTS);
            $part = $this->integer('part', 0, $parts - 1);
            $mime = $this->request->post('mime', '', null);
            $data = $this->request->post('content', '', null);
            $content = is_string($data) && strlen($data) <= 699052 ? base64_decode($data, true) : false;
            if ($content === false || $content === '' || strlen($content) > self::CHUNK_BYTES
                || ($part < $parts - 1 && strlen($content) !== self::CHUNK_BYTES)
                || !is_string($mime) || !preg_match('/\A[a-zA-Z0-9.+-]+\/[a-zA-Z0-9.+-]+\z/', $mime)
                || strlen($mime) > 128) {
                throw new InvalidArgumentException('画布素材分片无效');
            }
            $key = $this->owner() + ['board_id' => $board, 'asset_id' => $asset];
            $index = $this->asset($board, $asset);
            if ($index) {
                InfiniteCanvasMedia::checkRetry($index, $part, $parts, $mime, $content);
                return ['stored' => true];
            }
            // Finish uploads begun before the switch with their original storage.
            if (env('canvas.oss_write', false) && !$this->media($board, $asset)->where('part', 0)->value('id')) {
                InfiniteCanvasMedia::store($key, $part, $parts, $mime, $content);
                return ['stored' => true];
            }
            if ($part > 0) {
                $first = $this->media($board, $asset)->where('part', 0)->field('parts,mime')->find();
                if (!$first || (int)$first['parts'] !== $parts || $first['mime'] !== $mime) {
                    throw new InvalidArgumentException('画布素材分片不匹配');
                }
            }

            $inserted = Db::name('infinite_canvas_media_chunk')->extra('IGNORE')->insert($this->owner() + [
                'board_id' => $board, 'asset_id' => $asset, 'part' => $part,
                'parts' => $parts, 'mime' => $mime, 'content' => $content,
            ]);
            if (!$inserted) {
                $existing = $this->media($board, $asset)->where('part', $part)->find();
                if (!$existing || (int)$existing['parts'] !== $parts || $existing['mime'] !== $mime
                    || $existing['content'] !== $content) {
                    throw new InvalidArgumentException('画布素材编号冲突');
                }
            }
            return ['stored' => true];
        }, true);
    }

    public function videoModels()
    {
        return $this->respond(fn() => ['models' => ModelHubVideoClient::configured()->textVideoModels(includeReferenceLimits: true)], video: true);
    }

    public function videoQuote()
    {
        return $this->respond(function () {
            $input = $this->request->post(false);
            return CanvasVideoService::quote(
                $this->userId, $this->videoTarget(), CanvasVideoService::options($input),
                $input['reference_video_seconds'] ?? null
            );
        }, write: true, video: true);
    }

    public function videoSubmit()
    {
        return $this->respond(function () {
            $input = $this->request->post(false);
            $call = CanvasVideoService::submit($this->userId, $this->videoTarget(), CanvasVideoService::options($input), $input);
            return CanvasVideoService::describe($call);
        }, write: true, video: true);
    }

    public function videoStatus()
    {
        return $this->respond(function () {
            $call = CanvasVideoService::ownedCall($this->integer('task_id', 1, PHP_INT_MAX), $this->userId, $this->videoTarget(requireSavedNode: false));
            $call = ModelHubVideoService::refresh($call);
            $task = CanvasVideoService::describe($call);
            if ($task['content_available']) {
                $videoId = (string)$call['result']['gateway_video_id'];
                try {
                    $link = ModelHubVideoClient::configured()->playbackUrls([$videoId])[$videoId] ?? null;
                    $task['playback_url'] = $link['url'] ?? null;
                } catch (\Exception $e) {
                    \think\facade\Log::warning('Infinite canvas playback URL unavailable: ' . get_class($e));
                }
            }
            return $task;
        }, video: true);
    }

    public function videoContent()
    {
        return $this->respond(function () {
            $call = CanvasVideoService::ownedCall($this->integer('task_id', 1, PHP_INT_MAX), $this->userId, $this->videoTarget(requireSavedNode: false));
            if (!CanvasVideoService::describe($call)['content_available']) {
                return $this->fail('视频尚未完成')->code(409);
            }
            $path = tempnam(sys_get_temp_dir(), 'canvas-video-');
            if ($path === false) {
                throw new \RuntimeException('无法创建视频临时文件');
            }
            register_shutdown_function(static function () use ($path): void {
                if (is_file($path)) {
                    unlink($path);
                }
            });
            try {
                $type = ModelHubVideoClient::configured()->downloadForMerge((string)$call['result']['gateway_video_id'], $path);
            } catch (\Throwable $e) {
                unlink($path);
                throw $e;
            }
            return new \app\common\service\open_platform\OpenStreamResponse(static function () use ($path): void {
                readfile($path);
            }, [
                'Content-Type' => $type,
                'Content-Length' => (string)filesize($path),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        }, video: true);
    }

    private function videoTarget(bool $requireSavedNode = true): array
    {
        $board = $this->request->param('board_id', null, null);
        if (in_array($board, self::REMIX_BOARD_IDS, true)
            && $this->request->param('node_id', null, null) === 'remix') {
            if ($requireSavedNode) {
                $body = $this->request->post(false);
                $videos = $body['reference_video_file_ids'] ?? [];
                if (isset($body['remix_frame_count'])) {
                    // 关键帧走图片参考报价。文件类型、归属及顺序仍由 CanvasVideoService 校验。
                    $count = $body['remix_frame_count'];
                    $images = $body['reference_file_ids'] ?? [];
                    if ($board !== 'tool-viral-remix' || $videos !== [] || !is_int($count)
                        || $count < 2 || $count > 5 || !is_array($images) || count($images) < $count) {
                        throw new InvalidArgumentException('爆款复刻关键帧参数无效');
                    }
                } elseif (!is_array($videos) || count($videos) !== 1) {
                    throw new InvalidArgumentException('爆款复刻需要一条原视频');
                }
            }
            return ['board_id' => $board, 'node_id' => 'remix'];
        }
        $target = ['board_id' => $this->key('board_id'), 'node_id' => $this->key('node_id')];
        if (!$requireSavedNode) {
            return $target;
        }
        $document = $this->boards()->where('board_id', $target['board_id'])->value('document');
        if (is_string($document)) {
            foreach (json_decode($document, true, 512, JSON_THROW_ON_ERROR)['nodes'] ?? [] as $node) {
                if (($node['id'] ?? null) === $target['node_id'] && ($node['kind'] ?? null) === 'video') {
                    return $target;
                }
            }
        }
        throw new InvalidArgumentException('请先保存画布视频节点');
    }

    private function respond(callable $action, bool $write = false, bool $video = false)
    {
        try {
            $owner = $this->owner();
            if ($owner['user_id'] <= 0 || $owner['tenant_id'] <= 0
                || (int)$this->request->tenantId !== $owner['tenant_id']
                || $this->integer('owner_id', 1, PHP_INT_MAX) !== $owner['user_id']
                || $this->integer('tenant_id', 1, PHP_INT_MAX) !== $owner['tenant_id']) {
                throw new InvalidArgumentException('账号与租户不匹配，请重新登录');
            }
            if ($write ? !$this->request->isPost() : !$this->request->isGet()) {
                throw new InvalidArgumentException('请求方式错误');
            }
            $result = $action();
            return $result instanceof Response ? $result : $this->data($result);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('Infinite canvas: ' . get_class($e));
            return $this->fail($video ? '画布视频服务暂不可用，请稍后重试' : '画布存储暂不可用，请稍后重试');
        }
    }

    private function owner(): array
    {
        return ['tenant_id' => (int)($this->userInfo['tenant_id'] ?? 0), 'user_id' => (int)$this->userId];
    }

    private function boards()
    {
        return Db::name('infinite_canvas_board')->where($this->owner());
    }

    private function media(string $board, string $asset)
    {
        return Db::name('infinite_canvas_media_chunk')->where($this->owner())
            ->where('board_id', $board)->where('asset_id', $asset);
    }

    private function asset(string $board, string $asset): ?array
    {
        return Db::name('infinite_canvas_asset')->where($this->owner())
            ->where('board_id', $board)->where('asset_id', $asset)->find() ?: null;
    }

    private function key(string $field): string
    {
        return $this->validateKey($this->request->param($field, null, null));
    }

    private function validateKey($value): string
    {
        if (!is_string($value) || !preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $value)) {
            throw new InvalidArgumentException('画布或素材编号无效');
        }
        return $value;
    }

    private function integer(string $field, int $min, int $max): int
    {
        $value = filter_var($this->request->param($field), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        if ($value === false) {
            throw new InvalidArgumentException('画布参数无效');
        }
        return $value;
    }
}
