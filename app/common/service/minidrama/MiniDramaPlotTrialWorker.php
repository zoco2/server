<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use RuntimeException;
use Throwable;

/** 平台试写仅派发一次文本请求。领取后异常退出不自动再次扣费。 */
final class MiniDramaPlotTrialWorker
{
    public static function work(?callable $writer = null): bool
    {
        MiniDramaPlotTrials::query()->where('status', 'writing')->where('update_time', '<', time()-900)
            ->update(['status'=>'failed','error'=>'生成超时或中断，未自动重试，请先核对平台用量。','update_time'=>time()]);
        $task = MiniDramaPlotTrials::query()->where('status', 'queued')->order('id', 'asc')->find();
        if (!$task) {
            return false;
        }
        $admin = (int)$task['admin_id'];
        $owned = static fn() => MiniDramaPlotTrials::query($admin)->where('id', $task['id']);
        if (!$owned()->where('status','queued')->update(['status'=>'writing', 'update_time'=>time()])) {
            return false;
        }
        $started = false;
        try {
            $jobId = (int)$task['job_id'];
            $isSmart = $jobId === 0;
            if (!MiniDramaPlotTrials::allowed($admin, $isSmart)) {
                throw new RuntimeException('管理员已失去测试权限');
            }
            $materials = MiniDramaPlotTrialMaterials::decode($task['materials'] ?? null);
            $skill = $isSmart ? null : MiniDramaPlotTrials::skill($admin, $jobId);
            $writer ??= [MiniDramaPlotTrialScript::class, 'generate'];
            $started = true;
            $result = $writer($skill, $task['brief'], (int)$task['seconds'], $task['ratio'], $materials);
            if (empty($result['script'])) {
                throw new RuntimeException('试写缺少正文');
            }
            $update = ['status'=>'ready', 'result'=>json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
        } catch (Throwable $error) {
            $message = $started ? '未能生成有效剧本，请核对主题和平台模型用量。' : '原分析不可用或管理员已失去测试权限。';
            if ($error instanceof MiniDramaSmartReviewException) {
                $message = $error->getMessage();
            }
            $update = ['status'=>'failed','error'=>$message];
        }
        $owned()->where('status','writing')->update($update + ['update_time'=>time()]);
        return true;
    }
}
