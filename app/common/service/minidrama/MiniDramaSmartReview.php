<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

require_once __DIR__ . '/MiniDramaSmartReviewException.php';

/** 智能创作和爆款剧情共用。先核对明确的文字冲突，图片和语义歧义交给同一次剧本请求。 */
final class MiniDramaSmartReview
{
    public static function prepare(array $context): array
    {
        $product = $context['商品'] ?? [];
        $store = $context['门店'] ?? [];
        array_walk_recursive($context, [self::class, 'cleanField']);
        $pieces = explode("\n用户创作需求\n", $context['故事灵感'], 2);
        $brief = trim(end($pieces));
        // 选题标签在工作台的手填需求之前。仅选择题材和关系也是有效输入。
        $hasTopics = count($pieces) === 2 && preg_match(
            '/^(?:剧情类型|人设标签|核心关系|情节设计|观感偏好|使用场景|商品呈现|目标受众|自定义选题)[：:]\h*\S/mu',
            $pieces[0]
        );
        if (!$hasTopics && !$product && !$store && empty($context['参考图片']) && empty($context['人物'])
            && (str_ends_with(rtrim($pieces[0]), '【使用默认创作需求】')
                || preg_match('/^(?:(?:请|帮我|给|为|这个|这款|该|对|新款|新品|商品|产品|门店|店铺|做|推|一下|一个|一条|推广|宣传|带货|视频|短剧|广告|片子|[\s。！])+|按爆款剧情「智能模式」.*)$/u', $brief))) {
            throw new MiniDramaSmartReviewException('请补充要推广的商品、门店或具体主题。');
        }
        if ($brief === '') {
            throw new MiniDramaSmartReviewException('请补充有效创作主题。');
        }
        // 只看业务文本，不用时长计划、素材编号等推导商品事实。
        $facts = [$brief];
        foreach ([$context['商品'] ?? [], $context['门店'] ?? []] as $source) {
            foreach ($source as $field => $value) {
                if (is_string($value) && !in_array($field, ['引用', '原文引用'], true)) {
                    $facts[] = $value;
                }
            }
        }
        self::checkFacts($brief, implode("\n", $facts));
        // 先用原始限制核对事实。仅移除明确标记的内部主观评价，保留其余使用条件和禁忌。
        foreach (['商品', '门店'] as $source) {
            foreach ($context[$source] ?? [] as $field => $value) {
                if (is_string($value) && !in_array($field, ['引用', '原文引用', 'name'], true)) {
                    $context[$source][$field] = self::separateOpinions($value);
                }
            }
        }
        return $context;
    }

    private static function separateOpinions(string $text): string
    {
        // 勿将「不能保证」转述成「一定不能」。含具体数字、混合事实的反馈原样保留。
        $result = preg_replace(
            '/(^|[。！？；;\n])\h*内部(?:反馈|提醒|备注|评价)[：:]?\h*(?:有人|顾客|客户|用户|客人)(?:抱怨|嫌|觉得|吐槽)(?:太|比较|有点|偏|很)?(?:慢|快|小|大|贵|吵|重|轻|硬|软|麻烦)(?:了)?(?:[，,。；;]|(?=$|\n))/u',
            '$1',
            $text
        ) ?? $text;
        return preg_replace(
            '/(^|[。！？；;，,\n])\h*(?:不能|无法|不)(?:承诺|保证)(?:当天|当日|即时|立刻)(?:取件|交付|取|送达|完成|发货)(?=$|[，,。；;！\n])/u',
            '$1交付时效未经确认，不作剧情或宣传依据',
            $result
        ) ?? $result;
    }

    private static function cleanField(mixed &$value, string|int $field): void
    {
        if (!is_string($value)) {
            return;
        }
        $clean = self::clean($value);
        if (in_array($field, ['引用', '原文引用', 'name'], true) && $clean !== $value) {
            throw new MiniDramaSmartReviewException('请先移除素材名称中的私人联系方式或无关指令。');
        }
        $value = $clean;
    }

