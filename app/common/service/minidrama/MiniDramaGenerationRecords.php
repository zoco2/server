<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\ai\ModelHubCall;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaJob;
use app\common\model\minidrama\MiniDramaProduct;
use app\common\model\minidrama\MiniDramaProject;
use app\common\model\minidrama\MiniDramaRole;
use app\common\model\minidrama\MiniDramaShot;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\model_hub\ModelHubVideoClient;
use InvalidArgumentException;
use think\db\Query;

final class MiniDramaGenerationRecords
{
    private const PAGE_SIZE = 20;
    private const ROLE_IMAGE = 'role_image';
    private const SHOT_VIDEO = 'shot_video';

    public static function list(int $user, ?string $kind, ?int $projectId, ?int $beforeId, bool $resolvePlayback = false): array
    {
        $query = self::jobs($user);
        if ($kind !== null) {
            if (!in_array($kind, [self::ROLE_IMAGE, MiniDramaProductImages::ACTION, self::SHOT_VIDEO], true)) {
                throw new InvalidArgumentException('生成类型无效');
            }
            $query->where('action', $kind);
        }
        if ($projectId !== null) {
            MiniDramaScripts::project($user, $projectId);
            $query->where(['project_id' => $projectId, 'action' => self::SHOT_VIDEO]);
        }
        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }

        // 按任务 ID 翻页，生成回调和账单结算不会改变记录顺序。
        $jobs = $query->order('id', 'desc')->limit(self::PAGE_SIZE + 1)->select()->all();
        $hasMore = count($jobs) > self::PAGE_SIZE;
        $jobs = array_slice($jobs, 0, self::PAGE_SIZE);
        if ($jobs === []) {
            return ['items' => [], 'next_before_id' => null];
        }

        $roleIds = $productIds = $projectIds = $shotIds = $callIds = $jobIds = [];
        foreach ($jobs as $job) {
            $callIds[] = (int)$job['model_hub_call_id'];
            $jobIds[] = (int)$job['id'];
            if ($job['action'] === self::ROLE_IMAGE) {
                $roleIds[] = (int)$job['role_id'];
            } elseif ($job['action'] === MiniDramaProductImages::ACTION) {
                $productIds[] = (int)$job['product_id'];
            } else {
                $projectIds[] = (int)$job['project_id'];
                $shotIds[] = (int)$job['shot_id'];
            }
        }

        // 只为已保存且有归属的产物签发播放地址。列表不读取视频文件。
        $roles = $roleIds === [] ? [] : MiniDramaRole::where('user_id', $user)->whereIn('id', $roleIds)->column('name', 'id');
        $products = $productIds === [] ? [] : MiniDramaProduct::where('user_id', $user)->whereIn('id', $productIds)->column('name', 'id');
        $projects = $projectIds === [] ? [] : MiniDramaProject::where('user_id', $user)->whereIn('id', $projectIds)
            ->column('name,delete_time', 'id');
        $shots = $shotIds === [] ? [] : MiniDramaShot::where('user_id', $user)->whereIn('id', $shotIds)
            ->column('name,project_id,delete_time', 'id');
        $calls = [];
        foreach (ModelHubCall::where('user_id', $user)->whereIn('id', $callIds)
            ->field('id,capability,status,reserved_points,charged_points,result')->select() as $call) {
            $calls[(int)$call['id']] = $call;
        }
        $assets = MiniDramaAsset::where(['user_id' => $user, 'output_no' => 1])->whereNull('delete_time')
            ->whereIn('job_id', $jobIds)->column('target_kind,target_id,media_kind,gateway_resource_id', 'job_id');

