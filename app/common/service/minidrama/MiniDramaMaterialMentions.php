<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

final class MiniDramaMaterialMentions
{
    public const PATTERN = '/@(角色|商品|图片|视频|音频)\h*「([1-9][0-9]*)·([^」\r\n]*)」/u';
    public const FILE_LABELS = ['image' => '图片', 'video' => '视频', 'audio' => '音频'];

    public static function name(string $name): string
    {
        return trim(str_replace(['「', '」', "\r", "\n"], ' ', $name));
    }

    public static function token(string $label, int $id, string $name): string
    {
        return '@' . $label . '「' . $id . '·' . self::name($name) . '」';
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
