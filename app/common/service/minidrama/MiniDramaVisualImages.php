<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\AdminTerminalEnum;
use app\common\enum\FileEnum;
use app\common\model\ai\ModelHubCall;
use app\common\model\file\TenantFile;
use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaProject;
use app\common\model\minidrama\MiniDramaRole;
use app\common\service\FileService;
use app\common\service\app\aigc_image\AigcImageAssetService;
use app\common\service\app\aigc_micro_video\MicroVideoSeedVoice as Seed;
use app\common\service\model_hub\ModelHubAudioClient;
use app\common\service\model_hub\ModelHubAudioService;
use app\common\service\model_hub\ModelHubBillingClient;
use app\common\service\model_hub\ModelHubCatalogService;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\model_hub\ModelHubMediaSettlement;
use app\common\service\model_hub\ModelHubMediaWebhook;
use app\common\service\model_hub\ModelHubRuntimeService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use Throwable;
use WpOrg\Requests\Exception as RequestException;

/**
 * 短剧带货「生图设定」（自动角色定妆图与场景参考图）的 Model Hub 接入与 Workerman 常驻对账服务。
 */
final class MiniDramaVisualImages
{
    private const POLL_WINDOW_SECONDS = 7200;
    // PC 轮询单次可等待 35 秒，拿到结果后还要转存与保存整批设定。
    private const OFFLINE_ADVANCE_IDLE_SECONDS = 60;

