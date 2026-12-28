<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

/** 短剧首页和一键成片共用一份可编辑创意。素材顺序就是视频模型的图片序号。 */
final class DramaPlan
{
    public const USES = ['product' => '商品', 'store' => '门店', 'role' => '角色', 'image' => '参考图'];

    public static function image(array $c): array
    {
        $use = Problem::text($c, 'use', 10, '图片用途');
        Problem::need(isset(self::USES[$use]), '请选择图片用途');
        return [
            'use' => $use,
            'name' => Problem::text($c, 'name', 100, '图片名称', false) ?: self::USES[$use],
            'detail' => Problem::text($c, 'detail', 360, '图片说明', false),
        ];
    }

    public static function fields(array $v, array $clips): array
    {
        $topics = $v['topics'] ?? [];
        Problem::need(is_array($topics) && array_is_list($topics) && count($topics) <= 16, '最多选择 16 个选题');
        $topics = array_values(
            array_unique(array_map(fn($t) => Problem::text(['t' => $t], 't', 40, '选题'), $topics)),
        );
        $frames = $v['shots'] ?? [];
        Problem::need(is_array($frames) && array_is_list($frames) && count($frames) <= 60, '最多支持 60 段分镜');
        $shots = [];
        foreach ($frames as $r) {
            Problem::need(is_array($r), '分镜数据有误');
            $asset = empty($r['asset']) ? 0 : Problem::id($r['asset']);
            Problem::need(
                !$asset || in_array($asset, array_column($clips, 'id'), true),
                '镜头图片已移除，请重新选择',
            );
            $seconds = $r['seconds'] ?? 5;
            Problem::need(is_int($seconds) && $seconds > 0 && $seconds <= 120, '单段分镜时长须在 1 至 120 秒内');
            $shots[] = [
                'text' => Problem::text($r, 'text', 6000, '画面描述', false),
                'line' => Problem::text($r, 'line', 1200, '对白', false),
                'asset' => $asset,
                'seconds' => $seconds,
            ];
        }
        $mode = $v['mode'] ?? ($shots || !empty($v['script']) ? 'script' : 'idea');
        Problem::need(in_array($mode, ['idea', 'script'], true), '请选择创作模式');
        Problem::need(count($clips) === count(array_unique(array_column($clips, 'id'))), '同一张照片只需引用一次');
        $entry = $v['entry'] ?? ($mode === 'idea' ? 'quick' : 'drama');
        Problem::need(in_array($entry, ['quick', 'drama'], true), '请选择有效的创作入口');
        return compact('topics', 'shots', 'mode', 'entry') + [
            'script' => Problem::text($v, 'script', 12000, '剧本', false),
            'selling' => Problem::text($v, 'selling', 1200, '商品卖点', false),
            'storeName' => Problem::text($v, 'storeName', 100, '拍摄门店', false),
            'location' => Problem::text($v, 'location', 700, '场景说明', false),
            'plot' => empty($v['plot']) ? 0 : Problem::id($v['plot']),
            'plotName' => Problem::text($v, 'plotName', 100, '剧情', false),
            'basedOn' => Problem::text($v, 'basedOn', 120, '剧本来源', false),
        ];
    }

