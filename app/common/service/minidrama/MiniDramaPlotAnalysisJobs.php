<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\platformapi\logic\auth\AuthLogic;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use Throwable;

/** 请求只负责入队，独立 Workerman 进程处理视频和模型调用。 */
final class MiniDramaPlotAnalysisJobs
{
    public const TABLE = 'minidrama_plot_analysis_job';
    private const RUNNING = ['resolving', 'analyzing'];
    private const ACTIVE = ['queued', 'resolving', 'analyzing'];
    private const FIELDS = 'id,source_url,caption,prompt_version,status,title,error,create_time,update_time';
    private const INTERRUPTED = '分析进程中断或超时，未自动重试。请确认平台用量后再试。';

    public static function environment(): string
    {
        $env = config('mns.environment');
        if (!in_array($env, ['development', 'production'], true)) {
            throw new RuntimeException('请检查分析任务的运行环境');
        }
        return $env;
    }

    private static function jobs(?int $admin = null)
    {
        $query = Db::name(self::TABLE)->where('environment', self::environment());
        if ($admin !== null) {
            $query->where('admin_id', $admin);
        }
        return $query;
    }

    public static function submit(int $admin, array $input): array
    {
        $fileId = MiniDramaLibrary::id($input['video_file_id'] ?? null);
        if ($fileId !== null) {
            if (trim((string)($input['url'] ?? '')) !== '') {
                throw new InvalidArgumentException('请只选择一个视频来源');
            }
            MiniDramaPlotSkillLinkAnalyzer::assertSafeOutboundUrl(MiniDramaPlotVideo::url($fileId), false);
            $source = ['url' => MiniDramaPlotVideo::PREFIX . $fileId, 'share_caption' => ''];
        } else {
            $source = MiniDramaPlotSkillLinkAnalyzer::extractShareInput((string)($input['url'] ?? ''), false);
            MiniDramaPlotSkillLinkAnalyzer::assertSafeOutboundUrl($source['url'], false);
        }
        $request = (string)($input['request_id'] ?? bin2hex(random_bytes(16)));
        if (!preg_match('/\A[a-zA-Z0-9_-]{12,64}\z/', $request)) {
            throw new InvalidArgumentException('无效的提交编号，请刷新页面再试');
        }
        return Db::transaction(static function () use ($admin, $source, $request) {
            // 只在提交的短事务内锁定当前管理员，防止跨标签页重复消耗额度。
            if (!self::admin($admin)->lock(true)->find()) {
                throw new InvalidArgumentException('当前管理员不可用');
            }
            $same = self::jobs($admin)->where('request_id', $request)->find();
            if ($same && $same['source_url'] !== $source['url']) {
                throw new InvalidArgumentException('该提交编号已被使用');
            }
            $same ??= self::jobs($admin)->whereIn('status', self::ACTIVE)
                ->where('source_url', $source['url'])->find();
            if ($same) {
                return ['id' => (int)$same['id'], 'status' => $same['status'], 'reused' => true];
            }
            $rules = MiniDramaPlotPromptVersions::current();
            $now = time();
            $id = Db::name(self::TABLE)->insertGetId([
                'admin_id' => $admin, 'environment' => self::environment(), 'request_id' => $request,
                'source_url' => $source['url'], 'caption' => $source['share_caption'],
                'prompt_version' => $rules['version'], 'prompt_rules' => $rules['prompt'],
                'status' => 'queued', 'create_time' => $now, 'update_time' => $now,
            ]);
            return ['id' => (int)$id, 'status' => 'queued', 'reused' => false];
        });
    }

    private static function admin(int $id)
    {
        return Db::name('admin')->where('id', $id)->where('disable', 0)->whereNull('delete_time')->field('id,root');
    }

    private static function canAnalyze(int $admin): bool
    {
        $owner = self::admin($admin)->find();
        return $owner && ($owner['root'] || in_array('minidrama.plotSkill/analyze', AuthLogic::getAuthByAdminId($admin), true));
    }

    public static function mediaJob(int $admin, int $id): ?array
    {
        return self::canAnalyze($admin)
            ? self::jobs($admin)->where('id', $id)->field('id,source_url,create_time')->find()
            : null;
    }

    public static function listing(int $admin, array $input): array
    {
        $query = self::jobs($admin);
        $count = (int)(clone $query)->count();
        $page = max(1, min((int)ceil($count / 20), (int)($input['page_no'] ?? 1)));
        $active = (int)(clone $query)->whereIn('status', self::ACTIVE)->count();
        $items = $query->field(self::FIELDS)->order('id', 'desc')->page($page, 20)->select()->toArray();
        foreach ($items as $index => $job) {
            $items[$index] = self::describe($admin, $job);
        }
        return ['items' => $items, 'active' => $active, 'count' => $count, 'page_no' => $page,
            'categories' => MiniDramaPlotSkills::CATEGORIES];
    }

