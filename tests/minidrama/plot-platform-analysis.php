<?php
declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;
use RuntimeException;

require __DIR__ . '/../../app/common/service/minidrama/MiniDramaPlotSkills.php';
require __DIR__ . '/../../app/common/service/minidrama/MiniDramaPlotSkillLinkAnalyzer.php';

// 仅替换出站边界，实际解析、组装多模态消息和返回草稿都使用业务实现。
final class MiniDramaScriptGeneration
{
    public const MODEL = 'fixture-script-model';
    public static array $calls = [];
    public static string $reply = '';
    public static function chatClient(): self { return new self(); }
    public function completeMessages(string $model, array $messages, int $limit, bool $allowEmpty, array $options): array
    {
        self::$calls[] = [$model, $messages, $options];
        return ['status' => 'success', 'result' => ['reply' => self::$reply]];
    }
}

$input = ['url' => '这是标题 https://example.org/story/42'];
$video = 'https://example.org/movie.mp4';
function expectAnalysis(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL ' . $label);
    echo "PASS $label\n";
}
foreach (['', '不是链接', 'http://localhost/video.mp4', 'https://127.0.0.1/a.mp4'] as $url) {
    try {
        MiniDramaPlotSkillLinkAnalyzer::analyzeForPlatform(['url' => $url]);
        throw new RuntimeException('invalid link accepted');
    } catch (InvalidArgumentException) {}
}
expectAnalysis(!MiniDramaScriptGeneration::$calls, 'invalid input rejected before model');
try {
    MiniDramaPlotSkillLinkAnalyzer::analyzeForPlatform($input, fn() => '');
    throw new RuntimeException('invalid fallback');
} catch (RuntimeException $e) {
    expectAnalysis(str_contains($e->getMessage(), '停止分析') && !MiniDramaScriptGeneration::$calls, 'no title-only fallback');
}
MiniDramaScriptGeneration::$reply = json_encode([
    'source_observations'=>'原片事实','hook_summary'=>'原题答案','style_hint'=>'背光跟拍','title'=>'故事','skill_prompt'=>"开场\n反转",'category'=>'本地生活','recommended_assets'=>['store'],
    'id'=>123,'recipients'=>[1],'enabled'=>1,'audience'=>'all','source_video_url'=>'https://example.org/invalid',
]);
$resolved = '';
$draft = MiniDramaPlotSkillLinkAnalyzer::analyzeForPlatform($input, fn() => $video, static function (string $media) use (&$resolved) {
    $resolved = $media;
});
expectAnalysis($resolved === $video && !str_contains(json_encode($draft, JSON_UNESCAPED_SLASHES), $video),
    'preview uses the model input without exposing a provider URL in the Skill');
[$model, $messages, $options] = MiniDramaScriptGeneration::$calls[0];
expectAnalysis($options['provider']==='ark' && $messages[1]['content'][1]['video_url']['url']===$video, 'Model Hub receives video');
expectAnalysis($draft['skill_prompt']==="开场\n反转" && $draft['category']==='本地生活' && $draft['source_video_url']==='https://example.org/story/42', 'structured Skill and original source');
$block = MiniDramaPlotSkills::composeSystemBlock($draft);
expectAnalysis($draft['source_observations']==='原片事实' && !str_contains($block,'原片事实') && !str_contains($block,'原题答案')
    && $block === $draft['skill_prompt'], 'only reusable directions reach script writing');
expectAnalysis(!array_key_exists('source_observations', MiniDramaPlotSkills::normalizeDraft($draft)), 'observations stay out of saved presets');
expectAnalysis(!array_intersect(['id','recipients','enabled','audience','skill_key'], array_keys($draft)), 'model cannot publish or assign');
expectAnalysis($messages[0]['content'] === MiniDramaPlotSkills::EXTRACT_SYSTEM_PROMPT
    && str_contains($messages[1]['content'][0]['text'], '这是标题'), 'default instructions and caption reach the model separately');
expectAnalysis(str_contains($messages[0]['content'], '古人的认知差')
    && str_contains($messages[0]['content'], '删掉整段广告后')
    && str_contains($messages[0]['content'], '可选的【跳戏推荐】'), 'separate storytelling from optional promotion in extraction');
expectAnalysis(str_contains($messages[0]['content'], '核心结构元素')
    && str_contains($messages[0]['content'], '不用固定栏目')
    && str_contains($messages[0]['content'], '门店可以是剧情结局')
    && !str_contains($messages[0]['content'], '600至1100字')
    && str_contains($messages[1]['content'][0]['text'], '不要按时间顺序转述'),
    'extract transferable reasons to watch without a fixed timeline or minimum length');
$legacy = MiniDramaPlotSkills::composeSystemBlock(['skill_prompt'=>'开场报店名，前景推荐时后景继续偷吃']);
expectAnalysis($legacy === '开场报店名，前景推荐时后景继续偷吃',
    'legacy skill supplies creative text only, without additional plot fusion or forced promotion');
MiniDramaPlotSkillLinkAnalyzer::analyzeForPlatform($input + ['caption'=>'排队时的文案','prompt'=>'不得覆盖'], fn() => $video, null, '提交时的指令');
$customMessages = MiniDramaScriptGeneration::$calls[1][1];
expectAnalysis($customMessages[0]['content'] === "提交时的指令\n\n" . MiniDramaPlotSkills::EXTRACT_PROTOCOL
    && str_contains($customMessages[1]['content'][0]['text'], '排队时的文案'), 'job snapshot uses fixed output protocol');
MiniDramaScriptGeneration::$reply = '{"title":"缺少指令"}';
try {
    MiniDramaPlotSkillLinkAnalyzer::analyzeForPlatform($input, fn() => $video);
    throw new RuntimeException('empty prompt accepted');
} catch (RuntimeException $e) {
    expectAnalysis(str_contains($e->getMessage(), 'Skill'), 'missing prompt rejected');
}
