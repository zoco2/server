<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\file\FileLogic;
use app\api\logic\merchant\BrandLogic;
use app\api\logic\mobile_ops\{Directory, Library, Problem, Tasks};
use app\common\enum\FileEnum;
use app\common\model\file\UserFileCate;
use app\common\model\merchant\{MerchantBrand, MerchantCopy, MerchantTopic};
use app\common\service\DefaultWorkGroup;
use app\common\service\user_task\UserTaskPlanService;
use think\facade\Db;

/** 不接受前端传入的业务参数。调用方已在当前身份下锁定原始预览与审批回合。 */
final class Operations
{
    public const GROUPS = ['video' => '成片组', 'finished_image' => '成品图片组', 'topic' => '话题组', 'copy' => '文案组'];
    public const FOLDERS = ['视频' => FileEnum::VIDEO_TYPE, '图片' => FileEnum::IMAGE_TYPE, '音频' => FileEnum::AUDIO_TYPE];

    public function __construct(private Actor $actor) {}

    public function apply(array $plan, int $turn): array
    {
        try {
            if ($plan['kind'] === 'brand') {
                return $this->saveSection($plan);
            }
            if ($this->actor->mobile || $plan['kind'] === 'assign') {
                return $this->mobile($plan, $turn);
            }
            return match ($plan['kind']) {
                'group' => $this->group($plan),
                'bundle', 'campaign' => $this->bundle($plan),
                'folder' => $this->folder($plan),
                'copy', 'topic' => $this->text($plan),
                'pause' => $this->pause($plan),
                default => throw new Problem('这项操作已失效，请重新提交'),
            };
        } catch (\InvalidArgumentException $e) {
            throw new Problem('操作条件发生变化，请刷新资料后重试', '', 409);
        }
    }

    private function receipt(int $id, string $text, string $target, string $label, int $linkId = 0): array
    {
        Problem::need($id > 0, '未能核对保存结果，请稍后重试');
        return ['target' => $id, 'answer' => ['text' => $text, 'links' => [Guides::link($target, $label, $linkId)]]];
    }

    private function mobile(array $plan, int $turn): array
    {
        $s = $this->actor->mobile ?: StoreTasks::owner($this->actor, $plan);
        $key = 'agent_turn_' . str_pad((string)$turn, 10, '0', STR_PAD_LEFT);
        if ($plan['kind'] === 'finish') {
            return Receipt::save($s, $plan);
        }
        if ($plan['kind'] === 'draft') {
            $lib = new Library($s);
            $result = $lib->save(['title' => $plan['title'], 'body' => $plan['body'], 'type' => 'text',
                'visibility' => 'private', 'key' => $key]);
            $saved = $lib->detail($result['id']);
            Problem::need($saved['mine'] && $saved['body'] === $plan['body'], '暂时无法核对草稿');
            return $this->receipt($result['id'], '已保存到个人草稿「' . $plan['title'] . '」。', 'asset', '查看草稿', $result['id']);
        }
        Problem::allow($plan['kind'] === 'assign');
        $s->managers();
        $params = $plan['task'];
        $store = $s->store($plan['store'], true);
        Problem::need($store['name'] === $plan['storeName'], '门店信息有变动，请重新选择');
        if (!empty($params['staff'])) {
            $person = $s->staff()->where(['id' => $params['staff'][0], 'store_id' => $store['id']])->lock(true)->find();
            Problem::need($person && $person['name'] === $plan['person'], '员工或所属门店已变化，请重新选择');
        }
        if (!empty($plan['receiver'])) {
            $receiver = $s->rows('member')->where(['id' => $plan['receiver'], 'staff_id' => $params['staff'][0],
                'enabled' => 1, 'store_id' => $store['id']])->lock(true)->find();
            Problem::need($receiver && $receiver['activated_at'] && (int)$receiver['revision'] === $plan['revision'],
                '员工权限已变更，请重新指定接收人', '', 409);
        }
        $result = (new Tasks($s))->run('createTask', $params + ['key' => $key]);
        $saved = $s->rows('task')->where('id', $result['id'])->find();
        Problem::need($saved && $saved['title'] === $params['title'], '暂时无法核对任务');
        if (!$this->actor->mobile) {
            return ['target' => $result['id'], 'answer' => [
                'text' => '已为' . $plan['recipient'] . '创建「' . $params['title'] . '」。',
                'topic' => 'operations', 'note' => '任务已写入「' . $s->brandName . '」手机经营台，请接收人在任务页查看。',
                'suggestions' => [$s->brandName . ' 查看手机经营任务「' . mb_substr($params['title'], 0, 60) . '」'],
            ]];
        }
        return $this->receipt($result['id'], '已在经营台为' . $plan['recipient'] . '创建「' . $params['title'] . '」。',
            'task', '查看任务', $result['id']);
    }

