<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\service\smart_edit\SmartEditBillingService;
use app\common\service\smart_edit\SmartEditImsConfigService;
use app\common\service\smart_edit\SmartEditService;
use app\common\service\smart_edit\VideoEditService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;

/** 报价只保存经校验的计划。仅同账号的显式确认可把它转为 Workerman 可认领的任务。 */
final class RemixBatchService
{
    public const TABLE = 'viral_remix_batch';
    public const TARGET = ['board_id' => 'tool-viral-remix', 'node_id' => 'remix'];

    public static function environment(): string
    {
        $env = config('mns.environment');
        if (!in_array($env, ['development', 'production'], true)) {
            throw new RuntimeException('请检查复刻队列运行环境');
        }
        return $env;
    }

    private static function owner(int $tenant, int $user): array
    {
        if ($tenant <= 0 || $user <= 0 || (int)request()->tenantId !== $tenant) {
            throw new InvalidArgumentException('请重新登录');
        }
        return ['tenant_id' => $tenant, 'user_id' => $user, 'environment' => self::environment()];
    }

    private static function fingerprint(array $input): string
    {
        $fields = [
            $input['source_file_id'] ?? null, $input['ratio'] ?? null,
            $input['audio_mode'] ?? null, $input['captions'] ?? false, $input['parts'] ?? null,
        ];
        // Preserve the fingerprint of pending quotes created before style support.
        $style = self::subtitleFields($input);
        if ($style) $fields[] = $style;
        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    private static function subtitleFields(array $input): array
    {
        return array_intersect_key($input, array_flip([
            'subtitle_mode', 'subtitle_font', 'subtitle_font_size', 'subtitle_y_percent', 'subtitle_options',
        ]));
    }

    private static function requestId(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $id)) {
            throw new InvalidArgumentException('请提供有效的批量请求号');
        }
        return $id;
    }

    private static function points(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    public static function quote(int $tenant, int $user, array $input, callable $videoOptions): array
    {
        $scope = self::owner($tenant, $user);
        $file = $input['source_file_id'] ?? null;
        $ratio = $input['ratio'] ?? null;
        $audio = $input['audio_mode'] ?? null;
        $captions = $input['captions'] ?? false;
        $parts = $input['parts'] ?? null;
        if (!is_int($file) || $file < 1 || !is_string($ratio) || !isset(SmartEditService::OUTPUT_SIZES[$ratio])
            || !in_array($audio, ['original', 'generated', 'mute'], true)
            || !is_bool($captions) || ($audio === 'mute' && $captions)) {
            throw new InvalidArgumentException('请检查原片、画幅、音轨和字幕设置');
        }
        if (!is_array($parts) || !array_is_list($parts) || count($parts) < 2 || count($parts) > SmartEditService::MAX_CLIPS) {
            throw new InvalidArgumentException('请选择 2 至 ' . SmartEditService::MAX_CLIPS . ' 段分镜');
        }
        $fields = self::subtitleFields($input);
        if ($fields && (!$captions || ($fields['subtitle_mode'] ?? null) !== 'AI_ASR'
            || !empty($fields['subtitle_options']['align_dialogue']))) {
            throw new InvalidArgumentException('全片字幕仅支持识别成片语音，请检查字幕设置');
        }
        $style = $fields ? VideoEditService::subtitleStyle($fields) : [];
        RemixLibraryService::sourceMaterial($tenant, $user, $file);
        try {
            SmartEditImsConfigService::requirePlatform();
        } catch (\Exception $error) {
            throw new InvalidArgumentException('尚未配置智能剪辑，请联系管理员开通后再生成', 0, $error);
        }
        $merge = SmartEditBillingService::unitPoints();
        $plan = [
            'source_file_id' => $file, 'ratio' => $ratio, 'audio_mode' => $audio, 'captions' => $captions,
            'subtitle_style' => $style,
            'merge_points' => $merge, 'parts' => [],
        ];
        $progress = [
            'merge_id' => null, 'error' => '', 'audio_mode' => $audio, 'audio_note' => '', 'parts' => [],
        ];
        $prices = [];
        $reserved = $estimated = (float)$merge;
        $end = 0.0;
        foreach ($parts as $i => $part) {
            $start = $part['start'] ?? null;
            $to = $part['end'] ?? null;
            $tail = $part['tail'] ?? null;
            $label = '第 ' . ($i + 1) . ' 段';
            if (!is_bool($tail) || ($i === 0 && $tail) || !is_numeric($start) || !is_numeric($to)
                || !is_finite((float)$start) || !is_finite((float)$to)
                || abs((float)$start - $end) > 0.001 || (float)$to - $end < 1 / 30 || (float)$to - $end > 45.001) {
                throw new InvalidArgumentException($label . '切点或尾帧依赖无效');
            }
            $spec = ['start' => $end, 'end' => (float)$to, 'tail' => $tail];
            $end = (float)$to;
            $task = $part['task_id'] ?? null;
            $request = $part['request'] ?? null;
            $price = ['reserved_points' => '0.00', 'estimated_points' => '0.00'];
            try {
                if ($task !== null) {
                    if ($tail || $request !== null || (!is_int($task) && !is_string($task))
                        || !filter_var($task, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                        throw new InvalidArgumentException('请指定可复用的分镜任务');
                    }
                    $task = (int)$task;
                    $call = CanvasVideoService::ownedCall($task, $user, self::TARGET);
                    if (!CanvasVideoService::describe($call)['content_available']) {
                        throw new InvalidArgumentException('分镜尚未生成成功');
                    }
                    $spec['duration'] = (int)($call['result']['seconds'] ?? 0);
                } else {
                    if (!is_array($request) || ($request['remix_storyboard'] ?? null) !== 1) {
                        throw new InvalidArgumentException('仅支持普通分镜请求');
                    }
                    $options = $videoOptions($request, $tail);
                    $seconds = $request['reference_video_seconds'] ?? null;
                    $price = CanvasVideoService::quote($user, self::TARGET, $options, $seconds);
                    $price['estimated_points'] ??= $price['reserved_points'];
                    $spec += ['options' => $options, 'seconds' => $seconds, 'duration' => $options['seconds'], 'price' => $price];
                }
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException($label . '，' . $e->getMessage(), 0, $e);
            }
            $reserved += (float)$price['reserved_points'];
            $estimated += (float)$price['estimated_points'];
            unset($price['quote_key']);
            $prices[] = $price;
            $plan['parts'][] = $spec;
            $progress['parts'][] = [
                'status' => $task === null ? 'waiting' : 'success',
                'task_id' => $task, 'tail_id' => null, 'error' => '',
            ];
        }

        $quote = bin2hex(random_bytes(32));
        $now = time();
        Db::name(self::TABLE)->insert($scope + [
            'quote_key' => $quote, 'input_hash' => self::fingerprint($input),
            'plan' => json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'progress' => json_encode($progress, JSON_THROW_ON_ERROR),
            'status' => 'quoted', 'next_tick' => $now + 1800, 'create_time' => $now, 'update_time' => $now,
        ]);
        return [
            'quote_key' => $quote, 'reserved_points' => self::points($reserved),
            'estimated_points' => self::points($estimated), 'merge_points' => $merge, 'parts' => $prices,
        ];
    }

    public static function submit(int $tenant, int $user, array $input): array
    {
        $scope = self::owner($tenant, $user);
        $id = self::requestId($input['request_id'] ?? null);
        $quote = $input['quote_key'] ?? null;
        if (!is_string($quote) || !preg_match('/\A[a-f0-9]{64}\z/', $quote)) {
            throw new InvalidArgumentException('请先确认批量报价');
        }
        $hash = self::fingerprint($input);
        Db::transaction(static function () use ($scope, $quote, $hash, $id, $input, $tenant, $user): void {
            $row = Db::name(self::TABLE)->where($scope + ['quote_key' => $quote])->lock(true)->find();
            if (!$row || !hash_equals($row['input_hash'], $hash)) {
                throw new InvalidArgumentException('分镜计划已变化，请重新报价');
            }
            if ($row['request_id'] === $id) return;
            if ($row['status'] !== 'quoted' || (int)$row['next_tick'] <= time()) {
                throw new InvalidArgumentException('报价已过期或已提交，请查看批量任务');
            }
            if (Db::name(self::TABLE)->where($scope + ['request_id' => $id])->find()) {
                throw new InvalidArgumentException('此请求号已用于其他分镜任务');
            }
            RemixLibraryService::sourceMaterial($tenant, $user, (int)$input['source_file_id']);
            $plan = json_decode($row['plan'], true, 512, JSON_THROW_ON_ERROR);
            if (SmartEditBillingService::unitPoints() !== $plan['merge_points']) {
                throw new InvalidArgumentException('剪辑单价已更新，请重新确认全片报价');
            }
            Db::name(self::TABLE)->where('id', $row['id'])->update([
                'status' => 'queued', 'request_id' => $id, 'next_tick' => time(), 'update_time' => time(),
            ]);
        });
        return self::status($tenant, $user, $id);
    }

    public static function status(int $tenant, int $user, string $requestId): array
    {
        $id = self::requestId($requestId);
        $row = Db::name(self::TABLE)->where(self::owner($tenant, $user) + ['request_id' => $id])
            ->field('status,progress,next_tick')->find();
        if (!$row) return ['request_id' => $id, 'status' => 'not_found'];
        $progress = json_decode($row['progress'], true, 512, JSON_THROW_ON_ERROR);
        if (in_array($row['status'], ['queued', 'running', 'merging'], true)
            && time() - (int)$row['next_tick'] > 120 && $progress['error'] === '') {
            $progress['error'] = '后台队列已延迟，请联系管理员检查复刻 Worker，勿重复提交';
        }
        $url = '';
        if ($row['status'] === 'success') {
            // 只在读取时重新签发成片地址，不在批量任务中持久化临时 URL。
            $edit = VideoEditService::status($tenant, $user, (int)$progress['merge_id']);
            $url = $edit['video_url'];
        }
        return [
            'request_id' => $id, 'status' => $row['status'], 'video_url' => $url,
            'audio_mode' => $progress['audio_mode'], 'audio_note' => $progress['audio_note'],
            'error' => $progress['error'], 'merge_id' => $progress['merge_id'],
            'parts' => array_map(static fn(array $part) => array_intersect_key(
                $part, array_flip(['status', 'task_id', 'tail_id', 'error'])
            ), $progress['parts']),
        ];
    }
}
