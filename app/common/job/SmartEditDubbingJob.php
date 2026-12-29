<?php

namespace app\common\job;

use app\common\service\smart_edit\SmartEditFailure;
use app\common\model\smart_edit\SmartEditGroup;
use app\common\service\smart_edit\SmartEditDubbingService;
use app\common\service\smart_edit\SmartEditGroupService;
use think\facade\Log;

/**
 * 智能剪辑镜头组：生成 TTS 口播，完成后转入展开阶段。
 *
 * 配音是整组共用的（一个音色一套口播），必须在展开成成百上千个任务之前做完，
 * 否则每条成片都会各自去合成一遍，成本和耗时都不可控。
 *
 * 没有选配音演员时直接跳过这一步，保持旧流程。
 */
class SmartEditDubbingJob extends Job implements RetryOnDnsFailure
{
    /** 配音最多尝试 2 次（首次 + 一次重投） */
    public const MAX_ATTEMPTS = 2;

    /** 重投间隔（秒） */
    private const RETRY_DELAY = 30;

    /** 逐句合成是串行 HTTP，文案多时耗时较长 */
    protected int $timeout = 900;

    public function handle()
    {
        $batchNo = trim((string)($this->data['batch_no'] ?? ''));
        if ($batchNo === '') {
            throw new \RuntimeException('SmartEditDubbingJob 缺少 batch_no');
        }
        $tenantId = (int)($this->tenantId ?? 0);
        if ($tenantId <= 0) {
            throw new \RuntimeException('SmartEditDubbingJob 缺少租户 ID');
        }
        $attempt = (int)($this->data['attempt'] ?? 0);

        $group = SmartEditGroup::where('tenant_id', $tenantId)->where('batch_no', $batchNo)->findOrEmpty();
        if ($group->isEmpty()) {
            Log::channel('mns')->warning('[smart_edit] dubbing skipped, group not found batch=' . $batchNo);
            return;
        }
        // 用户可能在排队期间删了组；已进入展开的组不重复配音
        if ((string)$group['status'] !== SmartEditGroup::STATUS_DUBBING) {
            Log::channel('mns')->info(sprintf(
                '[smart_edit] dubbing skipped batch=%s status=%s',
                $batchNo,
                (string)$group['status']
            ));
            return;
        }

        $shared = (array)$group['config_json'];
        $voiceKeys = (array)($shared['voices'] ?? []);
        $subtitles = (array)($shared['subtitle_groups'][0] ?? []);
        $gap = isset($shared['subtitle_gap']) && is_numeric($shared['subtitle_gap'])
            ? (float)$shared['subtitle_gap']
            : SmartEditDubbingService::DEFAULT_GAP;
        // 音量 / 语速按用户提交值合成；语速没传时由服务层回落租户默认值
        $speed = isset($shared['voice_speed']) && is_numeric($shared['voice_speed'])
            ? (float)$shared['voice_speed']
            : null;
        $volume = isset($shared['voice_volume']) && is_numeric($shared['voice_volume'])
            ? (float)$shared['voice_volume']
            : null;

        Log::channel('mns')->info(sprintf(
            '[smart_edit] dubbing start batch=%s voices=%d subtitles=%d attempt=%d',
            $batchNo,
            count($voiceKeys),
            count($subtitles),
            $attempt
        ));

        try {
            SmartEditDubbingService::generate(
                $tenantId,
                (int)$group['user_id'],
                $batchNo,
                $subtitles,
                $voiceKeys,
                $gap,
                $speed,
                $volume
            );
        } catch (\Throwable $e) {
            SmartEditFailure::report('dubbing', $batchNo, $e);
            $this->retryOrFail($group, $attempt, $tenantId);
            return;
        }

        // 配音过程中组可能已经删除或失败，只有当前状态仍在配音才能进入展开。
        $changed = SmartEditGroup::where(['id' => (int)$group['id'], 'tenant_id' => $tenantId])
            ->where('status', SmartEditGroup::STATUS_DUBBING)->update([
                'status' => SmartEditGroup::STATUS_EXPANDING,
                'error_code' => '',
                'error_message' => '',
                'update_time' => time(),
            ]);
        if (!$changed) {
            return;
        }
        try {
            SmartEditGroupExpandJob::dispatch(['batch_no' => $batchNo], 0, '', $tenantId);
        } catch (\Throwable $e) {
            $group['status'] = SmartEditGroup::STATUS_EXPANDING;
            SmartEditFailure::report('dubbing_expand_dispatch', $batchNo, $e);
            SmartEditGroupService::failPending($group, 'DISPATCH_FAILED', SmartEditFailure::message($e, SmartEditFailure::QUEUE));
            return;
        }

        Log::channel('mns')->info('[smart_edit] dubbing done, expand dispatched batch=' . $batchNo);
    }

    /**
     * 失败后按次数重投，用尽才把组置失败。
     */
    private function retryOrFail(SmartEditGroup $group, int $attempt, int $tenantId): void
    {
        $nextAttempt = $attempt + 1;
        if ($nextAttempt < self::MAX_ATTEMPTS) {
            try {
                self::dispatch(
                    ['batch_no' => (string)$group['batch_no'], 'attempt' => $nextAttempt],
                    self::RETRY_DELAY,
                    '',
                    $tenantId
                );
                return;
            } catch (\Throwable $dispatchError) {
                SmartEditFailure::report('dubbing_retry_dispatch', (string)$group['batch_no'], $dispatchError);
                SmartEditGroupService::failPending($group, 'DISPATCH_FAILED', SmartEditFailure::message($dispatchError, SmartEditFailure::QUEUE));
                return;
            }
        }

        SmartEditGroupService::failPending($group, 'DUBBING_FAILED', SmartEditFailure::DUBBING);
    }
}
