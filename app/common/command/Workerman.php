<?php

namespace app\common\command;

use app\common\model\FailedJob;
use app\common\job\Job;
use app\common\model\smart_edit\SmartEditTask;
use app\common\service\ai\WorkermanAiTaskGroup;
use app\common\service\model_hub\ModelHubSeedCardJobService;
use app\common\service\model_hub\RemixBatchWorker;
use app\common\service\model_hub\RemixLasBilling;
use app\common\service\model_hub\RemixSeedBilling;
use app\common\service\geo\GeoDiagnosisService;
use app\common\service\geo\GeoOrderService;
use app\common\service\mq\LightMqService;
use app\common\service\publish_task\PublishTaskDispatcher;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\user_task\UserTaskPlanService;
use app\common\service\user_task\UserTaskRunService;
use app\common\service\wenan\SeedCardJobService;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;
use Workerman\Timer;
use Workerman\Worker;

/**
 * Workerman 常驻消费 MNS 队列。
 *
 * 参照 kkvoice_server 的实现：单进程循环拉取，成功才删除消息；
 * 失败不删除，交由 MNS 的 VisibilityTimeout 重投，达到上限后记入失败表。
 *
 * 用法：
 *   php think workerman start        前台运行
 *   php think workerman start -d     守护进程
 *   php think workerman stop|restart|status
 */
class Workerman extends Command
{
    /** 每次拉取的长轮询等待秒数 */
    private const CONSUMER_WAIT_SECONDS = 3;
    /** 拉取间隔秒数 */
    private const CONSUMER_INTERVAL = 0.2;
    /** 空闲心跳日志间隔秒数 */
    private const IDLE_HEARTBEAT_SECONDS = 60;

    /** 智能剪辑轮询间隔秒数 */
    private const SMART_EDIT_POLL_INTERVAL = 3;

    /** 单轮最多轮询的剪辑任务数 */
    private const SMART_EDIT_POLL_BATCH = 50;

    protected function configure(): void
    {
        $this->setName('workerman')
            ->addArgument('action', Argument::OPTIONAL, 'start|stop|restart|reload|status|connections', 'start')
            ->addOption('daemon', 'd', Option::VALUE_NONE, '以守护进程运行')
            ->addOption('remix-only', null, Option::VALUE_NONE, '仅运行爆款复刻分镜任务（适用于 Windows）')
            ->addOption('queue', null, Option::VALUE_OPTIONAL, '队列名，默认取 mns.default_queue', '')
            ->setDescription('MNS 队列常驻消费者');
    }

