<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use think\facade\Db;

final class MoviePlan
{
    public static function multi(array $d): bool
    {
        return $d['kind'] === 'drama' || !empty($d['edit']);
    }

    public static function rows(array $row)
    {
        return Db::name('mobile_movie_step')->where([
            'movie_id' => $row['id'],
            'tenant_id' => $row['tenant_id'],
            'user_id' => $row['user_id'],
            'revision' => $row['revision'],
        ]);
    }

    public static function price(Scope $s, array $row, array $d, string $engine): array
    {
        $steps = [];
        $cache = [];
        $pcOnly = false;
        $durations = [];
        $step = static function (string $kind, int $seconds, array $quote = []) use (&$steps) {
            $steps[] = [
                'seq' => count($steps) + 1,
                'kind' => $kind,
                'seconds' => $seconds,
                'digest' => $quote['digest'] ?? '',
                'reserved' => (float) ($quote['reserved'] ?? 0),
            ];
        };
        if ($engine === 'hub') {
            $m = null;
            foreach (MovieHub::available() as $opt) {
                if ($opt['model'] === $d['model'] && $opt['provider'] === $d['provider']) {
                    $m = $opt;
                }
            }
            Problem::need($m, '所选视频模型暂不可用，请更换模型');
            $durations = DramaPlan::split($d['seconds'], $m['min'], $m['max']);
        }
        if ($engine === 'script' || ($engine === 'hub' && $d['kind'] === 'drama' && $d['mode'] === 'idea')) {
            $step('script', 0, DramaScript::price($s, $row, $d, $durations));
        }
        foreach ($durations as $duration) {
            $quote = $cache[$duration] ??= MovieHub::price($row, array_replace($d, ['seconds' => $duration]));
            $pcOnly = $quote['pcOnly'];
            $step('video', $duration, $quote);
        }
        if ($engine === 'local') {
            $step('local', $d['kind'] === 'avatar' ? $d['duration'] : $d['seconds']);
        }
        if (count($durations) > 1) {
            $step('join', $d['seconds']);
        }
        if (!empty($d['edit'])) {
            $sec = $engine === 'local' ? $d['duration'] : $d['seconds'];
            $step('edit', $sec, BroadcastEdit::price($s, $row, $d, $sec));
        }
        return [
            'digest' => hash('sha256', json_encode($steps, JSON_THROW_ON_ERROR)),
            'pcOnly' => $pcOnly,
            'reserved' => round(array_sum(array_column($steps, 'reserved')), 2),
            'steps' => $steps,
        ];
    }

    public static function put(array $row, array $steps): void
    {
        Db::name('mobile_movie_step')
            ->where(['movie_id' => $row['id'], 'tenant_id' => $row['tenant_id']])
            ->delete();
        foreach ($steps as $step) {
            Db::name('mobile_movie_step')->insert(
                $step + [
                    'movie_id' => $row['id'],
                    'tenant_id' => $row['tenant_id'],
                    'user_id' => $row['user_id'],
                    'revision' => $row['revision'],
                    'updated_at' => time(),
                ],
            );
        }
    }

    public static function summary(array $steps): array
    {
        return array_map(
            fn($i) => [
                'kind' => $i['kind'],
                'seconds' => (int) $i['seconds'],
                'points' => (float) $i['reserved'],
                'state' => $i['state'] ?? 'pending',
                'charged' => isset($i['charged']) ? (float) $i['charged'] : null,
            ],
            $steps,
        );
    }

    public static function details(Scope $s, array $row): array
    {
        if ($row['state'] === 'draft') {
            return [];
        }
        $steps = self::rows($row)->order('seq')->select()->toArray();
        $out = ['steps' => self::summary($steps), 'original' => 0];
        $original = (int) (MovieSpec::read($row)['sourceAsset'] ?? 0);
        if (
            $original &&
            $s
                ->rows('asset')
                ->where(['author' => $s->memberId, 'id' => $original])
                ->whereNull('deleted_at')
                ->count()
        ) {
            $out['original'] = $original;
        }
        foreach ($steps as $step) {
            if ($step['kind'] === 'script' && $step['state'] === 'done') {
                $out['written'] = json_decode($step['result'], true);
            }
            if (in_array($step['kind'], ['video', 'local'], true) && $step['asset_id'] && $row['kind'] === 'avatar') {
                if (
                    $s
                        ->rows('asset')
                        ->where(['author' => $s->memberId, 'id' => $step['asset_id']])
                        ->whereNull('deleted_at')
                        ->count()
                ) {
                    $out['original'] = (int) $step['asset_id'];
                }
            }
        }
        return $out;
    }
}
