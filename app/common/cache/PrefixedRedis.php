<?php

declare(strict_types=1);

namespace app\common\cache;

use InvalidArgumentException;
use RuntimeException;
use think\cache\driver\Redis;

/** 多个环境共享 Redis 时，禁止框架默认的整库清空操作。 */
final class PrefixedRedis extends Redis
{
    private string $keyPrefix;

    public function __construct(array $options = [])
    {
        $prefix = $options['prefix'] ?? '';
        // 单段前缀避免通配符和嵌套命名空间误匹配其他环境。
        if (!is_string($prefix) || !preg_match('/\A[a-zA-Z0-9_-]+:\z/', $prefix)) {
            throw new InvalidArgumentException('CACHE.PREFIX 必须由字母、数字、下划线或连字符组成，并以冒号结尾');
        }
        $this->keyPrefix = $prefix;
        parent::__construct($options);
    }

    public function clear(): bool
    {
        // SCAN 返回物理键。使用原始命令，避免 Predis 再给键添加一次前缀。
        $redis = $this->handler();
        $run = static fn (array $args) => $redis instanceof \Redis
            ? $redis->rawCommand(...$args)
            : $redis->executeRaw($args);

        $cursor = '0';
        do {
            $page = $run(['SCAN', $cursor, 'MATCH', $this->keyPrefix . '*', 'COUNT', '200']);
            if (!is_array($page) || !isset($page[0], $page[1]) || !is_array($page[1])) {
                throw new RuntimeException('Redis 缓存扫描失败');
            }
            $cursor = (string)$page[0];
            $keys = [];
            foreach ($page[1] as $key) {
                // 短剧任务流和租约与缓存共用前缀，清缓存时必须保留。
                if (str_starts_with($key, $this->keyPrefix)
                    && !str_starts_with($key, $this->keyPrefix . 'short_drama:')) {
                    $keys[] = $key;
                }
            }
            if ($keys && !is_int($run(['UNLINK', ...$keys]))) {
                throw new RuntimeException('Redis 缓存清理失败');
            }
        } while ($cursor !== '0');

        return true;
    }
}