    protected function execute(Input $input, Output $output): int
    {
        $queue = trim((string)$input->getOption('queue'));
        $override = $queue !== '';
        if ($queue === '') {
            $queue = (string)config('mns.default_queue', 'default');
        }

        // Workerman 从全局 $argv 读取 start/stop/restart 与 -d，
        // 这里按命令的 action 参数重组，避免把 think 的其它选项混进去。
        global $argv;
        $action = (string)$input->getArgument('action');
        if (!in_array($action, ['start', 'stop', 'restart', 'reload', 'status', 'connections'], true)) {
            $action = 'start';
        }
        $argv = ['think', $action];
        if ($input->getOption('daemon')) {
            $argv[] = '-d';
        }

        $development = (bool)config('mns.development');
        // 未配置独立队列的本地工作台仍需要数据库队列和智能剪辑轮询。
        $localOnly = $development && !$override && !config('mns.endpoint')
            && !config('mns.access_key_id') && !config('mns.access_key_secret');
        $remixOnly = (bool)$input->getOption('remix-only');
        if (in_array($action, ['start', 'restart'], true) && !$localOnly && !$remixOnly) {
            LightMqService::assertQueue($queue);
        }

        $logDir = app()->getRootPath() . 'runtime/log/workerman/';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        Worker::$logFile = $logDir . 'workerman.log';
        Worker::$stdoutFile = $logDir . 'stdout.log';
        Worker::$pidFile = $logDir . 'workerman.pid';

        // Windows 单个入口只运行第一个 Worker。独立启动时也使用完全相同的任务队列与认领逻辑。
        if ($remixOnly) {
            Worker::$pidFile = $logDir . 'remix.pid';
            self::registerTaskWorker('viral-remix-batch', static function (): void {
                static $nextBilling = 0;
                RemixBatchWorker::work();
                if (time() >= $nextBilling) {
                    $nextBilling = time() + 15;
                    if (RemixLasBilling::work()) $nextBilling = time() + 2;
                    if (RemixSeedBilling::work()) $nextBilling = time() + 2;
                }
            }, 2);
            Worker::runAll();
            return 0;
        }

        $worker = new Worker();
        $worker->name = $localOnly ? 'smart-edit-poller' : 'mns-consumer';
        $worker->count = 1;
        $worker->onWorkerStart = function (Worker $worker) use ($queue, $localOnly) {
            if ($localOnly) {
                Worker::log('[smart-edit-poller] 本地未启用 DEV_MNS，仅轮询智能剪辑任务');
                self::pollSmartEdit($worker);
                return;
            }
            self::startMnsConsumer($queue, $worker);
        };

        // 任务调度子进程各自运行事件循环，MNS 长轮询和 Job 耗时都不会阻塞调度。
        self::registerTaskWorker('user-task-scheduler', [UserTaskPlanService::class, 'scheduleDue']);
        self::registerTaskWorker('user-task-runner', [UserTaskRunService::class, 'drain']);
        // 导入的计划可能包含真实收件人，开发队列也不得自动重放。
        if (!$development) {
            self::registerTaskWorker('publish-task-dispatcher', [PublishTaskDispatcher::class, 'scan']);
        }
        self::registerTaskWorker('wenan-seed-card-runner', [SeedCardJobService::class, 'work']);
        self::registerTaskWorker('model-hub-seed-card-runner', [ModelHubSeedCardJobService::class, 'work']);
        // 一个进程处理较长的 FFmpeg 合成时，另一进程可继续发起分镜并跟踪其它批次。
        self::registerTaskWorker('viral-remix-batch', [RemixBatchWorker::class, 'work'], 2, 2);
        self::registerTaskWorker('viral-remix-las-billing', [RemixLasBilling::class, 'work'], 5);
        self::registerTaskWorker('viral-remix-seed-billing', [RemixSeedBilling::class, 'work'], 15);
        self::registerTaskWorker('minidrama-model-hub-poller',
            [\app\common\service\minidrama\MiniDramaVisualImages::class, 'pollDue'], 3);

        self::registerTaskWorker('minidrama-plot-analysis',
            [\app\common\service\minidrama\MiniDramaPlotAnalysisJobs::class, 'work'], 2);

        // 在子进程内首次加载试写逻辑。传入类方法数组会在主进程校验 callable 时预加载旧版本。
        self::registerTaskWorker('minidrama-plot-trial',
            static fn() => \app\common\service\minidrama\MiniDramaPlotTrialWorker::work(), 2);

        if (env('workerman.ai_task_group', false)) {
            WorkermanAiTaskGroup::register(app()->getRootPath(), $action, (bool)$input->getOption('daemon'));
        }

        self::registerTaskWorker('geo-diag-poller', static function (): void {
            $stat = GeoDiagnosisService::syncDue();
            if ($stat['failed'] > 0) {
                Worker::log(sprintf('[geo-diag-poller] failed to sync %d of %d batches', $stat['failed'], $stat['checked']));
            }
        }, 60);

        self::registerTaskWorker('geo-order-poller', static function (): void {
            $stat = GeoOrderService::pollDue();
            if ($stat['queried'] > 0 || $stat['failed'] > 0) {
                Worker::log(sprintf('[geo-order-poller] queried=%d changed=%d failed=%d',
                    $stat['queried'], $stat['changed'], $stat['failed']));
            }
        }, 60);

        self::registerTaskWorker('video-font-template-poller',
            [\app\common\service\smart_edit\VideoEditService::class, 'pollTemplates'], 15);

        Worker::runAll();
        return 0;
    }

    private static function registerTaskWorker(string $name, callable $tick, int $interval = 1, int $count = 1): void
    {
        $worker = new Worker();
        $worker->name = $name;
        $worker->count = $count;
        $worker->onWorkerStart = static function (Worker $worker) use ($name, $tick, $interval): void {
            Worker::log(sprintf('[%s] started', $name));
            $retryAt = 0;
            Timer::add($interval, static function () use ($worker, $name, $tick, &$retryAt): void {
                if ($worker->stopping || time() < $retryAt
                    || (function_exists('aigc_runtime_generation_changed') && \aigc_runtime_generation_changed())) {
                    return;
                }
                try {
                    $tick();
                } catch (\Throwable $e) {
                    Worker::log(sprintf('[%s] tick failed: %s', $name, $e->getMessage()));
                    self::closeDatabase();
                    // 数据库不可用时退避，避免每秒重连并重复写日志。
                    $retryAt = time() + 5;
                }
            });
        };
    }

    private static function startMnsConsumer(string $queue, Worker $worker): void
    {
        $parent = function_exists('posix_getppid') ? posix_getppid() : 0;
        Log::channel('mns')->info(sprintf('[mns] consumer started queue=%s pid=%d ppid=%d', $queue, getmypid(), $parent));
        $queueReady = false;
        self::consume($queue, $worker, $parent, $queueReady);
        self::pollSmartEdit($worker, $parent, $queueReady);
    }

