<?php

declare(strict_types=1);

namespace app\common\service\smart_edit;

use InvalidArgumentException;

/** 短剧自动成片与手动剪辑共用同一组 IMS 自动字幕参数。 */
final class SmartEditSubtitleStyle
{
    private const FONTS = [
        'AlibabaPuHuiTi', 'Microsoft YaHei', 'SimSun', 'KaiTi', 'Source Han Sans CN',
        'Source Han Serif CN', 'HappyZcool-2016', 'Yuanti SC', 'FZFangSong-Z02S', 'FZHei-B01S',
        'FZKai-Z03S', 'FZShuSong-Z01S', 'WenQuanYi MicroHei', 'WenQuanYi Zen Hei Mono', 'WenQuanYi Zen Hei Sharp',
    ];
    private const FLAGS = ['align_dialogue', 'highlight', 'bold', 'italic', 'underline', 'background'];
    private const COLORS = ['font_color', 'highlight_color', 'highlight_outline_color', 'outline_color', 'shadow_color', 'background_color'];
    private const RANGES = [
        'opacity' => [1, 100], 'outline' => [0, 20], 'shadow' => [0, 20],
        'background_opacity' => [0, 100], 'spacing' => [0, 30], 'line_spacing' => [0, 60],
        'text_width' => [40, 100], 'highlight_outline' => [0, 20],
    ];

    public static function validFont(mixed $font): bool
    {
        return is_string($font) && (in_array($font, self::FONTS, true) || $font === 'Alibaba PuHuiTi'
            || (str_starts_with($font, 'library:') && isset(SmartEditFontService::catalog()[substr($font, 8)])));
    }

    public static function validOptions(mixed $options): bool
    {
        if (!is_array($options) || array_is_list($options)) {
            return false;
        }
        foreach ($options as $key => $value) {
            $range = self::RANGES[$key] ?? null;
            $valid = match (true) {
                in_array($key, self::FLAGS, true) => is_bool($value),
                in_array($key, self::COLORS, true) => is_string($value) && preg_match('/\A#[a-fA-F0-9]{6}\z/', $value) === 1,
                $range !== null => is_int($value) && $value >= $range[0] && $value <= $range[1],
                $key === 'alignment' => in_array($value, ['left', 'center', 'right'], true),
                $key === 'adapt' => in_array($value, ['AutoWrap', 'AutoScale'], true),
                default => false,
            };
            if (!$valid) {
                return false;
            }
        }
        return true;
    }

    /** 文本来自已鉴权的生成记录，绝不接受浏览器提供的字体地址或整份时间线。 */
    public static function withDialogue(array $style, array $sources): array
    {
        if (!empty($style['options']['align_dialogue'])) {
            $style['alignment_texts'] = array_map(static fn(array $source): string => $source['dialogue'] ?? '', $sources);
        }
        return $style;
    }

    public static function effect(array $style, int $height, int $index, int $defaultSize): array
    {
        $opt = $style['options'] ?? [];
        $font = $style['font'] ?? 'AlibabaPuHuiTi';
        if (!self::validFont($font)) {
            throw new InvalidArgumentException('不支持的字幕字体');
        }
        $effect = [
            'Type' => 'AI_ASR',
            'Font' => $font,
            'FontSize' => max(1, (int)round(($height > 0 ? $height : 1080) * ($style['font_size'] ?? $defaultSize) / 1080)),
            'FontColor' => $opt['font_color'] ?? '#ffffff',
            'Alignment' => 'TopCenter',
            'Y' => isset($style['y_percent']) ? min(0.9999, round($style['y_percent'] / 100, 4)) : 0.84,
            'Outline' => $opt['outline'] ?? 2,
            'OutlineColour' => $opt['outline_color'] ?? '#000000',
        ];
        if (str_starts_with($font, 'library:')) {
            $effect['FontUrl'] = SmartEditFontService::subtitleUrl(substr($font, 8));
            unset($effect['Font']);
        }
        if (!$opt) {
            return $effect;
        }
        $text = trim($style['alignment_texts'][$index] ?? '');
        if (!empty($opt['align_dialogue']) && $text !== '') {
            $effect['AlignmentText'] = $text;
        }
        $effect['FontFace'] = [
            'Bold' => $opt['bold'] ?? false, 'Italic' => $opt['italic'] ?? false,
            'Underline' => $opt['underline'] ?? false,
        ];
        $effect['FontColorOpacity'] = (string)(($opt['opacity'] ?? 100) / 100);
        $effect['Spacing'] = $opt['spacing'] ?? 0;
        $effect['LineSpacing'] = $opt['line_spacing'] ?? 0;
        $effect['AdaptMode'] = $opt['adapt'] ?? 'AutoWrap';
        $width = ($opt['text_width'] ?? 90) / 100;
        $effect['TextWidth'] = (string)$width;
        $align = $opt['alignment'] ?? 'center';
        if ($align !== 'center') {
            $effect['Alignment'] = $align === 'left' ? 'Left' : 'Right';
            $margin = max(0.01, round((1 - $width) / 2, 4));
            $effect['X'] = $align === 'left' ? $margin : 1 - $margin;
        }
        if (!empty($opt['highlight'])) {
            $effect['NeedHighlighting'] = true;
            $effect['HighlightingStyle'] = [
                'FontColor' => substr($opt['highlight_color'] ?? '#ffda39', 1),
                'OutlineColour' => substr($opt['highlight_outline_color'] ?? $effect['OutlineColour'], 1),
                'Outline' => $opt['highlight_outline'] ?? $effect['Outline'],
            ];
        }
        return self::addLayers($effect, $opt);
    }

    private static function addLayers(array $effect, array $opt): array
    {
        $shadow = $opt['shadow'] ?? 0;
        $color = $opt['shadow_color'] ?? '#000000';
        if (empty($opt['background'])) {
            if ($shadow) {
                $effect['Shadow'] = $shadow;
                $effect['BackColour'] = $color;
            }
            return $effect;
        }
        // IMS 一旦设置 SubtitleEffects，普通 Outline / Shadow 不再生效，需按层重建。
        $layers = [[
            'Type' => 'Box', 'Color' => $opt['background_color'] ?? '#000000',
            'Opacity' => (string)(($opt['background_opacity'] ?? 60) / 100), 'XBord' => 0.28, 'YBord' => 0.12,
        ]];
        if ($shadow) {
            $layers[] = ['Type' => 'Shadow', 'Shift' => $shadow, 'Color' => $color];
        }
        if ($effect['Outline'] > 0) {
            $layers[] = ['Type' => 'Outline', 'Bord' => $effect['Outline'], 'Color' => $effect['OutlineColour']];
        }
        unset($effect['Outline'], $effect['OutlineColour']);
        $effect['SubtitleEffects'] = $layers;
        return $effect;
    }
}
