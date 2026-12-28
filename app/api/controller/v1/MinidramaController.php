<?php

declare(strict_types=1);

namespace app\api\controller\v1;

use app\api\controller\BaseApiController;
use app\common\service\minidrama\MiniDramaEditHistory;
use app\common\service\minidrama\MiniDramaGenerationRecords;
use app\common\service\minidrama\MiniDramaGenerationProgress;
use app\common\service\minidrama\MiniDramaLibrary;
use app\common\service\minidrama\MiniDramaPlotSkills;
use app\common\service\minidrama\MiniDramaProductImages;
use app\common\service\minidrama\MiniDramaProductRewrite;
use app\common\service\minidrama\MiniDramaRoleImages;
use app\common\service\minidrama\MiniDramaRoleManagement;
use app\common\service\minidrama\MiniDramaVoiceGeneration;
use app\common\service\minidrama\MiniDramaScriptGeneration;
use app\common\service\minidrama\MiniDramaScripts;
use app\common\service\minidrama\MiniDramaShots;
use app\common\service\minidrama\MiniDramaShotVideos;
use app\common\service\minidrama\MiniDramaStores;
use app\common\service\minidrama\MiniDramaSubtitleSettings;
use app\common\service\minidrama\MiniDramaAutoEdit;
use app\common\service\minidrama\MiniDramaTemplateApprovals;
use app\common\service\minidrama\MiniDramaTemplateMaterials;
use app\common\service\minidrama\MiniDramaTemplates;
use app\common\service\minidrama\MiniDramaCanvasTemplates;
use app\common\service\minidrama\MiniDramaVideoMerge;
use app\common\service\minidrama\MiniDramaVideoPlayback;
use app\common\service\model_hub\ModelHubImageClient;
use app\common\service\model_hub\ModelHubVideoClient;
use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use RuntimeException;
use think\Response;
use think\response\Json;
use WpOrg\Requests\Exception as RequestException;

final class MinidramaController extends BaseApiController
{
    private const EDITOR_CAPABILITIES = [
        'supports_generation_progress' => true,
        'supports_inline_shots' => true,
        'supports_reference_materials' => true,
    ];

    public array $notNeedLogin = ['shotVideoPlayback'];

    public function library(): Json
    {
        return $this->run(false, function (int $user): array {
            $kind = (string)$this->request->get('kind', '');
            $result = StorageConfigService::withStoredFileConfigCache(
                fn() => MiniDramaLibrary::catalog($kind, $user, $this->request->get())
            );
            if ($kind === 'role' && $this->request->get('view') !== 'covers') {
                $result['supports_role_voice'] = MiniDramaLibrary::supportsRoleVoice();
                $result['supports_role_management'] = MiniDramaRoleManagement::available();
            }
            return $result;
        });
    }

