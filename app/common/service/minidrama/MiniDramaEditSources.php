<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\smart_edit\SmartEditService;
use InvalidArgumentException;
use think\facade\Db;

/** 手动剪辑可选历史版本，只读已结算的分镜产物，不轮询或刷新任务。 */
final class MiniDramaEditSources
{
    private const UNAVAILABLE = '所选分镜视频不可用，请重新选择当前项目中已完成的视频';

    /** @return list<array{video_id:string,seconds:int,dialogue:string}> */
    public static function resolveDetails(int $tenant, int $user, int $projectId, array $jobIds): array
    {
        if ($tenant <= 0 || $user <= 0 || $projectId <= 0
            || (int)(request()->tenantId ?? $tenant) !== $tenant || (int)(request()->userId ?? $user) !== $user) {
            throw new InvalidArgumentException(self::UNAVAILABLE);
        }
        if (!array_is_list($jobIds) || !$jobIds || count($jobIds) > SmartEditService::MAX_CLIPS) {
            throw new InvalidArgumentException('请选择 1 至 ' . SmartEditService::MAX_CLIPS . ' 段分镜视频');
        }
        foreach ($jobIds as $id) {
            if ((!is_int($id) && !is_string($id)) || (int)$id <= 0 || (string)(int)$id !== (string)$id) {
                throw new InvalidArgumentException('请选择有效的分镜生成任务');
            }
        }

        // 五张表均为共享表。一次查询同时约束每一方的归属，避免逐镜查询或混用不同版本的结果。
        $query = Db::name('minidrama_job')->alias('j')
            ->join('minidrama_project p', 'p.id = j.project_id')
            ->join('minidrama_shot s', 's.id = j.shot_id')
            ->join('model_hub_call c', 'c.id = j.model_hub_call_id')
            ->join('minidrama_asset a', 'a.job_id = j.id')
            ->whereIn('j.id', array_unique($jobIds))
            ->where([
                'j.project_id' => $projectId, 's.project_id' => $projectId,
                'j.action' => 'shot_video', 'j.status' => 'completed',
                'c.capability' => 'video', 'c.status' => 'settled',
                'a.target_kind' => 'shot', 'a.media_kind' => 'video', 'a.output_no' => 1,
            ])
            ->whereColumn('a.target_id', 'j.shot_id')
            ->whereNull('p.delete_time')->whereNull('s.delete_time')->whereNull('a.delete_time');
        foreach (['j', 'p', 's', 'c', 'a'] as $alias) {
            $query->where([$alias . '.tenant_id' => $tenant, $alias . '.user_id' => $user]);
        }

        $byId = [];
        foreach ($query->field('j.id,j.input_json,s.duration_ms,c.result,a.gateway_resource_id')->select() as $row) {
            $id = (int)$row['id'];
            $videoId = $row['gateway_resource_id'];
            $bill = json_decode((string)$row['result'], true);
            // 旧调用单可能只有业务标记。已记录的网关任务号和状态必须与产物一致。
            if (isset($byId[$id]) || !ModelHubVideoClient::isVideoId($videoId)
                || ($bill['minidrama_shot_video'] ?? false) !== true
                || (array_key_exists('gateway_video_id', $bill) && $bill['gateway_video_id'] !== $videoId)
                || (array_key_exists('video_status', $bill) && $bill['video_status'] !== 'completed')) {
                throw new InvalidArgumentException(self::UNAVAILABLE);
            }
            $input = json_decode((string)$row['input_json'], true);
            $seconds = $input['seconds'] ?? 0;
            $byId[$id] = [
                'video_id' => $videoId,
                // 早期任务可能没有记录生成秒数，优先沿用生成快照，其次取分镜时长。
                'seconds' => is_numeric($seconds) && (int)$seconds > 0 ? (int)$seconds
                    : max(0, (int)ceil((int)$row['duration_ms'] / 1000)),
                'dialogue' => MiniDramaSubtitleDialogue::extract(is_string($input['prompt'] ?? null) ? $input['prompt'] : ''),
            ];
        }

        // 仅查询时去重。每次使用同一片段都对应时间线上的独立位置。
        return array_map(static fn($id): array => $byId[$id] ?? throw new InvalidArgumentException(self::UNAVAILABLE), $jobIds);
    }
}
