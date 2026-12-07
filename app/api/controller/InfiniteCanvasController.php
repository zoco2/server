<?php

namespace app\api\controller;

use InvalidArgumentException;
use think\facade\Db;

class InfiniteCanvasController extends BaseApiController
{
    private const CHUNK_BYTES = 524288;
    private const MAX_PARTS = 200;

    public function lists()
    {
        return $this->respond(fn() => $this->boards()->field('board_id AS id,name')->order('id')->select()->toArray());
    }

    public function detail()
    {
        return $this->respond(function () {
            $record = $this->boards()->where('board_id', $this->key('board_id'))->find();
            return ['board' => $record ? [
                'doc' => json_decode($record['document'], false, 512, JSON_THROW_ON_ERROR),
                'revision' => (int)$record['revision'],
                'writer' => $record['writer'],
            ] : null];
        });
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
            $record = $this->media($this->key('board_id'), $this->key('asset_id'))
                ->where('part', $this->integer('part', 0, self::MAX_PARTS - 1))->find();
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

    private function respond(callable $action, bool $write = false)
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
            return $this->data($action());
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('Infinite canvas: ' . get_class($e));
            return $this->fail('画布存储暂不可用，请稍后重试');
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
