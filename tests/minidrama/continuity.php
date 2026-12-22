<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaContinuity as Continuity;

$root = dirname(__DIR__, 2) . '/app/common/service/minidrama/';
require_once $root . 'MiniDramaMaterialMentions.php';
require_once $root . 'MiniDramaContinuity.php';

function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function shot(int $id, string $text, array $roles = [], array $images = [], bool $product = false): array
{
    return [
        'id' => $id, 'name' => '分镜', 'prompt_template' => $text, 'dialogue' => '私密对白' . $id,
        'duration_ms' => 6000, 'role_ids' => $roles, 'reference_file_ids' => $images, 'use_product' => $product,
    ];
}

$shots = [
    shot(82, "画面风格：复古胶片\n场景：茶室，午后\n动作：拆开信封。", [42], [37]),
    shot(30, "场景：茶室，午后\n服饰：青衫\n站位：桌边偏左\n光线：左侧窗光\n"
        . "尾镜：@角色「42·茶师」右手扶住@商品「378·茶罐」，小声说“邻镜台词”。\n"
        . "旁白：不得传递。\n本镜参考：茶室对应@图片「37·室内图」。", [42], [37], true),
    shot(17, "衔接：连续动作\n首镜：继续旋开盖子。\n尾镜：看向门口。", [42], [37], true),
    shot(18, "衔接：正反打\n场景：茶室，午后\n首镜：店员亮出密信。\n台词：秘密在这里。", [8], [37]),
];
$values = ['visual_plan' => [
    'applied' => true,
    'rows' => [
        ['kind' => 'role', 'reference_id' => 42, 'name' => '茶师', 'shot_indexes' => [0, 1, 2], 'prompt' => '长发低束，全身正面'],
        ['kind' => 'role', 'reference_id' => 42, 'name' => '同演员分饰', 'shot_indexes' => [0], 'prompt' => '蓝色西装'],
        ['kind' => 'role', 'reference_id' => 8, 'name' => '店员', 'shot_indexes' => [2, 3], 'prompt' => '短发'],
        ['kind' => 'scene', 'reference_id' => 37, 'name' => '茶室', 'shot_indexes' => [2], 'prompt' => '木质茶桌，无人空景'],
    ],
    'scenes' => [['file_id' => 37, 'note' => '临窗摆件'], ['file_id' => 59, 'note' => '未出镜背景']],
]];
$body = "参考图对应：图片1为茶师。\n图片1继续旋开盖子。\n台词：这是本段台词。";
$plan = Continuity::plan($shots, 17, $values, $body);
check($plan['relation'] === 'match', '按照列表顺序判断当前镜头的入镜关系');
check($plan === Continuity::plan($shots, 17, $values, $body), '相同输入可用于报价和提交复算');
check(str_ends_with($plan['prompt'], $body) && substr_count($plan['prompt'], '这是本段台词') === 1, '保留当前素材图例、正文与台词');
foreach (['第3段', '复古胶片', '青衫', '桌边偏左', '左侧窗光', '右手扶住商品', '长发低束', '木质茶桌', '临窗摆件', '反打'] as $text) {
    check(str_contains($plan['prompt'], $text), '缺少同场状态、全剧设定或下一镜衔接方向 ' . $text);
}
foreach (['邻镜台词', '私密对白', '不得传递', '拆开信封', '店员', '亮出密信', '秘密在这里', '蓝色西装', '未出镜背景', '@', '378', '无人空景', '全身正面'] as $text) {
    check(!str_contains($plan['prompt'], $text), '泄露非本段内容或素材标识 ' . $text);
}
foreach (['image' => '最后一张参考图', 'video' => '最后一个参考视频', 'first_frame' => '作为首帧'] as $mode => $label) {
    $withMedia = Continuity::plan($shots, 17, $values, $body, $mode);
    check(str_contains($withMedia['prompt'], $label) && !str_contains($plan['prompt'], $label), '媒体模式匹配 ' . $mode);
}
$pending = $values;
$pending['visual_plan']['applied'] = false;
check(!str_contains(Continuity::plan($shots, 17, $pending, $body)['prompt'], '长发低束'), '不自动应用未确认的角色');
$reverse = Continuity::plan($shots, 18, $values, $body);
check($reverse['relation'] === 'reverse' && !str_contains($reverse['prompt'], '看向门口')
    && str_contains($reverse['prompt'], '短发'), '反打只沿用轴线与光向，不复制对方动作');
