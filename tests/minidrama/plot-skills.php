<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaDraftConfig;
use app\common\service\minidrama\MiniDramaGenerationProgress;
use app\common\service\minidrama\MiniDramaPlotSkills;
use app\common\service\minidrama\MiniDramaPlotModelPrompts;
use app\common\service\minidrama\MiniDramaScriptGeneration;

require __DIR__ . '/../../runtime-loader.php';
$app = new AigcRuntimeApp(realpath(__DIR__ . '/../..'));
$app->initialize();

function checkSkill(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// 1. 平台级表可用性与公开列表脱敏校验
checkSkill(MiniDramaPlotSkills::available(), 'la_minidrama_plot_skill 表应可用');
$public = MiniDramaPlotSkills::publicList();
checkSkill(count($public) >= 31, '应预置至少 31 套平台级爆款剧情预设');
$alienScience = array_values(array_filter(
    $public,
    static fn(array $item): bool => ($item['skill_key'] ?? '') === 'viral_alien_science_commerce'
));
checkSkill(
    count($alienScience) === 1 && ($alienScience[0]['title'] ?? '') === '外星人科普带货',
    '应预置外星人科普带货（viral_alien_science_commerce）爆款剧情预设'
);
$alienEnabled = MiniDramaPlotSkills::findEnabled($alienScience[0]['id']);
checkSkill(
    str_contains($alienEnabled['skill_prompt'], '打赌') && str_contains($alienEnabled['skill_prompt'], '比喻空间'),
    '外星人科普带货 skill_prompt 应完整包含打赌钩子与钻进比喻空间科普机制'
);
$categories = array_values(array_unique(array_column($public, 'category')));
foreach (MiniDramaPlotSkills::CATEGORIES as $expectedCat) {
    checkSkill(in_array($expectedCat, $categories, true), '四大选题模板分类应齐全: ' . $expectedCat);
}
foreach ($public as $item) {
    checkSkill(!array_key_exists('skill_prompt', $item), '前端公开列表严禁下发 skill_prompt');
    checkSkill(!array_key_exists('source_video_url', $item), '前端公开列表严禁下发 source_video_url');
}

// 2. 后端读取完整预设与创作指令注入校验
$first = MiniDramaPlotSkills::findEnabled($public[0]['id']);
checkSkill(trim($first['skill_prompt']) !== '', '后端应可读出完整 skill_prompt');
$block = MiniDramaPlotSkills::composeSystemBlock($first);
checkSkill($block === trim($first['skill_prompt']), '只取预设创作指令，不附加融合护栏');
$sharedSuffix = substr(MiniDramaScriptGeneration::plotSystem(),
    strlen(trim(MiniDramaPlotModelPrompts::current(MiniDramaPlotModelPrompts::TARGET_SMART_PLOT)['prompt'])));
checkSkill(MiniDramaScriptGeneration::plotSystem($first) === $block . $sharedSuffix,
    '真实预设和智能创作仅创作正文不同');

// 3. 后台 JSON 拆解容错校验
$parsed = MiniDramaPlotSkills::parseExtractedJson("```json\n{\"title\":\"测试套路\",\"category\":\"本地生活\"}\n```");
checkSkill(($parsed['title'] ?? '') === '测试套路' && ($parsed['category'] ?? '') === '本地生活', '应能解析 Markdown 代码块中的 JSON');

// 4. 平台后台 CRUD 闭环校验（创建 -> 上下架 -> 读取校验 -> 软删清理）
$testKey = 'test_plot_skill_' . bin2hex(random_bytes(4));
$created = MiniDramaPlotSkills::adminSave([
    'skill_key' => $testKey,
    'title' => '临时回归测试剧情',
    'category' => '本地生活',
    'hook_summary' => '用于验证平台级预设保存与上下架',
    'applicable_industries' => ['餐饮'],
    'recommended_assets' => ['store'],
    'recommended_seconds' => ['min' => 15, 'max' => 30],
    'style_hint' => '自然光实拍',
    'skill_prompt' => '【套路定位】测试指令',
    'sort' => 999,
    'enabled' => 1,
]);
try {
    checkSkill($created['id'] > 0 && $created['skill_key'] === $testKey, '平台预设保存成功');
    $disabled = MiniDramaPlotSkills::adminStatus($created['id'], false);
    checkSkill($disabled['enabled'] === 0, '停用状态生效');
    $rejected = false;
    try {
        MiniDramaPlotSkills::findEnabled($created['id']);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    checkSkill($rejected, '停用的爆款剧情不可用于生成');
} finally {
    MiniDramaPlotSkills::adminDelete($created['id']);
    \think\facade\Db::name(MiniDramaPlotSkills::TABLE)->where('id', $created['id'])->delete();
}

// 5. draft_config & pending_script 透传 skill_id 校验
$values = [];
MiniDramaDraftConfig::merge($values, [
    'draft_config' => [
        'version' => 1, 'prompt' => '宣传门店', 'seconds' => '30',
        'provider' => '', 'model' => '', 'topics' => ['上班族'],
        'style' => '电影质感', 'ratio' => '9:16', 'skill_id' => $first['id'],
    ],
], [], null);
checkSkill(($values['draft_config']['skill_id'] ?? null) === $first['id'], 'draft_config 应保留 skill_id');
MiniDramaGenerationProgress::mergeScript($values, [
    'pending_script' => ['id' => 'skill-check-1', 'prompt' => '宣传门店', 'skill_id' => $first['id']],
]);
checkSkill(($values['pending_script']['skill_id'] ?? null) === $first['id'], 'pending_script 应保留 skill_id');

// 6. 分页检索目录与 scriptGenerationOptions 轻量返回检查
$options = MiniDramaScriptGeneration::options();
checkSkill(($options['supports_plot_skills'] ?? false) === true, 'options 应声明 supports_plot_skills=true');
checkSkill(($options['plot_skill_count'] ?? 0) >= 8, 'options 应返回 plot_skill_count>=8');
checkSkill(!array_key_exists('plot_skills', $options), 'options 不应再全量下发无分页 plot_skills 列表');

$page1 = MiniDramaPlotSkills::catalog(['page_no' => 1, 'page_size' => 3]);
checkSkill($page1['total_count'] >= 8 && $page1['count'] >= 8, 'catalog 应返回总启用预设数');
checkSkill(count($page1['items']) === 3, 'catalog 分页大小应生效');
checkSkill(count($page1['categories']) >= 4, 'catalog 应返回四大分类计数');

$lastItem = $public[count($public) - 1];
$pageWithSelected = MiniDramaPlotSkills::catalog([
    'page_no' => 1,
    'page_size' => 2,
    'selected_id' => $lastItem['id'],
]);
checkSkill(($pageWithSelected['selected']['id'] ?? null) === $lastItem['id'], 'catalog 应支持跨页解析 selected_id');
checkSkill(!array_key_exists('skill_prompt', $pageWithSelected['selected']), 'selected 严禁下发 skill_prompt');

$localLife = MiniDramaPlotSkills::catalog(['category' => '本地生活', 'page_size' => 20]);
checkSkill($localLife['count'] >= 1, '本地生活分类检索应有结果');
foreach ($localLife['items'] as $row) {
    checkSkill($row['category'] === '本地生活', '分类筛选结果必须全部属于本地生活');
    checkSkill(!array_key_exists('skill_prompt', $row), 'catalog 条目严禁下发 skill_prompt');
}

$searched = MiniDramaPlotSkills::catalog(['keyword' => mb_substr($first['title'], 0, 2, 'UTF-8')]);
checkSkill($searched['count'] >= 1, '关键词搜索应命中预设标题');

// 7. 选用频次动态统计与热门灵感排行校验
checkSkill(count($options['hot_plot_skills'] ?? []) >= 1 && count($options['hot_plot_skills']) <= 5, 'options 应返回 Top 5 热门爆款灵感');
checkSkill(trim((string)($options['hot_plot_skills'][0]['cover_url'] ?? '')) !== '', '预置爆款剧情应返回独立 cover_url');
$rankTest = MiniDramaPlotSkills::adminSave([
    'skill_key' => 'test_hot_rank_' . bin2hex(random_bytes(4)),
    'title' => '高频灵感排行验证',
    'category' => '电商',
    'hook_summary' => '验证选用频次自动上浮至热门首位',
    'applicable_industries' => ['餐饮', '美业'],
    'recommended_assets' => ['product'],
    'recommended_seconds' => ['min' => 15, 'max' => 25],
    'style_hint' => '自然光',
    'skill_prompt' => '【套路定位】测试高频排行',
    'sort' => 9999,
    'enabled' => 1,
]);
try {
    \think\facade\Db::name(MiniDramaPlotSkills::TABLE)
        ->where('id', $rankTest['id'])
        ->update(['use_count' => 999998]);
    MiniDramaPlotSkills::recordUsage($rankTest['id']);
    $hotAfter = MiniDramaPlotSkills::hotList(4);
    checkSkill(($hotAfter[0]['id'] ?? 0) === $rankTest['id'], '高频选用的爆款剧情应自动动态排在热门灵感第 1 位');
    checkSkill(($hotAfter[0]['use_count'] ?? 0) === 999999, 'recordUsage 应累加选用次数');
} finally {
    \think\facade\Db::name(MiniDramaPlotSkills::TABLE)->where('id', $rankTest['id'])->delete();
}

// 8. 分享口令提取 + 「分析爆款」与「我的」多租户多用户严格隔离校验
$shareParsed = \app\common\service\minidrama\MiniDramaPlotSkillLinkAnalyzer::extractShareInput(
    '7.43 复制打开抖音，看看【阿强的作品】深夜暴雨老板死守亮灯面馆只为等老客 https://v.douyin.com/iYtest888/#comment 08/21 o@k.Px',
    false
);
checkSkill($shareParsed['url'] === 'https://v.douyin.com/iYtest888/', '应从抖音分享文案中提取干净的去锚点链接');
checkSkill(str_contains($shareParsed['share_caption'], '深夜暴雨老板死守亮灯面馆'), '应保留分享文案中的有效剧情描述并清理口令噪点');
checkSkill(!str_contains($shareParsed['share_caption'], '复制打开抖音'), '应剥离平台固定分享引导语');

$ssrfRejected = false;
try {
    \app\common\service\minidrama\MiniDramaPlotSkillLinkAnalyzer::extractShareInput('http://127.0.0.1:8080/internal.mp4', true);
} catch (InvalidArgumentException) {
    $ssrfRejected = true;
}
checkSkill($ssrfRejected, '内网地址必须被 SSRF 校验拦截');

$analyzed = MiniDramaPlotSkills::analyzeFromUrl(
    101,
    2001,
    ['url' => '4.12 复制打开抖音，看看 探店实拍反转 https://v.douyin.com/iYmine01/'],
    static fn(int $t, int $u, string $url, string $caption): array => [
        'video_url' => 'https://cdn.siroc.cn/uploads/aigc_video/20261223/demo.mp4',
        'is_oss_video' => true,
        'image_urls' => [],
        'persisted_cover_url' => '/images/minidrama/plot-skills/viral_local_store_visit.jpg',
        'page_title' => '探店实拍',
        'page_description' => $caption,
    ],
    static fn(string $url, array $media, array $ctx, string $cat): array => [
        'title' => '深夜守店反转探店',
        'category' => '本地生活',
        'hook_summary' => '雨夜亮灯引客进店',
        'applicable_industries' => ['餐饮', '面馆'],
        'recommended_assets' => ['store', 'role'],
        'recommended_seconds' => ['min' => 15, 'max' => 30],
        'style_hint' => '暖光烟火气实拍',
        'skill_prompt' => "【套路定位】3秒雨夜门头反差直入冲突\n【角色位映射】守店老板与食客",
    ]
);
$mineSkill = $analyzed['skill'] ?? [];
$mineId = (int)($mineSkill['id'] ?? 0);
checkSkill($mineId > 0 && ($mineSkill['is_mine'] ?? false) === true, '分析结果应自动标记 is_mine=true');
checkSkill(!array_key_exists('skill_prompt', $mineSkill) && !array_key_exists('source_video_url', $mineSkill), '我的剧情返回前端时严禁泄露 skill_prompt');

// 拿不到视频画面时必须明确失败：不能只凭标题/文案让模型编造剧情，也不能调用多模态模型。
$extractorCalled = false;
$noVideoMessage = '';
try {
    MiniDramaPlotSkills::analyzeFromUrl(
        101,
        2003,
        ['url' => '3.1 复制打开抖音，看看 拍视频被怼牙太黄了，三个月后同一个人来问链接 https://v.douyin.com/iNoVideo01/'],
        static fn(int $t, int $u, string $url, string $caption): array => [
            'video_url' => '',
            'is_oss_video' => false,
            'image_urls' => [],
            'persisted_cover_url' => '',
            'page_title' => '拍视频被怼牙太黄了，三个月后同一个人来问链接',
            'page_description' => '品牌旗舰店发布',
            'video_error' => '生成视频下载失败',
        ],
        static function () use (&$extractorCalled): array {
            $extractorCalled = true;
            return ['title' => '不应被调用'];
        }
    );
} catch (RuntimeException $error) {
    $noVideoMessage = $error->getMessage();
}
checkSkill($noVideoMessage !== '' && !$extractorCalled, '取不到视频画面时应直接失败且不得调用多模态拆解');
checkSkill(
    str_contains($noVideoMessage, '拍视频被怼牙太黄了') && str_contains($noVideoMessage, '拒绝了下载')
        && str_contains($noVideoMessage, '已停止分析'),
    '失败提示应指出作品名、真实原因并说明已停止分析'
);
checkSkill(
    \think\facade\Db::name(MiniDramaPlotSkills::TABLE)->where('user_id', 2003)->count() === 0,
    '取不到视频画面时不得保存任何「我的」剧情'
);

try {
    // 本人视角：我的分类与全部首位均可见
    $mineCatalogOwner = MiniDramaPlotSkills::catalog(['category' => '我的'], 101, 2001);
    checkSkill($mineCatalogOwner['mine_count'] === 1 && $mineCatalogOwner['count'] === 1, '本人查询「我的」标签应返回分析出的剧情');
    checkSkill(($mineCatalogOwner['items'][0]['id'] ?? 0) === $mineId && ($mineCatalogOwner['items'][0]['is_mine'] ?? false) === true, '「我的」列表中卡片应带 is_mine=true');

    $allCatalogOwner = MiniDramaPlotSkills::catalog(['page_no' => 1, 'page_size' => 5], 101, 2001);
    checkSkill(($allCatalogOwner['items'][0]['id'] ?? 0) === $mineId, '「全部」列表中本人刚分析的「我的」剧情应置顶展示');

    $ownerEnabled = MiniDramaPlotSkills::findEnabled($mineId, 101, 2001);
    checkSkill(str_contains($ownerEnabled['skill_prompt'], '3秒雨夜门头反差'), '本人生成剧本时应可正常读取自己的「我的」剧情');

    checkSkill(MiniDramaScriptGeneration::plotSystem($ownerEnabled) === trim($ownerEnabled['skill_prompt']) . $sharedSuffix,
        '个人提炼的创作指令与平台预设共用当前上下文和格式');

    // 其他用户/其他租户视角：完全不可见、不可选、不可删、不进公共热门榜
    \think\facade\Db::name(MiniDramaPlotSkills::TABLE)->where('id', $mineId)->update(['use_count' => 9999999]);
    $otherCatalog = MiniDramaPlotSkills::catalog(['category' => '我的', 'selected_id' => $mineId], 101, 2002);
    checkSkill($otherCatalog['mine_count'] === 0 && $otherCatalog['count'] === 0, '其他用户的「我的」列表不得看到他人分析的剧情');
    checkSkill($otherCatalog['selected'] === null, '其他用户通过 selected_id 也不可越权读取他人私有剧情');

    $hotPublic = MiniDramaPlotSkills::hotList(5);
    foreach ($hotPublic as $hotItem) {
        checkSkill($hotItem['id'] !== $mineId && ($hotItem['is_mine'] ?? false) === false, '个人「我的」剧情严禁进入全平台公共热门灵感榜');
    }

    $crossUserBlocked = false;
    try {
        MiniDramaPlotSkills::findEnabled($mineId, 101, 2002);
    } catch (InvalidArgumentException) {
        $crossUserBlocked = true;
    }
    checkSkill($crossUserBlocked, '其他用户严禁调用他人的私有「我的」剧情生成剧本');

    $crossDeleteBlocked = false;
    try {
        MiniDramaPlotSkills::deleteMine(101, 2002, $mineId);
    } catch (InvalidArgumentException) {
        $crossDeleteBlocked = true;
    }
    checkSkill($crossDeleteBlocked, '其他用户严禁删除他人的私有「我的」剧情');

    MiniDramaPlotSkills::deleteMine(101, 2001, $mineId);
    $afterDelete = MiniDramaPlotSkills::catalog(['category' => '我的'], 101, 2001);
    checkSkill($afterDelete['mine_count'] === 0 && $afterDelete['count'] === 0, '本人软删后「我的」列表应立即清空');
} finally {
    if ($mineId > 0) {
        \think\facade\Db::name(MiniDramaPlotSkills::TABLE)->where('id', $mineId)->delete();
    }
}

echo "MiniDrama plot skills integration checks passed (" . $options['plot_skill_count'] . " platform presets)\n";
