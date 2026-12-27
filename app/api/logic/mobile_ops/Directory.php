<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\api\logic\merchant\{StaffWechatBindingLogic, BrandLogic};
use app\common\model\merchant\MerchantBrand;
use think\facade\Db;

final class Directory
{
    public function __construct(private Scope $s) {}

    public function brandProfile(?array $changes = null): array
    {
        $s = $this->s;
        Problem::allow($s->role === 'brand');
        return Db::transaction(function () use ($s, $changes) {
            $row = $s
                ->merchant('brand')
                ->where('id', $s->brand)
                ->lock($changes !== null)
                ->find();
            Problem::allow($row);
            $sections = MerchantBrand::SECTION_LABELS;
            if ($changes !== null) {
                $section = Problem::text($changes, 'section', 40, '资料段落');
                Problem::need(isset($sections[$section]), '资料段落无效');
                $content = Problem::text($changes, 'content', 5000, '资料内容', false);
                Problem::need(
                    ($changes['original'] ?? null) === (string) $row[$section],
                    '这段资料已被更新，请重新加载后编辑',
                );
                $ok = BrandLogic::saveSection(['id' => $s->brand, 'section' => $section, 'content' => $content]);
                Problem::need($ok, BrandLogic::getError() ?: '保存失败，请稍后再试');
                $s->audit('brand.section', $s->brand);
                $row[$section] = $content;
            }
            $list = [];
            foreach ($sections as $key => $title) {
                $list[] = ['key' => $key, 'name' => $title, 'content' => (string) $row[$key]];
            }
            return ['name' => $row['name'], 'industry' => $row['industry'], 'sections' => $list];
        });
    }

    public function stores(): array
    {
        $list = $this->s
            ->stores()
            ->field('id,name,status,logo_url,business_hours,address,phone,intro,update_time')
            ->order('id asc')
            ->select()
            ->toArray();
        $all = [];
        if ($this->s->role !== 'employee') {
            $all = $this->s
                ->staff()
                ->field(
                    "store_id,count(*) as total,sum(if(openid is null or openid='' or appid is null or appid='',1,0)) unbound",
                )
                ->group('store_id')
                ->select()
                ->toArray();
        }
        $counts = array_column($all, null, 'store_id');
        $covers = $this->s
            ->rows('cover')
            ->whereIn('store_id', array_column($list, 'id') ?: [0])
            ->column('asset_id', 'store_id');
        foreach ($list as &$v) {
            $v['cover'] = (int) ($covers[$v['id']] ?? 0);
            $v['count'] = (int) ($counts[$v['id']]['total'] ?? 0);
            $v['unbound'] = (int) ($counts[$v['id']]['unbound'] ?? 0);
            if ($this->s->role === 'employee') {
                unset($v['address'], $v['phone'], $v['intro']);
            }
            if (!preg_match('#^https://#i', $v['logo_url'] ?? '')) {
                $v['logo_url'] = '';
            }
        }
        return $list;
    }

    public function saveStore(array $v): array
    {
        $this->s->managers();
        $fields = [
            'name' => Problem::text($v, 'name', 100, '门店名'),
            'address' => Problem::text($v, 'address', 255, '地址', false),
            'phone' => Problem::text($v, 'phone', 32, '电话', false),
            'intro' => Problem::text($v, 'intro', 1000, '简介', false),
            'business_hours' => Problem::text($v, 'business_hours', 64, '营业时间', false),
            'status' => !empty($v['status']) ? 1 : 0,
        ];
        Problem::need(
            !$fields['phone'] || preg_match('/^[0-9+() -]{5,32}$/D', $fields['phone']),
            '请核对电话号码',
            'phone',
        );
        return Db::transaction(function () use ($fields, $v) {
            $id = (int) ($v['id'] ?? 0);
            if ($id) {
                $store = $this->s->store($id, true);
                Problem::need(
                    (int) $store['update_time'] === (int) ($v['update_time'] ?? -1),
                    '门店资料已更新，请重新打开',
                );
                if ($store['name'] !== $fields['name']) {
                    Problem::need(
                        !$this->s->stores()->where('name', $fields['name'])->where('id', '<>', $id)->count(),
                        '已有同名门店，请使用不同的门店名称',
                        'name',
                    );
                }
                $fields['update_time'] = max(time(), $store['update_time'] + 1);
                $this->s->stores()->where('id', $id)->update($fields);
            } else {
                Problem::allow($this->s->role === 'brand');
                $t = Db::name('tenant')->where('id', $this->s->tenant)->lock(true)->find();
                Problem::need(
                    Scope::tenantRows($this->s->tenant, 'merchant_store')->count() < (int) $t['max_store_count'],
                    '门店数量已达站点上限',
                );
                Problem::allow(
                    $this->s->merchant('brand')->where('id', $this->s->brand)->lock(true)->find(),
                    '所属品牌已更新，请重新登录',
                );
                Problem::need(!$this->s->stores()->where('name', $fields['name'])->count(), '已有同名门店', 'name');
                $id = (int) Db::name(Scope::table($this->s->tenant, 'merchant_store'))->insertGetId(
                    $this->s->bound + $fields + ['create_time' => time(), 'update_time' => time()],
                );
            }
            if (array_key_exists('cover', $v) && $this->s->role === 'brand') {
                $asset = (int) $v['cover'];
                if ($asset) {
                    $row = (new Library($this->s))->detail($asset, true);
                    Problem::need(
                        $row['hasImage'] && $row['visibility'] === 'brand',
                        '请从品牌共享图片中选择门店封面',
                    );
                }
                $this->s->rows('cover')->where('store_id', $id)->delete();
                if ($asset) {
                    Db::name('mobile_cover')->insert($this->s->bound + ['store_id' => $id, 'asset_id' => $asset]);
                }
            }
            $this->s->audit('store.save', $id);
            return ['id' => $id];
        });
    }

