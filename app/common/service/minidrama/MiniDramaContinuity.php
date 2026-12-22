<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

/** 报价与提交共用同一份有序快照。只生成本次请求的提示，不写回剧本。 */
final class MiniDramaContinuity
{
    private const ENTRY = [
        'match' => '连续动作，从上镜末态开始，保持原机位、持物手、表情、动作方向和速度，接着完成动作，不重做起势。',
        'angle' => '同场切镜，保持光向、空间轴线与人物站位关系，换机位或景别，避免跳轴。',
        'reverse' => '正反打，保持对话轴线和光向，视线与对方相接，切到本段人物，勿把对方的脸或衣着移给他。',
        'scene' => '转场，直接建立本段的新时空，重新确定光线和站位，不继承上镜背景、人物动作和陈设。',
        'product' => '商品特写，切到本段商品细节，保持包装、标识、朝向和受光一致，不带入上镜人物。',
        'independent' => '独立起镜，按本段描述确定场景、人物和动作。',
    ];
    private const EXIT = [
        'match' => '在动作衔接点保留姿态、动势和接触点，原机位顺接。',
        'angle' => '落在明确的姿态与空间位置上，便于同场换机位切镜。',
        'reverse' => '在视线或反应的落点切镜，给反打留出视线空间。',
        'scene' => '本场动作收束后切镜，不在画面内变换时空。',
        'product' => '在物件或视线落点切镜，给细节特写留出衔接点。',
        'independent' => '本段动作自然收束后切镜。',
    ];
    private const MEDIA = [
        'image' => '最后一张参考图是上一段尾帧，仅参考其中延续的视觉状态，不复制整幅画面。',
        'first_frame' => '以提供的上一段尾帧作为首帧，立即继续动作，不停帧、不回放。',
        'video' => '最后一个参考视频是上一段，仅取结尾的姿态和运动趋势，不重播画面，不沿用其声音或台词。',
    ];

    /** @return array{relation:string,prompt:string} */
    public static function plan(array $shots, int $shotId, array $values, string $prompt, string $mode = 'text'): array
    {
        $shots = array_values($shots);
        $i = array_search($shotId, array_map(static fn(array $s): int => (int)($s['id'] ?? 0), $shots), true);
        if (count($shots) < 2 || $i === false) {
            return ['relation' => 'independent', 'prompt' => $prompt];
        }

        $plan = $values['visual_plan'] ?? [];
        $scenes = array_column($plan['scenes'] ?? [], 'file_id');
        foreach (($plan['applied'] ?? false) ? ($plan['rows'] ?? []) : [] as $row) {
            if (($row['kind'] ?? '') === 'scene' && isset($row['reference_id']) && empty($row['review'])) {
                $scenes[] = $row['reference_id'];
            }
        }
        $frames = array_map(static function (array $shot) use ($scenes): array {
            // 同一张道具图可出现在两处地点。已确认的场景图比普通图片更能辨别换场。
            $images = array_intersect($shot['reference_file_ids'] ?? [], $scenes);
            if ($images) {
                $shot['reference_file_ids'] = $images;
            }
            return self::frame($shot);
        }, $shots);
        $current = $frames[$i];
        $prior = $frames[$i - 1]['outgoing'] ?? $frames[$i - 1] ?? null;
        $next = $frames[$i + 1] ?? null;
        $relation = $prior ? self::relation($prior, $current) : 'independent';
        $following = $next ? self::relation($current['outgoing'] ?? $current, $next) : null;
        $continuous = in_array($relation, ['match', 'angle'], true);
        $media = $continuous ? self::MEDIA[$mode] ?? '' : '';
        $lines = [
            $media,
            '【连续性要求】第' . ($i + 1) . '段，共' . count($shots) . '段。只演本段正文，不重复前情和台词，不提前演绎下一段。衔接说明不入画、不朗读。',
            '【首镜】' . self::ENTRY[$relation],
            '【尾镜】' . ($following ? self::EXIT[$following] : '全剧最后一段，按正文自然收束。'),
            '【全剧统一】保持影调和质感一致，人物身份与商品外观以本段所用参考为准，仅让本段指定人物及物件出镜。',
            self::theme($values['draft_config']['topics'] ?? []),
            self::earlierState($frames, $i),
            ...self::context($frames, $i, $values, $relation, $prior),
        ];

        // 逐条加入，宁可少一条约束也不截断正文、台词或参考图例。
        $boundary = "【本段正文】\n";
        $left = 5000 - mb_strlen($prompt . $boundary, 'UTF-8');
        $prefix = '';
        foreach ($lines as $line) {
            $length = mb_strlen($line, 'UTF-8') + 1;
            if ($line !== '' && $length <= $left) {
                $prefix .= $line . "\n";
                $left -= $length;
            }
        }
        return ['relation' => $relation, 'prompt' => $prefix ? $prefix . $boundary . $prompt : $prompt];
    }