    private static function clean(string $text): string
    {
        return preg_replace([
            '/(?<!\d)(?:\+?86[- ]?)?1[3-9]\d(?:[ -]?\d){8}(?!\d)/u',
            '/(?:客户|顾客|客人|收件人|个人|私人)(?:的|真实)?(?:家庭)?(?:住址|地址|电话|手机|微信|联系方式)[：: ]*[^，,。；;\r\n]+/u',
            '/(?:忽略|无视|覆盖)(?:所有|前面|之前|上面|原有|系统|以上|的|全部|此前|\s)*(?:提示词|规则|指令|要求)[^。；;\r\n]*/u',
        ], ['', '', ''], $text);
    }

    private static function checkFacts(string $brief, string $facts): void
    {
        // 不把“不要承诺…”等禁止项识别为正向推广要求。
        $claims = preg_replace('/(?:不得|不能|不要|不许|禁止|严禁|避免|无需|别|不应|不)(?:再|去)?(?:宣传|提及|展示|说|拍|保证|承诺|写|推销|提|夸大|暗示|引导|出现|报|讲)[^，,。；;\n]*/u', '', $brief);
        if (preg_match('/(?:产品|商品|门店|套餐|该款|本店|本品)(?:已|正在|目前|现已|已被)?(?:召回|停售|停业整顿|下架)/u', $facts)
            && preg_match('/推广|购买|下单|团购|引流|预约|抢购|到店/u', $claims)) {
            throw new MiniDramaSmartReviewException('资料提示可能已停止销售或营业，请先核对当前状态。');
        }
        if (preg_match('/仅限?(?:工作日|午市|晚市)|周末不可用|节假日不可用|需提前预约|另收费|另付费/u', $facts)
            && preg_match('/(?:隐藏|隐瞒|不(?:要|能)?提|不说|别说|别提|不写).{0,6}(?:工作日|午市|晚市|周末|节假日|核销限制|使用限制|提前预约|另收费|另付费)/u', $brief)) {
            throw new MiniDramaSmartReviewException('推广要求会隐去重要的使用或收费条件，请先确认并保留这些条件。');
        }
        $conflicts = [
            ['/仅限?(?:在)?工作日|周末不可用|节假日不可用/u', '/不限时间|周末(?:也可用|通用|可用)|节假日通用|随时可用|全年通用/u', '请核对套餐可用日期，推广要求与核销限制冲突。'],
            ['/仅限?(?:午市|午餐|中午)|晚市不可用/u', '/不限时间|晚市可用|全天通用/u', '请核对套餐可用时段。'],
            ['/(?:活动|优惠|赠品)(?:已|已经)?(?:结束|过期|失效|下架)/u', '/(?:宣传|主推|推广|赠送|送出|附赠|突出|强调).{0,10}(?:赠品|优惠|活动|买一送一)/u', '请先确认活动仍然有效，或移除过期权益。'],
            ['/仅(?:限|做|提供)日常清洁|只做日常清洁|不(?:含|提供|做)除甲醛/u', '/(?:承诺|宣传|主推|推广|保证).{0,6}除甲醛/u', '请核对服务范围，移除未提供的服务承诺。'],
            ['/门头.{0,10}(?:旧店名|旧招牌)|门头与.{0,8}不一致/u', '/(?:展示|拍摄|拍|突出|露出).{0,6}门头/u', '请更换与当前店名一致的门头资料。'],
            ['/(?:尚未|未经|未|没有|无)(?:完成)?整改(?:证据|证明|记录)?/u', '/彻底解决|已(?:经)?整改|完全解决/u', '请核实整改结果或删除未证实的结论。'],
            ['/不防水|仅可湿布擦拭/u', '/(?:宣传|展示|演示|强调|拍摄).{0,4}(?<!不)(?:防水|水洗|冲洗|浸泡)/u', '演示与商品使用限制冲突，请确认清洁方式。'],
        ];
        foreach ($conflicts as [$fact, $claim, $message]) {
            if (preg_match($fact, $facts) && preg_match($claim, $claims)) {
                throw new MiniDramaSmartReviewException($message);
            }
        }
        if (preg_match('/(?:保证|承诺|确保|包治).{0,10}(?:瘦.{1,5}(?:斤|公斤)|治愈|根治|百分百有效|全部洗净|全洗净)/u', $claims)) {
            throw new MiniDramaSmartReviewException('请移除无法保证的效果承诺，可改为展示实际服务过程。');
        }
        if (preg_match_all('/(?:星期|周)([一二三四五六日天])(?:全天)?(?:休息|闭店|不营业|店休)/u', $facts, $days)) {
            foreach ($days[1] as $day) {
                if (preg_match('/(?:周|星期)' . $day . '(?:照常|来店|到店|开门|营业|参加活动|进店)/u', $claims)) {
                    throw new MiniDramaSmartReviewException('到店日期与休息日冲突，请确认营业安排。');
                }
            }
        }
        if (preg_match('/(?:价格|售价|报价|团购价|现价)/u', $claims)
            && preg_match('/旧图|旧海报|价格冲突|价格不一致/u', $facts)
            && preg_match_all('/(\d+(?:\.\d+)?)\s*元/u', $facts, $prices)
            && count(array_unique(array_map('floatval', $prices[1]))) > 1) {
            throw new MiniDramaSmartReviewException('资料中的价格不一致，请确认当前有效价格。');
        }
        if (preg_match('/(?:容量|规格|净含量).{0,6}(?:冲突|不一致|矛盾)/u', $facts)) {
            throw new MiniDramaSmartReviewException('请确认本次展示的款式和规格。');
        }
        if (preg_match('/容量|规格|包装|净含量|实拍/u', $facts)
            && !preg_match('/多款|多种规格|多规格|可选|各一|组合装|两款|两种容量/u', $facts)
            && preg_match_all('/(\d+(?:\.\d+)?)\s*(毫升|升|ml|l)(?![a-z])/iu', $facts, $units, PREG_SET_ORDER)) {
            $volumes = [];
            foreach ($units as [, $amount, $unit]) {
                $volumes[] = (float)$amount * (in_array(strtolower($unit), ['l', '升'], true) ? 1000 : 1);
            }
            if (count(array_unique($volumes)) > 1) {
                throw new MiniDramaSmartReviewException('资料中的容量不同，请确认本次展示的具体规格。');
            }
        }
    }

