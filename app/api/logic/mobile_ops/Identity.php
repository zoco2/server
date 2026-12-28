<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\api\validate\LoginAccountValidate;
use app\common\service\wechat\WeChatMnpService;
use think\facade\Db;

final class Identity
{
    public function __construct(private int $tenant) {}

    public function throttle(string $group, int $max = 30, int $seconds = 600): void
    {
        $key = hash(
            'sha256',
            implode(':', [$this->tenant, $group, request()->server('REMOTE_ADDR', ''), intdiv(time(), $seconds)]),
        );
        $table = Db::name('mobile_limit')->getTable();
        Db::execute("INSERT INTO $table (bucket,n,expires_at) VALUES (?,1,?) ON DUPLICATE KEY UPDATE n=n+1", [
            $key,
            time() + $seconds,
        ]);
        Problem::need(
            (int) Db::name('mobile_limit')->where('bucket', $key)->value('n') <= $max,
            '操作过于频繁，请稍后再试',
            '',
            429,
        );
        if (random_int(1, 50) === 1) {
            foreach (['mobile_limit', 'mobile_session'] as $t) {
                Db::name($t)->where('expires_at', '<', time())->limit(200)->delete();
            }
        }
    }

    private function users()
    {
        return Scope::tenantRows($this->tenant, 'user')->where('is_disable', 0);
    }

    public function ownerLogin(array $v): array
    {
        $account = Problem::text($v, 'account', 80, '美拓账号');
        $this->throttle('brand:' . strtolower($account), 10);
        $params = ['account' => $account, 'scene' => 1, 'terminal' => 3, 'password' => self::password($v, false)];
        $validator = new LoginAccountValidate();
        try {
            $result = $validator->checkConfig(1, '', $params);
        } catch (\TypeError $e) {
            throw new Problem('站点登录配置无效，请联系站点管理员');
        }
        Problem::need(
            $result === true &&
                $validator->getVerifiedUser() &&
                (int) $validator->getVerifiedUser()->tenant_id === $this->tenant,
            '账号或密码有误，或该站点未开放密码登录',
            'password',
        );
        $uid = (int) $validator->getVerifiedUser()->id;
        $u = $this->users()->where('id', $uid)->find();
        Problem::allow($u, '账号已失效');
        $brands = Scope::tenantRows($this->tenant, 'merchant_brand')
            ->where('user_id', $uid)
            ->field('id,name')
            ->order('id desc')
            ->select()
            ->toArray();
        Problem::need($brands, '此账号尚未分配品牌，请联系站点管理员创建或授权品牌', 'account');
        $selected = (int) ($v['brand'] ?? 0);
        if (!$selected && count($brands) > 1) {
            return ['choices' => $brands];
        }
        $brand = $selected ?: (int) $brands[0]['id'];
        Problem::allow(in_array($brand, array_map('intval', array_column($brands, 'id')), true));
        return $this->issue($u, $brand, [], 'session');
    }

    private function issue(array $user, int $brand, array $member, string $purpose): array
    {
        $token = bin2hex(random_bytes(32));
        Db::name('mobile_session')->insert([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $this->tenant,
            'user_id' => $user['id'],
            'brand_id' => $brand,
            'member_id' => $member['id'] ?? 0,
            'purpose' => $purpose,
            'fingerprint' => self::fingerprint($user, $member),
            'expires_at' => time() + ($purpose === 'session' ? 604800 : 300),
        ]);
        $s = $this->resolve($token, $purpose);
        $s->audit($purpose === 'session' ? 'login' : 'verify');
        return ['token' => $token, 'activate' => $purpose !== 'session', 'identity' => $this->profile($s)];
    }