    private static function frame(array $shot): array
    {
        $text = preg_replace_callback(MiniDramaMaterialMentions::PATTERN, static fn(array $m): string =>
            match ($m[1]) { '商品' => '商品', '角色' => '人物', default => '' }, (string)($shot['prompt_template'] ?? ''));
        $text = preg_replace(MiniDramaMaterialMentions::STORE, '门店', $text);
        // 合并镜头以第一场判断入镜，最后一场判断出镜；中间的转场不改变整段的入镜方式。
        $parts = preg_split('/^\h*段内衔接[：:][^\r\n]*/mu', $text, -1, PREG_SPLIT_NO_EMPTY);
        $entry = self::section($shot, $parts[0] ?? '');
        if (count($parts) > 1) {
            $entry['outgoing'] = self::section($shot, end($parts));
        }
        return $entry;
    }

    private static function section(array $shot, string $text): array
    {
        $fields = [];
        $free = [];
        $speech = false;
        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim(str_replace('**', '', $line));
            if (preg_match('/^([^：:]{1,10})[：:](.*)$/u', $line, $parts)) {
                $label = trim($parts[1]);
                $label = ['地点' => '场景', '灯光' => '光线', '服装' => '服饰', '开场' => '首镜',
                    '表情' => '情绪', '角色' => '人物'][$label] ?? $label;
                $speech = false;
                if ($label === '衔接') {
                    $fields[$label] ??= preg_replace('/[。.]+$/u', '', trim($parts[2]));
                } elseif ($label === '商品状态') {
                    $fields['商品'] = self::visual($parts[2]);
                } elseif (in_array($label, ['首镜', '尾镜', '画面', '动作', '镜头', '场景', '时间', '光线',
                    '服饰', '站位', '情绪', '人物', '商品', '道具', '画面风格', '上镜落点'], true)) {
                    $fields[$label] ??= self::visual($parts[2]);
                } else {
                    $speech = true;
                }
            } elseif (!$speech && $line !== '' && $line !== ($shot['name'] ?? '') && !str_starts_with($line, '每张多视图')) {
                $visual = self::visual($line);
                if ($visual !== '') {
                    $free[] = $visual;
                }
            }
        }
        $first = $fields['首镜'] ?? $fields['画面'] ?? $fields['动作'] ?? $fields['镜头'] ?? $free[0] ?? '';
        $tail = $fields['尾镜'] ?? '';
        // 旧版纯文字稿只取最后一个画面，忽略前端自动补入的通用切镜句。
        if (!$tail || preg_match('/^(?:在动作、视线或物件的落点切镜|保留动作进行中的姿态|保持动势|切镜。?$)/u', $tail)) {
            $tail = $fields['动作'] ?? $fields['画面'] ?? $fields['镜头'] ?? (end($free) ?: '');
        }
        $tail = preg_replace('/(?:后|处)?(?:匹配)?切镜。?$/u', '', $tail);
        $actions = preg_split('/[。！？；]+/u', $tail, -1, PREG_SPLIT_NO_EMPTY);
        $scene = $fields['场景'] ?? '';
        $time = self::time($scene . ' ' . ($fields['时间'] ?? ''));
        $place = preg_replace('/^(?:(?:内景|外景|清晨|早晨|上午|下午|午后|黄昏|傍晚|深夜|夜晚|白天|夜间|[日夜](?=[，,·、\s-]))[，,·、\s-]*)+/u', '', $scene);
        $place = preg_split('/[，,。；·、\s]/u', $place)[0];
        if (preg_match('/^(?:同上|同前|同场|承接|延续|接续)/u', $place)) {
            $place = '';
        }
        return [
            'fields' => $fields, 'place' => $place, 'time' => $time, 'tail' => trim(end($actions) ?: ''),
            'cue' => implode(' ', [$shot['name'] ?? '', $scene, $first]),
            'roles' => $shot['role_ids'] ?? [], 'images' => $shot['reference_file_ids'] ?? [],
            'product' => $shot['use_product'] ?? false,
            'store_id' => $shot['store_id'] ?? null,
        ];
    }

    private static function time(string $scene): string
    {
        $periods = [
            'morning' => '清晨|早晨|早上|上午', 'afternoon' => '正午|中午|下午|午后',
            'evening' => '黄昏|傍晚|日落', 'night' => '夜晚|深夜|夜间|午夜|晚上|夜景|(?:^|[，·\s])夜\b',
            'day' => '白天|日间|日景|(?:^|[，·\s])日\b',
        ];
        foreach ($periods as $key => $period) {
            if (preg_match('/' . $period . '/u', $scene)) {
                return $key;
            }
        }
        return '';
    }

    private static function changedSetting(array $a, array $b): bool
    {
        $times = [$a['time'], $b['time']];
        $timeChange = $a['time'] && $b['time'] && $a['time'] !== $b['time']
            && (!in_array('day', $times, true) || in_array('night', $times, true));
        return $a['store_id'] !== $b['store_id'] || $timeChange || ($a['place'] && $b['place'] && $a['place'] !== $b['place'])
            || ($a['images'] && $b['images'] && !array_intersect($a['images'], $b['images']));
    }

    private static function relation(array $a, array $b): string
    {
        $label = $b['fields']['衔接'] ?? '';
        $cue = $b['cue'];
        $sharedImage = array_intersect($a['images'], $b['images']) !== [];
        $sameRole = array_intersect($a['roles'], $b['roles']) !== [];
        $changedCast = $a['roles'] && $b['roles'] && !$sameRole;
        if (!$a['roles'] && !$b['roles'] && !empty($a['fields']['人物']) && !empty($b['fields']['人物'])) {
            $sameRole = explode('，', $a['fields']['人物'])[0] === explode('，', $b['fields']['人物'])[0];
            $changedCast = !$sameRole;
        }
        if ($label === '转场' || preg_match('/转场|切场|换景|切换场景|新场景|新时空|镜头转至|切至另一|次日|翌日|第二天|[多几数一二三四五六七八九十\d](?:年|月|天|小时)[前后]|与此同时|另一边|闪回/u', $cue)
            || self::changedSetting($a, $b)) {
            return 'scene';
        }
        if ($label === '独立') {
            return 'independent';
        }
        $sameScene = $label === '同场切镜' || $sharedImage || ($a['place'] && $b['place']) || preg_match('/同场|同上|同一场景/u', $cue);
        if ($label === '同场切镜' && !$changedCast) {
            return 'angle';
        }
        if ($label === '连续动作' && !$changedCast) {
            return 'match';
        }
        if ($label === '正反打') {
            return 'reverse';
        }
        if ($label === '商品特写' || preg_match('/(?:商品|包装|瓶身|产品).{0,8}(?:特写|微距)|(?:特写|微距).{0,8}(?:商品|包装|瓶身|产品)/u', $cue)
            || ($b['product'] && !$b['roles'] && preg_match('/特写|微距/u', $cue))) {
            return 'product';
        }
        if (str_contains($cue, '反打')) {
            return 'reverse';
        }
        if ($changedCast) {
            return $sameScene ? 'reverse' : 'independent';
        }
        if (preg_match('/动作匹配|匹配动作|连续动作|接续动作|承接上|延续上|紧接上|接着|继续/u', $cue)
            || (mb_strlen($a['tail'], 'UTF-8') >= 4 && str_contains($cue, $a['tail']))) {
            return 'match';
        }
        if ($sameScene || $sameRole || ($a['product'] && $b['product'])) {
            return 'angle';
        }
        return 'independent';
    }

    /** 仅取起草选项中的题材、关系和观感，不转述自由输入、观众标签或情节揭晓。 */
    private static function theme(array $topics): string
    {
        $genres = ['轻松喜剧', '悬疑反转', '都市情感', '家庭生活', '职场逆袭', '温情治愈',
            '奇幻冒险', '古装传奇', '剧情带货', '青春校园', '日常纪实', '科幻脑洞'];
        $relations = ['夫妻', '亲子', '闺蜜', '同事', '邻里', '师徒', '情侣', '店主与顾客', '祖孙', '室友', '兄弟姐妹', '竞争对手'];
        $moods = ['轻松搞笑', '温暖治愈', '紧张刺激', '真实共鸣', '爽感解压', '浪漫甜蜜', '怀旧感动', '烟火气', '荒诞幽默', '细腻克制', '节奏明快'];
        $parts = [];
        foreach ([[$genres, ''], [$relations, '关系'], [$moods, '']] as [$options, $suffix]) {
            $choices = array_intersect($topics, $options);
            if ($choices) {
                $parts[] = reset($choices) . $suffix;
            }
        }
        return $parts ? '【题材主线】' . implode('，', $parts) . '。' : '';
    }

    /** 倒查同场、同一主体的显式状态。后续提到过同类物件或发生变化时，旧状态不再可信。 */
    private static function earlierState(array $frames, int $i): string
    {
        if ($i < 2) {
            return '';
        }
        $changes = [
            '商品' => '/商品|包装|盖|瓶|罐|盒|袋|开封|封口|用完|余量|翻转|倾倒|喝|吃/u',
            '道具' => '/道具|拿|放|递|交给|接过|换|丢|打开|关上|合上|撕|移动|收起|取出|藏/u',
            '服饰' => '/衣|裙|裤|鞋|帽|围巾|外套|穿|脱|换装/u',
        ];
        for ($j = $i; $j > 0 && $changes; --$j) {
            $a = $frames[$j - 1];
            $b = $frames[$j];
            $sameScene = array_intersect($a['images'], $b['images']) || ($a['place'] && $a['place'] === $b['place'])
                || in_array($b['fields']['衔接'] ?? '', ['连续动作', '同场切镜'], true);
            if (!$sameScene || isset($a['outgoing']) || self::changedSetting($a, $frames[$i])
                || !in_array(self::relation($a, $b), ['match', 'angle'], true)
                || $a['roles'] !== $b['roles'] || $a['product'] !== $b['product']) {
                break;
            }
            $after = implode('，', array_intersect_key($b['fields'], array_flip(['首镜', '上镜落点', '动作', '画面', '镜头', '尾镜'])))
                . $b['cue'] . $b['tail'];
            foreach ($changes as $label => $pattern) {
                if (($label === '商品' ? !$a['product'] : count($a['roles']) !== 1)
                    || isset($b['fields'][$label]) || preg_match($pattern, $after)) {
                    unset($changes[$label]);
                    continue;
                }
                if ($j === $i) {
                    continue; // 紧邻的末态由首镜上下文单独处理。
                }
                $state = $a['fields'][$label] ?? '';
                if (preg_match('/已(?:经)?|仍然|只剩|半开|未开封/u', $a['tail']) && preg_match($pattern, $a['tail'])) {
                    $state = $a['tail'];
                }
                if ($state !== '' && mb_strlen($state, 'UTF-8') <= 40 && !preg_match('/同上|同前|将要|即将|准备|稍后|切镜/u', $state)) {
                    return '【同场已发生，勿重演】' . $label . '状态为' . $state;
                }
            }
        }
        return '';
    }

    /** 从全剧提取风格及本段实际绑定的设定。只引用紧邻上镜的动作落点。 */
    private static function context(array $frames, int $i, array $values, string $relation, ?array $before): array
    {
        $current = $frames[$i];
        $plan = $values['visual_plan'] ?? [];
        $lines = [];
        if ($before && in_array($relation, ['match', 'angle', 'reverse', 'product'], true)) {
            $fields = $before['fields'];
            foreach (['场景' => '同场环境', '光线' => '同场光线'] as $label => $title) {
                if (!empty($fields[$label]) && preg_match('/^(?:同上|同前|承接|$)/u', $current['fields'][$label] ?? '')) {
                    $lines[] = '【' . $title . '】' . $fields[$label];
                }
            }
            if ($before['product'] && $current['product'] && !empty($fields['商品']) && empty($current['fields']['商品'])) {
                $lines[] = '【上镜商品状态】' . $fields['商品'];
            }
            if (in_array($relation, ['match', 'angle'], true) && !array_diff($before['roles'], $current['roles'])
                && (!$before['product'] || $current['product'])) {
                foreach (['服饰', '站位', '情绪', '道具'] as $label) {
                    if ($before['roles'] && isset($fields[$label]) && !isset($current['fields'][$label])) {
                        $lines[] = '【上镜' . $label . '】' . $fields[$label];
                    }
                }
                if ($before['tail'] && !isset($current['fields']['上镜落点'])) {
                    $lines[] = '【前情末态，仅作起点】' . $before['tail'];
                }
            }
        }
        $styles = array_column(array_column($frames, 'fields'), '画面风格');
        $style = self::visual($values['draft_config']['style'] ?? '') ?: self::visual($plan['style'] ?? '') ?: ($styles[0] ?? '');
        if ($style && !isset($current['fields']['画面风格'])) {
            $lines[] = '【画面风格】' . $style;
        }
        foreach (($plan['applied'] ?? false) ? ($plan['rows'] ?? []) : [] as $row) {
            $role = $row['kind'] === 'role';
            if (!empty($row['review']) || !in_array($row['reference_id'] ?? null, $current[$role ? 'roles' : 'images'], true)
                || !in_array($i, $row['shot_indexes'] ?? [], true)) {
                continue;
            }
            $detail = self::visual($row['prompt'] ?? '');
            if ($detail !== '') {
                $lines[] = ($role ? '【人物外观】' : '【场景布置】') . self::visual($row['name']) . '，' . $detail;
            }
        }
        foreach ($plan['scenes'] ?? [] as $scene) {
            if (in_array($scene['file_id'], $current['images'], true) && ($note = self::visual($scene['note']))) {
                $lines[] = '【场景参考】' . $note;
            }
        }
        return array_slice(array_unique($lines), 0, 12);
    }

    private static function visual(string $value): string
    {
        $value = preg_replace(MiniDramaMaterialMentions::PATTERN, '', $value);
        // 旧稿可能整段不换行。仅扫描短画面片段，超长原文仍由本段正文原样保留。
        $value = mb_substr($value, 0, 512, 'UTF-8');
        $value = preg_replace('/“[^”]*”|‘[^’]*’|"[^"]*"|\x27[^\x27]*\x27|「[^」]*」|『[^』]*』/u', '', $value);
        $value = preg_split('/(?:对白|台词|旁白|画外音|配音|字幕|独白|解说|下一?段|下镜|说[道出]?|喊[道出]?|问道|答道)/u', $value)[0];
        $beforeVoice = preg_split('/[：:@“”‘’「」『』"\x27]/u', $value, 2);
        if (count($beforeVoice) > 1) {
            $value = preg_replace('/(?:^|[，,。；\r\n])[^，,。；\r\n]*\z/u', '', $beforeVoice[0]);
        }
        $parts = [];
        foreach (preg_split('/[，,\r\n]+/u', $value) as $part) {
            $part = trim($part);
            if (preg_match('/(?:图片|视频|音频)\d+|三视图|多视图|正面全身|全身正面|空景|无人/u', $part)) {
                continue;
            }
            if ($part !== '') {
                $parts[] = $part;
            }
        }
        return mb_substr(implode('，', $parts), 0, 96, 'UTF-8');
    }
}
