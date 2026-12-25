<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

require_once __DIR__ . '/MiniDramaSmartReview.php';

use InvalidArgumentException;
use RuntimeException;

/** 平台只试写一版剧本，不读取租户资料或创建用户项目。 */
final class MiniDramaPlotTrialScript
{
    public const DURATIONS = [5, 10, 15, 30, 45, 60, 90];

    /** null 选用后台智能创作指令，传入分析结果时只换创作指令。 */
    public static function generate(?array $skill, string $brief, int $seconds, string $ratio, array $materials = []): array
    {
        $brief = trim($brief);
        if (!preg_match('/\S/u', $brief) || mb_strlen($brief) > 1000) {
            throw new InvalidArgumentException('请填写 1 至 1000 字的试写需求');
        }
        if (!in_array($seconds, self::DURATIONS, true) || !in_array($ratio, ['9:16', '16:9'], true)) {
            throw new InvalidArgumentException('请选择支持的试写时长和画面比例');
        }
        if (!class_exists(MiniDramaPlotModelPrompts::class, false) && is_file(__DIR__ . '/MiniDramaPlotModelPrompts.php')) {
            require_once __DIR__ . '/MiniDramaPlotModelPrompts.php';
        }
        $context = MiniDramaSmartReview::prepare(self::context($brief, $materials));
        $context['故事灵感'] = "画面比例：{$ratio}\n总时长：{$seconds} 秒\n\n用户创作需求\n" . $context['故事灵感'];
        $templates = MiniDramaApplicationContext::current();
        $context = MiniDramaApplicationContext::apply($context, $templates);
        $system = MiniDramaScriptGeneration::plotSystem($skill, true, $templates);
        $userJson = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $receipt = MiniDramaScriptGeneration::chatClient()->completeMessages(MiniDramaScriptGeneration::MODEL, [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $userJson],
        ], MiniDramaScriptGeneration::MAX_OUTPUT_TOKENS, false, MiniDramaScriptGeneration::chatOptions());
        $result = $receipt['result'] ?? [];
        if (($receipt['status'] ?? '') === 'failed' && is_string($result['error_code'] ?? null)) {
            $hint = MiniDramaScriptGeneration::modelErrorMessage($result['error_code']);
            if ($hint !== null) {
                throw new MiniDramaSmartReviewException($hint);
            }
        }
        if (($receipt['status'] ?? '') !== 'success' || !is_string($result['reply'] ?? null) || trim($result['reply']) === '') {
            throw new RuntimeException('模型未能返回试写分镜，请检查 Model Hub 服务');
        }
        [$cleanReply, $operationAdvice] = MiniDramaPlotModelPrompts::extractOperationAdvice($result['reply']);
        $issue = MiniDramaSmartReview::outputIssue($result['reply'], $cleanReply, $userJson);
        if ($issue !== '') {
            throw new MiniDramaSmartReviewException($issue === 'smart_facts_unverified'
                ? '请核实商品、门店和图片资料是否一致，检查售价、使用条件与效果承诺。'
                : '试写未返回完整分镜，请检查主题和分镜要求。');
        }
        $parsed = self::parse($cleanReply, $seconds, ($result['finish_reason'] ?? 'stop') !== 'stop');
        $parsed['operation_advice'] = $operationAdvice;
        $parsed['model_input'] = [
            'model' => MiniDramaScriptGeneration::MODEL,
            'provider' => MiniDramaScriptGeneration::PROVIDER,
            'reasoning_effort' => MiniDramaScriptGeneration::REASONING_EFFORT,
            'system' => $system,
            'user' => $context,
        ];
        return $parsed;
    }

    /** 只使用提交时保存的文字资料，不向模型传递库内编号、媒体地址或其他管理字段。 */
    private static function context(string $instructions, array $materials): array
    {
        $fields = array_flip(['name', 'description', 'note']);
        $context = [
            '故事灵感' => $instructions,
            '人物' => array_map(static fn(array $role) => array_intersect_key($role, $fields), $materials['roles'] ?? []),
            '商品' => null,
            '参考图片' => [],
        ];
        if (isset($materials['product'])) {
            $productFields = $fields + array_flip(['brand', 'specification', 'selling_points', 'demo_action']);
            $context['商品'] = array_intersect_key($materials['product'], $productFields);
        }
        if (isset($materials['store'])) {
            $context['门店'] = array_intersect_key($materials['store'], array_flip(['name', 'description']));
        }
        return $context;
    }

    private static function parse(string $reply, int $total, bool $incomplete): array
    {
        $checks = $incomplete ? ['模型输出可能不完整，请核对剧本结尾。'] : [];
        $script = str_replace(["\r\n", "\r", '**'], ["\n", "\n", ''], trim($reply));
        $script = preg_replace('/^\h*(?:\x60{3}.*|#{1,6}\h*)/mu', '', $script);
        $script = trim(preg_replace('/^\h*[【\[]?(?:抖音)?运营(?:落地)?建议[】\]]?.*?(?:[【\[]?(?:运营)?建议结束[】\]]?|\z)/msu', '', $script));
        $script = trim(preg_replace('/^\h*[【\[]?生图设定[】\]]?.*?(?:[【\[]?(?:生图)?设定结束[】\]]?|\z)/msu', '', $script));
        $text = $script;
        $title = '试写剧本';
        if (preg_match('/\A(?:剧本名称|剧本名|剧名|片名|标题)\h*[：:]\h*(.+)|\A《([^》\n]+)》\h*$/mu', $script, $match)) {
            $title = trim($match[2] ?? $match[1]);
            $text = trim(substr($script, strlen($match[0])));
        }
        if ($text === '' || !preg_match('/[\p{L}\p{N}]/u', $text)) {
            throw new RuntimeException('模型没有返回剧本正文，请重试');
        }
        // 兼容「分镜 1（15秒）：标题」、【镜头一】及省略时长的草稿。
        $heading = '/^\h*[-【「\[]?\h*(?:分镜|镜头)\h*[\d一二三四五六七八九十百]+(?=[\h：:（(｜|】」\]、.-]|$)\h*[】」\]]?\h*(.*)$/mu';
        preg_match_all($heading, $text, $matches, PREG_OFFSET_CAPTURE);
        $shots = [];
        foreach ($matches[0] as $index => [$line, $offset]) {
            $start = $offset + strlen($line);
            $end = $matches[0][$index + 1][1] ?? strlen($text);
            $body = trim(substr($text, $start, $end - $start));
            if ($body === '') {
                continue;
            }
            $label = $matches[1][$index][0];
            $number = $index + 1;
            if (preg_match('/^[\h（(：:｜|]*(?:(\d+)\h*[-–至]\h*)?([1-9]\d{0,2})\h*(?:秒|s)[）)]?/iu', $label, $time)
                && (int)$time[2] > (int)$time[1]) {
                $seconds = (int)$time[2] - (int)$time[1];
                $label = substr($label, strlen($time[0]));
            } elseif (count($matches[0]) === 1) {
                $seconds = $total;
                $checks[] = "分镜 {$number} 未标明时长，暂按计划的 {$seconds} 秒显示。";
            } else {
                break;
            }
            $label = preg_replace('/^[\h：:｜|】」\]、.-]+|[】」\]]+$/u', '', trim($label));
            $shots[] = ['title' => $label ?: "分镜 {$number}", 'seconds' => $seconds, 'text' => $body];
        }
        if (!$shots || count($shots) !== count($matches[0])) {
            $checks[] = '未完整识别分镜和时长，已按整篇原稿显示，时长采用试写计划。';
            $shots = [['title' => $title, 'seconds' => $total, 'text' => $text]];
        } elseif (array_sum(array_column($shots, 'seconds')) !== $total) {
            $checks[] = '分镜总时长与试写要求不一致，已保留原稿。';
        }
        return compact('title', 'script', 'shots', 'checks');
    }
}
