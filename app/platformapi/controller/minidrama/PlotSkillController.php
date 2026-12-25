<?php

declare(strict_types=1);

namespace app\platformapi\controller\minidrama;

use app\common\cache\AdminAuthCache;
use app\common\service\minidrama\MiniDramaLibrary;
use app\common\service\minidrama\MiniDramaPlotAudience;
use app\common\service\minidrama\MiniDramaPlotAnalysisJobs;
use app\common\service\minidrama\MiniDramaPlotModelPrompts;
use app\common\service\minidrama\MiniDramaPlotSkills;
use app\common\service\minidrama\MiniDramaPlotPromptVersions;
use app\common\service\minidrama\MiniDramaPlotMedia;
use app\common\service\minidrama\MiniDramaPlotTrials;
use app\platformapi\controller\BaseAdminController;
use InvalidArgumentException;
use RuntimeException;
use think\response\Json;

/** 平台级统一「爆款剧情」创作 Skill 预设管理接口。 */
final class PlotSkillController extends BaseAdminController
{
    // 原生 <video> / <img> 不能附加登录请求头。仅该动作以短时单素材票据鉴权。
    public array $notNeedLogin = ['media'];

    public function media(): \think\Response
    {
        $method = $this->request->method();
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return response('', 405, ['Allow' => 'GET, HEAD']);
        }
        return MiniDramaPlotMedia::serve($this->request->get('ticket'), (string)$this->request->header('range', ''), $method === 'HEAD');
    }

    public function categories(): Json
    {
        return $this->respond('GET', static fn(): array => [
            'categories' => MiniDramaPlotSkills::CATEGORIES,
            'assets' => MiniDramaPlotSkills::ASSETS,
        ]);
    }

    public function extractPrompt(): Json
    {
        return $this->respond('GET', static function (array $input): array {
            $target = MiniDramaPlotModelPrompts::normalizeTarget($input['target'] ?? '');
            if (isset($input['id'])) {
                return MiniDramaPlotModelPrompts::detail($target, self::requireVersionId($input));
            }
            return MiniDramaPlotModelPrompts::settings($target) + ['categories' => MiniDramaPlotSkills::CATEGORIES];
        });
    }

    public function savePrompt(): Json
    {
        return $this->respond('POST', function (array $input): array {
            if (!$this->allowed('extractPrompt')) {
                throw new InvalidArgumentException('请先取得查看模型指令的权限');
            }
            return MiniDramaPlotModelPrompts::save($this->adminId, $input);
        });
    }

    public function lists(): Json
    {
        return $this->respond('GET', static fn(array $input): array => MiniDramaPlotSkills::adminList($input));
    }

    public function records(): Json
    {
        return $this->respond('GET', static fn(array $input): array => isset($input['id'])
            ? MiniDramaPlotSkills::recordDetail(self::requireId($input))
            : MiniDramaPlotSkills::adminList($input, true));
    }

    public function recipients(): Json
    {
        return $this->respond('GET', fn(array $input): array => MiniDramaPlotAudience::search($input, $this->adminId));
    }

    public function analyze(): Json
    {
        if ($this->request->method() === 'GET') {
            return $this->respond('GET', fn(array $input): array => isset($input['id'])
                ? MiniDramaPlotAnalysisJobs::detail($this->adminId, self::requireId($input))
                : MiniDramaPlotAnalysisJobs::listing($this->adminId, $input));
        }
        return $this->respond('POST', fn(array $input): array => MiniDramaPlotAnalysisJobs::submit($this->adminId, $input));
    }

    public function trial(): Json
    {
        $read = $this->request->method() === 'GET';
        return $this->respond($read ? 'GET' : 'POST', function (array $input) use ($read): array {
            $isSmart = ($input['mode'] ?? '') === 'smart';
            if ($isSmart) {
                if (!$this->allowed('trial') && !$this->allowed('extractPrompt')) {
                    throw new InvalidArgumentException('请先取得模型指令或测试生成权限');
                }
            } elseif (!$this->allowed('analyze') || !$this->allowed('trial')) {
                throw new InvalidArgumentException('请先取得平台分析和测试生成权限');
            }
            return $read ? MiniDramaPlotTrials::read($this->adminId, $input)
                : MiniDramaPlotTrials::submit($this->adminId, $input);
        });
    }

    public function detail(): Json
    {
        return $this->respond('GET', function (array $input): array {
            $item = MiniDramaPlotSkills::adminDetail(self::requireId($input));
            if (!$this->allowed('recipients')) {
                $item['recipients'] = [];
            }
            return $item;
        });
    }

    public function save(): Json
    {
        return $this->respond('POST', function (array $input): array {
            if (!isset($input['audience']) || !in_array($input['enabled'] ?? null, [0, 1, '0', '1'], true)) {
                throw new InvalidArgumentException('请明确选择开放范围与上架状态');
            }
            $existing = null;
            if (isset($input['id'])) {
                if (!$this->allowed('detail') || empty($input['update_time'])) {
                    throw new InvalidArgumentException('请从有权限的预设详情页重新编辑');
                }
                $existing = MiniDramaPlotSkills::adminDetail(self::requireId($input));
            }
            if (($input['audience'] === 'selected' || ($existing['audience'] ?? '') === 'selected')
                && !$this->allowed('recipients')) {
                throw new InvalidArgumentException('没有配置指定用户的权限');
            }
            if (((int)$input['enabled'] || !empty($existing['enabled'])) && !$this->allowed('status')) {
                throw new InvalidArgumentException('没有修改已上架预设的权限');
            }
            $saved = MiniDramaPlotSkills::adminSave($input, $this->adminId);
            return ['id' => $saved['id']];
        });
    }

    public function status(): Json
    {
        return $this->respond('POST', static function (array $input): array {
            if (!in_array($input['enabled'] ?? null, [0, 1, '0', '1'], true)) {
                throw new InvalidArgumentException('请选择正确的上架状态');
            }
            return MiniDramaPlotSkills::adminStatus(self::requireId($input), (bool)$input['enabled']);
        });
    }

    public function delete(): Json
    {
        return $this->respond('POST', static fn(array $input): array =>
            MiniDramaPlotSkills::adminDelete(self::requireId($input)));
    }

    public function extract(): Json
    {
        return $this->respond('POST', static fn(array $input): array => MiniDramaPlotSkills::extractDraft($input));
    }

    private function allowed(string $action): bool
    {
        return (int)($this->adminInfo['root'] ?? 0) === 1
            || in_array('minidrama.plotSkill/' . $action, (new AdminAuthCache($this->adminId))->getAdminUri(), true);
    }

    private function respond(string $method, callable $action): Json
    {
        if ($this->request->method() !== $method) {
            return $this->fail('请使用 ' . $method . ' 请求');
        }
        if ($this->adminId <= 0) {
            return $this->fail('请先登录');
        }
        try {
            $input = $method === 'GET' ? $this->request->get() : $this->request->post(false);
            return $this->data($action($input))->header(['Cache-Control' => 'private, no-store']);
        } catch (InvalidArgumentException|RuntimeException $error) {
            $message = $error instanceof \PDOException ? '剧情数据暂不可用，请检查数据库升级状态' : $error->getMessage();
            return $this->fail($message, ['message' => $message], 0, 0);
        } catch (\Throwable $error) {
            return $this->fail('剧情服务暂时不可用，请稍后重试');
        }
    }

    private static function requireId(array $input): int
    {
        return MiniDramaLibrary::id($input['id'] ?? null) ?? throw new InvalidArgumentException('请选择爆款剧情预设');
    }

    private static function requireVersionId(array $input): int
    {
        $raw = $input['id'] ?? null;
        if ((is_int($raw) || is_string($raw)) && preg_match('/\A(?:0|[1-9]\d{0,9})\z/', (string)$raw)) {
            return (int)$raw;
        }
        throw new InvalidArgumentException('请选择有效的指令版本号');
    }
}
