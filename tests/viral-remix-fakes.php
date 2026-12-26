<?php
declare(strict_types=1);

// Standalone test. No cloud call, customer files or wallet are touched.
namespace {
    class Rows {
        public static array $files = [];
        public function __construct(private string $model, private array $conditions = []) {}
        public function where(array $fields): self { $this->conditions = $fields; return $this; }
        public function order(...$args): self { return $this; }
        public function whereRaw(...$args): self { return $this; }
        public function lock(bool $lock): self { return $this; }
        public function find() {
            $rows = $this->model === 'tenant_file' ? self::$files : $this->model::$rows;
            foreach (array_reverse($rows) as $row) {
                foreach ($this->conditions as $name => $value) if ($row[$name] !== $value) continue 2;
                return $row;
            }
            return null;
        }
    }
    class Record extends ArrayObject {
        public static function where($key, $value = null): Rows {
            return new Rows(static::class, is_array($key) ? $key : [$key => $value]);
        }
        public static function create(array $fields): static {
            $id = count(static::$rows) + 1;
            return static::$rows[$id] = new static(['id' => $id] + $fields);
        }
        public function save(array $fields): void { foreach ($fields as $k => $v) $this[$k] = $v; }
        public function getData(string $key) { return $this[$key]; }
        public function toArray(): array { return $this->getArrayCopy(); }
    }
}
namespace think\facade {
    class Db {
        public static function name(string $name): \Rows { return new \Rows($name); }
        public static function transaction(callable $callback) { return $callback(); }
    }
}
namespace app\common\model\ai {
    class AiAppTask extends \Record { public static array $rows = []; }
    class AiConsumptionLog extends \Record { public static array $rows = []; }
}
namespace app\common\enum {
    class FileEnum { const SOURCE_USER = 1, VIDEO_TYPE = 3; }
}
