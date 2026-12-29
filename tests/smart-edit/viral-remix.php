<?php
declare(strict_types=1);

// php -n tests/smart-edit/viral-remix.php. No DB, job queue or paid requests.
namespace app\common\model\smart_edit {
    final class SmartEditTask
    {
        public const STATUS_PENDING = 'pending';
        public static array $existing = [];
        public static function where(array $filter): self
        {
            return new self($filter);
        }
        public function __construct(private array $filter) {}
        public function find(): ?self
        {
            return self::$existing === $this->filter ? $this : null;
        }
        public function toArray(): array
        {
            return ['id' => 35, 'status' => 'pending'] + $this->filter;
        }
    }
}
namespace app\common\service\smart_edit {
    final class SmartEditBillingService
    {
        public static function quote(array $params): int
        {
            throw new \LogicException('new task');
        }
    }
}
namespace {
    use app\common\service\smart_edit\SmartEditService;
    use app\common\model\smart_edit\SmartEditTask;
    require __DIR__ . '/../../app/common/service/smart_edit/SmartEditFailure.php';
    require __DIR__ . '/../../app/common/service/smart_edit/SmartEditService.php';
    $shared = ['reference_id' => 'viral-remix:merge:12345678-1234-4321-8123-123456789abc'];
    $number = new ReflectionMethod(SmartEditService::class, 'remixMergeNumber');
    $key = $number->invoke(null, 1, 2, $shared);
    if (!is_string($key) || !preg_match('/^SER[A-F0-9]{29}$/', $key)) {
        throw new RuntimeException('Invalid merge task number');
    }
    SmartEditTask::$existing = ['tenant_id' => 1, 'user_id' => 2, 'task_no' => $key];
    $result = SmartEditService::submitSingleTask(1, 2, $shared, [], []);
    if ($result['id'] !== 35) throw new RuntimeException('Expected to reuse the first task');
    foreach ([[1, 3, $shared], [2, 2, $shared], [1, 2, []],
        [1, 2, ['reference_id' => 'viral-remix:merge:12345678-1234-4321-8123-123456789abd']],
        [1, 2, ['reference_id' => 'viral-remix:result:1234']]] as [$tenant, $user, $input]) {
        try {
            SmartEditService::submitSingleTask($tenant, $user, $input, [], []);
            throw new RuntimeException('Reused an unrelated task');
        } catch (LogicException $e) {
            if ($e->getMessage() !== 'new task') throw $e;
        }
    }
    echo "PASS remix merge idempotency and account isolation\n";
}
