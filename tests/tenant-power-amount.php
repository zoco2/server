<?php
// Run standalone with php tests/tenant-power-amount.php. No database or payment provider required.
namespace app\common\enum {
    class PayEnum { public const UNPAID = 0; }
}

namespace app\common\model\power {
    class TenantPowerOrder
    {
        public static array $row;
        public static function create(array $row): array
        {
            self::$row = $row;
            return ['id' => 1];
        }
    }
}

namespace {
    use app\common\model\power\TenantPowerOrder;
    use app\common\service\pay\PaymentAmount;
    use app\common\service\power\TenantPowerMallService;

    require __DIR__ . '/../app/common/service/pay/PaymentAmount.php';
    require __DIR__ . '/../app/common/service/pay/CashCheckoutService.php';
    require __DIR__ . '/../app/common/service/power/TenantPowerMallService.php';

    function mustReject(callable $run): void
    {
        try {
            $run();
        } catch (RuntimeException $e) {
            return;
        }
        throw new LogicException('Invalid amount was accepted');
    }

    $create = fn($amount) => TenantPowerMallService::createOrder(1, 2, 3, 0, $amount);
    foreach (['0.99', '0', '100000.01', '100001', '1.001', '1e2', '-1', ''] as $amount) {
        mustReject(fn() => $create($amount));
    }
    foreach ([['1', 100], ['1.15', 115], ['12.3', 1230], ['99999.99', 9999999], ['100000.00', 10000000]] as [$amount, $points]) {
        $create($amount);
        $row = TenantPowerOrder::$row;
        if ($row['points'] !== $points . '.00' || $row['expire_time'] !== 0
            || PaymentAmount::cents($row['order_amount']) !== $points) {
            throw new LogicException('Invalid custom order');
        }
        PaymentAmount::checkWechat($amount, $points);
        PaymentAmount::checkAlipay($amount, $row['order_amount']);
        foreach ([-1, 1] as $delta) {
            mustReject(fn() => PaymentAmount::checkWechat($amount, $points + $delta));
            mustReject(fn() => PaymentAmount::checkAlipay($amount, number_format(($points + $delta) / 100, 2, '.', '')));
        }
    }
    PaymentAmount::checkWechat('0.29', 29);
    foreach ([null, '', false, [], '115.0', '1.150', '1.15abc'] as $invalid) {
        mustReject(fn() => PaymentAmount::checkWechat('1.15', $invalid));
        mustReject(fn() => PaymentAmount::checkAlipay('1.15', $invalid));
    }
    echo "Tenant power amount checks passed\n";
}
