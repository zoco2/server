<?php
namespace app\api\controller;

use app\api\controller\concern\ReadsWorkspaceLibrary;
use app\api\logic\file\FileLogic;
use app\common\service\WorkspaceCapabilities;
use app\common\service\WorkspaceLibrary;
use app\common\service\WorkspaceAssetService;
use app\common\service\WorkspaceSmartEditAssetService;
use app\common\service\storage\StorageConfigService;
use app\common\service\UploadService;
use app\common\enum\FileEnum;
use InvalidArgumentException;

/** Shared account asset library, independent of any single installed AI app. */
class WorkspaceAssetController extends BaseApiController
{
    use ReadsWorkspaceLibrary;

    public function capabilities()
    {
        return $this->readLibrary([WorkspaceCapabilities::class, 'read']);
    }

    public function feed()
    {
        return $this->readLibrary([WorkspaceLibrary::class, 'feed']);
    }

    public function canvas() { return $this->respond(fn($t, $u) => \app\common\service\WorkspaceCanvasAssetService::lists($t, $u, (int)$this->request->get('page_no', 1), (string)$this->request->get('kind', 'task'))); }
    public function smartEdit()
    {
        if (!$this->request->isGet()) {
            return $this->fail('请使用 GET 请求');
        }
        return $this->respond(function ($tenant, $user) {
            $keyword = $this->request->get('keyword', '', null);
            if (!is_string($keyword)) {
                throw new InvalidArgumentException('作品关键词格式无效');
            }
            $groupId = $this->request->get('work_group_id', null, null);
            if ($groupId !== null) {
                $groupId = filter_var($groupId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($groupId === false) {
                    throw new InvalidArgumentException('成片组编号无效');
                }
            }
            return WorkspaceSmartEditAssetService::lists(
                $tenant, $user, (int)$this->request->get('page_no', 1),
                (int)$this->request->get('page_size', 100), trim($keyword), $groupId
            );
        });
    }

    public function state()
    {
        return $this->respond(fn($t, $u) => (string)$this->request->get('flags_only', '') === '1'
            ? WorkspaceAssetService::flags($t, $u)
            : WorkspaceAssetService::read($t, $u));
    }

    public function taskPages()
    {
        if (!$this->request->isGet()) return $this->fail('请使用 GET 请求');
        return $this->respond(function ($tenant, $user) {
            $sources = $this->request->get('sources', '', null);
            if (!is_string($sources)) throw new InvalidArgumentException('作品来源无效');
            return WorkspaceAssetService::taskPages(
                $tenant, $user, explode(',', $sources), (int)$this->request->get('page_no', 1)
            );
        });
    }

    public function uploads()
    {
        return $this->respond(function ($tenant, $user) {
            $params = $this->request->get();
            if (isset($params['type'])) {
                return WorkspaceAssetService::materialPage($tenant, $user, $params);
            }
            // 成片库仍按原协议混合读取上传记录。
            return WorkspaceAssetService::uploads(
                $tenant, $user, min(10000, max(1, (int)($params['page_no'] ?? 1))),
                $params['cid'] ?? null, (string)($params['include_finished'] ?? '') === '1'
            );
        });
    }
    public function finishedUploads()
    {
        return $this->respond(fn($t, $u) => WorkspaceAssetService::finishedUploads(
            $t, $u, $this->request->get('kind'), $this->request->get('work_group_id'),
            max(1, (int)$this->request->get('page', 1)), min(100, max(1, (int)$this->request->get('page_size', 48)))
        ));
    }

    public function groupedAvatarVideos()
    {
        return $this->respond(fn($t, $u) => WorkspaceAssetService::groupedAvatarVideos(
            $t, $u, $this->request->get('work_group_id'),
            max(1, (int)$this->request->get('page', 1)), min(100, max(1, (int)$this->request->get('page_size', 48)))
        ));
    }

    public function update() { return $this->respond(fn($t, $u) => WorkspaceAssetService::update($t, $u, $this->request->post()), true); }
    public function label() { return $this->respond(fn($t, $u) => \app\common\service\WorkspaceAssetLabelService::change($t, $u, $this->request->post()), true); }
    public function upload()
    {
        return $this->respond(function ($t, $u) {
            $file = $this->request->file('file');
            if (!$file || $file->getSize() > 100 * 1024 * 1024) throw new InvalidArgumentException('请选择100MB以内的图片、视频或音频');
            $kind = $this->request->post('finished_kind', '');
            if (!in_array($kind, ['', 'image', 'video'], true)) {
                throw new InvalidArgumentException('成片类型无效');
            }
            $origin = $kind === '' ? 'local' : 'finished';
            $folder = $kind === '' ? $this->request->post('cid', 0) : 0;
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
            $ext = strtolower($file->getOriginalExtension());
            $store = fn(callable $upload) => $kind === '' ? $upload() : WorkspaceAssetService::storeFinishedUpload(
                $t, $u, $kind, $this->request->post('work_group_id', 0), $upload
            );
            if ($kind !== 'video' && in_array($ext, ['jpg','jpeg','png','webp','gif'], true) && @getimagesize($file->getPathname())) {
                return $store(fn() => UploadService::image(FileLogic::uploadCid(FileEnum::IMAGE_TYPE, $folder), $u, FileEnum::SOURCE_USER, uploadOrigin: $origin));
            }
            if ($kind !== 'image' && in_array($ext, ['mp4','mov','webm'], true) && str_starts_with($mime, 'video/')) {
                $type = $ext === 'webm' ? FileEnum::FILE_TYPE : FileEnum::VIDEO_TYPE;
                $cid = FileLogic::uploadCid($type, $folder);
                return $store(fn() => $ext === 'webm' ? UploadService::file($cid, $u, FileEnum::SOURCE_USER, uploadOrigin: $origin)
                    : UploadService::video($cid, $u, FileEnum::SOURCE_USER, uploadOrigin: $origin));
            }
            if ($kind !== '') {
                throw new InvalidArgumentException($kind === 'image' ? '请选择支持的图片格式' : '请选择 MP4、MOV 或 WebM 视频');
            }
            // 音频是独立类型（type=40），与图片、视频同级，有自己的分组和列表页签。
            if (in_array($ext, self::AUDIO_EXTENSIONS, true) && str_starts_with((string)$mime, 'audio/')) {
                $cid = FileLogic::uploadCid(FileEnum::AUDIO_TYPE, $this->request->post('cid', 0));
                return UploadService::audio($cid, $u, FileEnum::SOURCE_USER);
            }
            throw new InvalidArgumentException('请选择支持的图片、视频或音频格式');
        }, true);
    }

    /** 允许上传的音频扩展名；与 config/project.php 的 file_file 白名单保持一致 */
    private const AUDIO_EXTENSIONS = ['mp3', 'wav', 'm4a', 'aac', 'ogg', 'flac', 'opus'];

    private function respond(callable $action, bool $write = false)
    {
        try {
            $tenant = (int)($this->userInfo['tenant_id'] ?? 0);
            if (!$this->userId || $tenant <= 0 || (int)$this->request->tenantId !== $tenant) throw new InvalidArgumentException('账号与租户不匹配，请重新登录');
            if ($write && !$this->request->isPost()) throw new InvalidArgumentException('请使用POST请求');
            $result = $write ? $action($tenant, $this->userId)
                : StorageConfigService::withStoredFileConfigCache(fn() => $action($tenant, $this->userId));
            return $this->data($result);
        } catch (\Throwable $e) {
            return $this->fail($e instanceof InvalidArgumentException ? $e->getMessage() : '资产服务暂不可用，请稍后重试');
        }
    }
}
