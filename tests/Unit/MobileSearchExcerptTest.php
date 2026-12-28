<?php
declare(strict_types=1);

use app\api\logic\mobile_ops\SearchExcerpt;
use PHPUnit\Framework\TestCase;

final class MobileSearchExcerptTest extends TestCase
{
    public function testMatchPreservesTheTermAndSurroundingText(): void
    {
        $text = str_repeat('午后', 75) . 'NFC码牌' . str_repeat('雪', 50);
        $result = SearchExcerpt::around($text, 'nfc码牌');
        self::assertSame('…' . str_repeat('午后', 4) . 'NFC码牌' . str_repeat('雪', 32) . '…', $result['snippet']);
        self::assertSame(['snippet' => '🍓 · [夏季].50%'], SearchExcerpt::around('🍓 · [夏季].50%', '[夏季].50%'));
        self::assertSame(['snippet' => '周日新品'], SearchExcerpt::around('周日新品', '周日'));
    }

    public function testEmptyQueryAndMissingTermsDoNotOverridePreview(): void
    {
        self::assertSame([], SearchExcerpt::around('', '茶'));
        self::assertSame([], SearchExcerpt::around('今日', ''));
        self::assertSame([], SearchExcerpt::around('草莓拿铁', '抹茶'));
    }
}
