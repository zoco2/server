<?php

declare(strict_types=1);

namespace app\common\service\smart_edit;

use app\common\model\smart_edit\SmartEditTask;
use app\common\service\open_platform\OpenSafeHttp;
use InvalidArgumentException;
use think\facade\Log;

final class VideoEditService
{
    public static function submit(int $tenant, int $user, array $input): array
    {
        $videos = $input['videos'] ?? null;
        if (!is_array($videos) || !array_is_list($videos) || $videos === [] || count($videos) > SmartEditService::MAX_CLIPS) {
            throw new InvalidArgumentException('请选择 1 至 ' . SmartEditService::MAX_CLIPS . ' 段视频');
        }
        $subtitleMode = $input['subtitle_mode'] ?? '';
        if (!in_array($subtitleMode, ['', 'AI_ASR'], true)) {
            throw new InvalidArgumentException('subtitle_mode 只支持 AI_ASR');
        }
        $ratio = $input['aspect_ratio'] ?? SmartEditService::DEFAULT_ASPECT_RATIO;
        if (!is_string($ratio) || !isset(SmartEditService::OUTPUT_SIZES[$ratio])) {
            throw new InvalidArgumentException('不支持的视频比例');
        }
        $title = $input['title'] ?? '视频剪辑';
        if (!is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 100) {
            throw new InvalidArgumentException('请填写 100 字以内的剪辑标题');
        }
        $expectedPoints = $input['expected_unit_points'] ?? null;
        if ($expectedPoints !== null && (!is_int($expectedPoints) || $expectedPoints < 0)) {
            throw new InvalidArgumentException('expected_unit_points 必须是非负整数');
        }

        $referenceId = $input['reference_id'] ?? null;
        if ($referenceId !== null && (!is_string($referenceId) || trim($referenceId) === '' || mb_strlen($referenceId) > 160)) {
            throw new InvalidArgumentException('reference_id 必须是 160 字以内的非空字符串');
        }

        $style = $subtitleMode === 'AI_ASR' ? self::subtitleStyle($input) : [];
        $clips = self::clips($videos);
        $task = SmartEditService::submitSingleTask($tenant, $user, [
            'title' => trim($title),
            'aspect_ratio' => $ratio,
            'subtitle_mode' => $subtitleMode,
            'auto_subtitle_style' => $style,
            'reference_id' => $referenceId,
        ], $clips, ['expected_unit_points' => $expectedPoints]);

        return self::describe($task);
    }

    public static function status(int $tenant, int $user, int $id): array
    {
        return self::describe(SmartEditService::detail($tenant, $user, $id));
    }

    private static function subtitleStyle(array $input): array
    {
        $y = $input['subtitle_y_percent'] ?? null;
        $size = $input['subtitle_font_size'] ?? null;
        $font = $input['subtitle_font'] ?? null;
        if ($y !== null && ((!is_int($y) && !is_float($y)) || !is_finite($y) || $y < 0 || $y > 100)) {
            throw new InvalidArgumentException('字幕位置必须介于 0 和 100 之间');
        }
        if ($size !== null && (!is_int($size) || $size < 12 || $size > 120)) {
            throw new InvalidArgumentException('字幕字号必须是 12 到 120 之间的整数');
        }
        $fonts = ['AlibabaPuHuiTi', 'Microsoft YaHei', 'SimSun', 'KaiTi', 'Source Han Sans CN'];
        if ($font !== null && !in_array($font, $fonts, true)) {
            throw new InvalidArgumentException('不支持的字幕字体');
        }

        return ['y_percent' => $y, 'font_size' => $size, 'font' => $font];
    }

    private static function clips(array $videos): array
    {
        $clips = [];
        $validated = [];
        foreach ($videos as $input) {
            $video = is_string($input) ? ['url' => $input] : $input;
            $url = is_array($video) ? ($video['url'] ?? null) : null;
            if (!is_string($url) || strlen($url) > 8192 || str_contains($url, '\\') || !filter_var($url, FILTER_VALIDATE_URL)) {
                throw new InvalidArgumentException('请填写有效的公网视频 HTTPS 地址');
            }

            $in = self::seconds($video['in'] ?? 0);
            $out = self::seconds($video['out'] ?? 0);
            if ($out > 0 && $out <= $in) {
                throw new InvalidArgumentException('截取结束时间必须大于开始时间');
            }
            if (!isset($validated[$url])) {
                // 检查地址，下载由 IMS 执行。保留原 URL 中的 OSS 签名。
                OpenSafeHttp::resolve($url);
                $validated[$url] = true;
            }
            $clips[] = ['url' => $url, 'in' => $in, 'out' => $out];
        }

        // Timeline 和任务参数使用 MySQL TEXT，给其余剪辑字段留出空间。
        if (strlen(json_encode($clips, JSON_THROW_ON_ERROR)) > 48000) {
            throw new InvalidArgumentException('视频地址总长度超出限制');
        }
        return $clips;
    }

    private static function seconds(mixed $value): float
    {
        if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
            throw new InvalidArgumentException('截取时间必须是非负秒数');
        }
        return round((float)$value, 4);
    }

    private static function describe(array $task): array
    {
        $url = $task['status'] === SmartEditTask::STATUS_SUCCESS ? (string)$task['output_url'] : '';
        if ($url !== '') {
            $config = SmartEditImsConfigService::getPlatform();
            if ($config['private_access'] && $task['storage_domain'] === $config['domain']) {
                try {
                    $url = SmartEditImsConfigService::objectUrl($config, (string)$task['output_uri']);
                } catch (\Exception $error) {
                    Log::warning('[video_edit] 成片签名失败 task=' . $task['id'] . ' ' . $error->getMessage());
                    $url = '';
                }
            }
        }
        return [
            'id' => (int)$task['id'],
            'status' => (string)$task['status'],
            'subtitle_mode' => ($task['params_json']['subtitle_mode'] ?? '') ?: null,
            'reference_id' => $task['params_json']['reference_id'] ?? null,
            'video_url' => $url,
            'unit_points' => (int)($task['params_json']['unit_points'] ?? 0),
            'charged_points' => (float)($task['user_charge_points'] ?? 0),
            'error_code' => (string)($task['error_code'] ?? ''),
            'error_message' => (string)($task['error_message'] ?? ''),
        ];
    }
}