    /** 不给店长其它门店名单。PC 调店或换手机号后，原权限立即失效。 */
    public function members(array $v = []): array
    {
        $this->s->managers();
        $q = $this->s->staff();
        if (!empty($v['id'])) {
            $q->where('id', Problem::id($v['id']));
        }
        if (!empty($v['store'])) {
            $store = Problem::id($v['store']);
            $this->s->store($store);
            $q->where('store_id', $store);
        }
        if (!empty($v['unbound'])) {
            $q->whereRaw("(openid IS NULL OR openid='' OR appid IS NULL OR appid='')");
        }
        $access = $v['access'] ?? '';
        if (in_array($access, ['off', 'pending', 'active'], true)) {
            // PC 已调店、换号的档案按未开通处理。分页前完成筛选，以免当前页没有命中而误报空名单。
            $method = $access === 'off' ? 'whereNotIn' : 'whereIn';
            $q->alias('staff_row')->$method('staff_row.id', function ($sub) use ($access) {
                $sub->name('mobile_member')
                    ->where($this->s->bound)
                    ->where('enabled', 1)
                    ->whereColumn('store_id', 'staff_row.store_id')
                    ->whereColumn('phone', 'staff_row.mobile')
                    ->field('staff_id');
                if ($access === 'pending') {
                    $sub->where('activated_at', 0);
                } elseif ($access === 'active') {
                    $sub->where('activated_at', '>', 0);
                }
            });
        }
        $search = Problem::text($v, 'search', 60, '搜索', false);
        if ($search !== '') {
            $q->whereLike('name|mobile', '%' . addcslashes($search, '_%\\') . '%');
        }
        $page = max(1, (int) ($v['page'] ?? 1));
        $total = (clone $q)->count();
        $rows = $q->order('id desc')->page($page, 50)->select()->toArray();
        $map = Db::name('mobile_member')
            ->where($this->s->owner)
            ->whereIn('staff_id', array_column($rows, 'id') ?: [0])
            ->select()
            ->toArray();
        $grants = array_column($map, null, 'staff_id');
        $list = [];
        foreach ($rows as $staff) {
            $g = $grants[$staff['id']] ?? [];
            $same = $this->same($g, $staff);
            $enabled = $same && $g['enabled'];
            $list[] = [
                'id' => $staff['id'],
                'store' => $staff['store_id'],
                'name' => $staff['name'],
                'phone' => Scope::mask($staff['mobile']),
                'role' => $same ? $g['role'] : 'employee',
                'job' => $same ? $g['job'] : '店员',
                'status' => !$enabled ? '未开通' : ($g['activated_at'] ? '已激活' : '待激活'),
                'enabled' => (bool) $enabled,
                'ai' => $same && (bool) $g['ai'],
                'bound' => !empty($staff['appid']) && !empty($staff['openid']),
                'revision' => (int) ($g['revision'] ?? 0),
                'editable' => $this->s->role === 'brand' || empty($g) || $g['role'] === 'employee',
            ];
        }
        return ['list' => $list, 'more' => $page * 50 < $total, 'total' => $total];
    }

    private function same(array $g, array $staff): bool
    {
        return $g &&
            (int) $g['store_id'] === (int) $staff['store_id'] &&
            $g['phone'] === $staff['mobile'] &&
            (int) $g['brand_id'] === $this->s->brand;
    }

