<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\minidrama\{
    MiniDramaPlotSkills,
    MiniDramaSmartReview,
    MiniDramaSmartReviewException,
    MiniDramaPlotModelPrompts,
    MiniDramaApplicationContext,
};
use app\common\service\minidrama\MiniDramaScriptGeneration as Script;
use app\common\service\model_hub\ModelHubRuntimeService as Runtime;
use app\common\model\ai\ModelHubCall;

/** 使用短剧带货当前的创作规则、剧情预设、风控、模型与预占费率。素材编号只取已授权的移动端文件。 */
final class DramaScript
{
    private static function skill(Scope $s, array $d): ?array
    {
        if (!$d['plot']) {
            return null;
        }
        try {
            return MiniDramaPlotSkills::findEnabled($d['plot'], $s->tenant, $s->role === 'brand' ? $s->user : 0);
        } catch (\Throwable) {
            throw new Problem('所选剧情已不可用，请重新选择');
        }
    }

    private static function context(array $d, array $durations): array
    {
        $plan = ['总时长：' . $d['seconds'] . ' 秒', '画面比例：' . $d['ratio'], '画面风格：' . $d['tone']];
        if ($d['topics']) {
            $plan[] = '自定义选题：' . implode('、', $d['topics']);
        }
        if ($durations) {
            $plan[] =
                '分镜数为 ' .
                count($durations) .
                '，每段时长依次为 ' .
                implode('、', $durations) .
                ' 秒。每段画面和台词须在对应时长内完成。';
        }
        $text =
            implode("\n", array_filter([$d['brief'], DramaPlan::written($d)])) ?:
            '围绕所选资料创作一条自然、有情节的短剧。';
        $context = [
            '故事灵感' => implode("\n", $plan) . "\n用户创作需求\n" . $text,
            '人物' => [],
            '参考图片' => [],
            '商品' =>
                $d['subject'] !== '' || $d['selling'] !== ''
                    ? ['name' => $d['subject'], '卖点' => $d['selling']]
                    : [],
            '门店' =>
                $d['storeName'] !== '' || $d['location'] !== ''
                    ? ['name' => $d['storeName'], '场景' => $d['location']]
                    : [],
        ];
        foreach ($d['clips'] as $i => $c) {
            $image = ['name' => $c['name'], '引用' => '图片' . ($i + 1), '说明' => $c['detail']];
            if ($c['use'] === 'role') {
                $context['人物'][] = $image;
            } else {
                $context['参考图片'][] = $image + ['用途' => DramaPlan::USES[$c['use']]];
            }
            if ($c['use'] === 'product' && !$context['商品']) {
                $context['商品'] = $image;
            }
            if ($c['use'] === 'store' && !$context['门店']) {
                $context['门店'] = $image;
            }
        }
        try {
            return MiniDramaSmartReview::prepare($context);
        } catch (MiniDramaSmartReviewException $e) {
            throw new Problem($e->getMessage());
        }
    }

    public static function price(Scope $s, array $row, array $d, array $durations): array
    {
        Problem::allow($s->ai);
        Problem::need(
            trim((string) env('model_hub.api_key', '')) && trim((string) env('model_hub.base_url', '')),
            '剧本模型暂未配置，可先编写剧本或制作样片',
        );
        $skill = self::skill($s, $d);
        self::context($d, $durations);
        MovieHub::links($row, $d, false);
        $r = Script::runtimeRequest(Script::MODEL, []);
        $quote = Runtime::reservationQuote('chat', $r['model'], $r['estimated_units']);
        return [
            'reserved' => $quote['reserved_points'],
            'digest' => hash('sha256', json_encode([$r, Script::plotSystem($skill), $quote], JSON_THROW_ON_ERROR)),
        ];
    }

    public static function key(array $row): string
    {
        return 'mobile-drama-script:' . $row['id'] . ':' . $row['revision'];
    }