    private function saveSection(array $plan): array
    {
        $mobile = $this->actor->mobile;
        $id = $plan['id'];
        $key = $plan['section'];
        Problem::allow(!$mobile || ($mobile->role === 'brand' && $mobile->brand === $id));
        Problem::allow(isset(MerchantBrand::SECTION_LABELS[$key]));
        $q = $this->actor->merchant('brand')->where('id', $id);
        $row = (clone $q)->lock(true)->find();
        Problem::need($row && $row['name'] === $plan['brand'] && hash_equals($plan['version'], hash('sha256', (string)$row[$key])),
            '品牌资料已有变更，请重新核对后再保存', '', 409);
        $params = ['id' => $id, 'section' => $key, 'content' => $plan['content']];
        if ($mobile) {
            (new Directory($mobile))->brandProfile($params + ['original' => (string)$row[$key]]);
        } else {
            Problem::need(BrandLogic::saveSection($params), '品牌资料保存失败，请检查后再试');
        }
        Problem::need($q->value($key) === $params['content'], '保存后核对失败，请重新加载资料');
        return $this->receipt($id, '已更新「' . $row['name'] . '」的' . MerchantBrand::SECTION_LABELS[$key] . '。',
            $mobile ? 'brandInfo' : 'brand', '查看品牌资料');
    }

    private function group(array $plan): array
    {
        $scope = $this->actor->owner + ['type' => $plan['type'], 'name' => $plan['name']];
        Problem::allow(isset(self::GROUPS[$plan['type']]) && $plan['name'] !== DefaultWorkGroup::NAME);
        // 锁定账号后检查同名分组，保护不同对话中的重复确认。
        Problem::allow($this->actor->account()->lock(true)->find());
        $q = Db::name('work_group')->where($scope)->whereNull('delete_time');
        Problem::need(!(clone $q)->lock(true)->find(), '已有同名分组，请更换名称或使用现有分组', '', 409);
        $id = Db::name('work_group')->insertGetId($scope + [
            'max_uses' => $plan['limit'], 'create_time' => time(), 'update_time' => time(),
        ]);
        Problem::need($q->where('id', $id)->find(), '未能核对新分组');
        $page = match ($plan['type']) {
            'video' => 'works', 'finished_image' => 'images', default => $plan['type'],
        };
        return $this->receipt((int)$id, '已创建' . self::GROUPS[$plan['type']] . '「' . $plan['name'] . '」。',
            $page, '查看分组');
    }

    private function bundle(array $plan): array
    {
        // 共用外层确认事务。任何分组冲突都回滚前面已写入的组。
        $routes = ['video' => 'works', 'finished_image' => 'images', 'topic' => 'topic', 'copy' => 'copy'];
        $links = [];
        $target = 0;
        $groups = $plan['existing'] ?? [];
        if ($plan['kind'] === 'campaign') {
            Problem::allow($this->actor->account()->lock(true)->find());
            Problem::need(Campaign::groups($this->actor, $plan['name'], true) === $groups,
                '分组已有变更，请重新发送要求核对资料', '', 409);
        }
        foreach ($plan['types'] as $type) {
            $item = $this->group(['type' => $type, 'name' => $plan['name'], 'limit' => 0]);
            $groups[$type] = $item['target'];
            $target = $target ?: $item['target'];
            $links[] = Guides::link($routes[$type], '查看' . self::GROUPS[$type]);
        }
        if ($plan['kind'] === 'campaign') {
            $copy = $this->text(['kind' => 'copy', 'title' => $plan['name'], 'body' => $plan['body'], 'groupId' => $groups['copy']]);
            foreach ($plan['topics'] as $topic) {
                $this->text(['kind' => 'topic', 'title' => $topic, 'groupId' => $groups['topic']]);
            }
            return ['target' => $copy['target'], 'answer' => [
                'text' => '已保存「' . $plan['name'] . '」活动资料', 'topic' => 'works',
                'rows' => ['新建 ' . count($links) . ' 个分组，沿用 ' . (4 - count($links)) . ' 个分组',
                    '文案 1 条 · 话题 ' . count($plan['topics']) . ' 个'],
                'detail' => $plan['body'],
                'links' => [Guides::link('copy', '查看文案'), Guides::link('topic', '查看话题'), Guides::link('works', '查看成片组')],
                'suggestions' => ['把这段文案带到数字人', '检查员工发稿准备情况'],
            ]];
        }
        return ['target' => $target, 'answer' => [
            'text' => '已为「' . $plan['name'] . '」创建 ' . count($links) . ' 个分组。', 'topic' => 'works',
            'links' => $links, 'suggestions' => ['检查员工发稿准备情况'],
        ]];
    }

