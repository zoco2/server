<?php

declare(strict_types=1);

// Keep the installed Workerman child shutdown code. Drive timers manually, with no sockets, queues or database.
namespace Workerman {
    final class Timer
    {
        public static array $ticks = [];
        public static array $exits = [];
        public static function add($interval, $tick): void { self::$ticks[] = $tick; }
        public static function repeat($interval, $tick): void { self::$exits[] = $tick; }
    }
}

namespace app\common\command {
    function config(string $key): string
    {
        $env = $GLOBALS['fixtureEnvironment'] ?? 'production';
        return $key === 'mns.environment' ? $env : ($env === 'development' ? 'offline-dev' : 'offline');
    }
    function posix_getppid(): int { return $GLOBALS['fixtureParent']; }
}

namespace think\facade {
    final class Log
    {
        public static array $warnings = [];
        public static function channel(string $channel): self { return new self(); }
        public function info(string $line): void {}
        public function warning(string $line): void { self::$warnings[] = $line; }
        public function error(string $line): void { throw new \LogicException($line); }
    }
    final class Db
    {
        public static function connect(string $name): self { return new self(); }
        public function query(string $sql): void {}
        public static function close(): void {}
    }
}

namespace app\common\model\smart_edit {
    final class SmartEditTask
    {
        public const RUNNING_STATUSES = [];
        public static int $polls = 0;
        public static function whereIn(...$args): self { self::$polls++; return new self(); }
        public function __call($method, $args): mixed { return $method === 'column' ? [] : $this; }
    }
}

namespace app\common\service\smart_edit {
    final class SmartEditService
    {
        public static int $scans = 0;
        public static function recoverDueClips(): void { self::$scans++; }
    }
}

namespace app\common\service\mq {
    final class LightMqService
    {
        public const RECEIVE_KEY_PAYLOAD = 'payload', RECEIVE_KEY_RECEIPT_HANDLE = 'receipt',
            RECEIVE_KEY_MESSAGE_ID = 'message', RECEIVE_KEY_DEQUEUE_COUNT = 'count';
        public static array $events = [];
        public static bool $changeDuringReceive = false;
        public static bool $failed = false;
        public static bool $busy = false;
        public function receiveMessage(...$args): ?array
        {
            self::$events[] = 'receive';
            if (self::$failed) throw new \RuntimeException('fixture unavailable');
            if (!self::$changeDuringReceive && !self::$busy) return null;
            if (self::$changeDuringReceive) $GLOBALS['fixtureParent'] = 900;
            return ['payload' => ['job' => 'offline'], 'receipt' => 'offline'];
        }
        public static function restoreJob(array $payload): self { return new self(); }
        public function handle(): void { self::$events[] = 'handle'; }
        public function clearTenantContext(): void { self::$events[] = 'clear'; }
        public function getId(): string { return 'offline'; }
        public function deleteMessage(...$args): void { self::$events[] = 'ack'; }
    }
}

namespace {
    use app\common\command\Workerman;
    use app\common\model\smart_edit\SmartEditTask;
    use app\common\service\mq\LightMqService as Queue;
    use app\common\service\smart_edit\SmartEditService;
    use think\facade\Log;
    use Workerman\Timer;
    use Workerman\Worker;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    function check(bool $condition, string $message): void
    {
        if (!$condition) throw new LogicException($message);
    }
    function start(int $parent): Worker
    {
        $GLOBALS['fixtureParent'] = $parent;
        $worker = new Worker();
        $worker->name = 'mns-consumer';
        (new ReflectionMethod(Workerman::class, 'startMnsConsumer'))->invoke(null, 'offline', $worker);
        return $worker;
    }

    if (!function_exists('posix_getppid')) {
        $worker = start(100);
        $GLOBALS['fixtureParent'] = 900;
        Timer::$ticks[0]();
        Timer::$ticks[1]();
        check(!$worker->stopping && Queue::$events === ['receive'] && SmartEditTask::$polls === 1, 'Non-POSIX fallback');
        echo "PASS MNS without POSIX parent lookup\n";
        exit;
    }

