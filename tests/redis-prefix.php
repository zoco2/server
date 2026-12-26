<?php

declare(strict_types=1);

use app\common\cache\PrefixedRedis;
use app\common\service\app\aigc_short_drama\ShortDramaRedisQueue;
use think\App;

// php tests/redis-prefix.php [vendor 目录] [临时空 Redis 的 Unix socket]
// 不加载站点 .env。未指定 socket 时只运行无网络测试。
$vendor = $argv[1] ?? dirname(__DIR__) . '/vendor';
$loader = require $vendor . '/autoload.php';
$loader->setPsr4('app\\', dirname(__DIR__) . '/app');
require_once $vendor . '/topthink/framework/src/helper.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$app = new App(dirname(__DIR__));
$config = require dirname(__DIR__) . '/config/cache.php';
check($config['stores']['redis']['prefix'] === 'la:', 'Default prefix changed');
foreach (['', '*', 'la*:', 'la:test:', 'la', '?:', 'la[ab]:'] as $bad) {
    try {
        new PrefixedRedis(['prefix' => $bad]);
        throw new RuntimeException('Unsafe prefix accepted');
    } catch (InvalidArgumentException) {
    }
}

$app->env->set(parse_ini_string("[CACHE]\nDRIVER=redis\nPREFIX=la_test:\n", true, INI_SCANNER_RAW));
$config = require dirname(__DIR__) . '/config/cache.php';
$socket = $argv[2] ?? '';
if ($socket !== '') {
    check(str_starts_with($socket, '/') && filetype($socket) === 'socket', 'Expected a Unix socket');
    $app->env->set(['CACHE' => ['HOST' => $socket, 'PORT' => '0', 'PASSWORD' => '']]);
    $config = require dirname(__DIR__) . '/config/cache.php';
}
$app->config->set($config, 'cache');
$cache = $app->cache->store();
check($cache instanceof PrefixedRedis, 'Unexpected cache driver');
check($cache->getCacheKey('k') === 'la_test:k', 'Wrong test prefix');

// 空批次不能提前结束；即便扫描结果含有其他环境的键，也不应删除。
$fake = new class {
    public array $deleted = [];
    public function executeRaw(array $args)
    {
        if ($args[0] === 'SCAN') {
            check($args[3] === 'la_test:*', 'Unexpected scan pattern');
            return match ($args[1]) {
                '0' => ['7', []],
                '7' => ['0', ['la:k', 'la_test:k', 'la_test:short_drama:jobs', 'la_test:short_drama:lease:4']],
            };
        }
        check($args[0] === 'UNLINK', 'Unexpected Redis command');
        $this->deleted = array_merge($this->deleted, array_slice($args, 1));
        return count($args) - 1;
    }
};
$handler = new ReflectionProperty($cache, 'handler');
$handler->setValue($cache, $fake);
check($app->cache->clear() && $fake->deleted === ['la_test:k'], 'Clear escaped the cache namespace');
$handler->setValue($cache, null);
echo "PASS config, prefix validation, scoped clear\n";

if ($socket === '') {
    exit(0);
}
$client = $cache->handler();
check($client instanceof Redis && $client->getHost() === $socket, 'Not connected to the test socket');
check((int)$client->info('server')['tcp_port'] === 0 && $client->dbSize() === 0, 'Requires an empty socket-only instance');
check($client->set('la:k', 'other') && $client->set('unrelated', 'keep'), 'Fixture failed');
check($cache->set('k', 'test') && $cache->get('k') === 'test', 'Round trip failed');
check($client->exists('la_test:k') === 1, 'Wrong physical key');
for ($i = 0; $i < 450; ++$i) {
    $cache->set('batch:' . $i, $i);
}
$cache->tag('test')->set('tagged', 1);
check(ShortDramaRedisQueue::enqueue(1, 1, 4) !== null, 'Queue write failed');
check(ShortDramaRedisQueue::lease(4, 'test'), 'Lease failed');
check($app->cache->clear(), 'Clear failed');
check($client->dbSize() === 4, 'Unexpected remaining keys');
check($client->get('la:k') === 'other' && $client->get('unrelated') === 'keep', 'Unrelated key deleted');
check($client->xLen('la_test:short_drama:jobs') === 1, 'Queue lost or wrong prefix');
check($client->get('la_test:short_drama:lease:4') === 'test', 'Lease lost or wrong prefix');
echo "PASS isolated Redis, multi-page clear, tags, queue and lease\n";
