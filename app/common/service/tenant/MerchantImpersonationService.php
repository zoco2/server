<?php

declare(strict_types=1);

namespace app\common\service\tenant;

use app\common\enum\user\UserTerminalEnum;
use app\common\model\merchant\MerchantBrand;
use app\common\model\user\User;
use DomainException;
use think\facade\Db;

final class MerchantImpersonationService
{
    private const TABLE = 'merchant_impersonation';
    private const TOKEN_PREFIX = 'merchant_ops_';
    private const TICKET_TTL = 60;
    private const SESSION_TTL = 1800;

    public static function issue(int $tenantId, int $adminId, int $brandId, int $userId, string $redirect, string $proof): array
    {
        if ($tenantId <= 0 || $adminId <= 0 || $brandId <= 0 || $userId <= 0
            || !in_array($redirect, ['/ai', '/merchant'], true) || !self::validSecret($proof)) {
            throw new DomainException('代运营参数无效');
        }

        self::assertBrandOwner($tenantId, $brandId, $userId);
        if (self::activeUser($tenantId, $userId)->isEmpty()) {
            throw new DomainException('商家账号不存在或已停用');
        }

        $ticket = bin2hex(random_bytes(32));
        $now = time();
        Db::name(self::TABLE)->insert([
            'tenant_id' => $tenantId,
            'admin_id' => $adminId,
            'brand_id' => $brandId,
            'user_id' => $userId,
            'redirect' => $redirect,
            'ticket_hash' => hash('sha256', $ticket),
            'proof_hash' => hash('sha256', $proof),
            'ticket_expires_at' => $now + self::TICKET_TTL,
            'create_time' => $now,
        ]);

        return ['ticket' => $ticket, 'expires_in' => self::TICKET_TTL];
    }

    public static function exchange(int $tenantId, string $ticket, string $proof): array
    {
        if ($tenantId <= 0 || !self::validSecret($ticket) || !self::validSecret($proof)) {
            throw new DomainException('代运营票据无效，请从租户后台重新进入');
        }

        return Db::transaction(static function () use ($tenantId, $ticket, $proof): array {
            $row = Db::name(self::TABLE)->where([
                'tenant_id' => $tenantId,
                'ticket_hash' => hash('sha256', $ticket),
            ])->lock(true)->find();
            $now = time();
            if (!$row || (int)$row['used_at'] > 0 || (int)$row['ticket_expires_at'] <= $now
                || !hash_equals($row['proof_hash'], hash('sha256', $proof))) {
                throw new DomainException('代运营票据无效或已过期，请从租户后台重新进入');
            }

            $userId = (int)$row['user_id'];
            self::assertBrandOwner($tenantId, (int)$row['brand_id'], $userId);
            if (self::activeUser($tenantId, $userId)->isEmpty()) {
                throw new DomainException('商家账号不存在或已停用');
            }

            $token = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
            $expiresAt = $now + self::SESSION_TTL;
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'used_at' => $now,
                'session_hash' => hash('sha256', $token),
                'session_expires_at' => $expiresAt,
            ]);

            return ['token' => $token, 'expire_time' => $expiresAt, 'redirect' => $row['redirect']];
        });
    }

    public static function isToken(string $token): bool
    {
        return str_starts_with($token, self::TOKEN_PREFIX);
    }

    public static function userInfo(string $token): array
    {
        $row = Db::name(self::TABLE)->where('session_hash', hash('sha256', $token))
            ->where('session_expires_at', '>', time())->find();
        if (!$row) {
            return [];
        }

        $user = self::activeUser((int)$row['tenant_id'], (int)$row['user_id']);
        if ($user->isEmpty()) {
            return [];
        }

        return [
            'user_id' => $user->id,
            'tenant_id' => $user->tenant_id,
            'nickname' => $user->nickname,
            'token' => $token,
            'sn' => $user->sn,
            'mobile' => $user->mobile,
            'avatar' => $user->avatar,
            'terminal' => UserTerminalEnum::PC,
            'expire_time' => (int)$row['session_expires_at'],
        ];
    }

    public static function revoke(string $token): bool
    {
        return Db::name(self::TABLE)->where('session_hash', hash('sha256', $token))
            ->where('session_expires_at', '>', time())->update(['session_expires_at' => time()]) > 0;
    }

    private static function assertBrandOwner(int $tenantId, int $brandId, int $userId): void
    {
        if (MerchantBrand::where(['tenant_id' => $tenantId, 'id' => $brandId, 'user_id' => $userId])
            ->findOrEmpty()->isEmpty()) {
            throw new DomainException('品牌与本租户的商家账号不匹配');
        }
    }

    private static function activeUser(int $tenantId, int $userId): User
    {
        return User::where(['tenant_id' => $tenantId, 'id' => $userId, 'is_disable' => 0])->findOrEmpty();
    }

    private static function validSecret(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
