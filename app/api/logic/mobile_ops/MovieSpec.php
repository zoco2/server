<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

final class MovieSpec
{
    public static function normalize(Scope $s, array $v): array
    {
        $kind = self::option($v, 'kind', ['film', 'story', 'avatar', 'drama']);
        $title = Problem::text($v, 'title', 60, '作品名称');
        $source = [];
        if (!empty($v['source'])) {
            Problem::need($kind === 'avatar', '只支持使用数字人原片重新剪辑');
            $source = BroadcastEdit::original($s, Problem::id($v['source']));
            $v = [
                'store' => $source['store'],
                'edit' => $v['edit'] ?? null,
                'tone' => '自然讲述',
                'seconds' => max(2, $source['seconds']),
            ];
        }
        $store = !empty($v['store']) ? Problem::id($v['store'], 'store') : $s->storeId;
        if ($store) {
            $s->store($store);
        }
        $subject = Problem::text($v, 'subject', $kind === 'drama' ? 100 : 30, '商品名', false);
        $brief = Problem::text($v, 'brief', $kind === 'drama' ? 2000 : 600, '创作描述', false);
        $channel = self::option($v, 'channel', ['抖音', '小红书', '快手', '朋友圈', '门店执行']);
        $tone =
            $kind === 'drama'
                ? (Problem::text($v, 'tone', 60, '画面风格', false) ?:
                '写实电影')
                : self::option(
                    $v,
                    'tone',
                    match ($kind) {
                        'avatar' => ['自然讲述', '元气推荐', '沉稳专业', '亲切温柔'],
                        'story' => ['反转种草', '朋友对话', '探店实拍'],
                        default => ['清新日常', '节奏快剪', '简约留白'],
                    },
                );
        $ratio = self::option(
            $v,
            'ratio',
            $kind === 'drama'
                ? ['9:16', '16:9', '1:1', '4:3', '3:4', '21:9', '9:21', '3:2', '2:3']
                : ['9:16', '16:9', '1:1'],
        );
        $fit = self::option($v, 'fit', ['contain', 'cover']);
        $pace = self::option($v, 'pace', [2, 3, 4, 5, 6]);
        $seconds = self::option($v, 'seconds', range(2, $kind === 'drama' ? 120 : 30));
        $lines = $kind !== 'story' ? ['', '', ''] : $v['lines'] ?? ['', '', ''];
        Problem::need(is_array($lines) && array_is_list($lines) && count($lines) === 3, '请检查三段分镜');
        $lines = array_map(fn($line) => Problem::text(['line' => $line], 'line', 60, '分镜台词', false), $lines);
        $mute = ($v['mute'] ?? false) === true;
        $clips = $v['clips'] ?? [];
        $max = match ($kind) {
            'film' => 8,
            'drama' => 12,
            'story' => 3,
            'avatar' => 1,
        };
        Problem::need(
            is_array($clips) && array_is_list($clips) && count($clips) <= $max,
            '最多可选 ' . $max . ' 个素材',
        );
        $library = new Library($s);
        $sources =
            $kind === 'film'
                ? []
                : $library->pcKeys(array_values(array_filter(array_column($clips, 'id'), 'is_int')));
        foreach ($clips as $i => $c) {
            Problem::need(is_array($c), '素材格式不正确');
            $item = $library->media(Problem::id($c['id'] ?? null), Problem::id($c['revision'] ?? null));
            Problem::need(!$item['video'] || $kind === 'film', '请选择静态图片');
            $caption = Problem::text($c, 'caption', 36, '字幕', false);
            $start = $item['video'] ? $c['start'] ?? 0 : 0;
            Problem::need(is_int($start) && $start >= 0 && $start <= 600, '起始时间超出范围');
            $clips[$i] =
                [
                    'id' => $item['id'],
                    'revision' => $item['revision'],
                    'video' => $item['video'],
                    'pc' => ($sources[$item['id']] ?? null) === basename($item['path']),
                    'caption' => $caption,
                    'start' => $start,
                ] + ($kind === 'drama' ? DramaPlan::image($c) : []);
        }
        $recording = 0;
        $duration = 0;
        if (!empty($v['recording'])) {
            Problem::need($kind === 'avatar', '此工具不支持口播录音');
            $recording = Problem::id($v['recording']);
            $duration = (new Recordings($s))->get($recording)['duration'];
        }
        $provider = Problem::text($v, 'provider', 80, '服务商', false);
        $model = Problem::text($v, 'model', 160, '视频模型', false);
        $size = Problem::text($v, 'size', 24, '画面尺寸', false);
        $other = $kind === 'drama' ? DramaPlan::fields($v, $clips) : [];
        if ($kind === 'avatar' && !$source) {
            $other['motion'] = Problem::text($v, 'motion', 200, '讲述动作', false);
        }
        if (!empty($v['edit'])) {
            Problem::need($kind === 'avatar' && is_array($v['edit']), '此功能只支持图片数字人');
            $other['edit'] = BroadcastEdit::fields($v['edit']);
        }
        return $source +
            $other +
            compact(
                'kind',
                'title',
                'store',
                'subject',
                'brief',
                'channel',
                'tone',
                'ratio',
                'fit',
                'pace',
                'seconds',
                'lines',
                'mute',
                'clips',
                'recording',
                'duration',
                'provider',
                'model',
                'size',
            );
    }

