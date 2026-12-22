<?php
// php scripts/import-infinite-canvas-oss.php /private/verified.jsonl [--apply]
declare(strict_types=1);

use app\common\service\InfiniteCanvasMedia;
use think\facade\Db;

if (PHP_SAPI !== 'cli' || !in_array($argc, [2, 3], true) || ($argc === 3 && $argv[2] !== '--apply')) {
    exit(1);
}
require dirname(__DIR__) . '/runtime-loader.php';
(new \AigcRuntimeApp(dirname(__DIR__)))->initialize();

$apply = $argc === 3;
$counts = ['matched' => 0, 'inserted' => 0, 'existing' => 0, 'failed' => 0];
$input = new SplFileObject($argv[1], 'r');
foreach ($input as $line => $json) {
    if (trim((string)$json) === '') {
        continue;
    }
    try {
        $r = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        $key = array_intersect_key($r, array_flip(['tenant_id', 'user_id', 'board_id', 'asset_id']));
        if (count($key) !== 4 || !is_int($key['tenant_id']) || !is_int($key['user_id'])
            || $key['tenant_id'] <= 0 || $key['user_id'] <= 0
            || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $key['board_id'])
            || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $key['asset_id'])
            || $r['storage_scope'] !== 'platform' || $r['storage_engine'] !== 'aliyun'
            || $r['source'] !== 'legacy' || $r['size_bytes'] <= 0 || $r['size_bytes'] > 104857600) {
            throw new RuntimeException('invalid manifest');
        }
        $existing = Db::name('infinite_canvas_asset')->where($key)->find();
        if ($existing) {
            if ($existing['sha256'] !== $r['sha256'] || $existing['uri'] !== $r['uri']
                || $existing['bucket'] !== $r['bucket'] || $existing['region'] !== $r['region']) {
                throw new RuntimeException('index conflict');
            }
            $counts['existing']++;
            continue;
        }
        $row = $key + array_intersect_key($r, array_flip([
            'storage_scope', 'storage_engine', 'storage_domain', 'bucket', 'region', 'uri',
            'mime', 'size_bytes', 'sha256', 'source', 'category',
        ])) + ['verified_at' => gmdate('Y-m-d H:i:s')];
        // The migration manifest describes the ACL at copy time, not necessarily today's ACL.
        $row['object_acl'] = InfiniteCanvasMedia::currentAcl($row);
        $parts = (int)ceil($r['size_bytes'] / InfiniteCanvasMedia::CHUNK_BYTES);
        $legacy = fn() => Db::name('infinite_canvas_media_chunk')->where($key);
        if ((int)$legacy()->count() !== $parts) {
            throw new RuntimeException('missing or incomplete source');
        }
        $hash = hash_init('sha256');
        for ($i = 0; $i < $parts; $i++) {
            $chunk = $legacy()->where('part', $i)->find();
            if (!$chunk || (int)$chunk['parts'] !== $parts || $chunk['mime'] !== $r['mime']
                || base64_encode($chunk['content']) !== InfiniteCanvasMedia::read($row, $i)['content']) {
                throw new RuntimeException('source and OSS differ');
            }
            hash_update($hash, $chunk['content']);
        }
        if (!hash_equals($r['sha256'], hash_final($hash))) {
            throw new RuntimeException('checksum mismatch');
        }
        $counts['matched']++;
        if ($apply) {
            Db::name('infinite_canvas_asset')->insert($row);
            $counts['inserted']++;
        }
    } catch (Throwable $e) {
        $counts['failed']++;
        fwrite(STDERR, sprintf("line %d skipped: %s\n", $line + 1,
            get_class($e) === RuntimeException::class ? $e->getMessage() : get_class($e)));
    }
}
echo ($apply ? 'apply ' : 'dry-run ') . json_encode($counts) . PHP_EOL;
exit($counts['failed'] || !$counts['matched'] && !$counts['existing'] ? 1 : 0);