    /** 只在两次同步任务之间检查自己启动时的父进程，不干扰其它实例和已取出的消息。 */
    private static function stopIfReparented(int $parent): bool
    {
        if ($parent <= 0) {
            return false;
        }
        $current = posix_getppid();
        if ($current <= 0 || $current === $parent) {
            return false;
        }
        try {
            Log::channel('mns')->warning(sprintf(
                '[mns] consumer reparented, stopping pid=%d initial_ppid=%d current_ppid=%d',
                getmypid(), $parent, $current
            ));
        } finally {
            // 子进程调用只停止自己的事件循环，包括同一进程内的剪辑轮询。
            Worker::stopAll();
        }
        return true;
    }

    /**
     * 常驻消费循环。
     */
    private static function consume(string $queue, Worker $worker, int $parent, bool &$queueReady): void
    {
        $state = [
            'service' => null,
            'idle' => 0,
            'lastHeartbeat' => time(),
        ];

        Timer::add(self::CONSUMER_INTERVAL, function () use ($queue, $worker, $parent, &$state, &$queueReady) {
            if ($worker->stopping) {
                Log::channel('mns')->info('[mns] consumer stopping');
                return;
            }

            if (self::stopIfReparented($parent)) {
                return;
            }
            $queueReady = false;
            try {
                // 懒加载：首次或连接失效后重建，避免每轮都读配置
                if ($state['service'] === null) {
                    $state['service'] = new LightMqService();
                }
                /** @var LightMqService $service */
                $service = $state['service'];

                // 不自动删除：成功才删，失败留给 MNS 重投
                $message = $service->receiveMessage($queue, self::CONSUMER_WAIT_SECONDS, false);
                if ($message === null) {
                    // 正式默认队列拉取为空才恢复，避免积压时重复投递或误处理测试库导入的数据。
                    $queueReady = config('mns.environment') === 'production'
                        && $queue === (string)config('mns.default_queue');
                    $state['idle']++;
                    $now = time();
                    if (($now - $state['lastHeartbeat']) >= self::IDLE_HEARTBEAT_SECONDS) {
                        Log::channel('mns')->info(sprintf('[mns] heartbeat queue=%s idle_loops=%d', $queue, $state['idle']));
                        $state['lastHeartbeat'] = $now;
                    }
                    // 空闲时释放数据库连接，避免长连接被 MySQL 回收
                    self::closeDatabase();
                    return;
                }
                $state['idle'] = 0;
                $state['lastHeartbeat'] = time();

                self::reconnectDatabase();
                self::handleMessage($service, $queue, $message);
                self::closeDatabase();
            } catch (\Throwable $e) {
                Log::channel('mns')->error(sprintf(
                    '[mns] consume error: %s @ %s:%d',
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ));

                // 数据库连接断开的典型症状，重建 service 与连接
                if (str_contains($e->getMessage(), 'MySQL server has gone away')
                    || str_contains($e->getMessage(), 'Lost connection')) {
                    $state['service'] = null;
                    self::closeDatabase();
                }
                // 避免异常时空转打满 CPU
                usleep(100000);
            }
        });
    }

    /**
     * 智能剪辑轮询：把到期的剪辑任务查一次 IMS，把成片落地。
     *
     * 独立定时器，与 MNS 消费互不阻塞；替代原先单独启动的 smart-edit:worker。
     */
    private static function pollSmartEdit(Worker $worker, int $parent = 0, bool &$queueReady = false): void
    {
        Timer::add(self::SMART_EDIT_POLL_INTERVAL, function () use ($worker, $parent, &$queueReady) {
            if ($worker->stopping || self::stopIfReparented($parent)) {
                return;
            }
            try {
                self::reconnectDatabase();
                $tasks = SmartEditTask::whereIn('status', SmartEditTask::RUNNING_STATUSES)
                    ->where('provider_job_id', '<>', '')
                    ->where('next_poll_time', '<=', time())
                    ->order('next_poll_time', 'asc')
                    ->limit(self::SMART_EDIT_POLL_BATCH)
                    ->column('id');
                foreach ($tasks as $taskId) {
                    try {
                        SmartEditService::refresh((int)$taskId);
                    } catch (\Throwable $e) {
                        Log::channel('mns')->error(sprintf(
                            '[smart_edit] poll failed id=%d %s',
                            (int)$taskId,
                            $e->getMessage()
                        ));
                    }
                }
                if ($queueReady) {
                    SmartEditService::recoverDueClips();
                }
            } catch (\Throwable $e) {
                Log::channel('mns')->error(sprintf(
                    '[smart_edit] poll error: %s @ %s:%d',
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ));
                if (str_contains($e->getMessage(), 'MySQL server has gone away')
                    || str_contains($e->getMessage(), 'Lost connection')) {
                    self::closeDatabase();
                }
            }
        });
    }