    public static function call(
        Scope $s,
        array $row,
        array $d,
        array $step,
        array $durations,
        callable $remember,
    ): ModelHubCall {
        $key = self::key($row);
        $old = Runtime::findReceiptForUser($s->user, $key, 'chat');
        if ($old) {
            return $old;
        }
        $price = self::price($s, $row, $d, $durations);
        Problem::need(hash_equals($step['digest'], $price['digest']), '剧情或剧本报价有变化，请重新确认');
        $templates = MiniDramaApplicationContext::current();
        $system = Script::plotSystem(self::skill($s, $d), false, $templates);
        $context = MiniDramaApplicationContext::apply(self::context($d, $durations), $templates, !!$d['clips']);
        $request = Script::runtimeRequest(Script::MODEL, [
            'movie' => $row['id'],
            'actor' => $s->memberId,
            'revision' => $row['revision'],
            'draft' => $d,
            'durations' => $durations,
        ]);
        $client = Script::chatClient();
        [$urls] = MovieHub::links($row, $d, true);
        $content = [
            ['type' => 'text', 'text' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        ];
        $labels = DramaPlan::cast($d);
        foreach ($urls as $i => $url) {
            $content[] = ['type' => 'text', 'text' => $labels[$i]];
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
        }
        return Runtime::runForUser($s->user, $key, $request, function ($capability, $model) use (
            $s,
            $key,
            $client,
            $system,
            $content,
            $remember,
        ) {
            $receipt = Runtime::findReceiptForUser($s->user, $key, 'chat');
            $remember((int) $receipt['id']);
            return $client->completeMessages(
                $model,
                [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $content]],
                Script::MAX_OUTPUT_TOKENS,
                true,
                Script::chatOptions(),
            );
        });
    }

    public static function read(ModelHubCall $call, array $d): array
    {
        $result = (array) $call['result'];
        $raw = trim((string) ($result['reply'] ?? ''));
        Problem::need(
            $raw !== '' && ($result['finish_reason'] ?? '') !== 'length',
            '起草结果不完整，已停止后续视频生成',
        );
        [$body, $advice] = MiniDramaPlotModelPrompts::extractOperationAdvice($raw);
        $source = implode("\n", [
            $d['brief'],
            $d['subject'],
            $d['selling'],
            $d['storeName'],
            $d['location'],
            DramaPlan::written($d),
            ...DramaPlan::cast($d),
        ]);
        $issue = MiniDramaSmartReview::outputIssue($raw, $body, $source);
        Problem::need(
            !$issue,
            $issue === 'smart_facts_unverified'
                ? '剧本包含未核实的价格，已停止生成视频'
                : '剧本缺少有效分镜，已停止生成视频',
        );
        Problem::need(mb_strlen(trim($body)) <= 12000, '剧本超过 12000 字，已停止生成视频，请缩短创意或时长');
        return ['script' => trim($body), 'advice' => mb_substr($advice, 0, 1600)];
    }

    /** 保留完整分镜。自由文本优先在句末分段，避免逐段重复整份剧本。 */
    public static function chapter(string $body, int $index, int $total): string
    {
        $body = trim(explode('【生图设定】', $body, 2)[0]);
        if ($total === 1) {
            return $body;
        }
        $parts = preg_split(
            '/(?=^\h*[#*【\[]*\h*(?:分镜|镜头)\h*[0-9一二三四五六七八九十]+)/mu',
            $body,
            -1,
            PREG_SPLIT_NO_EMPTY,
        );
        $context = '';
        if (count($parts) > 1 && !preg_match('/(?:分镜|镜头)\h*[0-9一二三四五六七八九十]/u', $parts[0])) {
            $context = array_shift($parts);
        }
        if (count($parts) < $total) {
            $parts = preg_split('/(?<=[。！？；\n])/u', implode("\n", $parts), -1, PREG_SPLIT_NO_EMPTY);
        }
        $parts = array_values(array_filter(array_map('trim', $parts), 'strlen'));
        $context = trim($context) !== '' ? '全片设定：' . trim($context) . "\n" : '';
        $a = (int) ceil((count($parts) * $index) / $total);
        $end = (int) ceil((count($parts) * ($index + 1)) / $total);
        $cue = $index === 0 ? '建立情境' : ($index === $total - 1 ? '承接上段并收尾' : '延续情节，推动发展');
        $line = implode("\n", array_slice($parts, $a, $end - $a));
        if ($line === '') {
            $line =
                '延续上一段画面的动作、光线与情绪，拍摄自然的无对白镜头，不重复讲述。上一段背景：' .
                ($parts[$a - 1] ?? '');
        }
        return $context . '全片第' . ($index + 1) . '/' . $total . '段，' . $cue . '。' . $line;
    }
}