    /** 两个编辑页签共享草稿。实际派单只使用当前页签，并按图片的用途重新对应导入剧本中的位置。 */
    public static function active(array $d, bool $validateSlots = false): array
    {
        if ($d['kind'] !== 'drama') {
            return $d;
        }
        if ($d['mode'] === 'idea') {
            $d['script'] = '';
            $d['shots'] = [];
            $d['basedOn'] = '';
        } else {
            $d['brief'] = $d['plotName'] = '';
            $d['plot'] = 0;
            $d['topics'] = [];
        }
        $names = [];
        foreach ($d['clips'] as $c) {
            $names[self::USES[$c['use']]][] = $c['name'];
        }
        if ($d['subject'] !== '') {
            $names['商品'][0] ??= $d['subject'];
        }
        if ($d['storeName'] !== '') {
            $names['门店'][0] ??= $d['storeName'];
        }
        $bind = static fn($text) => preg_replace_callback(
            '/【(商品|角色|门店|参考图)([1-9]\d*)】/u',
            static function (array $m) use ($names, $validateSlots): string {
                $name = $names[$m[1]][(int) $m[2] - 1] ?? '';
                // 新报价与确认前校验。保留旧任务已确认的展开方式，草稿允许暂时缺图。
                if ($validateSlots) {
                    Problem::need(trim($name) !== '', '请补充' . $m[1] . $m[2] . '的图片或填写名称，再生成');
                }
                return $name !== '' ? $name : $m[1] . $m[2];
            },
            $text,
        );
        $d['brief'] = $bind($d['brief']);
        $d['script'] = $bind($d['script']);
        foreach ($d['shots'] as $i => $shot) {
            $d['shots'][$i]['text'] = $bind($shot['text']);
            $d['shots'][$i]['line'] = $bind($shot['line']);
        }
        return $d;
    }

    public static function ready(array $d, string $engine): void
    {
        Problem::need(
            $d['brief'] !== '' ||
                $d['subject'] !== '' ||
                $d['storeName'] !== '' ||
                $d['script'] !== '' ||
                $d['shots'] ||
                $d['clips'],
            '请添加素材或填写故事想法',
        );
        if ($d['mode'] === 'script' && $engine !== 'script') {
            Problem::need($d['script'] !== '' || $d['shots'], '请填写剧本或添加分镜');
        }
        if ($d['mode'] === 'script') {
            Problem::need(count($d['shots']) <= $d['seconds'], '请增加总时长，每段分镜至少需要 1 秒');
        }
        if ($engine === 'local') {
            Problem::need(count($d['clips']) > 0, '图文样片至少需要一张照片');
            Problem::need(count($d['shots'] ?: $d['clips']) <= $d['seconds'], '请增加总时长，每个画面至少 1 秒');
        }
        foreach ($d['shots'] as $shot) {
            Problem::need($shot['text'] !== '' || $shot['line'] !== '', '请补全空白分镜或将其移除');
        }
    }

    public static function split(int $seconds, int $min, int $max): array
    {
        $count = (int) ceil($seconds / $max);
        Problem::need(
            $count > 0 && $count <= 24 && $seconds >= $min * $count,
            '所选模型无法按这个时长拆分，请改时长或模型',
        );
        $v = [];
        for ($i = 0; $i < $count; $i++) {
            $v[] = intdiv($seconds, $count) + (int) ($i < $seconds % $count);
        }
        return $v;
    }

    public const CAPTION_LENGTH = 60;

    public static function caption(array $shot): string
    {
        return $shot['line'] !== '' ? $shot['line'] : $shot['text'];
    }

