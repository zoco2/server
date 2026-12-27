<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

final class Problem extends \RuntimeException
{
    public function __construct(string $message, public string $field = '', int $status = 422)
    {
        parent::__construct($message, $status);
    }

    public static function need(mixed $condition, string $message, string $field = '', int $code = 422): void
    {
        if (!$condition) {
            throw new self($message, $field, $code);
        }
    }

    public static function allow(mixed $condition, string $message = '无权访问此内容'): void
    {
        self::need($condition, $message, '', 403);
    }

    public static function text(array $form, string $key, int $max, string $label, bool $required = true): string
    {
        $raw = $form[$key] ?? '';
        self::need(is_string($raw) && mb_check_encoding($raw, 'UTF-8'), '请检查' . $label, $key);
        $v = trim($raw);
        self::need(!$required || $v !== '', '请填写' . $label, $key);
        self::need(mb_strlen($v) <= $max, $label . '最多 ' . $max . ' 字', $key);
        return $v;
    }

    public static function id(mixed $value, string $key = 'id'): int
    {
        self::need(
            (is_int($value) || is_string($value)) && preg_match('/^[1-9]\d{0,15}$/D', (string) $value),
            '请选择有效记录',
            $key,
        );
        return (int) $value;
    }

    public static function requestKey(array $v): string
    {
        $key = self::text($v, 'key', 72, '操作编号');
        self::need(preg_match('/^[a-zA-Z0-9_-]{12,72}$/D', $key), '操作已失效，请重新提交');
        return $key;
    }
}