$first = Continuity::plan($shots, 82, [], $body, 'video');
check($first['relation'] === 'independent' && !str_contains($first['prompt'], '最后一个参考视频'), '首段不接收前情');
check(Continuity::plan([$shots[2]], 17, [], $body) === ['relation' => 'independent', 'prompt' => $body], '单段保持原样');
check(Continuity::plan($shots, 999, [], $body)['prompt'] === $body, '快照缺少当前镜头时不拼错分镜');

foreach ([
    ['angle', shot(20, "衔接：同场切镜\n首镜：继续看向杯子。", [42])],
    ['angle', shot(20, "场景：茶室，午后\n动作：推近至中景。")],
    ['angle', shot(20, '中景看向桌面。', [], [37])],
    ['reverse', shot(20, '场景：茶室，午后', [8], [37])],
    ['product', shot(20, '衔接：商品特写', [], [37], true)],
    ['product', shot(20, '镜头：推向包装特写。', [], [], true)],
    ['scene', shot(20, '衔接：转场', [42], [37])],
    ['scene', shot(20, "衔接：连续动作\n场景：地铁站，午后", [42], [37])],
    ['scene', shot(20, "衔接：连续动作\n场景：茶室，深夜", [42], [37])],
    ['scene', shot(20, "衔接：连续动作\n场景：茶室，午后", [42], [59])],
    ['scene', shot(20, "衔接：同场切镜\n首镜：次日推门。", [42], [37])],
    ['independent', shot(20, "段内衔接：转场\n天空有流云。")],
    ['independent', shot(20, '一名陌生人离开。', [9])],
] as [$expected, $shot]) {
    $result = Continuity::plan([$shots[1], $shot], 20, [], '当前镜头', 'image');
    check($result['relation'] === $expected, '关系应为 ' . $expected . '，得到 ' . $result['relation'] . '，输入 ' . $shot['prompt_template']);
    if (in_array($expected, ['scene', 'independent'], true)) {
        foreach (['青衫', '左侧窗光', '桌边偏左', '茶室', '最后一张参考图'] as $text) {
            check(!str_contains($result['prompt'], $text), '错误跨场继承 ' . $text);
        }
    }
    if (in_array($expected, ['product', 'reverse'], true)) {
        check(!str_contains($result['prompt'], '右手扶住') && !str_contains($result['prompt'], '青衫'), '反打或特写不串入原角色');
    }
}
foreach (['小王：秘密，保密', '对白：秘密', '“秘密”', '旁白：秘密', '说道：秘密', '下段才看到秘密'] as $private) {
    $pair = [shot(1, "尾镜：右手悬在空中，" . $private), shot(2, '衔接：连续动作')];
    $result = Continuity::plan($pair, 2, [], '继续向前。');
    check(str_contains($result['prompt'], '右手悬在空中') && !preg_match('/秘密|保密/u', $result['prompt']), '仅保留可见落点 ' . $private);
}
$merged = [
    shot(1, "场景：茶室，上午\n尾镜：旧场关门。"),
    shot(2, "衔接：同场切镜\n场景：茶室，上午\n尾镜：茶水溢出。\n段内衔接：转场\n场景：车站，傍晚\n尾镜：左手捏着车票。"),
    shot(3, "衔接：连续动作\n场景：车站，傍晚\n首镜：继续检票。"),
];
check(Continuity::plan($merged, 2, [], '合并段')['relation'] === 'angle', '段内转场不能误判为整段换场');
$departure = Continuity::plan($merged, 3, [], '检票');
check($departure['relation'] === 'match' && str_contains($departure['prompt'], '左手捏着车票')
    && !str_contains($departure['prompt'], '茶水溢出'), '合并段仅向下一段提供最后一场的落点');