        $items = $videoCalls = $playbackRows = [];
        foreach ($jobs as $job) {
            $jobId = (int)$job['id'];
            $isVideo = $job['action'] === self::SHOT_VIDEO;
            $call = $calls[(int)$job['model_hub_call_id']] ?? null;
            if (($call['capability'] ?? '') !== ($isVideo ? 'video' : 'image')) {
                $call = null;
            }
            $asset = $assets[$jobId] ?? [];
            $item = self::describe($job, $call);
            if ($isVideo) {
                $projectId = (int)$job['project_id'];
                $shotId = (int)$job['shot_id'];
                $project = $projects[$projectId] ?? null;
                $shot = $shots[$shotId] ?? null;
                $sameProject = $shot !== null && $projectId > 0 && (int)$shot['project_id'] === $projectId;
                $item += [
                    'project_id' => $projectId, 'project_name' => (string)($project['name'] ?? ''),
                    'shot_id' => $shotId, 'name' => $sameProject ? (string)$shot['name'] : '',
                    'seconds' => (int)($job['input_json']['seconds'] ?? 0),
                    'has_media' => $project !== null && $project['delete_time'] === null
                        && $sameProject && $shot['delete_time'] === null
                        && $job['status'] === 'completed' && ($call['status'] ?? '') === 'settled'
                        && self::matchingAsset($asset, $shotId, 'shot', 'video')
                        && ModelHubVideoClient::isVideoId($asset['gateway_resource_id'] ?? null),
                ];
                if ($item['has_media']) {
                    $item['playback_url'] = MiniDramaVideoPlayback::url(
                        (int)$job['tenant_id'], $user, $projectId, $shotId, $jobId, $asset['gateway_resource_id']
                    );
                    if ($resolvePlayback && $asset['gateway_resource_id'] === ($call['result']['gateway_video_id'] ?? null)) {
                        $callId = (int)$call['id'];
                        $videoCalls[$callId] = $call;
                        $playbackRows[count($items)] = $callId;
                    }
                }
            } else {
                $isProduct = $job['action'] === MiniDramaProductImages::ACTION;
                $target = $isProduct ? 'product' : 'role';
                $targetId = (int)$job[$target . '_id'];
                $names = $isProduct ? $products : $roles;
                $item += [
                    $target . '_id' => $targetId, 'name' => (string)($names[$targetId] ?? ''),
                    'has_media' => self::canPreviewImage($job, $call) && self::matchingAsset($asset, $targetId, $target, 'image'),
                ] + ($isProduct ? ['four_view' => true] : ['three_view' => ($call['result']['three_view'] ?? false) === true]);
            }
            $items[] = $item;
        }
        $links = MiniDramaVideoPlayback::directLinks($user, $videoCalls);
        foreach ($playbackRows as $index => $callId) {
            if (isset($links[$callId])) {
                $ticket = $items[$index]['playback_url'];
                if ($ticket !== null) {
                    $items[$index]['download_url'] = $ticket . '&download=1';
                }
                $items[$index]['playback_url'] = $links[$callId]['url'];
                $items[$index]['playback_url_expires_at'] = $links[$callId]['expires_at'];
            }
        }
        return ['items' => $items, 'next_before_id' => $hasMore ? (int)end($jobs)['id'] : null];
    }

    /** 历史产物按任务 ID 读取，不受人物或商品当前封面影响。 */
    public static function image(int $user, int $jobId): array
    {
        $job = self::jobs($user)->where('id', $jobId)
            ->whereIn('action', [self::ROLE_IMAGE, MiniDramaProductImages::ACTION])->findOrEmpty();
        if ($job->isEmpty()) {
            throw new InvalidArgumentException('生图记录不存在');
        }
        $call = ModelHubCall::where(['id' => (int)$job['model_hub_call_id'], 'user_id' => $user, 'capability' => 'image'])
            ->findOrEmpty();
        if (!self::canPreviewImage($job, $call)) {
            throw new InvalidArgumentException('图片尚不可预览');
        }
        $target = $job['action'] === MiniDramaProductImages::ACTION ? 'product' : 'role';
        $asset = MiniDramaLibrary::assets($target, $user, (int)$job[$target . '_id'])->where([
            'job_id' => $jobId, 'media_kind' => 'image', 'output_no' => 1,
        ])->findOrEmpty();
        $url = $asset->isEmpty() ? '' : MiniDramaRoleImages::imageUrl($asset);
        if ($url === '') {
            throw new InvalidArgumentException('图片暂不可预览');
        }
        return ['url' => $url];
    }

    private static function jobs(int $user): Query
    {
        if ($user <= 0 || (int)(request()->tenantId ?? 0) <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        return MiniDramaJob::where('user_id', $user)->whereIn('action', [self::ROLE_IMAGE, MiniDramaProductImages::ACTION, self::SHOT_VIDEO]);
    }

    private static function describe(MiniDramaJob $job, ?ModelHubCall $call): array
    {
        $result = (array)($call['result'] ?? []);
        $stateKey = $job['action'] === self::SHOT_VIDEO ? 'video_status' : 'image_status';
        $state = $result[$stateKey] ?? $job['status'];
        $generationStatus = in_array($state, ['queued', 'in_progress', 'completed', 'failed'], true) ? $state : 'unknown';
        $item = [
            'job_id' => (int)$job['id'], 'kind' => (string)$job['action'],
            'provider' => (string)$job['provider'], 'model' => (string)$job['model'], 'size' => (string)$job['size'],
            'generation_status' => $generationStatus, 'billing_status' => match ($call['status'] ?? '') {
                'running' => 'reserved',
                'settled' => ($result['billing_charge']['status'] ?? '') === 'released' ? 'released' : 'settled',
                'refunded' => 'released',
                default => 'needs_review',
            },
            'reserved_points' => number_format((float)($call['reserved_points'] ?? 0), 2, '.', ''),
            'charged_points' => number_format((float)($call['charged_points'] ?? 0), 2, '.', ''),
            'create_time' => (int)$job->getData('create_time'),
        ];
        if ($generationStatus === 'failed') {
            $message = $result['error_message'] ?? $result['error_code'] ?? '';
            if (is_string($message) && $message !== '') {
                // 历史上游错误中可能包含临时素材地址或授权信息。
                $message = preg_replace('~https?://[^\s<>"\x27]+~i', '[链接已隐藏]', $message);
                $message = preg_replace('/\bBearer\s+\S+|\bsk-[a-z0-9_-]{12,}/i', '[凭证已隐藏]', (string)$message);
                $item['error_message'] = mb_substr($message, 0, 500, 'UTF-8');
            }
        }
        return $item;
    }

    private static function matchingAsset(array $asset, int $id, string $target, string $media): bool
    {
        return ($asset['target_kind'] ?? '') === $target && (int)$asset['target_id'] === $id && $asset['media_kind'] === $media;
    }

    private static function canPreviewImage(MiniDramaJob $job, ?ModelHubCall $call): bool
    {
        return $job['status'] === 'completed' && in_array($call['status'] ?? '', ['settled', 'refunded'], true)
            && ModelHubImageClient::isTaskId($job['gateway_task_id']);
    }
}
