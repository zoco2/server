<?php

declare(strict_types=1);

use app\common\enum\AdminTerminalEnum;
use app\common\service\minidrama\MiniDramaApplicationContext as Context;
use app\common\service\minidrama\MiniDramaScriptGeneration as Generation;
use app\common\service\minidrama\MiniDramaDraftConfig;
use app\common\service\minidrama\MiniDramaPlotModelPrompts as Prompts;
use app\common\service\minidrama\MiniDramaPlotTrials as Trials;
use app\common\service\minidrama\MiniDramaPlotTrialWorker as Worker;
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
$app = new AigcRuntimeApp(dirname(__DIR__, 2));
$app->initialize();
$config = config('database.connections.' . config('database.default'));
if (!in_array($config['hostname'], ['127.0.0.1', 'localhost'], true) || getenv('PLOT_LOCAL_TEST') !== '1'
    || config('mns.environment') !== 'development') {
    throw new RuntimeException('仅允许显式启用的本机开发库');
}

function smartCheck(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $label);
    }
    echo "PASS $label\n";
}

// 1. 验证运营建议剥离器绝不污染分镜正文与生图设定
$rawModelReply = <<<'TEXT'
剧本名称：猛火破局
分镜 1（42秒）：辞职拍桌
场景：办公室与小炒馆
首镜：林飒将辞职信拍在桌上。
动作：转身推门转场到店里吃黄豆鸡爪。
对白：
林飒：这班我不上了！
尾镜：大口扒饭满足微笑。
【生图设定】
角色｜林飒｜1｜-｜26岁都市干练女性
【设定结束】
【运营建议】
发布文案：受啥窝囊气，不如来炫一碗脱骨鸡爪 #江西小炒 #打工人下班日常
挂载与尾卡：建议左下角挂「双人回血解馋餐」，片尾接2秒猛火出锅实拍卡。
评论区钩子：置顶“报暗号【不加班】送拌饭黄豆一勺！”
投放建议：晚18:00-22:30定向门店周边5公里18-35岁上班族。
【建议结束】
TEXT;

[$cleanedScript, $extractedAdvice] = Prompts::extractOperationAdvice($rawModelReply);
smartCheck(
    !str_contains($cleanedScript, '运营建议')
    && !str_contains($cleanedScript, '左下角挂')
    && str_contains($cleanedScript, '【生图设定】')
    && str_contains($extractedAdvice, '发布文案：')
    && str_contains($extractedAdvice, '投放建议：'),
    'operation advice cleanly separated from script and visual specs'
);

// 2. 验证 DraftConfig 支持 plot_mode = smart 与 operation_advice 持久化
$values = [];
MiniDramaDraftConfig::merge($values, [
    'draft_config' => [
        'version' => 1,
        'prompt' => '围绕门店创作',
        'seconds' => '45',
        'provider' => '',
        'model' => '',
        'topics' => [],
        'style' => '',
        'ratio' => '9:16',
        'plot_mode' => 'smart',
        'operation_advice' => $extractedAdvice,
    ],
], [], null);
smartCheck(
    ($values['draft_config']['plot_mode'] ?? '') === 'smart'
    && ($values['draft_config']['operation_advice'] ?? '') === $extractedAdvice
    && !isset($values['draft_config']['skill_id']),
    'draft_config persists smart plot_mode and operation_advice'
);

