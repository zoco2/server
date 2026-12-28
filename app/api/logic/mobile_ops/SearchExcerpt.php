<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

final class SearchExcerpt
{
    // A match can fall beyond the ordinary first 90 characters. The original
    // preview stays intact for clients that use it when selecting an item.
    public static function around(string $text, string $term): array
    {
        if ($term === '' || $text === '') {
            return [];
        }
        $at = mb_stripos($text, $term, 0, 'UTF-8');
        if ($at === false) {
            return [];
        }
        $start = max(0, $at - 8);
        $length = $at - $start + mb_strlen($term, 'UTF-8') + 32;
        $part = mb_substr($text, $start, $length, 'UTF-8');
        $head = $start > 0 ? '…' : '';
        $tail = $start + $length < mb_strlen($text, 'UTF-8') ? '…' : '';
        return ['snippet' => $head . $part . $tail];
    }
}
