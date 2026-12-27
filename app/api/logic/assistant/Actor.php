<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\{Problem, Scope};
use think\facade\Db;

final class Actor
{
    public readonly array $owner;
    public readonly array $scope;

    public function __construct(
        public readonly int $tenant,
        public readonly int $user,
        public readonly ?Scope $mobile = null,
    ) {
        Problem::allow(Availability::enabled($tenant), '本站暂未开放智能助手');
        $this->owner = ['tenant_id' => $tenant, 'user_id' => $user];
        $this->scope = $this->owner + [
            'client' => $mobile ? 'mobile' : 'pc',
            'brand_id' => $mobile?->brand ?? 0,
            'member_id' => $mobile?->memberId ?? 0,
            'store_id' => $mobile?->storeId ?? 0,
            'actor_role' => $mobile?->role ?? 'owner',
        ];
        if (!$mobile) {
            Problem::allow(Scope::tenantRows($tenant, 'user')->where(['id' => $user, 'is_disable' => 0])->find(),
                '当前账号不可用，请重新登录');
        }
    }

    /** 在确认事务内重新校验写入人，处理打开页面后被停用或调整权限的情况。 */
    public function verifyWriter(): void
    {
        Problem::allow($this->account()->lock(true)->find(), '账号已停用，请联系负责人');
        $s = $this->mobile;
        if (!$s) {
            return;
        }
        Problem::allow($s->merchant('brand')->where('id', $s->brand)->lock(true)->find(), '品牌已变更，请重新登录');
        if ($s->memberId) {
            $row = $s->rows('member')->where(['id' => $s->memberId, 'role' => $s->role, 'store_id' => $s->storeId,
                'staff_id' => $s->staffId, 'enabled' => 1, 'revision' => $s->member['revision']])->lock(true)->find();
            Problem::allow($row && $row['activated_at'] && (bool)$row['ai'] === $s->ai,
                '成员权限已调整，请重新登录');
        }
    }

    public function canUseModel(): bool
    {
        return ($this->mobile?->ai ?? true) && Availability::flag('model_enabled');
    }

    public function account()
    {
        return Scope::tenantRows($this->tenant, 'user')->where(['id' => $this->user, 'is_disable' => 0]);
    }

    public function merchant(string $name)
    {
        return Scope::tenantRows($this->tenant, 'merchant_' . $name)->where('user_id', $this->user);
    }

    public function throttle(string $action): void
    {
        $limit = match ($action) {
            'ask' => 30,
            'decide' => 20,
            'model' => 8,
            default => 100,
        };
        $bucket = hash('sha256', implode('|', [...array_values($this->scope), $action, intdiv(time(), 60)]));
        $table = Db::name('assistant_rate')->getTable();
        Db::execute("INSERT INTO $table (bucket,hits,expires_at) VALUES (?,1,?) ON DUPLICATE KEY UPDATE hits=hits+1",
            [$bucket, time() + 120]);
        Problem::need((int)Db::name('assistant_rate')->where('bucket', $bucket)->value('hits') <= $limit,
            '操作太频繁，请稍等一分钟再试', '', 429);
        if (random_int(1, 32) === 1) {
            Db::name('assistant_rate')->where('expires_at', '<', time())->limit(200)->delete();
        }
    }

    public function audit(int $thread, int $turn, string $operation, string $event, int $target = 0): void
    {
        Db::name('assistant_audit')->insert($this->owner + [
            'member_id' => $this->scope['member_id'],
            'thread_id' => $thread,
            'turn_id' => $turn,
            'operation' => $operation,
            'event' => $event,
            'target_id' => $target,
            'created_at' => time(),
        ]);
    }
}
