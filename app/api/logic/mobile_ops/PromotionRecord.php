<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\model\geo\GeoArticle;
use app\common\model\geo\GeoOrder;

/** 固定白名单输出。正文只返回可复制的文字，不返回预览地址、外部报告、任务配置或上游错误。 */
final class PromotionRecord
{
    public const BODY_LIMIT = 65536;

    private const GEO = [
        'pending' => '等待诊断', 'queued' => '排队中', 'running' => '诊断中', 'completed' => '已完成',
        'partial_failed' => '部分失败', 'failed' => '诊断失败', 'cancelled' => '已取消',
    ];
    private const PLAN = ['enabled' => '已启用', 'paused' => '已暂停', 'finished' => '已结束'];
    private const RUN = [
        'queued' => '排队中', 'running' => '执行中', 'success' => '已完成', 'failed' => '执行失败',
        'expired' => '已过期', 'cancelled' => '已取消', 'skipped' => '已跳过',
    ];

    public static function item(string $kind, array $r): array
    {
        $title = trim((string) ($r['title'] ?? $r['name'] ?? ''));
        $labels = match ($kind) {
            'articles' => GeoArticle::STATUS_TEXT,
            'orders' => GeoOrder::STATUS_TEXT,
            'geo' => self::GEO,
            'plans' => self::PLAN,
        };
        $summary = [
            'kind' => $kind, 'id' => (string) $r['id'], 'title' => $title,
            'createdAt' => (int) $r['create_time'], 'updatedAt' => (int) $r['update_time'],
        ] + self::state($labels, (string) $r['status']);
        return $summary + match ($kind) {
            'articles' => ['digest' => self::plain((string) $r['digest'])] + self::article($r),
            'orders' => [
                'media' => trim((string) $r['media_name']),
                'orderNo' => preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', (string) $r['order_no']) ? (string) $r['order_no'] : '',
                'finishedAt' => (int) $r['status'] === GeoOrder::STATUS_DONE ? (int) $r['finish_time'] : 0,
            ] + (isset($r['article_id']) ? ['articleId' => (string) $r['article_id']] : []),
            'geo' => self::diagnosis($r),
            'plans' => self::plan($r),
        };
    }

    public static function question(array $r, ?array $summary): array
    {
        return [
            'id' => (string) $r['id'], 'kind' => 'geo', 'prompt' => trim((string) $r['prompt']),
            'samples' => $summary ? (int) $summary['samples'] : null,
            'mentions' => $summary ? (int) $summary['mentions'] : null,
        ] + self::state(self::GEO, (string) $r['status']);
    }

    public static function execution(array $r): array
    {
        return [
            'id' => (string) $r['id'], 'kind' => 'plans', 'scheduledAt' => (int) $r['scheduled_at'],
            'startedAt' => (int) $r['started_at'], 'finishedAt' => (int) $r['finished_at'],
        ] + self::state(self::RUN, (string) $r['status']);
    }

    private static function state(array $labels, string $value): array
    {
        $tone = match ($value) {
            'published', '5', 'completed', 'success' => 'ok',
            'rejected', '2', '100', 'failed', 'partial_failed' => 'warn',
            'submitted', '0', '1', '3', '4', 'queued', 'running', 'enabled' => 'active',
            default => 'neutral',
        };
        return ['state' => $labels[$value] ?? '状态待确认', 'tone' => $tone];
    }

    private static function diagnosis(array $r): array
    {
        $done = (int) $r['completed_count'];
        $percent = static fn($n) => $done > 0 && is_numeric($n) && $n >= 0 && $n <= 1
            ? round((float) $n * 100, 2) : null;
        return [
            'completed' => $done, 'failed' => (int) $r['failed_count'], 'units' => (int) $r['unit_count'],
            'questions' => (int) $r['question_count'], 'finishedAt' => (int) $r['finish_time'],
            'mention' => $percent($r['mention_rate']), 'coverage' => $percent($r['coverage_rate']),
            'citation' => $percent($r['citation_rate']),
        ];
    }

    private static function plan(array $r): array
    {
        $target = $r['target'];
        $schedule = match ($r['schedule_type']) {
            'once' => '仅一次', 'daily' => '每天', 'weekly' => '每周', 'monthly' => '每月',
            'interval' => self::interval((int) $r['interval_seconds']),
            default => '周期待确认',
        };
        return [
            'schedule' => $schedule, 'startAt' => (int) $r['start_at'], 'endAt' => (int) $r['end_at'],
            'nextAt' => $r['status'] === 'enabled' ? (int) $r['next_run_at'] : 0,
            'target' => is_numeric($target) && $target >= 0 && $target <= 100 ? round((float) $target, 2) : null,
        ] + (isset($r['question']) && $r['question'] !== 'null' ? ['question' => trim((string) $r['question'])] : []);
    }

    private static function interval(int $seconds): string
    {
        if ($seconds > 0) {
            foreach ([86400 => '天', 3600 => '小时', 60 => '分钟', 1 => '秒'] as $unit => $label) {
                if ($seconds % $unit === 0) {
                    return '每 ' . intdiv($seconds, $unit) . ' ' . $label;
                }
            }
        }
        return '定时执行';
    }

    private static function article(array $r): array
    {
        if (!array_key_exists('body', $r)) {
            return [];
        }
        $body = (string) $r['body'];
        return ['body' => self::plain(mb_substr($body, 0, self::BODY_LIMIT)), 'truncated' => mb_strlen($body) > self::BODY_LIMIT];
    }

    private static function plain(string $html): string
    {
        $text = preg_replace('~<(script|style|iframe|object|svg)\b[^>]*>.*?</\1\s*>~is', '', $html) ?? '';
        $text = preg_replace('~<(?:br\b[^>]*|/(?:p|div|li|h[1-6]|tr|blockquote)\s*)>~i', "\n", $text) ?? '';
        $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        $plain = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $plain);
        return trim(preg_replace("/[ \t]*\n(?:[ \t]*\n){2,}/", "\n\n", $plain) ?? '');
    }
}