    public static function quote(int $user, array $input): array
    {
        if ($user <= 0 || self::currentTenantId() <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        [$provider, $model, $size] = self::route($input);
        $client = ModelHubImageClient::configured();
        $client->requireAvailableSize($provider, $model, $size);
        $quote = ModelHubCatalogService::quote(
            $provider,
            ['capability' => 'image', 'model' => $model, 'size' => $size, 'n' => 1],
            $client
        );
        $points = ModelHubBillingClient::points($quote['estimated_amount_nano'], true);
        return [
            'user_charge_points' => number_format($points, 2, '.', ''),
            'reserved_points' => number_format($points, 2, '.', ''),
            'settlement_mode' => 'reserved',
            'provider' => $provider,
            'model' => $model,
            'size' => $size,
        ];
    }

    public static function submit(int $user, array $input): array
    {
        $tenantId = self::currentTenantId();
        if ($user <= 0 || $tenantId <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $requestId = $input['request_id'] ?? null;
        if (!is_string($requestId) || !preg_match('/\A[a-zA-Z0-9._:-]{1,64}\z/', $requestId)) {
            throw new InvalidArgumentException('生图请求号无效');
        }
        [$provider, $model, $size] = self::route($input);
        $prompt = is_string($input['prompt'] ?? null) ? trim($input['prompt']) : '';
        if ($prompt === '' || mb_strlen($prompt, 'UTF-8') > 4000) {
            throw new InvalidArgumentException('请填写 1 至 4000 字的生图提示词');
        }

        [$webhookId] = ModelHubMediaWebhook::config();
        $client = ModelHubImageClient::configured();
        [$call, $fresh] = ModelHubRuntimeService::reserveCall(
            $user,
            'minidrama-visual-image:' . $requestId,
            [
                'capability' => 'image',
                'model' => $model,
                'estimated_units' => 1,
                'parameters' => ['provider' => $provider, 'size' => $size, 'prompt' => $prompt],
            ],
            [
                'minidrama_visual_image' => true,
                'request_id' => $requestId,
                'provider' => $provider,
                'size' => $size,
                'image_status' => 'queued',
            ],
            static function () use ($client, $provider, $model, $size): array {
                $client->requireAvailableSize($provider, $model, $size);
                $spec = ['capability' => 'image', 'model' => $model, 'size' => $size, 'n' => 1];
                $local = ModelHubCatalogService::quote($provider, $spec, $client);
                $online = $client->quote($provider, $spec);
                if ($online['estimated_amount_nano'] !== $local['estimated_amount_nano']
                    || $online['sku_id'] !== $local['sku_id']
                    || $online['price_version'] !== $local['price_version']) {
                    throw new InvalidArgumentException('Model Hub 报价已更新，请重新估算');
                }
                return $online;
            }
        );

        if (!$fresh) {
            return self::describe(self::refreshAndPersist($call, $tenantId));
        }

        try {
            $receipt = $client->submit((string)$call['call_key'], $provider, $model, $prompt, $size, $webhookId);
        } catch (RequestException) {
            $receipt = ['image_status' => 'submission_unknown'];
        }
        $updated = self::applyReceipt($call, $client, $receipt);
        return self::describe(self::persistCompletedFile($updated, $tenantId));
    }

    public static function status(int $user, int $callId): array
    {
        $tenantId = self::currentTenantId();
        if ($user <= 0 || $tenantId <= 0 || $callId <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $call = self::ownedQuery($user)->where('id', $callId)->findOrEmpty();
        if ($call->isEmpty()) {
            throw new InvalidArgumentException('not_visual_hub_call');
        }
        return self::describe(self::refreshAndPersist($call, $tenantId));
    }

    public static function notify(int $callId, int $userId, array $event): int
    {
        $tenantId = self::currentTenantId();
        $call = self::ownedQuery($userId)->where('id', $callId)->findOrEmpty();
        $eventTaskId = $event['image_task_id'] ?? '';
        $result = (array)$call['result'];
        if ($call->isEmpty() || !isset($result['image_status'])
            || (isset($result['gateway_image_task_id']) && $result['gateway_image_task_id'] !== $eventTaskId)) {
            return 409;
        }
        if (in_array((string)$call['status'], ['settled', 'refunded'], true)) {
            if (($result['gateway_image_task_id'] ?? '') === $eventTaskId && ($result['image_status'] ?? '') === ($event['status'] ?? '')) {
                self::persistCompletedFile($call, $tenantId);
                return 204;
            }
            return 409;
        }
        $client = ModelHubImageClient::configured();
        try {
            $receipt = $client->status((string)$eventTaskId);
        } catch (RequestException) {
            return 503;
        }
        if ($receipt === null || ($receipt['image_status'] ?? '') !== ($event['status'] ?? '')) {
            return 503;
        }
        $updated = self::persistCompletedFile(self::applyReceipt($call, $client, $receipt), $tenantId);
        return in_array((string)$updated['status'], ['settled', 'refunded'], true) ? 204 : 503;
    }

    /**
     * Workerman 常驻进程定时对账：推进未终态 Model Hub 生图结算与素材转存，并在浏览器离线时续接已完成的角色建档与自动配音。
     */
    public static function pollDue(int $limit = 20): void
    {
        if (trim((string)env('model_hub.api_key', '')) === '') {
            return;
        }
        $since = time() - self::POLL_WINDOW_SECONDS;
        $rows = Db::name('model_hub_call')
            ->where('capability', 'image')
            ->where('create_time', '>=', $since)
            ->whereRaw("JSON_EXTRACT(result, '$.minidrama_visual_image') = true")
            ->where(static function ($q): void {
                $q->whereIn('status', ['running', 'needs_review'])
                    ->whereOr(static function ($s): void {
                        $s->where('status', 'settled')
                            ->whereRaw("JSON_EXTRACT(result, '$.file_id') IS NULL");
                    });
            })
            ->order('id', 'asc')
            ->limit(max(1, $limit))
            ->field('id,tenant_id,user_id')
            ->select()
            ->toArray();

        foreach ($rows as $row) {
            $tenantId = (int)($row['tenant_id'] ?? 0);
            $userId = (int)($row['user_id'] ?? 0);
            $callId = (int)($row['id'] ?? 0);
            if ($tenantId <= 0 || $userId <= 0 || $callId <= 0) {
                continue;
            }
            self::withTenantContext($tenantId, static function () use ($tenantId, $userId, $callId): void {
                $call = self::ownedQuery($userId)->where('id', $callId)->findOrEmpty();
                if (!$call->isEmpty()) {
                    self::refreshAndPersist($call, $tenantId);
                }
            });
        }

        self::advanceOfflineRolePlans($since, max(1, min(10, $limit)));
    }

    private static function advanceOfflineRolePlans(int $since, int $limit): void
    {
        $idleBefore = time() - self::OFFLINE_ADVANCE_IDLE_SECONDS;
        $projects = Db::name('minidrama_project')
            ->whereNull('delete_time')
            ->where('update_time', '>=', $since)
            ->where('update_time', '<=', $idleBefore)
            ->whereRaw("JSON_EXTRACT(form_values_json, '$.visual_plan.applied') = false")
            ->order('update_time', 'asc')
            ->limit($limit)
            ->field('id,tenant_id,user_id')
            ->select()
            ->toArray();

        foreach ($projects as $projRow) {
            $tenantId = (int)($projRow['tenant_id'] ?? 0);
            $userId = (int)($projRow['user_id'] ?? 0);
            $projectId = (int)($projRow['id'] ?? 0);
            if ($tenantId <= 0 || $userId <= 0 || $projectId <= 0) {
                continue;
            }
            self::withTenantContext($tenantId, static function () use ($tenantId, $userId, $projectId, $idleBefore): void {
                self::advanceSingleProjectPlan($tenantId, $userId, $projectId, $idleBefore);
            });
        }
    }

    private static function advanceSingleProjectPlan(int $tenantId, int $userId, int $projectId, int $idleBefore): void
    {
        $pendingVoices = [];
        $pendingBills = [];
        Db::transaction(static function () use ($userId, $projectId, $idleBefore, &$pendingVoices, &$pendingBills): void {
            $project = MiniDramaProject::where(['id' => $projectId, 'user_id' => $userId])
                ->whereNull('delete_time')->lock(true)->findOrEmpty();
            if ($project->isEmpty() || (int)$project->getData('update_time') > $idleBefore) {
                return;
            }
            $values = (array)$project['form_values_json'];
            $plan = $values['visual_plan'] ?? null;
            if (!is_array($plan) || !empty($plan['applied']) || isset($values['pending_script'])) {
                return;
            }
            // 前端等待回执时并不改项目。先在项目锁内检查整批，避免只完成一张图就抢先建档、改变版本。
            $files = self::offlineBatchFiles($userId, $plan['rows'] ?? [], $idleBefore, $pendingBills);
            if ($files === null) {
                return;
            }
            $changed = false;
            foreach ($plan['rows'] ?? [] as $idx => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $taskId = MiniDramaLibrary::id($row['image_task_id'] ?? null);
                if ($taskId !== null && empty($row['file_id']) && empty($row['reference_id'])) {
                    if (!isset($files[$taskId])) {
                        continue;
                    }
                    $fileId = $files[$taskId];
                    unset($row['image_task_id']);
                    $row['generated'] = true;
                    if (($row['kind'] ?? '') === 'role' && trim((string)($row['name'] ?? '')) !== '') {
                        $created = MiniDramaLibrary::save('role', $userId, [
                            'name' => trim((string)$row['name']),
                            'description' => trim((string)($row['prompt'] ?? '')),
                            'file_ids' => [$fileId],
                            'cover_file_id' => $fileId,
                        ]);
                        $roleId = (int)($created['id'] ?? 0);
                        $assetId = (int)($created['cover_asset_id'] ?? ($created['images'][0]['id'] ?? 0));
                        if ($roleId > 0 && $assetId > 0) {
                            $row['reference_id'] = $roleId;
                            $row['asset_id'] = $assetId;
                            if (($row['voice_state'] ?? '') === 'planned' && ($row['voice_direction'] ?? null) !== '') {
                                $row['voice_state'] = 'pending';
                                $pendingVoices[] = $row;
                            } else {
                                unset($row['voice_state']);
                            }
                        } else {
                            $row['file_id'] = $fileId;
                        }
                    } else {
                        $row['file_id'] = $fileId;
                    }
                    $plan['rows'][$idx] = $row;
                    $changed = true;
                } elseif (($row['kind'] ?? '') === 'role' && ($row['voice_state'] ?? '') === 'pending'
                    && !empty($row['reference_id']) && !empty($row['asset_id'])) {
                    $pendingVoices[] = $row;
                }
            }
            if ($changed) {
                $values['visual_plan'] = $plan;
                $project->save(['form_values_json' => $values]);
            }
        });

        // 已有配音单只做对账。网关请求留在事务外，结算后等下一次空闲再同步到项目。
        foreach ($pendingBills as $callId) {
            try {
                ModelHubAudioService::status($userId, $callId);
            } catch (Throwable) {
                // 后续轮询按原单重试。
            }
        }
        if ($pendingVoices === []) {
            return;
        }

        $voiceOffer = null;
        try {
            foreach (ModelHubAudioClient::configured()->models() as $offer) {
                if (($offer['provider'] ?? '') === 'ark' && ($offer['model'] ?? '') === MiniDramaVoiceGeneration::HUB_MODEL) {
                    $voiceOffer = $offer;
                    break;
                }
            }
        } catch (Throwable) {
            $voiceOffer = null;
        }

        if ($voiceOffer === null) {
            return;
        }

        foreach ($pendingVoices as $item) {
            try {
                self::completeOfflineRoleVoice($tenantId, $userId, $projectId, $item);
            } catch (Throwable) {
                // 单角色异常不阻断其他离线任务推进
            }
        }
    }

    /** @return array<int,int>|null 已转存的任务 ID 到文件 ID 的映射，null 表示整批仍在进行。 */
    private static function offlineBatchFiles(int $userId, array $rows, int $idleBefore, array &$pendingBills): ?array
    {
        $files = [];
        $taskIds = array_column($rows, 'image_task_id');
        if ($taskIds) {
            foreach (self::ownedQuery($userId)->whereIn('id', $taskIds)->select() as $call) {
                if ((int)$call->getData('update_time') > $idleBefore
                    || !in_array($call['status'], ['settled', 'refunded'], true)) {
                    return null;
                }
                $result = (array)$call['result'];
                if ($call['status'] === 'settled' && ($result['image_status'] ?? '') === 'completed') {
                    $file = MiniDramaLibrary::id($result['file_id'] ?? null);
                    if ($file === null) {
                        return null;
                    }
                    $files[(int)$call['id']] = $file;
                }
            }
        }
        foreach ($rows as $row) {
            if (($row['kind'] ?? '') !== 'role' || ($row['voice_state'] ?? '') !== 'pending'
                || empty($row['reference_id']) || empty($row['asset_id'])) {
                continue;
            }
            $key = 'audio-generation:drama-voice-' . $row['reference_id'] . '-' . $row['asset_id'];
            $call = ModelHubRuntimeService::findReceiptForUser($userId, $key, ModelHubAudioClient::CAPABILITY);
            if (!$call) {
                continue;
            }
            if ((int)$call->getData('update_time') > $idleBefore) {
                return null;
            }
            if (ModelHubMediaSettlement::pending($call)) {
                $pendingBills[] = (int)$call['id'];
            } elseif (!in_array($call['status'], ['settled', 'refunded'], true)) {
                return null;
            }
        }
        return $pendingBills ? null : $files;
    }

    private static function offlineVoicePrompt(array $item): string
    {
        $character = implode('，', array_filter([trim($item['name']), trim($item['prompt'])]));
        $direction = trim($item['voice_direction'] ?? '');
        return implode("\n", array_filter([
            '生成一段单人普通话干声试音，不要背景音乐、环境音、混响、音效或其他人声。',
            $character !== '' ? "角色设定（不朗读）：{$character}" : '',
            $direction !== '' ? "声音要求（不朗读）：{$direction}" : Seed::STYLE,
            '只朗读下列台词一次，目标约' . Seed::SECONDS . '秒，自然说完即停止，不加词、不重复：' . json_encode(Seed::TEXT, JSON_UNESCAPED_UNICODE),
        ]));
    }

    private static function completeOfflineRoleVoice(int $tenantId, int $userId, int $projectId, array $item): void
    {
        $roleId = (int)$item['reference_id'];
        $assetId = (int)$item['asset_id'];
        $requestId = "drama-voice-{$roleId}-{$assetId}";
        $role = MiniDramaRole::where(['id' => $roleId, 'user_id' => $userId])->findOrEmpty();
        if ($role->isEmpty()) {
            return;
        }
        $dto = MiniDramaLibrary::roleDto($role);
        if (!empty($dto['voice']['id'])) {
            self::clearProjectRowVoiceState($userId, $projectId, $roleId, $assetId, null);
            return;
        }
        $existing = ModelHubRuntimeService::findReceiptForUser($userId, 'audio-generation:' . $requestId, ModelHubAudioClient::CAPABILITY);
        if ($existing === null) {
            $prompt = self::offlineVoicePrompt($item);
            $call = ModelHubAudioService::submit($userId, $requestId, 'ark', MiniDramaVoiceGeneration::HUB_MODEL, $prompt, ['output_format' => 'wav']);
        } else {
            $call = ModelHubAudioService::status($userId, (int)$existing['id']);
        }
        $described = ModelHubAudioService::describe($call);
        if ($described['status'] === 'refunded' || ($described['status'] === 'settled' && $described['audio_status'] === 'failed')) {
            self::clearProjectRowVoiceState($userId, $projectId, $roleId, $assetId, 'incomplete');
            return;
        }
        if ($described['status'] !== 'settled' || $described['audio_status'] !== 'success') {
            return;
        }
        $media = ModelHubAudioService::content($userId, (int)$call['id']);
        $saved = MiniDramaVoiceGeneration::persistOfflineAudition($tenantId, $userId, $media['body']);
        if ($saved['duration'] < 1 || $saved['duration'] > 15) {
            self::clearProjectRowVoiceState($userId, $projectId, $roleId, $assetId, 'incomplete');
            return;
        }
        $owned = [
            'tenant_id' => $tenantId, 'source_id' => $userId, 'source' => FileEnum::SOURCE_USER,
            'uri' => $saved['uri'], 'type' => FileEnum::FILE_TYPE,
        ];
        $file = TenantFile::where($owned)->order('id', 'desc')->findOrEmpty();
        if ($file->isEmpty()) {
            return;
        }
        $audioName = mb_substr($item['name'] ?: '角色', 0, 20, 'UTF-8') . ' · AI声音 · ' . round((float)$saved['duration'], 3) . '秒.wav';
        TenantFile::where($owned + ['id' => (int)$file['id']])->update([
            'type' => FileEnum::AUDIO_TYPE,
            'name' => $audioName,
        ]);
        MiniDramaLibrary::save('role', $userId, [
            'id' => $roleId,
            'name' => (string)$role['name'],
            'description' => (string)$role['description'],
            'voice_file_id' => (int)$file['id'],
            'voice_duration' => (float)$saved['duration'],
            'voice_source' => 'generated',
            'voice_direction' => $item['voice_direction'] ?? '',
            'voice_text' => Seed::TEXT,
        ]);
        self::clearProjectRowVoiceState($userId, $projectId, $roleId, $assetId, null);
    }

    private static function clearProjectRowVoiceState(int $userId, int $projectId, int $roleId, int $assetId, ?string $nextState): void
    {
        Db::transaction(static function () use ($userId, $projectId, $roleId, $assetId, $nextState): void {
            $project = MiniDramaProject::where(['id' => $projectId, 'user_id' => $userId])
                ->whereNull('delete_time')->lock(true)->findOrEmpty();
            if ($project->isEmpty()) {
                return;
            }
            $values = (array)$project['form_values_json'];
            $plan = $values['visual_plan'] ?? null;
            if (!is_array($plan) || !empty($plan['applied']) || isset($values['pending_script'])) {
                return;
            }
            $changed = false;
            foreach ($plan['rows'] ?? [] as $idx => $row) {
                if (($row['kind'] ?? '') === 'role' && ($row['reference_id'] ?? null) === $roleId
                    && ($row['asset_id'] ?? null) === $assetId && ($row['voice_state'] ?? null) === 'pending'
                    && $row['voice_state'] !== $nextState) {
                    if ($nextState === null) {
                        unset($row['voice_state']);
                    } else {
                        $row['voice_state'] = $nextState;
                    }
                    $plan['rows'][$idx] = $row;
                    $changed = true;
                }
            }
            if ($changed) {
                $values['visual_plan'] = $plan;
                $project->save(['form_values_json' => $values]);
            }
        });
    }

    private static function refreshAndPersist(ModelHubCall $call, int $tenantId): ModelHubCall
    {
        $refreshed = self::refreshCall($call);
        return self::persistCompletedFile($refreshed, $tenantId);
    }

    private static function refreshCall(ModelHubCall $call): ModelHubCall
    {
        if (in_array((string)$call['status'], ['settled', 'refunded'], true)) {
            return $call;
        }
        $client = ModelHubImageClient::configured();
        if (ModelHubMediaSettlement::pending($call)) {
            return ModelHubMediaSettlement::reconcile($call, $client);
        }
        $result = (array)$call['result'];
        if (!isset($result['image_status'])) {
            return $call;
        }
        $taskId = (string)($result['gateway_image_task_id'] ?? '');
        try {
            $receipt = $taskId === '' ? $client->lookupByKey((string)$call['call_key']) : $client->status($taskId);
        } catch (RequestException) {
            $receipt = null;
        }
        if ($receipt === null && $taskId === '' && (string)$call['status'] === 'running' && time() - (int)$call['create_time'] >= 60) {
            $receipt = ['image_status' => 'submission_unknown'];
        }
        return $receipt === null ? $call : self::applyReceipt($call, $client, $receipt);
    }

    private static function applyReceipt(ModelHubCall $call, ModelHubImageClient $client, array $receipt): ModelHubCall
    {
        $current = Db::transaction(static function () use ($call, $receipt): ModelHubCall {
            $row = self::ownedQuery((int)$call['user_id'])->where('id', (int)$call['id'])->lock(true)->findOrFail();
            $result = (array)$row['result'];
            $id = (string)($result['gateway_image_task_id'] ?? '');
            if ($id !== '' && isset($receipt['gateway_image_task_id'])
                && ($receipt['gateway_image_task_id'] !== $id
                    || ($receipt['model_hub_request_id'] ?? '') !== ($result['model_hub_request_id'] ?? ''))) {
                throw new InvalidArgumentException('网关图片任务号或计费请求号不一致');
            }
            if (in_array((string)$row['status'], ['settled', 'refunded'], true) || ModelHubMediaSettlement::pending($row)) {
                return $row;
            }
            $state = (string)($receipt['image_status'] ?? 'queued');
            if (($id !== '' && !isset($receipt['gateway_image_task_id']))
                || (($result['image_status'] ?? '') === 'in_progress' && $state === 'queued')) {
                return $row;
            }
            $terminal = in_array($state, ['failed', 'completed'], true);
            $unknown = $state === 'submission_unknown';
            $row->save([
                'result' => array_replace($result, $receipt),
                'status' => $terminal || $unknown ? 'needs_review' : 'running',
                'reason' => $terminal ? 'billing_pending' : ($unknown ? 'upstream_unknown' : ''),
            ]);
            return $row;
        });
        return ModelHubMediaSettlement::reconcile($current, $client);
    }

    private static function persistCompletedFile(ModelHubCall $call, int $tenantId): ModelHubCall
    {
        $result = (array)$call['result'];
        if ((string)$call['status'] !== 'settled' || ($result['image_status'] ?? '') !== 'completed' || !empty($result['file_id'])) {
            return $call;
        }
        $remoteUrl = trim((string)($result['images'][0]['url'] ?? ''));
        if ($remoteUrl === '' && ModelHubImageClient::isTaskId($result['gateway_image_task_id'] ?? '')) {
            try {
                $fresh = ModelHubImageClient::configured()->status((string)$result['gateway_image_task_id']);
                $remoteUrl = trim((string)($fresh['images'][0]['url'] ?? ''));
            } catch (Throwable) {
                $remoteUrl = '';
            }
        }
        if ($remoteUrl === '') {
            return $call;
        }

        try {
            $stored = AigcImageAssetService::persistGeneratedImage($remoteUrl, $tenantId, (int)$call['user_id']);
        } catch (Throwable) {
            // 签名过期时刷新一次网关链接重试转存。
            if (!ModelHubImageClient::isTaskId($result['gateway_image_task_id'] ?? '')) {
                return $call;
            }
            try {
                $fresh = ModelHubImageClient::configured()->status((string)$result['gateway_image_task_id']);
                $freshUrl = trim((string)($fresh['images'][0]['url'] ?? ''));
                if ($freshUrl === '') {
                    return $call;
                }
                $stored = AigcImageAssetService::persistGeneratedImage($freshUrl, $tenantId, (int)$call['user_id']);
            } catch (Throwable) {
                return $call;
            }
        }

        $uri = trim((string)($stored['uri'] ?? ''));
        if ($uri === '') {
            return $call;
        }
        $file = TenantFile::where([
            'tenant_id' => $tenantId,
            'source_id' => (int)$call['user_id'],
            'uri' => $uri,
        ])->order('id', 'desc')->findOrEmpty();
        if ($file->isEmpty()) {
            return $call;
        }
        $fileUrl = FileService::getFileUrlByStorage(
            $uri,
            (string)($stored['storage_scope'] ?? $file['storage_scope'] ?? ''),
            (string)($stored['storage_engine'] ?? $file['storage_engine'] ?? ''),
            (string)($stored['storage_domain'] ?? $file['storage_domain'] ?? '')
        );

        return Db::transaction(static function () use ($call, $file, $fileUrl): ModelHubCall {
            $locked = self::ownedQuery((int)$call['user_id'])->where('id', (int)$call['id'])->lock(true)->findOrFail();
            $res = (array)$locked['result'];
            if (empty($res['file_id'])) {
                $res['file_id'] = (int)$file['id'];
                $res['file_url'] = $fileUrl;
                $locked->save(['result' => $res]);
            }
            return $locked;
        });
    }

    private static function describe(ModelHubCall $call): array
    {
        $id = (int)$call['id'];
        $status = (string)$call['status'];
        $result = (array)$call['result'];
        $imageStatus = (string)($result['image_status'] ?? 'queued');
        if ($status === 'refunded' || ($status === 'settled' && $imageStatus === 'failed')) {
            return [
                'id' => $id,
                'task_id' => $id,
                'status' => 'failed',
                'error' => (string)($result['error_message'] ?? $call['reason'] ?: '图片生成失败，预占算力已退回'),
            ];
        }
        $fileId = MiniDramaLibrary::id($result['file_id'] ?? null);
        $fileUrl = trim((string)($result['file_url'] ?? ($result['images'][0]['url'] ?? '')));
        if ($status === 'settled' && $imageStatus === 'completed' && $fileUrl !== '') {
            return [
                'id' => $id,
                'task_id' => $id,
                'status' => 'success',
                'image_url' => $fileUrl,
            ] + ($fileId !== null ? ['file_id' => $fileId] : []);
        }
        return [
            'id' => $id,
            'task_id' => $id,
            'status' => 'running',
        ];
    }

    private static function ownedQuery(int $user): \think\db\Query
    {
        return ModelHubCall::where('user_id', $user)
            ->where('capability', 'image')
            ->whereRaw("JSON_EXTRACT(result, '$.minidrama_visual_image') = true");
    }

    /** @return array{string, string, string} */
    private static function route(array $input): array
    {
        $provider = $input['provider'] ?? null;
        $model = $input['model'] ?? null;
        $size = $input['size'] ?? null;
        if (!ModelHubImageClient::isRoute($provider, $model) || !ModelHubImageClient::isSize($size)) {
            throw new InvalidArgumentException('请选择有效的 Model Hub 生图模型与尺寸');
        }
        return [$provider, $model, $size];
    }

    private static function currentTenantId(): int
    {
        return \function_exists('request') ? (int)(\request()->tenantId ?? 0) : 0;
    }

    private static function withTenantContext(int $tenantId, callable $callback): void
    {
        $req = \function_exists('request') ? \request() : null;
        $prevTenant = $req ? ($req->tenantId ?? null) : null;
        $prevSource = $req ? ($req->source ?? null) : null;
        if ($req) {
            $req->tenantId = $tenantId;
            $req->source = AdminTerminalEnum::USER;
        }
        try {
            $callback();
        } finally {
            if ($req) {
                $req->tenantId = $prevTenant;
                $req->source = $prevSource;
            }
        }
    }
}