    /**
     * 处理单条消息。
     *
     * @param array<string,mixed> $message
     */
    private static function handleMessage(LightMqService $service, string $queue, array $message): void
    {
        $payload = $message[LightMqService::RECEIVE_KEY_PAYLOAD] ?? null;
        $receiptHandle = (string)($message[LightMqService::RECEIVE_KEY_RECEIPT_HANDLE] ?? '');
        $messageId = (string)($message[LightMqService::RECEIVE_KEY_MESSAGE_ID] ?? '');
        $dequeueCount = (int)($message[LightMqService::RECEIVE_KEY_DEQUEUE_COUNT] ?? 0);

        if (!is_array($payload) || $payload === []) {
            Log::channel('mns')->error(sprintf('[mns] invalid payload message_id=%s', $messageId));
            self::safeDelete($service, $queue, $receiptHandle);
            return;
        }

        // 消息还原失败时没有 Job 实例，仍需按原始消息记录失败。
        $job = null;
        try {
            $job = LightMqService::restoreJob($payload);
            $job->handle();
            $job->clearTenantContext();
            self::safeDelete($service, $queue, $receiptHandle);
            Log::channel('mns')->info(sprintf(
                '[mns] handled queue=%s job=%s job_id=%s message_id=%s',
                $queue,
                get_class($job),
                $job->getId(),
                $messageId
            ));
        } catch (\Throwable $e) {
            self::handleFailure($service, $queue, $payload, $receiptHandle, $messageId, $dequeueCount, $e, $job);
            request()->tenantId = null;
            request()->source = null;
        }
    }

    /**
     * 失败处理：未达上限交给 MNS 重投，达上限记录后删除。
     *
     * @param array<string,mixed> $payload
     */
    private static function handleFailure(
        LightMqService $service,
        string $queue,
        array $payload,
        string $receiptHandle,
        string $messageId,
        int $dequeueCount,
        \Throwable $e,
        ?Job $job
    ): void {
        $jobClass = (string)($payload['data']['job'] ?? 'Unknown');
        $jobId = (string)($payload['id'] ?? '');
        $maxRetry = max(1, (int)config('mns.max_retry', 3));

        Log::channel('mns')->error(sprintf(
            '[mns] failed queue=%s job=%s job_id=%s message_id=%s dequeue=%d/%d error=%s',
            $queue,
            $jobClass,
            $jobId,
            $messageId,
            $dequeueCount,
            $maxRetry,
            $e->getMessage()
        ));

        if ($dequeueCount < $maxRetry) {
            // 不删除：MNS 在 VisibilityTimeout 到期后自动重投
            return;
        }

        try {
            self::reconnectDatabase();
            // 耗尽重试后先让任务更新业务状态，再记录失败并确认消息。
            $job?->failed();
            FailedJob::record($queue, $jobClass, $jobId, $payload, $e, $dequeueCount);
            self::safeDelete($service, $queue, $receiptHandle);
            Log::channel('mns')->error(sprintf('[mns] abandoned job=%s job_id=%s', $jobClass, $jobId));
        } catch (\Throwable $recordError) {
            Log::channel('mns')->error('[mns] record failed job error: ' . $recordError->getMessage());
        }
    }

    private static function safeDelete(LightMqService $service, string $queue, string $receiptHandle): void
    {
        if ($receiptHandle === '') {
            return;
        }
        try {
            $service->deleteMessage($queue, $receiptHandle);
        } catch (\Throwable $e) {
            Log::channel('mns')->error('[mns] delete error: ' . $e->getMessage());
        }
    }

    /**
     * 处理前探活：常驻进程长时间空闲后 MySQL 会断开。
     */
    private static function reconnectDatabase(): void
    {
        try {
            Db::connect('mysql')->query('SELECT 1');
        } catch (\Throwable $e) {
            Log::channel('mns')->warning('[mns] db ping failed, reconnecting: ' . $e->getMessage());
            try {
                Db::connect('mysql', true);
            } catch (\Throwable $reconnectError) {
                Log::channel('mns')->error('[mns] db reconnect failed: ' . $reconnectError->getMessage());
                throw $reconnectError;
            }
        }
    }

    private static function closeDatabase(): void
    {
        try {
            Db::close();
        } catch (\Throwable $e) {
            Log::channel('mns')->warning('[mns] db close failed: ' . $e->getMessage());
        }
    }
}
