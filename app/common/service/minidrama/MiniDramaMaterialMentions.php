<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

final class MiniDramaMaterialMentions
{
    public const PATTERN = '/@(角色|商品|图片|视频|音频)\h*「([1-9][0-9]*)·([^」\r\n]*)」/u';
    public const STORE = '/@门店\h*「([1-9][0-9]*)·([^」\r\n]*)」/u';
    public const FILE_LABELS = ['image' => '图片', 'video' => '视频', 'audio' => '音频'];

    public static function name(string $name): string
    {
        return trim(str_replace(['「', '」', "\r", "\n"], ' ', $name));
    }

    public static function token(string $label, int $id, string $name): string
    {
        return '@' . $label . '「' . $id . '·' . self::name($name) . '」';
    }

    public static function storeToken(string $text, ?int $storeId): ?string
    {
        if (!str_contains($text, '@门店')) {
            return null;
        }
        preg_match_all(self::STORE, $text, $matches, PREG_SET_ORDER);
        foreach ($matches as [$token, $rawId]) {
            if ($storeId === null || $rawId !== (string)$storeId) {
                throw new \InvalidArgumentException('请选择剧本已关联的门店');
            }
        }
        if (preg_match('/@门店\h*「/u', preg_replace(self::STORE, '', $text))) {
            throw new \InvalidArgumentException('门店引用无效，请重新选择');
        }
        return $matches[0][0] ?? null;
    }

    public static function detachStore(string $text, int $id): string
    {
        return preg_replace_callback(self::STORE, static fn(array $match): string =>
            $match[1] === (string)$id ? '门店' : $match[0], $text);
    }

    /** Resolve an old label only when it identifies one material in the allowed set. */
    public static function uniqueNamedId(array $namesById, string $name): ?int
    {
        $name = self::name($name);
        if ($name === '') {
            return null;
        }
        $found = null;
        foreach ($namesById as $id => $candidate) {
            if (self::name($candidate) === $name) {
                if ($found !== null) {
                    return null;
                }
                $found = (int)$id;
            }
        }
        return $found;
    }
}
