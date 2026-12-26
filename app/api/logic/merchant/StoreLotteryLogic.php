<?php

declare(strict_types=1);

namespace app\api\logic\merchant;

use app\common\model\merchant\MerchantStore;
use InvalidArgumentException as Invalid;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

final class StoreLotteryLogic
{
    private const SETTINGS = 'merchant_store_lottery';
    private const DRAWS = 'merchant_store_lottery_draw';
    private const TICKET_TTL = 1800;
    private const TOTAL = 10000;

    /** 两张抽奖表共用，所有读写都按租户、商家、门店限定。 */
    public static function enabledStores(int $tenant, int $owner, array $ids): array
    {
        try {
            return Db::name(self::SETTINGS)->where([
                'tenant_id' => $tenant, 'user_id' => $owner, 'enabled' => 1,
            ])->whereIn('store_id', $ids)->column('store_id');
        } catch (Throwable $e) {
            // 升级期间不让可选的抽奖功能阻断原门店列表和扫码页。
            Log::warning('读取门店抽奖开关失败', ['exception' => get_class($e)]);
            return [];
        }
    }

    private static function merchantScope(int $id, bool $lock = false): array
    {
        $store = MerchantScope::query(MerchantStore::class)->where('id', $id)
            ->field('id,tenant_id,user_id')->lock($lock)->findOrEmpty();
        if ($store->isEmpty() || (int)$store['tenant_id'] <= 0 || (int)$store['user_id'] <= 0) {
            throw new Invalid('门店不存在或无权限');
        }
        return ['tenant_id' => (int)$store['tenant_id'], 'user_id' => (int)$store['user_id'], 'store_id' => $id];
    }

    private static function settings(?array $row): array
    {
        return [
            'enabled' => (bool)($row['enabled'] ?? false),
            'prizes' => $row ? json_decode($row['prizes'], true, 16, JSON_THROW_ON_ERROR) : [],
            'revision' => (int)($row['revision'] ?? 0),
        ];
    }

    public static function detail(int $id): array
    {
        $scope = self::merchantScope($id);
        return self::settings(Db::name(self::SETTINGS)->where($scope)->find());
    }

