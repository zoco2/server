<?php
namespace app\common\service\pay;

use RuntimeException;

final class PaymentAmount
{
    public static function cents(mixed $yuan): int
    {
        if ((!is_string($yuan) && !is_int($yuan) && !is_float($yuan))
            || !preg_match('/\A([0-9]{1,15})(?:\.([0-9]{1,2}))?\z/', (string)$yuan, $parts)) {
            throw new RuntimeException('支付金额格式错误');
        }
        return (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
    }

    public static function checkWechat(mixed $expected, mixed $total): void
    {
        if ((!is_int($total) && !is_string($total)) || !preg_match('/\A[0-9]{1,17}\z/', (string)$total)) {
            throw new RuntimeException('微信支付金额格式错误');
        }
        self::checkTotal($expected, (int)$total);
    }

    public static function checkAlipay(mixed $expected, mixed $total): void
    {
        self::checkTotal($expected, self::cents($total));
    }

    private static function checkTotal(mixed $expected, int $actual): void
    {
        if ($actual <= 0 || self::cents($expected) !== $actual) {
            throw new RuntimeException('支付平台返回的订单金额不匹配');
        }
    }
}