    /** 缩放镜头时长到指定总秒数，至少 1 秒，最后一段消除累积舍入误差。 */
    public static function layout(array $d): array
    {
        $shots = $d['shots'];
        if (!$shots) {
            $lines = preg_split('/[\n。！？]+/u', trim($d['script'] ?: $d['brief']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $n = count($d['clips']);
            foreach ($d['clips'] as $i => $r) {
                $a = intdiv($i * count($lines), $n);
                $b = intdiv(($i + 1) * count($lines), $n);
                $line = implode('。', array_slice($lines, $a, $b - $a));
                $shots[] = [
                    'asset' => $r['id'],
                    'seconds' => 1,
                    'text' => $r['name'],
                    'line' => $line ?: ($r['detail'] ?: $r['name']),
                ];
            }
        }
        $n = count($shots);
        $total = array_sum(array_column($shots, 'seconds'));
        $used = $sum = 0;
        $ids = array_column($d['clips'], null, 'id');
        foreach ($shots as $i => $r) {
            $sum += $r['seconds'];
            $until = min($d['seconds'] - ($n - $i - 1), max($used + 1, (int) round(($d['seconds'] * $sum) / $total)));
            $shots[$i]['seconds'] = $until - $used;
            $shots[$i]['clip'] = $ids[$r['asset']] ?? $d['clips'][$i % count($d['clips'])];
            $used = $until;
        }
        return $shots;
    }

    public static function written(array $d): string
    {
        $text = $d['script'];
        foreach ($d['shots'] as $i => $r) {
            $ref = array_search($r['asset'], array_column($d['clips'], 'id'), true);
            $text .=
                "\n分镜 " .
                ($i + 1) .
                '（' .
                $r['seconds'] .
                ' 秒）' .
                ($ref === false ? '' : '重点参考图片' . ($ref + 1) . '。') .
                $r['text'] .
                ($r['line'] !== '' ? "\n对白：" . $r['line'] : '');
        }
        return trim($text);
    }

    /** 指定分镜时按时长分配到视频片段，跨段对白只演绎一次。 */
    public static function chapter(array $d, int $index, array $durations): string
    {
        $start = array_sum(array_slice($durations, 0, $index));
        $end = $start + $durations[$index];
        $total = array_sum(array_column($d['shots'], 'seconds'));
        $prefix = $d['script'] !== '' ? '剧本要求：' . $d['script'] . "\n" : '';
        $seconds = $b = 0;
        $lines = [];
        foreach ($d['shots'] as $i => $r) {
            $a = $b;
            $seconds += $r['seconds'];
            $b = min(
                $d['seconds'] - count($d['shots']) + $i + 1,
                max($a + 1, (int) round(($d['seconds'] * $seconds) / $total)),
            );
            if ($b <= $start || $a >= $end) {
                continue;
            }
            $ref = array_search($r['asset'], array_column($d['clips'], 'id'), true);
            $lines[] =
                '本段第' .
                max(0, $a - $start) .
                '至' .
                min($b - $start, $end - $start) .
                '秒，' .
                ($a < $start ? '接续' : '') .
                '分镜' .
                ($i + 1) .
                '。' .
                ($ref === false ? '' : '重点参考图片' . ($ref + 1) . '。') .
                $r['text'] .
                ($r['line'] !== '' && $a >= $start ? "\n对白：" . $r['line'] : '');
        }
        return $prefix .
            '全片第' .
            ($index + 1) .
            '/' .
            count($durations) .
            '段，时间从第' .
            $start .
            '至' .
            $end .
            "秒。只拍本段。\n" .
            implode("\n", $lines);
    }

    public static function cast(array $d): array
    {
        $list = [];
        foreach ($d['clips'] as $i => $c) {
            $list[] =
                '图片' .
                ($i + 1) .
                '为' .
                self::USES[$c['use']] .
                '「' .
                $c['name'] .
                '」' .
                ($c['detail'] === '' ? '' : '，' . $c['detail']);
        }
        return $list;
    }

    public static function video(array $d): string
    {
        $part = $d['chapter'] ?? self::written($d);
        $refs = implode("\n", self::cast($d));
        return '拍摄一段' .
            $d['seconds'] .
            '秒的' .
            $d['tone'] .
            '短剧，适用于' .
            $d['channel'] .
            '。' .
            '使用自然普通话对白、现场声，无配乐、无水印或额外文字，禁止捏造价格和功效。' .
            '图中人物、商品包装和场景前后一致，不要照搬图片上的文字。' .
            "\n" .
            implode(
                "\n",
                array_filter([
                    $refs,
                    $d['subject'] || $d['selling'] ? '商品：' . $d['subject'] . ' ' . $d['selling'] : '',
                    $d['storeName'] || $d['location'] ? '门店：' . $d['storeName'] . ' ' . $d['location'] : '',
                    implode('、', $d['topics']),
                    $d['brief'] ? '创意：' . $d['brief'] : '',
                    '仅演绎以下片段，按顺序完成动作和台词。',
                    $part,
                ]),
            );
    }
}