    public static function save(int $id, array $params): array
    {
        if (!is_bool($params['enabled'] ?? null) || !is_int($params['revision'] ?? null)) {
            throw new Invalid('请重新打开抽奖设置后保存');
        }
        return Db::transaction(static function () use ($id, $params) {
            // 首次保存也锁住门店，避免两份初始配置同时写入。
            $scope = self::merchantScope($id, true);
            $row = Db::name(self::SETTINGS)->where($scope)->lock(true)->find();
            $old = self::settings($row);
            if ($old['revision'] !== $params['revision']) {
                throw new Invalid('设置已被更新，请重新打开抽奖设置');
            }
            $enabled = $params['enabled'];
            // 关闭时保留最后一次有效奖品配置，丢弃未保存的表单编辑。
            $prizes = $enabled ? self::validatePrizes($params['prizes'] ?? null) : $old['prizes'];
            if ($old['enabled'] === $enabled && $prizes === $old['prizes']) {
                return $old;
            }
            $data = [
                'enabled' => (int)$enabled,
                'prizes' => json_encode($prizes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'revision' => $old['revision'] + 1,
                'update_time' => time(),
            ];
            if ($row) {
                Db::name(self::SETTINGS)->where($scope)->update($data);
            } else {
                Db::name(self::SETTINGS)->insert($scope + $data);
            }
            return self::settings($data);
        });
    }

    public static function validatePrizes(mixed $input): array
    {
        if (!is_array($input) || !$input || count($input) > 7 || !array_is_list($input)) {
            throw new Invalid('请设置 1 至 7 个奖品');
        }
        $prizes = [];
        $total = 0;
        foreach ($input as $index => $item) {
            $label = '第' . ($index + 1) . '个奖品';
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $bp = $item['probability_bp'] ?? null;
            if ($name === '' || mb_strlen($name) > 16 || preg_match('/[\p{C}<>]|^\s|\s$/u', $name)) {
                throw new Invalid($label . '名称需为 1 至 16 个可见字符');
            }
            if ($name === '谢谢参与' || in_array($name, array_column($prizes, 'name'), true)) {
                throw new Invalid($label . '名称重复，请更换名称');
            }
            if (!is_int($bp) || $bp < 1 || $bp > self::TOTAL) {
                throw new Invalid($label . '中奖概率应在 0.01% 至 100% 之间');
            }
            $total += $bp;
            $prizes[] = ['name' => $name, 'probability_bp' => $bp];
        }
        if ($total > self::TOTAL) {
            throw new Invalid('中奖概率合计不能超过 100%');
        }
        return $prizes;
    }

    /** 每次按万分比取一个整数，余量为谢谢参与。 */
    public static function prizeIndex(array $prizes, int $roll): int
    {
        foreach ($prizes as $index => $prize) {
            $roll -= $prize['probability_bp'];
            if ($roll <= 0) {
                return $index;
            }
        }
        return -1;
    }

    public static function prepare(int $id, array $params): array
    {
        $feature = $params['feature'] ?? null;
        $visitor = $params['visitor'] ?? null;
        if (!is_string($feature) || !is_string($visitor) || !preg_match('/^[a-f0-9]{32}$/D', $visitor)) {
            throw new Invalid('请重新从门店参与抽奖');
        }
        $scope = StoreDesignLogic::lotteryScope($id, $feature);
        $settings = self::settings(Db::name(self::SETTINGS)->where($scope)->find());
        if (!$settings['enabled']) {
            return ['enabled' => false];
        }
        $key = self::drawKey($scope, $visitor);
        $existing = Db::name(self::DRAWS)->where($key)->find();
        if ($existing) {
            return self::result($existing);
        }
        $ticket = bin2hex(random_bytes(24));
        $session = ['key' => $key, 'feature' => $feature, 'revision' => $settings['revision']];
        if (!Cache::set(self::cacheKey($ticket), $session, self::TICKET_TTL)) {
            throw new Invalid('暂时无法准备抽奖，请重试');
        }
        return ['enabled' => true, 'prizes' => $settings['prizes'], 'ticket' => $ticket];
    }

    public static function draw(int $id, array $params): array
    {
        $ticket = $params['ticket'] ?? null;
        $visitor = $params['visitor'] ?? null;
        if (!is_string($ticket) || !preg_match('/^[a-f0-9]{48}$/D', $ticket) || !is_string($visitor)
            || ($params['confirmed'] ?? null) !== true) {
            throw new Invalid('请确认完成转发或评价后再抽奖');
        }
        $session = Cache::get(self::cacheKey($ticket));
        if (!is_array($session)) {
            throw new Invalid('抽奖页面已过期，请重新加载');
        }
        $scope = StoreDesignLogic::lotteryScope($id, $session['feature']);
        return Db::transaction(static function () use ($scope, $visitor, $session) {
            $row = Db::name(self::SETTINGS)->where($scope)->lock(true)->find();
            if (empty($row['enabled'])) {
                return ['enabled' => false];
            }
            $key = self::drawKey($scope, $visitor);
            if ($key !== $session['key']) {
                throw new Invalid('抽奖资格已过期，请重新进入门店');
            }
            // 锁内回读当日结果，双击、并发标签页与超时重试都返回原奖品快照。
            $existing = Db::name(self::DRAWS)->where($key)->lock(true)->find();
            if ($existing) {
                return self::result($existing);
            }
            if ((int)$row['revision'] !== $session['revision']) {
                throw new Invalid('奖品设置已更新，请重新加载后抽奖');
            }
            $prizes = self::validatePrizes(self::settings($row)['prizes']);
            $draw = $key + [
                'feature' => $session['feature'],
                'revision' => $session['revision'],
                'prizes' => $row['prizes'],
                'prize_index' => self::prizeIndex($prizes, random_int(1, self::TOTAL)),
                'create_time' => time(),
            ];
            Db::name(self::DRAWS)->insert($draw);
            return self::result($draw);
        });
    }

    private static function drawKey(array $scope, string $visitor): array
    {
        $day = date('Y-m-d');
        return $scope + [
            'draw_day' => $day,
            'visitor_hash' => hash('sha256', implode(':', $scope) . ':' . $day . ':' . $visitor),
        ];
    }

    private static function cacheKey(string $ticket): string
    {
        return 'store_lottery:' . hash('sha256', $ticket);
    }

    private static function result(array $draw): array
    {
        return [
            'enabled' => true,
            'prizes' => json_decode($draw['prizes'], true, 16, JSON_THROW_ON_ERROR),
            'result' => [
                'index' => (int)$draw['prize_index'],
                'time' => date('Y-m-d H:i:s', (int)$draw['create_time']),
            ],
        ];
    }
}
