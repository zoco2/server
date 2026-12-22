<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\service\model_hub\ModelHubVideoClient;
use InvalidArgumentException;

/** 剧本私有的起草输入。可以尚未选完模型、选题，生成时再按当时的模型目录校验。 */
final class MiniDramaDraftConfig
{
    /** 旧编辑器只改分镜时，已有镜头沿用原画幅，新镜头使用项目默认画幅。 */
    public static function reorder(array $config, array $existing, array $shots): array
    {
        if (!isset($config['shot_ratios'])) {
            return $config;
        }
        $ratios = [];
        foreach (array_keys($existing) as $index => $id) {
            $ratios[$id] = $config['shot_ratios'][$index] ?? null;
        }
        $fallback = $config['ratio'] ?: '9:16';
        $config['shot_ratios'] = array_map(static fn(array $shot): string => $ratios[$shot['id']] ?? $fallback, $shots);
        return $config;
    }

    public static function merge(array &$values, array $input, array $existing, ?array $shots): void
    {
        $previous = $values['draft_config'] ?? [];
        if (!array_key_exists('draft_config', $input)) {
            if ($shots !== null && isset($previous['shot_ratios'])) {
                $values['draft_config'] = self::reorder($previous, $existing, $shots);
            }
            return;
        }
        $config = $input['draft_config'];
        if ($config === null) {
            unset($values['draft_config']);
            return;
        }
        if (!is_array($config) || ($config['version'] ?? null) !== 1) {
            throw new InvalidArgumentException('起草配置版本无效，请刷新后重试');
        }
        $prompt = $config['prompt'] ?? null;
        $style = $config['style'] ?? null;
        $seconds = $config['seconds'] ?? null;
        $ratio = $config['ratio'] ?? null;
        $provider = $config['provider'] ?? null;
        $model = $config['model'] ?? null;
        $topics = $config['topics'] ?? null;
        if (!is_string($prompt) || mb_strlen($prompt, 'UTF-8') > 6000
            || !is_string($style) || mb_strlen($style, 'UTF-8') > 2000) {
            throw new InvalidArgumentException('起草内容最多 6000 字，画面风格最多 2000 字');
        }
        if (!is_string($seconds) || strlen($seconds) > 32 || !preg_match('/\A[0-9]{0,16}\z/', trim($seconds))) {
            throw new InvalidArgumentException('请检查起草总时长，按整数秒填写');
        }
        if (!is_string($ratio) || !preg_match('/\A(?:auto|adaptive|[1-9]\d{0,3}:[1-9]\d{0,3})?\z/', $ratio)) {
            throw new InvalidArgumentException('起草画面比例无效');
        }
        if (($provider !== '' || $model !== '') && !ModelHubVideoClient::isRoute($provider, $model)) {
            throw new InvalidArgumentException('请重新选择起草使用的视频模型');
        }
        if (!is_array($topics) || !array_is_list($topics) || count($topics) > 256) {
            throw new InvalidArgumentException('起草选题无效');
        }
        $length = 0;
        foreach ($topics as $topic) {
            if (!is_string($topic) || trim($topic) === '' || ($length += mb_strlen($topic, 'UTF-8')) > 6000) {
                throw new InvalidArgumentException('请检查起草选题，总共最多 6000 字');
            }
        }
        $saved = ['version' => 1] + compact('prompt', 'seconds', 'provider', 'model', 'topics', 'style', 'ratio');
        if (array_key_exists('shot_ratios', $config)) {
            $ratios = $config['shot_ratios'];
            if (!is_array($ratios) || !array_is_list($ratios) || count($ratios) !== count($shots ?? $existing)) {
                throw new InvalidArgumentException('分镜画幅数量与当前镜头不一致');
            }
            $saved['shot_ratios'] = array_map(MiniDramaCanvasTemplates::ratio(...), $ratios);
        } elseif (isset($previous['shot_ratios'])) {
            $saved['shot_ratios'] = $previous['shot_ratios'];
            if ($shots !== null) {
                $saved = self::reorder($saved, $existing, $shots);
            }
        }
        $values['draft_config'] = $saved;
    }
}
