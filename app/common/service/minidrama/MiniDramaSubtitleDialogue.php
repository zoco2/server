<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

/** 只读取生成时的提示词快照，修改过的剧本不能覆盖旧视频的口播。 */
final class MiniDramaSubtitleDialogue
{
    private const NON_SPEECH = '场景|参考|画面|首镜|尾镜|字幕|标题|商品|道具|提示词|文案|招牌|标语|尾卡|文字|台卡|屏幕|音效|音乐|声音配合|声线|环境音|镜头|运镜|动作|贴纸|转场|旁白提示|服装|布置|定格|本镜|衔接|每张多视图|店名|门头|音色|构图|背景|灯光|光线|景别|画幅|时长|场次|风格|BGM|SFX';
    private const SPEECH = '台词|对白|对话|独白|旁白|口播|画外音|解说';

    public static function extract(string $prompt): string
    {
        $body = explode('【本段正文】', $prompt, 2);
        $body = $body[1] ?? $body[0];
        $body = preg_replace('/【(' . self::SPEECH . '|' . self::NON_SPEECH . ')】[：:]?/u', '$1：', $body) ?? '';
        $body = preg_replace('/\{[^{}]*\}|【[^】]*】/u', ' ', $body) ?? '';
        $lines = preg_split('/\R/u', $body) ?: [];
        $spoken = [];
        $explicit = [];
        $inDialogue = false;
        foreach ($lines as $line) {
            $line = trim($line);
            $hasLabel = preg_match('/^(' . self::SPEECH . ')\s*[：:]\s*(.*)$/u', $line, $m);
            if ($hasLabel) {
                $line = trim($m[2]);
                // 平台把独立台词字段追加为「台词：…」。正文中的旁白与角色对白应按出现顺序保留。
                if (in_array($m[1], ['台词', '对白', '对话'], true)) {
                    $inDialogue = true;
                }
            } elseif (preg_match('/^(?:' . self::NON_SPEECH . ')/iu', $line)) {
                $inDialogue = false;
            }
            if ($line === '') {
                continue;
            }
            // 限定为带说话者/语气标记的引文。招牌、商品名、尾卡里也常有引号。
            preg_match_all('/([\p{L}\p{N}_·]{1,18})(?:[（(][^（）()\n]{0,70}[）)])?\s*[：:]\s*[“「"『]([^”」"』\n]+)[”」"』]/u', $line, $quotes, PREG_SET_ORDER);
            if ($quotes) {
                foreach ($quotes as $part) {
                    if (!preg_match('/' . self::NON_SPEECH . '/iu', $part[1])) {
                        if ($inDialogue) {
                            $explicit[] = $part[2];
                        } else {
                            $spoken[] = $part[2];
                        }
                    }
                }
            } elseif ($inDialogue || $hasLabel) {
                $phrase = preg_replace('/^[\p{L}\p{N}_·]{1,12}(?:[（(][^）)]*[）)])?\s*[：:]\s*/u', '', $line) ?? '';
                if (preg_match('/^[“「"『]([^”」"』]+)[”」"』]/u', $phrase, $quoted)) {
                    $phrase = $quoted[1];
                }
                if ($inDialogue) {
                    $explicit[] = $phrase;
                } else {
                    $spoken[] = $phrase;
                }
            }
        }
        $text = '';
        foreach ($explicit ?: $spoken as $phrase) {
            $phrase = trim(preg_replace('/^[“「"『]|[”」"』]$|[（(][^）)]*[）)]/u', '', trim($phrase)) ?? '');
            if ($phrase === '' || preg_match('/^(无|无台词|无对白|无口播|无旁白|无对话|无声|纯音乐|静音|[-—]+)[。.!！]?$/u', $phrase)
                || preg_match('/@[^\s]*「|声音配合|本镜参考|尾镜[：:]|镜头[：:]|画面[：:]|参考素材|字幕[：:]/u', $phrase)) {
                continue;
            }
            if ($text !== '' && !preg_match('/[。！？；，、…!?.,;]$/u', $text)) {
                $text .= '。';
            }
            $text .= $phrase;
        }
        return $text;
    }
}