    private static function fingerprint(array $user, array $member): string
    {
        return hash(
            'sha256',
            json_encode(
                [$user['password'], $member['revision'] ?? 0, $member['phone'] ?? '', $member['store_id'] ?? 0],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    public static function password(array $v, bool $creating = true): string
    {
        $pwd = $v['password'] ?? '';
        Problem::need(
            is_string($pwd) &&
                strlen($pwd) > 0 &&
                strlen($pwd) <= ($creating ? 72 : 256) &&
                !str_contains($pwd, chr(0)),
            '请输入有效密码',
            'password',
        );
        if ($creating) {
            Problem::need(mb_strlen(trim($pwd)) >= 8, '密码至少 8 位，最长 72 个字节', 'password');
        }
        return $pwd;
    }

    public function memberLogin(array $v, string $mode): array
    {
        if ($mode === 'wechat') {
            $code = Problem::text($v, 'code', 256, '微信授权码');
            try {
                $response = (new WeChatMnpService($this->tenant))->getUserPhoneNumber($code);
                $info = $response['phone_info'] ?? [];
                $phone = (string) ($info['purePhoneNumber'] ?? '');
                Problem::need(
                    (string) ($info['countryCode'] ?? '86') === '86' && $phone !== '',
                    '未能获取中国大陆手机号，请重新授权',
                );
            } catch (\Throwable $e) {
                throw new Problem('微信手机号授权未完成，请重新授权或使用账号登录');
            }
        } else {
            $phone = Problem::text($v, 'phone', 11, '员工手机号');
        }
        Problem::need(preg_match('/^1[3-9]\d{9}$/D', $phone), '请填写有效的 11 位手机号', 'phone');
        $this->throttle('phone:' . $phone, 12);
        $matches = Db::name('mobile_member')
            ->where(['tenant_id' => $this->tenant, 'phone' => $phone, 'enabled' => 1])
            ->order('id desc')
            ->select()
            ->toArray();
        $invite = $mode === 'invite' ? strtoupper(Problem::text($v, 'invite', 32, '激活码')) : '';
        $pwd = $mode === 'password' ? self::password($v, false) : '';
        $options = [];
        foreach ($matches as $m) {
            if (
                $mode === 'password' &&
                (!$m['activated_at'] || !$m['secret_hash'] || !password_verify($pwd, $m['secret_hash']))
            ) {
                continue;
            }
            if (
                $mode === 'invite' &&
                ($m['invite_until'] < time() || !hash_equals($m['invitation'], hash('sha256', $invite)))
            ) {
                continue;
            }
            $u = $this->users()->where('id', $m['user_id'])->find();
            if (!$u || !$this->staffRecord($m)) {
                continue;
            }
            $b = Scope::tenantRows($this->tenant, 'merchant_brand')
                ->where(['user_id' => $u['id'], 'id' => $m['brand_id']])
                ->find();
            $s = Scope::tenantRows($this->tenant, 'merchant_store')
                ->where(['user_id' => $u['id'], 'brand_id' => $m['brand_id'], 'id' => $m['store_id']])
                ->find();
            if (!$b || !$s) {
                continue;
            }
            $options[] = [
                'user' => $u,
                'member' => $m,
                'name' => $b['name'] . ' · ' . $s['name'],
                'address' => (string) ($s['address'] ?? ''),
            ];
        }
        Problem::need(
            $options,
            match ($mode) {
                'wechat' => '没有可登录的员工档案，请联系负责人核对手机号和权限',
                'invite' => '手机号或激活码不正确，或已过期，请联系负责人',
                default => '手机号或密码不正确，首次使用请先激活',
            },
            $mode === 'invite' ? 'invite' : 'password',
        );
        if (count($options) > 1) {
            // 每个候选只发短时、单用途选择票据，微信动态码不可重复交换。
            $choices = [];
            $names = array_count_values(array_column($options, 'name'));
            foreach ($options as $o) {
                $r = $this->issue($o['user'], (int) $o['member']['brand_id'], $o['member'], 'pick');
                $choices[] = [
                    'name' => $o['name'],
                    'ticket' => $r['token'],
                    'brandLabel' => $r['identity']['brand'],
                    'storeLabel' => $r['identity']['store'],
                    'role' => $r['identity']['role'],
                    // 同名分店才需要使用营业地址进行区分。
                    'address' => $names[$o['name']] > 1 ? $o['address'] : '',
                ];
            }
            return ['choices' => $choices];
        }
        $o = $options[0];
        $purpose = $mode === 'invite' ? 'invite' : ($o['member']['activated_at'] ? 'session' : 'wechat');
        return $this->issue($o['user'], (int) $o['member']['brand_id'], $o['member'], $purpose);
    }

    private function staffRecord(array $member): ?array
    {
        return Scope::tenantRows($this->tenant, 'merchant_staff')
            ->where([
                'id' => $member['staff_id'],
                'user_id' => $member['user_id'],
                'store_id' => $member['store_id'],
                'mobile' => $member['phone'],
            ])
            ->find() ?:
            null;
    }

    public function resolve(string $token, string $purpose = 'session'): Scope
    {
        Problem::need(preg_match('/^[a-f0-9]{64}$/D', $token), '请重新登录', '', 401);
        $session = Db::name('mobile_session')
            ->where(['token_hash' => hash('sha256', $token), 'tenant_id' => $this->tenant, 'purpose' => $purpose])
            ->where('expires_at', '>', time())
            ->find();
        Problem::need($session, '登录已过期，请重新登录', '', 401);
        $uid = (int) $session['user_id'];
        $brand = (int) $session['brand_id'];
        return $this->actor($uid, $brand, (int) $session['member_id'], $purpose, $session['fingerprint']);
    }

    /** 长进程根据已确认任务的服务端归属重建权限，每次重新判断账号、成员和门店是否仍然有效。 */
    public function actor(
        int $uid,
        int $brand,
        int $memberId,
        string $purpose = 'session',
        ?string $fingerprint = null,
    ): Scope {
        $u = $this->users()->where('id', $uid)->find();
        $b = Scope::tenantRows($this->tenant, 'merchant_brand')
            ->where(['user_id' => $uid, 'id' => $brand])
            ->find();
        Problem::need($u && $b, '品牌或账号已停用', '', 401);
        $member = [];
        $name = trim((string) ($u['real_name'] ?: $u['nickname'])) ?: '品牌管理员';
        if ($memberId) {
            $member = Db::name('mobile_member')
                ->where([
                    'id' => $memberId,
                    'tenant_id' => $this->tenant,
                    'user_id' => $uid,
                    'brand_id' => $brand,
                    'enabled' => 1,
                ])
                ->find();
            Problem::need(
                $member &&
                    in_array($member['role'], ['employee', 'manager'], true) &&
                    ($purpose !== 'session' || $member['activated_at']),
                '登录权限已变更，请联系负责人',
                '',
                401,
            );
            $staff = $this->staffRecord($member);
            $store = Scope::tenantRows($this->tenant, 'merchant_store')
                ->where(['id' => $member['store_id'], 'user_id' => $uid, 'brand_id' => $brand])
                ->find();
            Problem::need($staff && $store, '员工或门店资料已变更，请重新激活', '', 401);
            $member['store'] = $store['name'];
            $member['bound'] = !empty($staff['openid']) && !empty($staff['appid']);
            $name = $staff['name'];
        }
        Problem::need(
            $fingerprint === null || hash_equals($fingerprint, self::fingerprint($u, $member)),
            '权限已调整，请重新登录',
            '',
            401,
        );
        return new Scope($this->tenant, $uid, $brand, $b['name'], $name, $member);
    }

    public function profile(Scope $s): array
    {
        return [
            'name' => $s->name,
            'brand' => $s->brandName,
            'store' => $s->member['store'] ?? '',
            'role' => $s->role,
            'job' => $s->member['job'] ?? '品牌管理员',
            'phone' => Scope::mask($s->member['phone'] ?? ''),
            'ai' => $s->ai,
            'assistantEnabled' => \app\api\logic\assistant\Availability::enabled($s->tenant),
            // 仅当该入口随正式版本上线后才显示，不能以本机存在开发类判断。
            'storeMenuEnabled' => filter_var(env('mobile_ops.store_menu_published', false), FILTER_VALIDATE_BOOLEAN)
                && class_exists(\app\api\logic\StoreMenu::class),
            'bound' => $s->member['bound'] ?? false,
            'storeId' => $s->storeId,
            'hasPassword' => !empty($s->member['secret_hash']),
            // 本机指引和筛选按身份隔离。此标记不含会话信息，服务端从不以它鉴权。
            'uiKey' => substr(
                hash(
                    'sha256',
                    implode('|', [
                        'mobile-ui-v1',
                        $s->tenant,
                        $s->user,
                        $s->brand,
                        $s->storeId,
                        $s->memberId,
                        $s->role,
                    ]),
                ),
                0,
                24,
            ),
        ];
    }

    public function changePassword(Scope $s, array $v): array
    {
        Problem::allow($s->memberId && $s->member['secret_hash'], '请由负责人重新签发激活码设置密码');
        $this->throttle('password:' . $s->memberId, 6);
        $old = self::password(['password' => $v['old'] ?? null], false);
        $new = self::password($v);
        Problem::need(password_verify($old, $s->member['secret_hash']), '原密码不正确', 'old');
        Problem::need($new !== $old, '新密码不能和原密码相同', 'password');
        return Db::transaction(function () use ($s, $new) {
            $affected = $s
                ->rows('member')
                ->where(['id' => $s->memberId, 'revision' => $s->member['revision'], 'enabled' => 1])
                ->update([
                    'secret_hash' => password_hash($new, PASSWORD_DEFAULT),
                    'updated_at' => time(),
                    'revision' => $s->member['revision'] + 1,
                ]);
            Problem::need($affected === 1, '权限已变更，请重新登录', '', 401);
            $s->rows('session')->where('member_id', $s->memberId)->delete();
            $s->audit('password.change', $s->staffId);
            return ['ok' => true];
        });
    }

    public function brands(Scope $s): array
    {
        Problem::allow($s->role === 'brand');
        return [
            'active' => $s->brand,
            'list' => $s->merchant('brand')->field('id,name')->order('id desc')->select()->toArray(),
        ];
    }

    public function switchBrand(Scope $s, string $token, array $v): array
    {
        Problem::allow($s->role === 'brand');
        $brand = Problem::id($v['brand'] ?? null);
        return Db::transaction(function () use ($s, $token, $brand) {
            $u = $this->users()->where('id', $s->user)->find();
            Problem::allow($u && $s->merchant('brand')->where('id', $brand)->find());
            $this->end($token);
            return $this->issue($u, $brand, [], 'session');
        });
    }

    public function endAll(Scope $s): array
    {
        Db::name('mobile_session')
            ->where($s->owner + ['member_id' => $s->memberId])
            ->delete();
        $s->audit('logout.all');
        return ['ok' => true];
    }

    public function end(string $token): void
    {
        Db::name('mobile_session')
            ->where(['tenant_id' => $this->tenant, 'token_hash' => hash('sha256', $token)])
            ->delete();
    }

    public function confirm(string $token, array $v, bool $pick): array
    {
        return Db::transaction(function () use ($token, $v, $pick) {
            $ticket = Db::name('mobile_session')
                ->where(['tenant_id' => $this->tenant, 'token_hash' => hash('sha256', $token)])
                ->lock(true)
                ->find();
            $purpose = $ticket['purpose'] ?? '';
            Problem::need(
                in_array($purpose, $pick ? ['pick'] : ['invite', 'wechat'], true),
                '身份确认已过期，请重新登录',
                '',
                401,
            );
            $s = $this->resolve($token, $purpose);
            $m = $s->rows('member')->where('id', $s->memberId)->lock(true)->find();
            Problem::need($m && $m['revision'] === $s->member['revision'], '员工资料已更新，请重试', '', 401);
            $u = $this->users()->where('id', $s->user)->find();
            $this->end($token);
            if ($pick) {
                return $this->issue($u, $s->brand, $m, $m['activated_at'] ? 'session' : 'wechat');
            }
            $changes = [
                'activated_at' => time(),
                'updated_at' => time(),
                'invitation' => '',
                'invite_until' => 0,
                'revision' => $m['revision'] + 1,
            ];
            if ($purpose === 'invite' || !empty($v['password'])) {
                $changes['secret_hash'] = password_hash(self::password($v), PASSWORD_DEFAULT);
            }
            if ($purpose === 'invite') {
                Problem::need($m['invitation'] && $m['invite_until'] >= time(), '激活码已过期');
            }
            $s->rows('member')->where('id', $s->memberId)->update($changes);
            $s->audit('activate', $s->staffId);
            return $this->issue($u, $s->brand, $changes + $m, 'session');
        });
    }
}