    // Run each consumer in its own address space as Workerman does. Child A loses its parent
    // while receiving. B retains its own parent and keeps consuming the same queue.
    if (!function_exists('pcntl_fork')) throw new RuntimeException('POSIX test needs pcntl_fork');
    foreach ([0, 1] as $nextTick) {
        $pid = pcntl_fork();
        check($pid >= 0, 'Cannot fork offline consumer');
        if ($pid === 0) {
            $a = start(100);
            Queue::$changeDuringReceive = true;
            Timer::$ticks[0]();
            check(!$a->stopping && Queue::$events === ['receive', 'handle', 'clear', 'ack'], 'In-flight message interrupted');
            Timer::$ticks[$nextTick]();
            Timer::$ticks[1 - $nextTick]();
            check($a->stopping && count(Timer::$exits) === 1 && count(Queue::$events) === 4 && SmartEditTask::$polls === 0,
                'Reparented consumer must stop before either next tick');
            check(count(Log::$warnings) === 1 && str_contains(Log::$warnings[0], 'initial_ppid=100 current_ppid=900'),
                'Reparenting must identify the original and new parent');
            Timer::$exits[0]();
            throw new RuntimeException('Worker did not exit');
        }
        check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0,
            'Consumer did not shut down cleanly');
    }
    $b = start(200);
    Timer::$ticks[1]();
    check(SmartEditService::$scans === 0, 'Recovery started before the queue was ready');
    Timer::$ticks[0]();
    Timer::$ticks[1]();
    check(!$b->stopping && Queue::$events === ['receive'] && SmartEditTask::$polls === 2
        && SmartEditService::$scans === 1, 'Independent master or default queue recovery affected');
    Queue::$failed = true;
    try {
        Timer::$ticks[0]();
        throw new LogicException('Expected a receive failure');
    } catch (LogicException $error) {
        check(str_contains($error->getMessage(), 'fixture unavailable'), 'Unexpected receive error');
    }
    Timer::$ticks[1]();
    check(SmartEditService::$scans === 1, 'Recovery after a failed receive');
    Queue::$failed = false;
    $local = new Worker();
    (new ReflectionMethod(Workerman::class, 'pollSmartEdit'))->invoke(null, $local);
    $GLOBALS['fixtureParent'] = 900;
    Timer::$ticks[2]();
    check(!$local->stopping && SmartEditTask::$polls === 4 && SmartEditService::$scans === 1 && !Timer::$exits, 'Local-only poller affected');
    (new ReflectionMethod(Workerman::class, 'startMnsConsumer'))->invoke(null, 'custom', new Worker());
    Timer::$ticks[3]();
    Timer::$ticks[4]();
    check(SmartEditService::$scans === 1, 'Custom queue should not requeue default work');
    $GLOBALS['fixtureParent'] = 200;
    Queue::$busy = true;
    Timer::$ticks[0]();
    Timer::$ticks[1]();
    check(SmartEditService::$scans === 1, 'Do not recover while the queue has a backlog');
    Queue::$busy = false;
    $GLOBALS['fixtureEnvironment'] = 'development';
    $beforePolls = SmartEditTask::$polls;
    $beforeReceives = count(Queue::$events);
    (new ReflectionMethod(Workerman::class, 'startMnsConsumer'))->invoke(null, 'offline-dev', new Worker());
    Timer::$ticks[5]();
    Timer::$ticks[6]();
    check(count(Queue::$events) === $beforeReceives + 1 && SmartEditTask::$polls === $beforePolls + 1
        && SmartEditService::$scans === 1, 'Development should receive and poll without recovering imported records');
    echo "PASS MNS reparenting, in-flight ack, isolated masters and local polling\n";
}