    public static function detail(int $admin, int $id): array
    {
        $job = self::jobs($admin)->where('id', $id)->field(self::FIELDS . ',result')->find();
        if (!$job) {
            throw new InvalidArgumentException('找不到此分析任务');
        }
        if (is_string($job['result'])) {
            $job['result'] = json_decode($job['result'], true, 32, JSON_THROW_ON_ERROR);
        }
        if (is_array($job['result'])) {
            $job['result'] = MiniDramaPlotVideo::describe($job['result']);
        }
        return self::describe($admin, $job);
    }

    private static function describe(int $admin, array $job): array
    {
        // 票据依赖任务原始标识。列表轮询不重新签发原片地址。
        $job += MiniDramaPlotMedia::links($admin, $job);
        $id = MiniDramaPlotVideo::id($job['source_url']);
        if ($id !== null) {
            $job['source_url'] = '';
            $job['video_file_id'] = $id;
        }
        return $job;
    }

    private static function expire(): void
    {
        // 服务重启后只标记失联任务。上游可能已经接受模型请求，不自动再扣费。
        $now = time();
        self::jobs()->whereIn('status', self::RUNNING)->where('update_time', '<', $now - 900)
            ->update(['status' => 'failed', 'error' => self::INTERRUPTED, 'update_time' => $now]);
    }

    public static function work(?callable $analyzer = null): bool
    {
        self::expire();
        $job = self::jobs()->where('status', 'queued')->order('id', 'asc')->find();
        if (!$job) {
            return false;
        }
        $admin = (int)$job['admin_id'];
        $owned = static fn() => self::jobs($admin)->where('id', $job['id']);
        if (!$owned()->where('status', 'queued')->update(['status' => 'resolving', 'update_time' => time()])) {
            return false;
        }
        $modelStarted = false;
        $onVideoReady = static function (string $video = '') use ($owned, $job, $admin, &$modelStarted): void {
            if ($video !== '') {
                try {
                    MiniDramaPlotMedia::store($admin, $job, static function (string $path) use ($video) {
                        MiniDramaPlotSkillLinkAnalyzer::downloadPreview($video, $path);
                    });
                } catch (Throwable) {
                    // 可选预览失败不能中断提炼，也不记录含签名的上游媒体地址。
                    error_log('[minidrama-plot-analysis] preview unavailable for job ' . (int)$job['id']);
                }
            }
            if (!$owned()->where('status', 'resolving')->update(['status' => 'analyzing', 'update_time' => time()])) {
                throw new RuntimeException(self::INTERRUPTED);
            }
            $modelStarted = true;
        };
        try {
            if (!self::canAnalyze($admin)) {
                throw new InvalidArgumentException('管理员已停用或失去平台分析权限');
            }
            $fileId = MiniDramaPlotVideo::id($job['source_url']);
            $input = $fileId !== null ? ['video_file_id' => $fileId]
                : ['url' => $job['source_url'], 'caption' => $job['caption']];
            $draft = $analyzer ? $analyzer($input, $onVideoReady)
                : MiniDramaPlotSkillLinkAnalyzer::analyzeForPlatform($input, null, $onVideoReady, $job['prompt_rules'] ?? null);
            if (!$modelStarted || empty($draft['skill_prompt'])) {
                throw new RuntimeException('模型没有返回可用的 Skill 指令，请重试');
            }
            $update = [
                'status' => 'succeeded', 'title' => $draft['title'] ?? '',
                'result' => json_encode($draft, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ];
        } catch (Throwable $e) {
            // 不将第三方原始异常、签名地址或数据库详情下发页面。
            $error = $modelStarted ? '模型请求中断或超时，请确认平台用量后再试。'
                : '视频解析失败，请检查作品是否公开，或使用 MP4 直链。';
            if (in_array(get_class($e), [InvalidArgumentException::class, RuntimeException::class], true)
                && preg_match('/\A(请粘贴|上传的视频不可用|平台未能|没有获取|链接域名|模型未|模型没有|管理员已|请在 Server|分析进程)/u', $e->getMessage())) {
                $error = mb_substr($e->getMessage(), 0, 320);
            }
            $update = ['status' => 'failed', 'error' => $error];
        }
        $owned()->whereIn('status', self::RUNNING)->update($update + ['update_time' => time()]);
        return true;
    }
}
