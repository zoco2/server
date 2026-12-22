<?php
// Dev-only CLI. Run the actual detail controller against an isolated, in-memory index.
declare(strict_types=1);

use app\api\controller\InfiniteCanvasController;
use think\facade\Db;

if (PHP_SAPI !== 'cli' || $argc !== 4 || !is_file($argv[1])) {
    exit(1);
}

[, $manifest, $domain, $bucket] = $argv;
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

try {
    $input = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
    $tenant = (int)$input->tenant;
    $owner = (int)$input->owner;
    $board = $input->id;
    if ($tenant < 1 || $owner < 1 || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $board)
        || !is_array($input->doc->nodes ?? null) || !$bucket || !str_starts_with($domain, 'https://')) {
        throw new InvalidArgumentException();
    }

    $app = new think\App($root . '/');
    $app->initialize();
    $app->config->set(['default' => 'canvas_dev', 'connections' => ['canvas_dev' => [
        'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'trigger_sql' => false,
    ]]], 'database');
    $db = Db::connect('canvas_dev');
    if (!$db instanceof think\db\connector\Sqlite || $db->getConfig('database') !== ':memory:') {
        throw new RuntimeException();
    }
    $db->execute('CREATE TABLE la_config(id INTEGER PRIMARY KEY, type TEXT, name TEXT, value TEXT)');
    $db->execute('CREATE TABLE la_infinite_canvas_board(
        tenant_id INTEGER, user_id INTEGER, board_id TEXT, document TEXT, revision INTEGER, writer TEXT)');
    $db->execute('CREATE TABLE la_infinite_canvas_asset(
        tenant_id INTEGER, user_id INTEGER, board_id TEXT, asset_id TEXT UNIQUE, storage_scope TEXT,
        storage_engine TEXT, bucket TEXT, uri TEXT, object_acl TEXT)');
    $db->name('config')->insert(['type' => 'storage', 'name' => 'aliyun', 'value' => json_encode([
        'domain' => $domain, 'bucket' => $bucket, 'private_access' => false,
    ], JSON_THROW_ON_ERROR)]);

    $key = ['tenant_id' => $tenant, 'user_id' => $owner, 'board_id' => $board];
    $db->name('infinite_canvas_board')->insert($key + [
        'document' => json_encode($input->doc, JSON_THROW_ON_ERROR), 'revision' => 1, 'writer' => '',
    ]);
    $prefix = "infinite-canvas/$tenant/$owner/$board/";
    foreach (new SplFileObject($manifest, 'r') as $line) {
        if (trim((string)$line) === '') {
            continue;
        }
        $row = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        if (($row['cdn'] ?? null) !== 206 || ($row['origin'] ?? null) !== 206
            || !in_array($row['acl'] ?? null, ['default', 'public-read'], true)
            || ($row['bucket'] ?? $bucket) !== $bucket || !str_starts_with($row['uri'] ?? '', $prefix)) {
            continue;
        }
        $db->name('infinite_canvas_asset')->insert($key + [
            'asset_id' => explode('/', $row['uri'])[4], 'storage_scope' => 'platform',
            'storage_engine' => 'aliyun', 'bucket' => $bucket, 'uri' => $row['uri'], 'object_acl' => $row['acl'],
        ]);
    }

    // The dev proxy has already checked this exact scope against the authenticated API.
    $app->request->withServer(['REQUEST_METHOD' => 'GET']);
    $app->request->withGet(['tenant_id' => $tenant, 'owner_id' => $owner, 'board_id' => $board]);
    $app->request->userInfo = ['user_id' => $owner, 'tenant_id' => $tenant];
    $app->request->tenantId = $tenant;
    $result = (new InfiniteCanvasController($app))->detail()->getData();
    $urls = $result['data']['board']['media_urls'] ?? null;
    if (!is_object($urls)) {
        throw new RuntimeException();
    }
    echo json_encode($urls, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    fwrite(STDERR, 'Canvas dev index failed: ' . get_class($error) . PHP_EOL);
    exit(1);
}