// 3. 验证超管多目标模型指令版本控制与智能模式试写队列
Db::startTrans();
try {
    request()->source = AdminTerminalEnum::PLATFORM;
    $admin = (int)Db::name('admin')->where(['root' => 1, 'disable' => 0])->whereNull('delete_time')->value('id');
    smartCheck($admin > 0, 'active root admin exists');

    foreach ([Prompts::TARGET_SMART_PLOT, Prompts::TARGET_CONTEXT, Prompts::TARGET_SCHEMA, Prompts::TARGET_OPERATION_ADVICE, Prompts::TARGET_EXTRACT] as $target) {
        $info = Prompts::settings($target);
        smartCheck(
            $info['target'] === $target
            && count($info['targets']) === 5
            && str_contains($info['model'], $target === Prompts::TARGET_EXTRACT ? 'doubao-seed-2-1-pro-260915' : 'gemini-helium')
            && $info['protocol'] !== '',
            'target settings loaded for ' . $target
        );
    }

    $smartBefore = Prompts::settings(Prompts::TARGET_SMART_PLOT);
    $v0 = $smartBefore['version'];
    $savedSmart = Prompts::save($admin, [
        'target' => Prompts::TARGET_SMART_PLOT,
        'version' => $v0,
        'prompt' => "黄金3秒零空镜强冲突开场。\n结合门店招牌特色完成神转折。",
    ]);
    smartCheck(
        $savedSmart['version'] === $v0 + 1
        && str_contains(Generation::plotSystem(), '结合门店招牌特色完成神转折')
        && str_contains(Generation::plotSystem(), '【运营建议】'),
        'smart plot prompt version saved and used by both trial and merchant'
    );
    smartCheck(Prompts::detail(Prompts::TARGET_SMART_PLOT, 0)['prompt'] === Prompts::DEFAULT_SMART_PLOT_RULES, 'version 0 returns default smart rules');

    $custom = '只拍静物剪纸。';
    Prompts::save($admin, ['target' => Prompts::TARGET_SMART_PLOT, 'version' => $savedSmart['version'], 'prompt' => $custom]);
    $merchant = Generation::plotSystem();
    $trial = Generation::plotSystem(null, true);
    foreach ([$merchant, $trial] as $input) {
        smartCheck(substr_count($input, $custom) === 1
            && !preg_match('/强冲突|反转|反差|开场|灵感参考|禁空镜|吃戏|写实|每秒|口播|必拍|戏核|导演级|商家过错|选中人物/u', $input),
            'custom prompt replaces default without hidden creative rules');
    }

    // 验证超管智能模式无 jobId 试写（支持 45s / 60s）
    $badId = bin2hex(random_bytes(12));
    try {
        Trials::submit($admin, [
            'mode' => 'smart', 'action' => 'script', 'request_id' => $badId,
            'brief' => '宣传不限时间', 'seconds' => 15, 'ratio' => '9:16',
            'materials' => ['product' => ['name' => '双人套餐', 'description' => '仅工作日可用']],
        ]);
        throw new RuntimeException('conflicting trial should stop before queue');
    } catch (InvalidArgumentException $e) {
        smartCheck(str_contains($e->getMessage(), '核销限制') &&
            !Trials::query($admin)->where('request_id', $badId)->count(), 'blocked smart trial is never queued');
    }

    $reqId = bin2hex(random_bytes(12));
    $submitted = Trials::submit($admin, [
        'mode' => 'smart',
        'action' => 'script',
        'request_id' => $reqId,
        'brief' => '江西小炒门店，招牌菜是黄豆鸡爪与辣炒黄喉',
        'seconds' => 45,
        'ratio' => '9:16',
        'materials' => [
            'store' => ['name' => '倪有福', 'description' => '江西猛火现炒，特色是黄豆鸡爪、辣炒黄喉'],
        ],
    ]);
    smartCheck($submitted['status'] === 'queued', 'smart mode trial queued without analysis job');
    $worked = Worker::work(static function (?array $modeInfo, string $brief, int $seconds, string $ratio, array $mats): array {
        smartCheck($modeInfo === null && $seconds === 45 && ($mats['store']['name'] ?? '') === '倪有福', 'worker dispatches smart trial');
        return [
            'title' => '深夜十一点的秘密',
            'script' => '分镜 1（45秒）：推门抓包',
            'shots' => [['title' => '推门抓包', 'seconds' => 45, 'text' => '老公在倪有福嗦黄豆鸡爪']],
            'checks' => [],
            'operation_advice' => '发布文案：建议查查老公加班是不是在这嗦鸡爪',
            'model_input' => ['model' => 'doubao-seed-2-1-pro-260915', 'provider' => 'ark', 'system' => 'sys', 'user' => ['故事灵感' => $brief]],
        ];
    });
    $trialRead = Trials::read($admin, ['mode' => 'smart']);
    smartCheck(
        $worked
        && $trialRead['items'][0]['status'] === 'ready'
        && ($trialRead['items'][0]['result']['operation_advice'] ?? '') !== ''
        && ($trialRead['items'][0]['result']['model_input']['model'] ?? '') === 'doubao-seed-2-1-pro-260915',
        'smart mode trial stores operation_advice and model_input'
    );

    $schema = Prompts::settings(Prompts::TARGET_SCHEMA);
    smartCheck($schema['read_only'] && !$schema['history'] && $schema['sections'] === Generation::outputSchema()
        && count($schema['sections']) === 5, 'schema mirrors actual script and advice protocols');
    foreach ($schema['sections'] as $label => $section) {
        $request = $label === '仅后台文字试写' ? $trial : $merchant;
        smartCheck(substr_count($request, $section) === 1, 'published format appears exactly once in its request');
    }
    $info = Prompts::settings(Prompts::TARGET_CONTEXT);
    smartCheck(count($info['fields']) === 18 && $info['prompt'] === Context::encode(Context::current()),
        'application context field catalog matches effective version');
    $draft = Context::defaults();
    $draft['segment'] = '用测试转场。';
    $draft['model'] = '模型 {{视频模型}} / {{单段范围}}s';
    $draft['duration'] = '长度 {{总时长}}s';
    $draft['fallback'] = '缺省创作要求';
    $draft['brief'] = '需求 {{创作需求}}';
    $draft['product'] = '引用本商品';
    $draft['ownership'] = '属于关联门店';
    $draft['images'] = '参考实拍';
    $draft['voice'] = '测试声音。';
    $write = ['target'=>Prompts::TARGET_CONTEXT, 'version'=>$info['version'], 'prompt'=>Context::encode($draft)];
    $updated = Prompts::save($admin, $write);
    smartCheck($updated['version'] === $info['version'] + 1 && Context::current() === $draft &&
        Prompts::detail(Prompts::TARGET_CONTEXT, $info['version'])['prompt'] === $info['prompt'], 'context versions are independent');
    $merchant = Generation::plotSystem();
    $trial = Generation::plotSystem(null, true);
    $skill = ['title'=>'原片标题', 'style_hint'=>'画风摘要', 'skill_prompt'=>'只用倒叙。'];
    foreach ([false, true] as $textOnly) {
        $smartSystem = $textOnly ? $trial : $merchant;
        $preset = Generation::plotSystem($skill, $textOnly);
        smartCheck($preset === $skill['skill_prompt'] . substr($smartSystem, strlen($custom)),
            'both sources use the same live segmentation, advice, visual prompts and output format');
    }
    try {
        Prompts::settings('plot_fusion');
        throw new RuntimeException('obsolete fusion target still available');
    } catch (InvalidArgumentException $e) {
        smartCheck(str_contains($e->getMessage(), '不支持'), 'obsolete fusion rules no longer served');
    }
    smartCheck(substr_count($merchant, $draft['segment']) === 1 && str_contains($trial, $draft['segment'])
        && !str_contains($merchant, Context::SEGMENT) && str_contains($merchant, $draft['voice'])
        && !str_contains($trial, $draft['voice']), 'both paths share segmentation, asset prompts only go to merchants');
    $plan = "视频模型：HappyWan，单段 2–45 秒\n总时长：30–60 秒\n";
    $raw = ['故事灵感'=>$plan . Context::DEFAULT_FLAG . "\n\n用户创作需求\n" . Context::DEFAULT_BRIEF,
        '商品'=>['id'=>1], '门店'=>['id'=>2]];
    $formatted = Context::apply($raw, $draft, true);
    smartCheck($formatted['故事灵感'] === "模型 HappyWan / 2–45s\n长度 30–60s\n\n需求 缺省创作要求"
        && $formatted['商品']['归属'] === $draft['ownership'] && $formatted['素材说明'] === ['引用本商品','参考实拍'],
        'runtime settings, ownership and optional descriptions render just once');
    foreach ([Context::DEFAULT_BRIEF, "总时长：15 秒\n{{总时长}}\n用户创作需求\n我想写自己的故事"] as $manual) {
        $formatted = Context::apply(['故事灵感'=>$plan . "\n用户创作需求\n" . $manual], $draft);
        smartCheck(str_ends_with($formatted['故事灵感'], '需求 ' . $manual) && !isset($formatted['素材说明']),
            'manual text is never interpreted as template or default');
    }
    foreach ([
        [array_replace($write, ['target'=>Prompts::TARGET_SCHEMA]), '只读'],
        [$write, '刷新'],
        [array_replace($write, ['prompt'=>Context::encode(array_replace($draft, ['model'=>'{{视频模型}}']))]), '变量'],
        [array_replace($write, ['prompt'=>Context::encode(array_replace($draft, ['duration'=>'{{总时长}}{{总时长}}']))]), '变量'],
    ] as [$invalid, $message]) {
        try {
            Prompts::save($admin, $invalid);
            throw new RuntimeException('unexpected prompt write');
        } catch (InvalidArgumentException $e) {
            smartCheck(str_contains($e->getMessage(), $message), 'reject schema edits, stale changes or broken variables');
        }
    }
} finally {
    Db::rollback();
}