    public function storeList(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaStores::list($user, $this->request->get()));
    }

    public function storePhotos(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaStores::photos($user, $this->request->post(false)));
    }

    public function storeSave(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaStores::save($user, $this->request->post(false)));
    }

    public function save(): Json
    {
        return $this->run(true, function (int $user): array {
            $data = $this->request->post();
            if (($data['kind'] ?? '') === 'role') {
                // 保留 null 解绑语义，语音字段交给角色服务按原始类型校验。
                $data = array_intersect_key($this->request->post(false), array_flip([
                    'voice_file_id', 'voice_duration', 'voice_source', 'voice_direction', 'voice_text',
                ])) + $data;
            }
            return MiniDramaLibrary::save((string)($data['kind'] ?? ''), $user, $data);
        });
    }

    public function roleVersions(): Json
    {
        return $this->run(false, fn(int $user): array => [
            'items' => MiniDramaRoleManagement::versions($user, $this->request->get('id')),
        ]);
    }

    public function archiveRole(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaRoleManagement::archive($user, $this->request->post(false)));
    }

    public function copyRole(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaRoleManagement::copy($user, $this->request->post(false)));
    }

    public function roleVoiceConfig(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaVoiceGeneration::config(
            $user, $this->request->get('model_id') === MiniDramaVoiceGeneration::HUB_MODEL
        ));
    }

    public function generateRoleVoice(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaVoiceGeneration::submit(
            $user, $this->request->post(false)
        ));
    }

    public function roleVoiceStatus(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaVoiceGeneration::status(
            $user, MiniDramaLibrary::id($this->request->get('id')) ?? throw new InvalidArgumentException('请选择声音任务')
        ));
    }

    public function scripts(): Json
    {
        return $this->run(false, function (int $user): array {
            $id = MiniDramaLibrary::id($this->request->get('project_id'));
            $items = match (true) {
                $this->request->get('view') === 'capabilities' => [],
                $id !== null => [MiniDramaScripts::describe(MiniDramaScripts::project($user, $id), false)],
                default => MiniDramaScripts::list($user),
            };
            return ['items' => $items] + self::EDITOR_CAPABILITIES;
        });
    }

    public function saveScript(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaScripts::save($user, $this->request->post(false)));
    }

    public function scriptProgress(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaGenerationProgress::script($user, $this->request->get()));
    }

    public function roleAudioProgress(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaGenerationProgress::voice($user, $this->request->get()));
    }

    public function saveGenerationProgress(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaGenerationProgress::saveVisuals($user, $this->request->post(false)));
    }

    public function scriptGenerationOptions(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaScriptGeneration::options((int)$this->request->tenantId, $user));
    }

    public function plotSkills(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaPlotSkills::catalog(
            $this->request->get(),
            (int)($this->request->tenantId ?? 0),
            $user
        ));
    }

    public function analyzePlotSkill(): Json
    {
        @ini_set('max_execution_time', '260');
        @set_time_limit(260);
        return $this->run(true, fn(int $user): array => MiniDramaPlotSkills::analyzeFromUrl(
            (int)($this->request->tenantId ?? 0),
            $user,
            $this->request->post(false)
        ));
    }

    public function deletePlotSkill(): Json
    {
        return $this->run(true, function (int $user): array {
            $id = MiniDramaLibrary::id($this->request->post('id'))
                ?? throw new InvalidArgumentException('请选择要删除的爆款剧情');
            return MiniDramaPlotSkills::deleteMine((int)($this->request->tenantId ?? 0), $user, $id);
        });
    }

    public function generateScript(): Json
    {
        @ini_set('max_execution_time', '260');
        @set_time_limit(260);
        return $this->run(true, fn(int $user): array => MiniDramaScriptGeneration::generate($user, $this->request->post(false)));
    }

    public function rewriteTemplateProduct(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaProductRewrite::run($user, $this->request->post(false)));
    }

    public function templates(): Json
    {
        return $this->run(false, function (int $user): array {
            $result = $this->request->get('view') === 'gallery'
                ? MiniDramaTemplates::gallery($user, $this->request->get())
                : MiniDramaTemplates::list($user);
            $canvas = MiniDramaCanvasTemplates::available();
            return $result + ['supports_inline_shots' => true, 'supports_template_projects' => true,
                'supports_template_delete' => true, 'supports_canvas_templates' => $canvas, 'supports_canvas_multishot' => $canvas];
        });
    }

    public function templateDetail(): Json
    {
        return $this->run(false, function (int $user): array {
            $id = MiniDramaLibrary::id($this->request->get('id')) ?? throw new InvalidArgumentException('请选择模板');
            return MiniDramaTemplates::detail($user, $id);
        });
    }

    public function saveTemplate(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaTemplates::save($user, $this->request->post(false)));
    }

    public function deleteTemplate(): Json
    {
        return $this->run(true, function (int $user): array {
            $id = MiniDramaLibrary::id($this->request->post('id'))
                ?? throw new InvalidArgumentException('请选择要删除的模板');
            MiniDramaTemplates::deleteOwned($user, $id);
            return ['id' => $id];
        });
    }

    public function submitTemplateApproval(): Json
    {
        return $this->run(true, fn(int $user): array => [
            'approval' => MiniDramaTemplateApprovals::submit($user, $this->request->post(false)),
        ]);
    }

    public function prepareTemplate(): Json
    {
        return $this->run(true, function (int $user): array {
            $templateId = MiniDramaLibrary::id($this->request->post('template_id'))
                ?? throw new InvalidArgumentException('请指定模板');
            $data = MiniDramaTemplateMaterials::prepare($user, $templateId);
            $data['companion_product_ids'] = MiniDramaLibrary::companionIds($user, $data);
            return $data;
        });
    }

    public function generationRecords(): Json
    {
        return $this->run(false, function (int $user): array {
            $kind = $this->request->get('kind', '');
            if (!is_string($kind)) {
                throw new InvalidArgumentException('任务类型无效');
            }
            return MiniDramaGenerationRecords::list(
                $user,
                $kind === '' ? null : $kind,
                MiniDramaLibrary::id($this->request->get('project_id')),
                MiniDramaLibrary::id($this->request->get('before_id')),
                $this->request->get('resolve_playback', '') === '1'
            ) + ['supports_project_video_merge' => true];
        })->header(['Cache-Control' => 'private, no-store']);
    }

    public function generationImage(): Json
    {
        return $this->run(false, function (int $user): array {
            $jobId = MiniDramaLibrary::id($this->request->get('job_id'))
                ?? throw new InvalidArgumentException('请选择生图任务');
            return MiniDramaGenerationRecords::image($user, $jobId);
        });
    }

    public function shots(): Json
    {
        return $this->run(false, function (int $user): array {
            $projectId = MiniDramaLibrary::id($this->request->get('project_id'))
                ?? throw new InvalidArgumentException('请选择剧本');
            $board = MiniDramaShots::list($user, $projectId);
            if ($this->request->get('view') === 'studio') {
                $board['companion_product_ids'] = MiniDramaLibrary::companionIds($user, $board['project']);
                $board += self::EDITOR_CAPABILITIES;
            }
            return $board;
        });
    }

    public function saveShots(): Json
    {
        // 默认 trim 过滤会把 JSON 布尔值变成字符串。保留原始类型，由分镜服务校验。
        return $this->run(true, fn(int $user): array => MiniDramaShots::save($user, $this->request->post(false)));
    }

    public function imageModels(): Json
    {
        return $this->run(false, static fn(): array => ['models' => ModelHubImageClient::configured()->textImageModels()]);
    }

    public function quoteVisualImage(): Json
    {
        return $this->run(true, fn(int $user): array => \app\common\service\minidrama\MiniDramaVisualImages::quote(
            $user,
            $this->request->post(false)
        ));
    }

    public function generateVisualImage(): Json
    {
        return $this->run(true, fn(int $user): array => \app\common\service\minidrama\MiniDramaVisualImages::submit(
            $user,
            $this->request->post(false)
        ));
    }

    public function visualImageStatus(): Json
    {
        return $this->run(false, function (int $user): array {
            $id = MiniDramaLibrary::id($this->request->get('id'))
                ?? throw new InvalidArgumentException('请选择生图任务');
            return \app\common\service\minidrama\MiniDramaVisualImages::status($user, $id);
        });
    }

    public function optimizeProductInput(): Json
    {
        @ini_set('max_execution_time', '90');
        @set_time_limit(90);
        return $this->run(true, fn(int $user): array => \app\common\service\minidrama\MiniDramaProductInputOptimizer::optimize(
            $user,
            $this->request->post(false)
        ));
    }

    public function quoteRoleImage(): Json
    {
        return $this->run(true, function (int $user): array {
            return MiniDramaRoleImages::quote($user, $this->roleId($this->request->post()), ...$this->options());
        });
    }

    public function generateRoleImage(): Json
    {
        return $this->run(true, function (int $user): array {
            $data = $this->request->post();
            $requestId = $data['request_id'] ?? null;
            if (!is_string($requestId)) {
                throw new InvalidArgumentException('请填写请求号');
            }
            return ['job' => MiniDramaRoleImages::submit($user, $this->roleId($data), $requestId, ...$this->options())];
        });
    }

    public function roleImageStatus(): Json
    {
        return $this->run(false, function (int $user): array {
            $data = $this->request->get();
            return ['job' => MiniDramaRoleImages::status($user, $this->roleId($data), MiniDramaLibrary::id($data['job_id'] ?? null))];
        });
    }

    public function quoteProductImage(): Json
    {
        return $this->run(true, fn(): array => MiniDramaProductImages::quote(...$this->imageOptions($this->request->post())));
    }

    public function generateProductImage(): Json
    {
        return $this->run(true, function (int $user): array {
            $data = $this->request->post();
            $requestId = $data['request_id'] ?? null;
            if (!is_string($requestId)) {
                throw new InvalidArgumentException('请填写请求号');
            }
            $referenceAsset = MiniDramaLibrary::id($data['reference_asset_id'] ?? null)
                ?? throw new InvalidArgumentException('请选择已上传的商品参考照片');
            return ['job' => MiniDramaProductImages::submit(
                $user, $this->productId($data), $referenceAsset, $requestId, ...$this->imageOptions($data)
            )];
        });
    }

    public function productImageStatus(): Json
    {
        return $this->run(false, function (int $user): array {
            $data = $this->request->get();
            return ['job' => MiniDramaProductImages::status($user, $this->productId($data), MiniDramaLibrary::id($data['job_id'] ?? null))];
        });
    }

    public function subtitleSettings(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaSubtitleSettings::read(
            $user, $this->request->get('project_id')
        ));
    }

    public function saveSubtitleSettings(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaSubtitleSettings::save(
            $user, $this->request->post(false)
        ));
    }

    public function videoModels(): Json
    {
        return $this->run(false, static fn(): array => ['models' => ModelHubVideoClient::configured()->textVideoModels(includeReferenceLimits: true)]);
    }

    public function estimateDraftVideo(): Json
    {
        return $this->run(true, fn(): array => MiniDramaShotVideos::estimateDraft($this->request->post(false)));
    }

    public function quoteShotVideo(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaShotVideos::quote($user, $this->request->post(false)));
    }

    public function generateShotVideo(): Json
    {
        return $this->run(true, fn(int $user): array => ['job' => MiniDramaShotVideos::submit($user, $this->request->post(false))]);
    }

    public function registerAutoEdit(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaAutoEdit::register($user, $this->request->post(false)));
    }

    public function autoEditStatus(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaAutoEdit::status(
            $user, MiniDramaLibrary::id($this->request->get('id')) ?? 0
        ));
    }

    public function cancelAutoEdit(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaAutoEdit::cancel(
            $user, MiniDramaLibrary::id($this->request->post('id')) ?? 0
        ));
    }

    public function shotVideoStatus(): Json
    {
        return $this->run(false, fn(int $user): array => ['job' => MiniDramaShotVideos::status($user, $this->request->get())]);
    }

    public function projectVideoRecords(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaShotVideos::projectRecords($user, $this->request->get()));
    }

    public function projectEditHistory(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaEditHistory::list($user, $this->request->get()));
    }

    public function hideProjectEdit(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaEditHistory::hide($user, $this->request->post(false)));
    }

    public function saveProjectEditNotes(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaEditHistory::saveNotes($user, $this->request->post(false)));
    }

    public function projectVideoMerge(): Json
    {
        return $this->run(false, fn(int $user): array => MiniDramaVideoMerge::status(
            $user, MiniDramaLibrary::id($this->request->get('project_id')) ?? throw new InvalidArgumentException('请选择剧本')
        ));
    }

    public function mergeProjectVideos(): Json
    {
        return $this->run(true, fn(int $user): array => MiniDramaVideoMerge::submit(
            $user, MiniDramaLibrary::id($this->request->post('project_id')) ?? throw new InvalidArgumentException('请选择剧本'),
            $this->request->post('revision')
        ));
    }

    public function shotVideoContent(): Response
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求')->code(405);
        }
        $user = (int)($this->request->userId ?? 0);
        if ($user <= 0 || (int)($this->request->tenantId ?? 0) <= 0) {
            return $this->fail('请先登录')->code(401);
        }
        try {
            $media = MiniDramaShotVideos::content($user, $this->request->get());
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage())->code(404);
        } catch (RuntimeException $error) {
            return $this->fail($error->getMessage())->code(502);
        } catch (RequestException) {
            return $this->fail('暂时无法从 Model Hub 读取视频')->code(502);
        }
        if ($media === null) {
            return $this->fail('视频尚未完成')->code(409);
        }
        return response($media['body'], 200, [
            'Content-Type' => $media['type'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function shotVideoPlayback(): Response
    {
        if (!$this->request->isGet()) {
            return $this->fail('仅支持 GET 请求')->code(405);
        }
        $tenant = (int)($this->request->tenantId ?? 0);
        $claims = MiniDramaVideoPlayback::verify($tenant, $this->request->get('ticket'));
        $user = (int)($this->request->userId ?? 0);
        $userTenant = (int)($this->request->userInfo['tenant_id'] ?? 0);
        if ($claims === null || ($user > 0 && ($user !== $claims['user_id'] || $userTenant !== $tenant))) {
            return $this->fail('播放链接无效或已过期')->code(403)->header(['Cache-Control' => 'private, no-store']);
        }

        try {
            $media = MiniDramaShotVideos::content($claims['user_id'], $claims, $claims['video_hash']);
        } catch (InvalidArgumentException) {
            return $this->fail('视频不存在')->code(404);
        } catch (RuntimeException | RequestException) {
            return $this->fail('暂时无法读取视频')->code(502);
        }
        if ($media === null) {
            return $this->fail('视频暂不可播放')->code(404);
        }

        $downloadJob = $this->request->get('download') === '1' ? $claims['job_id'] : null;
        return MiniDramaVideoPlayback::response($media, (string)$this->request->header('range', ''), $downloadJob);
    }

    private function roleId(array $data): int
    {
        return MiniDramaLibrary::id($data['role_id'] ?? null) ?? throw new InvalidArgumentException('请选择人物');
    }

    private function productId(array $data): int
    {
        return MiniDramaLibrary::id($data['product_id'] ?? null) ?? throw new InvalidArgumentException('请选择商品');
    }

    private function options(): array
    {
        // 保留 JSON 原始布尔类型，默认 trim 会把它转换为字符串。
        $raw = $this->request->post(false) + ['three_view' => false];
        if (!is_bool($raw['three_view'])) {
            throw new InvalidArgumentException('three_view 必须是布尔值');
        }
        $referenceAssetId = MiniDramaLibrary::id($raw['reference_asset_id'] ?? null);
        return [...$this->imageOptions($this->request->post()), $raw['three_view'], $referenceAssetId];
    }

    private function imageOptions(array $data): array
    {
        $provider = $data['provider'] ?? null;
        $model = $data['model'] ?? null;
        $size = $data['size'] ?? null;
        if (!ModelHubImageClient::isRoute($provider, $model) || !ModelHubImageClient::isSize($size)) {
            throw new InvalidArgumentException('请选择生成模型和分辨率');
        }
        return [$provider, $model, $size];
    }

    private function run(bool $post, callable $action): Json
    {
        if ($post ? !$this->request->isPost() : !$this->request->isGet()) {
            return $this->fail($post ? '仅支持 POST 请求' : '仅支持 GET 请求');
        }
        $user = (int)($this->request->userId ?? 0);
        if ($user <= 0 || (int)($this->request->tenantId ?? 0) <= 0) {
            return $this->fail('请先登录');
        }
        try {
            return $this->data($action($user))->header(['Cache-Control' => 'no-store']);
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
