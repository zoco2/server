<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

require_once __DIR__ . '/MiniDramaSmartReview.php';

use app\platformapi\logic\auth\AuthLogic;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;

/** 每次试写对应一条独立记录，仅接受本管理员已完成的分析任务。 */
final class MiniDramaPlotTrials
{
    public const TABLE = 'minidrama_plot_trial';

    public static function query(?int $admin = null)
    {
        $query = Db::name(self::TABLE)->where('environment', MiniDramaPlotAnalysisJobs::environment());
        return $admin === null ? $query : $query->where('admin_id', $admin);
    }

    public static function allowed(int $admin, bool $smart = false): bool
    {
        $actor = Db::name('admin')->where(['id'=>$admin, 'disable'=>0])->whereNull('delete_time')->field('id,root')->find();
        if (!$actor) {
            return false;
        }
        if ($actor['root']) {
            return true;
        }
        $auth = AuthLogic::getAuthByAdminId($admin);
        if ($smart) {
            return in_array('minidrama.plotSkill/trial', $auth, true)
                || in_array('minidrama.plotSkill/extractPrompt', $auth, true);
        }
        return !array_diff(['minidrama.plotSkill/analyze','minidrama.plotSkill/trial'], $auth);
    }

    public static function skill(int $admin, int $job): array
    {
        $analysis = MiniDramaPlotAnalysisJobs::detail($admin, $job);
        if ($analysis['status'] !== 'succeeded' || empty($analysis['result']['skill_prompt'])) {
            throw new InvalidArgumentException('请先完成爆款剧情分析');
        }
        // 结果随原分析任务只写一次。使用提炼时的 Skill，不依赖是否已上架或后来修改的预设。
        return $analysis['result'];
    }

    public static function read(int $admin, array $input): array
    {
        $isSmart = ($input['mode'] ?? '') === 'smart';
        if ($isSmart) {
            $job = 0;
            $smartPrompt = MiniDramaPlotModelPrompts::current(MiniDramaPlotModelPrompts::TARGET_SMART_PLOT);
            $skill = [
                'title' => '智能模式（V' . $smartPrompt['version'] . '）',
                'skill_prompt' => $smartPrompt['prompt'],
            ];
        } else {
            $job = MiniDramaLibrary::id($input['job_id'] ?? null) ?? throw new InvalidArgumentException('请选择分析任务');
            $skill = self::skill($admin, $job);
        }
        if (array_key_exists('library', $input)) {
            return MiniDramaPlotTrialMaterials::choices($input);
        }
        $items = self::query($admin)->where('job_id', $job)->order('id','desc')->limit(20)
            ->field('id,brief,ratio,seconds,status,error,create_time,update_time,result,materials')->select()->toArray();
        foreach ($items as &$row) {
            $row['materials'] = MiniDramaPlotTrialMaterials::decode($row['materials']) ?: null;
            if (is_string($row['result'])) {
                $row['result'] = json_decode($row['result'], true, 32, JSON_THROW_ON_ERROR);
            }
        }
        unset($row);
        return [
            'items' => $items,
            'skill' => array_intersect_key($skill, ['title'=>true,'skill_prompt'=>true]),
            'recent_stores' => MiniDramaPlotTrialMaterials::recentStores($admin),
        ];
    }

    public static function submit(int $admin, array $input): array
    {
        $isSmart = ($input['mode'] ?? '') === 'smart';
        if ($isSmart) {
            $job = 0;
        } else {
            $job = MiniDramaLibrary::id($input['job_id'] ?? null) ?? throw new InvalidArgumentException('请选择分析任务');
            self::skill($admin, $job);
        }
        if (($input['action'] ?? '') !== 'script') {
            throw new InvalidArgumentException('仅支持生成剧本');
        }
        $brief = is_string($input['brief'] ?? null) ? trim($input['brief']) : '';
        $seconds = MiniDramaLibrary::id($input['seconds'] ?? null);
        $ratio = $input['ratio'] ?? '';
        $request = $input['request_id'] ?? '';
        if (!preg_match('/\S/u', $brief) || mb_strlen($brief) > 1000) {
            throw new InvalidArgumentException('请填写 1 至 1000 字的测试主题');
        }
        if (!in_array($seconds, MiniDramaPlotTrialScript::DURATIONS, true) || !in_array($ratio, ['9:16','16:9'], true)) {
            throw new InvalidArgumentException('请检查时长和画幅');
        }
        if (!is_string($request) || !preg_match('/\A[a-zA-Z0-9_-]{12,64}\z/', $request)) {
            throw new InvalidArgumentException('无效的提交编号');
        }
        $materials = MiniDramaPlotTrialMaterials::selection($input['materials'] ?? null);
        return Db::transaction(static function () use ($admin, $job, $brief, $ratio, $seconds, $request, $materials) {
            if (!Db::name('admin')->where(['id'=>$admin,'disable'=>0])->whereNull('delete_time')->field('id')->lock(true)->find()) {
                throw new InvalidArgumentException('当前管理员不可用');
            }
            $data = ['job_id'=>$job,'brief'=>$brief,'seconds'=>$seconds,'ratio'=>$ratio];
            $matches = static fn(array $row): bool => !array_diff_assoc($data, $row)
                && MiniDramaPlotTrialMaterials::selection(MiniDramaPlotTrialMaterials::decode($row['materials'])) === $materials;
            $same = self::query($admin)->where('request_id', $request)->find();
            if ($same && !$matches($same)) {
                throw new InvalidArgumentException('该提交编号已被使用，请刷新后重试');
            }
            if (!$same) {
                // 同一主题可同时比较不同商品或选角，只有素材及本次用途也一致才合并。
                $pending = self::query($admin)->where($data)->whereIn('status', ['queued','writing'])
                    ->field('id,job_id,brief,seconds,ratio,status,materials')->select();
                foreach ($pending as $row) {
                    if ($matches($row)) {
                        $same = $row;
                        break;
                    }
                }
            }
            if ($same) {
                return ['id'=>(int)$same['id'], 'status'=>$same['status'], 'reused'=>true];
            }
            $snapshot = MiniDramaPlotTrialMaterials::snapshot($materials);
            $selected = MiniDramaPlotTrialMaterials::decode($snapshot);
            MiniDramaSmartReview::prepare([
                '故事灵感' => $brief, '商品' => $selected['product'] ?? null,
                '门店' => $selected['store'] ?? null, '人物' => $selected['roles'] ?? [],
            ]);
            $now = time();
            $id = Db::name(self::TABLE)->insertGetId($data + [
                'materials' => $snapshot,
                'environment'=>MiniDramaPlotAnalysisJobs::environment(),'admin_id'=>$admin,'request_id'=>$request,
                'status'=>'queued','create_time'=>$now,'update_time'=>$now,
            ]);
            return ['id'=>(int)$id,'status'=>'queued','reused'=>false];
        });
    }
}
