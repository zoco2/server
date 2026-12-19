<?php

declare(strict_types=1);

namespace app\api\controller;

use app\common\enum\FileEnum;
use app\common\model\merchant\MerchantCopy;
use app\common\model\merchant\MerchantTopic;
use app\common\service\DefaultWorkGroup;
use app\common\service\WorkspaceAssetService;
use app\common\service\smart_edit\SmartEditOutputGroupService;
use InvalidArgumentException;
use think\facade\Db;

final class WorkGroupController extends BaseApiController
{
    private const TYPES = ['video', 'finished_image', 'copy', 'topic'];

    public function lists()
    {
        if (!$this->request->isGet()) {
            return $this->fail('请使用 GET 请求');
        }

        try {
            $scope = $this->scope($this->request->get('type', null, null));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        $groups = Db::name('work_group')->where($scope)->whereNull('delete_time')
            ->field('id,type,name,max_uses')->order('id', 'desc')->select()->toArray();
        foreach ($groups as $index => $group) {
            $groups[$index]['id'] = (int)$group['id'];
            $groups[$index]['max_uses'] = (int)$group['max_uses'];
        }
        array_unshift($groups, ['id' => 0, 'type' => $scope['type'], 'name' => DefaultWorkGroup::NAME,
            'max_uses' => 0]);
        return $this->data(['lists' => $groups, 'count' => count($groups)]);
    }

    public function create()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }

        $input = $this->request->post(false);
        try {
            $scope = $this->scope($input['type'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        $name = $input['name'] ?? null;
        $name = is_string($name) ? preg_replace('/^\s+|\s+$/u', '', $name) : null;
        if ($name === null || $name === '' || mb_strlen($name, 'UTF-8') > 100) {
            return $this->fail('请输入 1 到 100 字的分组名称');
        }
        if ($name === DefaultWorkGroup::NAME) {
            return $this->fail('默认分组是系统分组，请使用其他名称');
        }
        $limit = array_key_exists('max_uses', $input) ? $input['max_uses'] : 0;
        if ((!is_int($limit) && !is_string($limit)) || !ctype_digit((string)$limit)
            || (int)$limit > 4294967295) {
            return $this->fail('每条作品的使用上限必须是 0 到 4294967295 的整数');
        }

        $group = ['type' => $scope['type'], 'name' => $name, 'max_uses' => (int)$limit];
        $now = time();
        $id = Db::name('work_group')->insertGetId($scope + $group + ['create_time' => $now, 'update_time' => $now]);
        return $this->data(['id' => (int)$id] + $group);
    }

    public function update()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        $input = $this->request->post(false);
        try {
            $scope = $this->scope($input['type'] ?? null);
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $limit = filter_var($input['max_uses'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]);
            if ($id === false || $limit === false) {
                throw new InvalidArgumentException('分组编号或使用次数无效');
            }
            $value = $input['name'] ?? null;
            $name = is_string($value) ? preg_replace('/^\s+|\s+$/u', '', $value) : null;
            if ($id === 0) {
                if (array_key_exists('name', $input) && $name !== DefaultWorkGroup::NAME) {
                    throw new InvalidArgumentException('默认分组名称不可修改');
                }
                $name = DefaultWorkGroup::NAME;
                if ($limit !== 0) {
                    throw new InvalidArgumentException('默认分组不限使用次数');
                }
            } else {
                if ($name === null || $name === '' || mb_strlen($name, 'UTF-8') > 100 || $name === DefaultWorkGroup::NAME) {
                    throw new InvalidArgumentException('请输入 1 到 100 字的自定义分组名称');
                }
                Db::transaction(static function () use ($scope, $id, $name, $limit): void {
                    $query = Db::name('work_group')->where($scope)->where('id', $id)->whereNull('delete_time');
                    if (!(clone $query)->lock(true)->find()) {
                        throw new InvalidArgumentException('所选分组不存在或已删除');
                    }
                    $query->update(['name' => $name, 'max_uses' => $limit, 'update_time' => time()]);
                });
            }
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
        return $this->data(['id' => $id, 'type' => $scope['type'], 'name' => $name, 'max_uses' => $limit]);
    }

    public function remove()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        try {
            $scope = $this->scope('video');
            $id = filter_var($this->request->post('id', null, null), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new InvalidArgumentException('请选择自定义成片组');
            }
            if (class_exists(SmartEditOutputGroupService::class)
                && in_array(Db::name('smart_edit_group')->getTable(), Db::connect()->getTables(), true)) {
                SmartEditOutputGroupService::repairMissingMemberships($scope['tenant_id'], $scope['user_id'], $id);
            }
            Db::transaction(static function () use ($scope, $id): void {
                $group = Db::name('work_group')->where($scope + ['id' => $id])->whereNull('delete_time');
                if (!(clone $group)->lock(true)->find()) {
                    throw new InvalidArgumentException('成片组不存在或已删除');
                }
                if (Db::name('work_item')->where($scope + ['group_id' => $id])
                    ->whereNull('delete_time')->lock(true)->find()) {
                    throw new InvalidArgumentException('成片组中还有视频，请移走后再删除');
                }
                $now = time();
                $group->update(['delete_time' => $now, 'update_time' => $now]);
            });
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
        return $this->data(['removed' => true]);
    }

    public function moveVideo()
    {
        return $this->moveItem('video');
    }

    public function move()
    {
        return $this->moveItem($this->request->post('type', null, null));
    }

    private function moveItem(mixed $type)
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }

        $input = $this->request->post(false);
        $idOptions = ['options' => ['min_range' => 0, 'max_range' => 4294967295]];
        $from = filter_var($input['from_group_id'] ?? null, FILTER_VALIDATE_INT, $idOptions);
        $to = filter_var($input['to_group_id'] ?? null, FILTER_VALIDATE_INT, $idOptions);
        $ref = $input['ref'] ?? null;
        if ($from === false || $to === false || $from === $to || !is_string($ref)) {
            return $this->fail('请选择作品和不同的目标分组');
        }

        try {
            $scope = $this->scope($type);
            $tenant = $scope['tenant_id'];
            $user = $scope['user_id'];
            if ($type === 'video' && !preg_match('/^(?:smart_edit:task:|(?:upload|digital_human|image_human|pic_lipsync):result:)[1-9][0-9]{0,10}$/D', $ref)) {
                throw new InvalidArgumentException('成片标识无效');
            }
            $asset = $type === 'video' ? WorkspaceAssetService::visibleAsset($tenant, $user, $ref) : null;
            $raw = $asset['raw'] ?? [];
            if ($type === 'video' && ($asset === null || (!in_array($asset['source'], ['upload', 'smart_edit'], true) && empty($raw['video_url']))
                || ($asset['source'] === 'upload' && (
                empty($raw['finished_upload']) || ($raw['type'] !== FileEnum::VIDEO_TYPE
                    && !($raw['type'] === FileEnum::FILE_TYPE && str_ends_with(strtolower($raw['uri']), '.webm')))
            )))) {
                throw new InvalidArgumentException('成片不存在或不可用');
            }
            if ($type === 'finished_image') {
                $raw = $this->groupImage($scope, $ref);
            } elseif ($type === 'copy' || $type === 'topic') {
                if (!preg_match('/^merchant_' . $type . ':([1-9][0-9]{0,10})$/D', $ref, $match)) {
                    throw new InvalidArgumentException('作品标识无效');
                }
                $model = $type === 'copy' ? MerchantCopy::class : MerchantTopic::class;
                $name = $model::where('user_id', $user)->where('id', (int)$match[1])->value('name');
                $raw = $name === null ? null : ['title' => $name];
            }
            if ($raw === null) {
                throw new InvalidArgumentException('作品不存在或不可用');
            }

            Db::transaction(static function () use ($scope, $from, $to, $ref, $raw): void {
                $ids = array_filter([$from, $to]);
                sort($ids, SORT_NUMERIC);
                foreach ($ids as $id) {
                    if (!Db::name('work_group')->where($scope + ['id' => $id])
                        ->whereNull('delete_time')->lock(true)->find()) {
                        throw new InvalidArgumentException('分组不存在或不可用');
                    }
                }

                $identity = $scope + ['source_ref' => $ref];
                $row = Db::name('work_item')->where($identity)->lock(true)->find();
                if (($row && $row['delete_time'] !== null) || (int)($row['group_id'] ?? 0) !== $from) {
                    throw new InvalidArgumentException('作品已不在原分组，请刷新后重试');
                }

                $now = time();
                $update = ['group_id' => $to, 'update_time' => $now];
                if ($row) {
                    Db::name('work_item')->where($identity)->update($update);
                } else {
                    Db::name('work_item')->insert($identity + $update + [
                        'title' => mb_substr((string)($raw['title'] ?? ''), 0, 255),
                        'create_time' => $now,
                    ]);
                }
            });
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
        return $this->data(['moved' => true]);
    }

    public function groupedImages()
    {
        try {
            $scope = $this->scope('finished_image');
            $id = (int)$this->request->get('group_id', 0);
            if ($id <= 0 || !Db::name('work_group')->where($scope + ['id' => $id])->whereNull('delete_time')->find()) {
                throw new InvalidArgumentException('图片组不存在或不可用');
            }
            $page = max(1, (int)$this->request->get('page', 1));
            $size = max(1, min(100, (int)$this->request->get('page_size', 48)));
            $members = Db::name('work_item')->where($scope + ['group_id' => $id])->whereNull('delete_time')
                ->where('source_ref', 'not like', 'upload:result:%');
            $count = (clone $members)->count();
            $lists = [];
            foreach ($members->order('id', 'desc')->page($page, $size)->column('source_ref') as $ref) {
                $image = $this->groupImage($scope, $ref);
                if ($image !== null) {
                    $lists[] = ['ref' => $ref] + $image;
                }
            }
            return $this->data(['lists' => $lists, 'count' => $count]);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    private function groupImage(array $scope, string $ref): ?array
    {
        $tenant = $scope['tenant_id'];
        $user = $scope['user_id'];
        if (preg_match('/^content_library_item:([1-9][0-9]{0,10})$/D', $ref, $match)) {
            $query = Db::name('content_library_item');
            if (!in_array($query->getTable(), Db::connect()->getTables(), true)) {
                return null;
            }
            $item = $query->where([
                'id' => (int)$match[1], 'tenant_id' => $tenant, 'user_id' => $user,
                'kind' => 'finished_image', 'delete_time' => 0, 'hidden_time' => 0,
            ])->field('name,file_ids')->find();
            if (!$item) {
                return null;
            }
            foreach (json_decode((string)$item['file_ids'], true) ?: [] as $id) {
                $file = WorkspaceAssetService::visibleAsset($tenant, $user, 'upload:result:' . (int)$id);
                if (($file['raw']['type'] ?? null) === FileEnum::IMAGE_TYPE && !empty($file['raw']['url'])) {
                    return ['title' => $item['name'], 'image' => $file['raw']['url']];
                }
            }
            return null;
        }

        try {
            WorkspaceAssetService::normalize(['refs' => [$ref], 'favorite' => 0]);
        } catch (InvalidArgumentException) {
            return null;
        }
        $asset = WorkspaceAssetService::visibleAsset($tenant, $user, $ref);
        $raw = $asset['raw'] ?? [];
        $url = $raw['image_url'] ?? '';
        if ($asset && $asset['source'] === 'upload' && ($raw['type'] ?? null) === FileEnum::IMAGE_TYPE
            && !empty($raw['finished_upload'])) {
            $url = $raw['url'] ?? '';
        } elseif (($raw['asset_type'] ?? '') === 'canvas_image'
            || str_starts_with((string)($raw['mime_type'] ?? ''), 'image/')) {
            $url = $url ?: ($raw['url'] ?? '');
        }
        return $url ? ['title' => ($raw['title'] ?? '') ?: ($raw['prompt'] ?? '未命名图片'), 'image' => $url] : null;
    }

    /** 返回本次查询的作品中需要从默认分组排除的引用。历史作品没有 work_item 行。 */
    public function exclusions()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }

        $input = $this->request->post(false);
        try {
            $scope = $this->scope($input['type'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        $refs = $input['refs'] ?? null;
        if (!is_array($refs) || !array_is_list($refs) || count($refs) > 100) {
            return $this->fail('请提供最多 100 个作品标识');
        }
        foreach ($refs as $ref) {
            if (!is_string($ref) || !preg_match('/^[\x00-\x7F]{1,128}$/D', $ref)) {
                return $this->fail('作品标识格式无效');
            }
        }
        if ($refs === []) {
            return $this->data(['refs' => []]);
        }
        $hits = DefaultWorkGroup::excludedItems($scope)
            ->whereIn('source_ref', $refs)->column('source_ref');
        return $this->data(['refs' => array_values(array_intersect(array_unique($refs), $hits))]);
    }

    private function scope(mixed $type): array
    {
        $tenantId = (int)($this->userInfo['tenant_id'] ?? 0);
        if ($tenantId <= 0 || $this->userId <= 0 || (int)$this->request->tenantId !== $tenantId) {
            throw new InvalidArgumentException('账号与租户不匹配，请重新登录');
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('请选择视频、成品图片、文案或发布话题');
        }
        return ['tenant_id' => $tenantId, 'user_id' => $this->userId, 'type' => $type];
    }
}
