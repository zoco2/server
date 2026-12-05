<?php

declare(strict_types=1);

namespace app\common\service\merchant;

final class StorefrontCopyVariation
{
    /** @return list<string> */
    public static function directions(): array
    {
        $directions = [
            '用资料里最具体的一个特色开头，第二句说这个特色适合什么需求。',
            '先用一句自然的口语带出一个契合资料的场景，再接上门店的具体特色。',
            '像给朋友提个选店建议，从一种偏好或需求切入，顺势说一个有依据的理由。',
            '先说一个能从资料中确认的细节。如果还有另一个独立细节，再自然带出两者的区别。',
            '用短句先点出亮点，再用一句长一点的口语补充能确认的细节。',
            '资料里有具体地区或服务对象时，从它切入再接一个特色。如果缺少这些信息，先写一个有依据的选店理由。',
        ];
        shuffle($directions);

        return array_slice($directions, 0, 2);
    }

    public static function isTooSimilar(string $draft, string $previousDraft): bool
    {
        $current = self::normalize($draft);
        $previous = self::normalize($previousDraft);
        if ($current === '' || $previous === '') {
            return false;
        }
        if ($current === $previous || (mb_strlen($current, 'UTF-8') >= 14 && mb_strlen($previous, 'UTF-8') >= 14
            && mb_substr($current, 0, 14, 'UTF-8') === mb_substr($previous, 0, 14, 'UTF-8'))) {
            return true;
        }

        $currentTrigrams = self::trigrams($current);
        $previousTrigrams = self::trigrams($previous);
        $total = array_sum($currentTrigrams) + array_sum($previousTrigrams);
        if ($total < 12) {
            return false;
        }
        $overlap = 0;
        foreach ($currentTrigrams as $trigram => $count) {
            $overlap += min($count, $previousTrigrams[$trigram] ?? 0);
        }

        return 2 * $overlap / $total >= 0.68;
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? '', 'UTF-8');
    }

    /** @return array<string, int> */
    private static function trigrams(string $text): array
    {
        $chars = mb_str_split($text, 1, 'UTF-8');
        $counts = [];
        $length = count($chars);
        for ($i = 2; $i < $length; $i++) {
            $key = $chars[$i - 2] . $chars[$i - 1] . $chars[$i];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }
}