$old = [
    shot(1, "场景：茶铺，白天\n人物：掌柜\n商品状态：正面朝左，开封一半\n动作：转身。举杯至胸前。\n对白：\n旧稿私密话\n尾镜：在动作、视线或物件的落点切镜。", [], [], true),
    shot(2, "场景：同上\n人物：掌柜\n首镜：继续。", [], [], true),
];
$oldPlan = Continuity::plan($old, 2, ['draft_config' => ['style' => '纪实摄影', 'prompt' => '整剧秘密']], '喝茶');
foreach (['茶铺', '正面朝左，开封一半', '纪实摄影', '举杯至胸前'] as $text) {
    check(str_contains($oldPlan['prompt'], $text), '兼容旧稿中的可见状态 ' . $text);
}
check(!preg_match('/旧稿私密话|整剧秘密|转身/u', $oldPlan['prompt']), '旧稿不继承前文台词、整剧底稿和已完成动作');
$old[1] = shot(2, "场景：茶铺，下午\n人物：客人");
check(Continuity::plan($old, 2, [], '客人接杯')['relation'] === 'reverse', '没有素材绑定的旧稿根据同场人物变化识别反打');
$old[1] = shot(2, "场景：茶铺，夜晚\n人物：掌柜");
check(Continuity::plan($old, 2, [], '夜景')['relation'] === 'scene', '同一人物和地点由白天切到夜晚仍是转场');
$topics = ['draft_config' => [
    'topics' => ['悬疑反转', '师徒', '细腻克制', '隐藏身份', '结尾揭晓', '银发人群', '自定义秘密结局'],
    'prompt' => '原始需求不可泄露。',
]];
$story = [
    shot(41, "场景：茶室\n动作：茶师低头捧起礼物。\n尾镜：茶罐已经开封。对白：秘密藏在罐底。", [42], [37], true),
    shot(42, "场景：茶室\n尾镜：侧身望向窗外。", [42], [37], true),
    shot(43, "场景：茶室\n首镜：继续看窗外。\n尾镜：轻轻点头。", [42], [37], true),
    shot(44, "场景：茶室\n首镜：抬眼微笑。", [42], [37], true),
];
$context = Continuity::plan($story, 44, $topics, '本段微笑。')['prompt'];
foreach (['悬疑反转', '师徒关系', '细腻克制', '茶罐已经开封', '轻轻点头'] as $text) {
    check(str_contains($context, $text), '保留题材摘要、同场未覆盖结果及上镜状态 ' . $text);
}
check(!preg_match('/秘密|原始需求|隐藏身份|结尾揭晓|银发人群|捧起礼物|侧身望向窗外/u', $context), '题材与前情不泄露原稿、受众、台词或更早动作');
foreach ([
    shot(42, "场景：茶室\n商品状态：重新密封。", [42], [37], true),
    shot(42, "场景：茶室\n动作：合上罐盖。", [42], [37], true),
    shot(42, "场景：茶室\n衔接：转场", [42], [37], true),
    shot(42, "场景：茶室", [8], [37], true),
    shot(42, "场景：茶室", [42], [37]),
    shot(42, "场景：茶室", [42], [59], true),
    shot(42, "场景：茶室\n衔接：正反打", [42], [37], true),
] as $replacement) {
    $changed = $story;
    $changed[1] = $replacement;
    check(!str_contains(Continuity::plan($changed, 44, $topics, '本段微笑。')['prompt'], '茶罐已经开封'), '更新状态、切场或换人后不可越界追溯');
}
$story[0]['prompt_template'] = "场景：茶室\n道具：红信封留在桌角。\n台词：秘密。";
check(str_contains(Continuity::plan($story, 44, [], '本段微笑。')['prompt'], '红信封留在桌角'), '可追溯较早同场的明确道具状态');
$unbound = [shot(1, '商品：茶罐已经开封。', [42], [], true), shot(2, '远景', [42], [], true), shot(3, '近景', [42], [], true)];
check(!str_contains(Continuity::plan($unbound, 3, [], '本段微笑。')['prompt'], '开封'), '仅凭人物相同不能把更早的商品状态带入缺少同场证据的镜头');
$props = [
    shot(1, "场景：@图片「37·门店」，茶铺\n商品：茶罐\n商品状态：瓶口仍朝左", [42], [37, 88], true),
    shot(2, "场景：茶铺\n衔接：商品特写", [], [37, 88], true),
];
$detail = Continuity::plan($props, 2, $values, '特写');
check($detail['relation'] === 'product' && str_contains($detail['prompt'], '瓶口仍朝左'), '图片标记不改变地点，商品状态比名称优先');
$props[1]['reference_file_ids'] = [59, 88];
check(Continuity::plan($props, 2, $values, '特写')['relation'] === 'scene', '共享普通图片不能掩盖已确认场景变化');
$oversized = [shot(1, str_repeat('镜', 65000)), shot(2, '衔接：连续动作')];
$limited = Continuity::plan($oversized, 2, [], '新分镜');
check(str_ends_with($limited['prompt'], '新分镜') && substr_count($limited['prompt'], '镜') < 130, '超长单行旧稿不会全文进入前情');
foreach ([4800, 4980, 5000] as $size) {
    $long = str_repeat('镜', $size);
    $result = Continuity::plan($shots, 17, $values, $long, 'video');
    check(mb_strlen($result['prompt'], 'UTF-8') <= 5000 && str_ends_with($result['prompt'], $long), '紧张预算下保留正文和有效 UTF-8');
}
echo "Minidrama continuity tests passed\n";
