<?php
declare(strict_types=1);

use app\api\logic\assistant\{Assignment, Continuation, Writing};
use app\api\logic\mobile_ops\Problem;
use PHPUnit\Framework\TestCase;

/** 不需要数据库、账号或模型凭据。 */
final class MarketingAssistantTest extends TestCase
{
    public function testAssignmentUsesBeijingTimeAcrossDayAndYearBoundaries(): void
    {
        $now = new DateTimeImmutable('2026-12-31 15:50:00 UTC');
        $zone = new DateTimeZone('Asia/Shanghai');
        $dates = [
            '今天 23:51' => '2026-12-31 23:51',
            '明天下午5点半前' => '2027-01-01 17:30',
            '后天中午1点15分' => '2027-01-02 13:15',
            '2027-2-28 09：02' => '2027-02-28 09:02',
        ];
        foreach ($dates as $human => $date) {
            self::assertSame((new DateTimeImmutable($date, $zone))->getTimestamp(), Assignment::deadline($human, $now), $human);
        }
    }

    public function testNoImplicitDeadlineWhenDateOrTimeIsInvalid(): void
    {
        $now = new DateTimeImmutable('2026-12-27 12:30:00 +0800');
        foreach (['今天12:30', '今天上午10点', '明天24:00', '明天12:61', '2027-02-29 17:30',
                  '明天晚上12点', '明天下午17点', '后天中午7点', '08:30', '明天', '下周'] as $value) {
            self::assertNull(Assignment::deadline($value, $now), $value);
        }
    }

    public function testOnlyExplicitRevisionEditsAPendingPreview(): void
    {
        $last = ['_slot' => ['type' => 'name', 'prefix' => '创建文案组', 'suffix' => '，最多使用 3 次'],
            'state' => 'pending', 'createdAt' => time()];
        self::assertSame('创建文案组夏日特饮，最多使用 3 次', Continuation::expand('改成夏日特饮', $last));
        foreach (['确认', '同意', '撤销', '换一批', '查看进度', '如何操作', '新名字'] as $line) {
            self::assertSame($line, Continuation::expand($line, $last));
        }
        $last['createdAt'] -= 900;
        self::assertSame('改成夏日特饮', Continuation::expand('改成夏日特饮', $last));
    }

    public function testAnswersMustRespectTheRequestedSlot(): void
    {
        $last = ['state' => 'answered', 'createdAt' => time(), '_slot' => [
            'type' => 'choice', 'choices' => ['视频', '图片'], 'prefix' => '新建', 'suffix' => '素材夹「六月」',
        ]];
        self::assertSame('新建图片素材夹「六月」', Continuation::expand('图片', $last));
        self::assertSame('音频', Continuation::expand('音频', $last));
        $last['_slot'] = ['type' => 'requirements', 'prefix' => '给小方派任务，', 'brief' => '检查陈列', 'due' => ''];
        self::assertSame('给小方派任务，明天17:30：检查陈列', Continuation::expand('明天17:30', $last));
        self::assertSame('任务列表', Continuation::expand('任务列表', $last));
    }

    public function testRequestKeysAreOpaqueAndBounded(): void
    {
        foreach ([str_repeat('a', 12), 'draft_1-request-23', str_repeat('b', 72)] as $key) {
            self::assertSame($key, Problem::requestKey(compact('key')));
        }
        foreach ([null, ['a'], 15, 'id=0000000000', str_repeat('a', 11), str_repeat('b', 73)] as $key) {
            try {
                Problem::requestKey(compact('key'));
                self::fail('无效编号未被拒绝');
            } catch (Problem $e) {
                self::assertSame(422, $e->getCode());
            }
        }
    }

    public function testModelInputRedactsCommonIdentifiersAndContactDetails(): void
    {
        $text = '茶会 13812345678，shop@example.org，请见 https://example.org/a?ref=1。'
            . str_repeat('A', 33) . ' 12345678901234567X 1234567890123456';
        $clean = new ReflectionMethod(Writing::class, 'clean');
        self::assertSame('茶会 [电话]，[邮箱]，请见 [链接]。[标识] [证件] [号码]', $clean->invoke(null, $text));
    }
}
