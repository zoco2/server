<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaSubtitleDialogue as Dialogue;
use app\common\service\smart_edit\SmartEditFontService as Fonts;
use app\common\service\smart_edit\SmartEditSubtitleStyle as Style;
use app\common\service\smart_edit\SmartEditTimelineBuilder as Timeline;
use app\common\service\smart_edit\VideoEditService as Edit;

$root = dirname(__DIR__, 2);
$loader = require $root . '/vendor/autoload.php';
$loader->setPsr4('app\\', $root . '/app');

function same(mixed $expected, mixed $actual): void
{
    if ($actual !== $expected) {
        throw new RuntimeException(var_export(compact('expected', 'actual'), true));
    }
}

$script = <<<'PROMPT'
【连续性要求】上一段林晓：“前情不应复述。”
【本段正文】
参考素材对应：图片1，林晓。音频1，女声。
动作：【0:00-0:08｜近景】林晓拍桌子。林晓（质问）：“去哪儿了？”
【0:08-0:13｜反打】陈屿：「攒钱订了顿狠的！」招牌：“菜市火锅”
音效：“咔嚓”
尾卡：“仅限今天”
本镜参考：陈屿对应图片2
PROMPT;
same('去哪儿了？攒钱订了顿狠的！', Dialogue::extract($script));
same('吃饭啦！到啦。', Dialogue::extract("【台词】\n阿林（轻声）：吃饭啦！\n小陈：到啦。\n【音效】开门声"));
same('店里好热闹。开吃吧！', Dialogue::extract("旁白：店里好热闹。\n男主：“开吃吧！”"));
same('来份辣子鸡！', Dialogue::extract($script . "\n台词：“来份辣子鸡！”（兴奋）\n声线：自然"));
same('团购29.9元！', Dialogue::extract("画面：门头特写\n口播：团购29.9元！\n字幕：大促销"));
same('', Dialogue::extract("台词：无对白。\n动作：两人点头\n招牌：“买一送一”\n尾卡：“现在下单”"));
same('', Dialogue::extract("【首镜】海报上印有“团购29.9”\n商品：“套餐”\n镜头：推进\n音效：“叮”"));

same(29, count(Fonts::catalog()));
foreach (Fonts::catalog() as $key => $asset) {
    $style = Edit::subtitleStyle(['subtitle_font' => 'library:' . $key]);
    $effect = Style::effect($style, 1080, 0, 42);
    same(false, isset($effect['Font']));
    same(true, str_ends_with($effect['FontUrl'], '/' . rawurlencode($asset['file'])));
    same('https', parse_url($effect['FontUrl'], PHP_URL_SCHEME));
}
foreach (['Alice', 'library:../x', 'https://example.invalid/style.ttf'] as $bad) {
    same(false, Style::validFont($bad));
}
foreach ([['align_dialogue' => 'false'], ['outline' => -1], ['adapt' => 'Stretch'],
          ['FontUrl' => 'bad'], ['highlight_color' => '#ABC'], ['alignment_texts' => ['注入']]] as $bad) {
    try {
        Edit::subtitleStyle(['subtitle_options' => $bad]);
        throw new RuntimeException('Unexpected style was accepted');
    } catch (InvalidArgumentException) {
    }
}
$options = [
    'align_dialogue' => true, 'highlight' => true, 'highlight_color' => '#F6DD14',
    'highlight_outline' => 4, 'highlight_outline_color' => '#873600',
    'font_color' => '#FAFAFA', 'opacity' => 87, 'bold' => true, 'italic' => false, 'underline' => true,
    'outline' => 3, 'outline_color' => '#123456', 'shadow' => 5, 'shadow_color' => '#010101',
    'background' => true, 'background_color' => '#303030', 'background_opacity' => 65,
    'spacing' => 1, 'line_spacing' => 2, 'text_width' => 80, 'adapt' => 'AutoScale', 'alignment' => 'right',
];
$input = ['subtitle_options' => $options, 'subtitle_font' => 'library:douyin-meihao',
    'subtitle_y_percent' => 67, 'subtitle_font_size' => 42];
$style = Style::withDialogue(Edit::subtitleStyle($input), [['dialogue' => '第一句'], [], ['dialogue' => '最后一句']]);
$items = array_fill(0, 3, ['media_url' => 'https://example.invalid/sample.mp4']);
$timeline = Timeline::buildMerge($items, outputHeight: 1920, autoSubtitles: true, autoSubtitleStyle: $style);
$clips = $timeline['VideoTracks'][0]['VideoTrackClips'];
same(['第一句', null, '最后一句'], array_map(static fn($clip) => $clip['Effects'][0]['AlignmentText'] ?? null, $clips));
$effect = $clips[0]['Effects'][0];
same('AI_ASR', $effect['Type']);
same(75, $effect['FontSize']);
same('#FAFAFA', $effect['FontColor']);
same('0.87', $effect['FontColorOpacity']);
same(['Bold' => true, 'Italic' => false, 'Underline' => true], $effect['FontFace']);
same('Right', $effect['Alignment']);
same(0.9, $effect['X']);
same(0.67, $effect['Y']);
same('0.8', $effect['TextWidth']);
same('AutoScale', $effect['AdaptMode']);
same(1, $effect['Spacing']);
same(2, $effect['LineSpacing']);
same(true, $effect['NeedHighlighting']);
same(['FontColor' => 'F6DD14', 'OutlineColour' => '873600', 'Outline' => 4], $effect['HighlightingStyle']);
same(['Box', 'Shadow', 'Outline'], array_column($effect['SubtitleEffects'], 'Type'));
same('0.65', $effect['SubtitleEffects'][0]['Opacity']);
same(false, isset($effect['Outline']) || isset($effect['Shadow']));
$style['options'] = array_replace($options, [
    'highlight' => false, 'align_dialogue' => false, 'background' => false, 'alignment' => 'left',
]);
$simple = Style::effect($style, 1080, 0, 42);
same(false, isset($simple['NeedHighlighting']) || isset($simple['HighlightingStyle']) || isset($simple['AlignmentText']));
same('Left', $simple['Alignment']);
same(0.1, $simple['X']);
same(5, $simple['Shadow']);
same('#010101', $simple['BackColour']);
same(3, $simple['Outline']);
same(false, isset(Timeline::buildMerge($items, autoSubtitleStyle: $style)['VideoTracks'][0]['VideoTrackClips'][0]['Effects']));
echo "Subtitle dialogue, catalog, alignment, highlighting, layers and typography checks passed.\n";