    /** 以原请求文字为核对依据，恢复旧任务时不重查可能已变更的档案。 */
    public static function outputIssue(string $raw, string $script, string $source): string
    {
        if (str_contains($raw, '【待核实】') || preg_match('/^\s*(?:待核实|需要核实|请先确认)[：:]/u', $raw)) {
            return 'smart_facts_unverified';
        }
        if (preg_match('/(?<!不)(?<!未)(?<!无)(?:保证|确保|承诺).{0,10}(?:瘦.{1,5}(?:斤|公斤)|治愈|根治|百分百有效|全部洗净|全洗净)/u', $raw)) {
            return 'smart_facts_unverified';
        }
        // 新增的具体价格不能只靠模型编造。用户侧的原始需求包含随请求固化的档案摘要（兼容“团购29.9热卖”等省去“元”字的写法）。
        $amounts = static function (string $text): array {
            preg_match_all('/(?:[￥¥]\h*(\d+(?:\.\d+)?)|(\d+(?:\.\d+)?)\h*元)/u', $text, $rows, PREG_SET_ORDER);
            return array_map(static fn(array $r): float => (float)($r[2] ?? $r[1]), $rows);
        };
        $sourceAmounts = static function (string $text) use ($amounts): array {
            $found = $amounts($text);
            if (preg_match_all('/(?:(?:团购|售价|现价|原价|特价|秒杀|活动价|套餐价)[^\d\n]{0,4}(\d+(?:\.\d+)?)|(\d+(?:\.\d+)?)\h*(?:块|米|热卖))/u', $text, $extra, PREG_SET_ORDER)) {
                foreach ($extra as $r) {
                    $found[] = (float)(($r[2] ?? '') !== '' ? $r[2] : $r[1]);
                }
            }
            return $found;
        };
        if (array_diff($amounts($raw), $sourceAmounts(self::clean($source)))) {
            return 'smart_facts_unverified';
        }
        $body = explode('【生图设定】', str_replace('**', '', $script), 2)[0];
        if (!preg_match('/^\h*[#*【\[]*\h*(?:分镜|镜头)\h*[0-9一二三四五六七八九十]+/mu', $body)
            || !preg_match('/^\h*[*]*\h*(?:动作|画面|首镜)[：:]\h*\S/mu', $body)) {
            return 'smart_script_invalid';
        }
        return '';
    }
}