    private static function option(array $v, string $key, array $choices): mixed
    {
        $val = $v[$key] ?? $choices[0];
        Problem::need(in_array($val, $choices, true), '参数不在可选范围内', $key);
        return $val;
    }

    public static function ready(Scope $s, array $d, string $engine): void
    {
        if (!empty($d['source'])) {
            Problem::allow($s->ai, '尚未开通 AI 创作权限');
            Problem::need($engine === 'edit' && !empty($d['edit']), '请先选择剪辑模板');
            return;
        }
        Problem::need(
            in_array($engine, ['local', 'hub'], true) || ($engine === 'script' && $d['kind'] === 'drama'),
            '请选择生成方式',
        );
        if ($d['kind'] === 'drama') {
            DramaPlan::ready($d, $engine);
        } else {
            Problem::need(count($d['clips']) > 0, '请先添加素材', 'clips');
        }
        if (!empty($d['edit']) || $engine === 'script') {
            Problem::allow($s->ai, '尚未开通 AI 创作权限');
        }
        if ($engine === 'hub') {
            Problem::allow($s->ai, '尚未开通 AI 创作权限');
            Problem::need($d['kind'] !== 'film', '素材混剪使用本地合成');
            Problem::need($d['model'] && $d['provider'] && $d['size'], '请选择可用的视频模型和规格');
        }
        if ($d['kind'] === 'avatar') {
            Problem::need($d['recording'] || $engine === 'hub', '请先录制一段口播，照片配音版会保留照片原貌。');
            Problem::need($d['recording'] || $d['brief'] !== '', '请填写口播文案或录制声音', 'brief');
            if ($engine === 'hub') {
                Problem::need($d['duration'] <= $d['seconds'], '录音超过视频时长，请调长视频或重新录制');
                Problem::need(
                    $d['recording'] || mb_strlen($d['brief']) <= $d['seconds'] * 6,
                    '口播文案偏长，请缩短文案或调长视频',
                );
            }
        }
        if ($d['kind'] === 'story') {
            Problem::need($d['subject'] !== '', '请填写主推商品', 'subject');
            Problem::need($d['brief'] !== '', '请填写商品卖点', 'brief');
            Problem::need(!in_array('', $d['lines'], true), '请补全开场、体验和收尾三段分镜', 'lines');
            Problem::need($d['seconds'] >= 6, '短剧至少需要 6 秒');
        }
    }

    public static function scope(array $row): Scope
    {
        $s = (new Identity((int) $row['tenant_id']))->actor(
            (int) $row['user_id'],
            (int) $row['brand_id'],
            (int) $row['actor'],
        );
        Problem::allow($s->storeId === (int) $row['store_id'], '门店权限已变更');
        return $s;
    }

    public static function read(array $row): array
    {
        return is_string($row['spec']) ? json_decode($row['spec'], true, 32, JSON_THROW_ON_ERROR) : $row['spec'];
    }

    public static function body(array $d): string
    {
        return match ($d['kind']) {
            'avatar' => $d['brief'],
            'drama' => mb_substr(DramaPlan::written($d) ?: $d['brief'], 0, 10000),
            'story' => $d['subject'] . "\n" . $d['brief'] . "\n" . implode("\n", $d['lines']),
            default => implode("\n", array_filter(array_column($d['clips'], 'caption'))),
        };
    }

    public static function prompt(array $d): string
    {
        if ($d['kind'] === 'drama') {
            return DramaPlan::video($d);
        }
        $common =
            '制作适合' .
            $d['channel'] .
            '的真实中文短视频，风格为' .
            $d['tone'] .
            '，时长 ' .
            $d['seconds'] .
            ' 秒。无背景音乐，不出现水印、贴纸或额外文字，不虚构价格和功效。';
        if ($d['kind'] === 'avatar') {
            $line = $d['recording']
                ? '使用音频1作为本人授权的口播内容与节奏，保持原声，按音频同步发音，禁止添加新台词。'
                : '人物用自然普通话清晰说出以下台词，逐字同步口型，不增加任何台词。台词为「' . $d['brief'] . '」。';
            return $common .
                '以图片1中已授权人物作为唯一主讲人。保持人物五官、发型、服饰和场景一致。胸像稳定中近景，正视镜头，表情、眨眼和微小手势自然。' .
                (!empty($d['motion']) ? '动作和表情参考（不念出）：' . $d['motion'] . '。' : '') .
                $line;
        }
        $refs = count($d['clips']) > 1 ? '图片2作为体验场景或角色参考。' : '';
        if (count($d['clips']) > 2) {
            $refs .= '图片3为结尾或门店实景参考。';
        }
        return $common .
            '根据图片1中的主推商品「' .
            $d['subject'] .
            '」制作有起承转合的带货短剧，保持商品包装和人物前后一致。' .
            $refs .
            '商品要点「' .
            $d['brief'] .
            '」。按以下顺序演绎三个场景，使用同步普通话对白。' .
            implode('；', $d['lines']);
    }
}