    public function saveMember(array $v): array
    {
        $s = $this->s;
        $s->managers();
        $store = Problem::id($v['store'] ?? null, 'store');
        $name = Problem::text($v, 'name', 60, '员工姓名');
        $job = Problem::text($v, 'job', 32, '岗位');
        $role = $v['role'] ?? 'employee';
        Problem::allow($role === 'employee' || ($s->role === 'brand' && $role === 'manager'), '只有总部可以设置店长');
        $id = (int) ($v['id'] ?? 0);
        $phone = Problem::text($v, 'phone', 11, '手机号', !$id);
        Problem::need($phone === '' || preg_match('/^1[3-9]\d{9}$/D', $phone), '请填写 11 位手机号', 'phone');
        foreach (['enabled', 'ai'] as $flag) {
            Problem::need(is_bool($v[$flag] ?? null), '请检查员工权限');
        }
        return Db::transaction(function () use ($s, $id, $v, $store, $name, $phone, $job, $role) {
            $s->store($store, true);
            $g = [];
            if ($id) {
                $staff = $s->staff()->where('id', $id)->lock(true)->find();
                Problem::allow($staff && (int) $staff['store_id'] === $store, '不能修改其他门店员工');
                $g =
                    Db::name('mobile_member')
                        ->where($s->owner + ['staff_id' => $id])
                        ->lock(true)
                        ->find() ?:
                    [];
                Problem::allow($s->role === 'brand' || !$g || $g['role'] === 'employee', '店长无法修改店长账号');
                Problem::need(
                    (int) ($g['revision'] ?? 0) === (int) ($v['revision'] ?? -1),
                    '员工资料已更新，请重新打开',
                );
                if ($phone === '') {
                    $phone = $staff['mobile'];
                }
                Problem::need($phone === $staff['mobile'], '换号请先在电脑端核对员工资料', 'phone');
            } else {
                Problem::need(
                    !$s
                        ->staff()
                        ->where(['store_id' => $store, 'mobile' => $phone])
                        ->lock(true)
                        ->count(),
                    '该门店已有此手机号，请打开已有员工',
                    'phone',
                );
                $id = (int) Db::name(Scope::table($s->tenant, 'merchant_staff'))->insertGetId(
                    $s->owner + [
                        'store_id' => $store,
                        'mobile' => $phone,
                        'name' => $name,
                        'create_time' => time(),
                        'update_time' => time(),
                    ],
                );
            }
            if ($g && !$this->same($g, $staff)) {
                // 门店或身份变更后新建授权，避免过去的私人草稿和任务流入新身份。
                Db::name('mobile_member')
                    ->where($s->owner + ['id' => $g['id']])
                    ->delete();
                $g = [];
            }
            Problem::allow($s->ai || !$v['ai'] || !empty($g['ai']), '需要品牌管理员授权 AI 创作');
            $s->staff()
                ->where('id', $id)
                ->update(['name' => $name, 'update_time' => time()]);
            $enabled = $v['enabled'];
            $reset = $enabled && (!$g || !$g['enabled'] || ($v['reset'] ?? false) === true);
            $invitation = $reset ? strtoupper(bin2hex(random_bytes(8))) : '';
            $data = [
                'job' => $job,
                'role' => $role,
                'ai' => (int) ($enabled && $v['ai']),
                'enabled' => (int) $enabled,
                'revision' => (int) ($g['revision'] ?? 0) + 1,
                'updated_at' => time(),
            ];
            if ($reset || !$enabled) {
                $data += [
                    'secret_hash' => '',
                    'activated_at' => 0,
                    'invitation' => $reset ? hash('sha256', $invitation) : '',
                    'invite_until' => $reset ? time() + 86400 : 0,
                ];
            }
            if ($g) {
                $s->rows('member')->where('id', $g['id'])->update($data);
                Db::name('mobile_session')
                    ->where($s->bound + ['member_id' => $g['id']])
                    ->delete();
            } else {
                Db::name('mobile_member')->insert(
                    $s->bound +
                        $data + ['staff_id' => $id, 'store_id' => $store, 'phone' => $phone, 'created_at' => time()],
                );
            }
            $s->audit($reset ? 'member.invite' : ($enabled ? 'member.edit' : 'member.disable'), $id);
            return ['id' => $id, 'invite' => $invitation, 'enabled' => $enabled, 'name' => $name];
        });
    }

    public function bind(array $v): array
    {
        $id = $this->s->role === 'employee' || empty($v['id']) ? $this->s->staffId : Problem::id($v['id']);
        $staff = $this->s->staff()->where('id', $id)->find();
        Problem::allow($staff);
        Problem::need(!$staff['openid'] || !$staff['appid'], '该员工已经绑定公众号');
        if ($this->s->role === 'manager' && $id !== $this->s->staffId) {
            Problem::allow(
                !$this->s
                    ->rows('member')
                    ->where(['staff_id' => $id, 'role' => 'manager'])
                    ->count(),
            );
        }
        try {
            $qr = StaffWechatBindingLogic::createQrcode($id);
        } catch (\Throwable) {
            throw new Problem('暂时无法获取绑定码，请检查公众号配置或稍后重试');
        }
        $this->s->audit('member.qr', $id);
        return $qr;
    }
}
