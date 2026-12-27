<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

/** 按经营目标串接多个业务页。页内操作和最终提交由用户在原页面核对。 */
final class Lessons
{
    public function __construct(private Actor $actor, private Guides $guides) {}

    public function answer(string $text, array $last): ?array
    {
        $step = 0;
        $lesson = '';
        if (isset($last['lesson']) && preg_match('/^(上一步|下一步|继续|接下来呢|然后呢|从头开始|我做好了|第一步)[？?。！!]*$/u', $text, $m)) {
            $lesson = $last['lesson'];
            $step = match ($m[1]) {
                '从头开始', '第一步' => 0,
                '上一步' => (int)$last['position'] - 1,
                default => (int)$last['position'] + 1,
            };
        } elseif (mb_strlen($text) <= 80 && !preg_match('/[：:\n]|^(?:不|别|取消|保存|添加|提交|创建|新建|复查|写一)/u', $text)) {
            $lesson = match (true) {
                (bool)preg_match('/第一次来|我是新手|新手入门|从零开始|从哪(?:里|儿)?开始|第一次用|新手怎么|刚开始用|刚注册|首次使用|带我入门|新账号怎么|教我用整个系统|(?:如何|怎么|教我|带我|不会|不懂).{0,5}(?:用|操作|熟悉|上手).{0,5}(?:系统|软件|平台|工作台)|(?:系统|软件|平台|工作台).{0,5}(?:怎么用|如何使用|从哪开始|怎么上手)/u', $text) => 'start',
                (bool)preg_match('/宣传门店|推广门店|门店推广|新店开业怎么|给店里做宣传|提高到店|增加客流|带动客流|推广新品|新品怎么推广|吸引顾客/u', $text) => 'store',
                (bool)preg_match('/AI.{0,8}(?:搜到|推荐|提到|找到|收录).{0,8}(?:我|店|品牌|公司)|提升.{0,5}(?:AI|品牌).{0,4}(?:曝光|可见|提及)|从诊断到投稿/iu', $text) => 'geo',
                default => '',
            };
        }
        if ($lesson === '') {
            return null;
        }
        if ($lesson === 'geo' && $this->actor->mobile) {
            return ['text' => '品牌诊断和媒体投稿请在电脑工作台完成。可以先在手机准备品牌资料和文案。',
                'suggestions' => $this->guides->has('knowledge') ? ['如何维护品牌知识库', '如何保存个人草稿'] : ['如何保存个人草稿']];
        }
        $titles = ['start' => '新手入门', 'store' => '推广门店与新品', 'geo' => '从品牌诊断到投稿'];
        $route = array_values(array_filter($this->route($lesson), fn($id) => $this->guides->has($id)));
        if (!$route || !isset($titles[$lesson])) {
            return null;
        }
        $step = min(max(0, $step), count($route) - 1);
        $id = $route[$step];
        $answer = $this->guides->guide($id);
        $answer['text'] = $titles[$lesson] . ' · ' . ($step + 1) . '/' . count($route) . ' ' . $answer['text'];
        $answer['lesson'] = $lesson;
        $answer['position'] = $step;
        $answer['note'] = isset($route[$step + 1])
            ? '在页面核对后回到这段对话，点「下一步」学习' . $this->guides->guide($route[$step + 1])['text'] . '。'
            : '这是最后一步。实际进度和结果请在对应业务页查看。';
        $answer['suggestions'] = array_values(array_filter([
            $step > 0 ? '上一步' : null,
            isset($route[$step + 1]) ? '下一步' : '从头开始',
            $answer['suggestions'][0] ?? null,
        ]));
        return $answer;
    }

    private function route(string $lesson): array
    {
        $mobile = $this->actor->mobile;
        if (!$mobile) {
            return match ($lesson) {
                'geo' => ['brand', 'geo', 'geoRecords', 'article', 'media', 'orders'],
                'store' => ['store', 'materials', 'drama', 'works', 'publish'],
                default => ['home', 'brand', 'store', 'tools', 'works'],
            };
        }
        if ($mobile->role === 'employee') {
            return $lesson === 'store' ? ['library', 'quick', 'movies', 'return']
                : ['home', 'tasks', 'library', 'return'];
        }
        if ($lesson === 'store') {
            return $mobile->role === 'brand' && !$this->guides->has('assign')
                ? ['stores', 'knowledge', 'poster'] : ['library', 'poster', 'storefront', 'assign', 'review'];
        }
        return ['home', 'knowledge', 'stores', 'team', 'assign', 'review'];
    }
}
