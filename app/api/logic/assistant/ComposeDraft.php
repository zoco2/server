<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

/** 将用户提供的文字带入现有创作表单。只允许指定字段，不提交、不触发生成。 */
final class ComposeDraft
{
    public static function prepare(Actor $actor, string $text, array $last): ?array
    {
        $mobile = (bool)$actor->mobile;
        $field = '(数字人口播|数字人台词|口播台词|数字人|口播|短剧剧本|短剧想法|短剧带货|短剧|宣传稿选题|宣传稿|选题方向)';
        if (preg_match('/^(?:请|帮我|请帮我|我想|我要|给我|准备)*(?:填入|带入|带到|制作|做个|做一条|做|创建|生成|填写|设置|用)?(?:一条|一个|一篇)?' . $field . '(?:的)?(?:文案|台词|内容|主题|选题|创意|脚本)?\s*[：:]\s*(.+)$/us', $text, $m)) {
            $body = trim($m[2]);
        } elseif (preg_match('/^(?:请|帮我|请帮我|我想|我要)*(?:用|将|把)(?:上一条|上面|这段|刚才|它|上条)(?:内容|文字|文案|稿子)?(?:做|用于|填入|带到|带入|制作|作为|放到)' . $field . '[。！!]?$/u', $text, $m)) {
            $body = trim((string)($last['copy'] ?? $last['detail'] ?? ''));
        } else {
            return null;
        }
        $kind = str_contains($m[1], '短剧') ? ($mobile ? 'story' : 'drama')
            : (preg_match('/数字人|口播/u', $m[1]) ? 'avatar' : 'article');
        if ($mobile && $kind === 'article') {
            return ['text' => '宣传稿选题请在电脑端填写。手机上可以先起草正文，保存到个人草稿。'];
        }
        $guides = new Guides($actor);
        if (!$guides->has($kind)) {
            return ['text' => '当前身份无法进入这项创作功能，请联系负责人。'];
        }
        [$name, $limit] = match ($kind) {
            'avatar' => ['数字人口播台词', $mobile ? 600 : 1800],
            'story' => ['短剧剧本', 12000],
            'drama' => ['短剧创作想法', 1000],
            'article' => ['宣传稿选题方向', 300],
        };
        if ($body === '' || mb_strlen($body) > $limit) {
            return ['text' => "请提供 1 至 {$limit} 字的{$name}，我会完整带入创作页。", 'example' => $m[1] . '：'];
        }
        return ['text' => '已整理' . $name, 'detail' => $body, 'topic' => $kind,
            'note' => '点击下方按钮，只填入文字。请在创作页检查设置和用量，再决定是否生成。',
            'links' => [Guides::link($kind, '填入' . $name) + ['source' => 'detail']],
            'suggestions' => ['教我' . $guides->guide($kind)['text']]];
    }

    public static function forWriting(Actor $actor, string $topic, string $copy): array
    {
        $length = mb_strlen($copy);
        $links = [];
        $mobile = (bool)$actor->mobile;
        $guides = new Guides($actor);
        if ($length > 0 && $length <= ($mobile ? 600 : 1800) && $guides->has('avatar')) {
            $links[] = Guides::link('avatar', '带入数字人口播') + ['source' => 'copy'];
        }
        $target = $mobile ? 'story' : 'drama';
        if ($length > 0 && $length <= ($mobile ? 12000 : 1000) && $guides->has($target)
            && ($mobile || in_array($topic, ['drama', 'clip', 'remix', 'editing'], true))) {
            $links[] = Guides::link($target, $mobile ? '带入短剧剧本' : '带入短剧想法') + ['source' => 'copy'];
        }
        return $links;
    }
}