    private function folder(array $plan): array
    {
        $params = ['type' => self::FOLDERS[$plan['media']], 'name' => $plan['name'], 'pid' => 0];
        $scope = $this->actor->owner + $params;
        Problem::allow($this->actor->account()->lock(true)->find());
        Problem::need(!UserFileCate::where($scope)->lock(true)->value('id'), '已有同名素材夹，请更换名称', '', 409);
        Problem::need(FileLogic::addCate($params), '素材夹创建失败，请检查名称');
        $id = (int)UserFileCate::where($scope)->value('id');
        $route = ['视频' => 'videoFolder', '图片' => 'imageFolder', '音频' => 'audioFolder'][$plan['media']];
        return $this->receipt($id, '已创建' . $plan['media'] . '素材夹「' . $plan['name'] . '」。', $route, '查看素材');
    }

    private function text(array $plan): array
    {
        $topic = $plan['kind'] === 'topic';
        $model = $topic ? MerchantTopic::class : MerchantCopy::class;
        $fields = ['name' => $plan['title']];
        if (!$topic) {
            $fields['content'] = $plan['body'];
        }
        // 商家文本库未登记 work_item 的记录即属于默认分组。显式指定租户，避免从请求中读取任意分组。
        Problem::allow($this->actor->account()->lock(true)->find());
        $scope = $this->actor->owner + $fields;
        $groupId = (int)($plan['groupId'] ?? 0);
        $duplicates = $model::where($scope);
        if ($groupId) {
            DefaultWorkGroup::filterTextList($duplicates, $this->actor->tenant, $this->actor->user, $plan['kind'], $groupId);
        }
        Problem::need(!$duplicates->lock(true)->value('id'), $topic ? '该话题已存在' : '同名同内容文案已存在', '', 409);
        $item = DefaultWorkGroup::createTextItemInGroup(
            $plan['kind'], $this->actor->tenant, $this->actor->user, $groupId,
            static fn() => $model::create($scope)
        );
        $id = (int)$item->id;
        Problem::need($model::where($scope + ['id' => $id])->find(), '暂时无法核对保存结果');
        if ($groupId > 0) {
            $linked = Db::name('work_item')->where($this->actor->owner + [
                'type' => $plan['kind'], 'group_id' => $groupId, 'source_ref' => 'merchant_' . $plan['kind'] . ':' . $id,
            ])->whereNull('delete_time')->find();
            Problem::need($linked, '未能核对内容所属分组，请重试');
        }
        $label = $topic ? '话题' : '文案';
        return $this->receipt($id, '已将「' . $plan['title'] . '」存入' . $label . '库' . ($groupId ? '指定分组。' : '默认分组。'), $plan['kind'], '查看' . $label);
    }

    private function pause(array $plan): array
    {
        $id = $plan['id'];
        $q = Db::name('user_task_plan')->where($this->actor->owner + ['id' => $id]);
        $current = (clone $q)->lock(true)->find();
        Problem::need($current && $current['status'] === 'enabled' && $current['name'] === $plan['name']
            && (int)$current['update_time'] === $plan['version'], '任务状态有变化，请重新查询', '', 409);
        UserTaskPlanService::pause($this->actor->tenant, $this->actor->user, $id);
        Problem::need($q->value('status') === 'paused', '请重新检查计划状态');
        return $this->receipt($id, '已暂停「' . $plan['name'] . '」，已开始的任务仍会继续。', 'plans', '查看计划任务');
    }
}
