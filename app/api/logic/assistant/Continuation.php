<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

/**
 * 从同一会话服务端保存的追问恢复一个缺失项。拼出的要求要从头解析和校验，
 * 不能把用户的补充当成授权，或者从模型正文里提取动作。
 */
final class Continuation
{
    public static function expand(string $text, array $prior): string
    {
        $slot = $prior['_slot'] ?? [];
        if (!$slot || ($prior['createdAt'] ?? 0) <= time() - 900) {
            return $text;
        }
        $revision = (bool)preg_match('/^(?:请|帮我)?(?:把)?(?:名字|名称|内容|正文|标题)?(?:修改为|换成|改成|改为|重命名为)\s*[：:]?\s*(.+)$/us', $text, $parts);
        if ($prior['state'] === 'pending' && !$revision) {
            return $text;
        }
        if (!$revision && preg_match('/^(?:你好|你会|我想|帮助|使用帮助|算力|指南|任务列表|我有|我的|我还|看一下|取消|撤销|确认|同意|继续|下一步|上一步|不要|不用|不想|好的|收到|没问题|算了|可以了|别|停止|返回|这里|这个页面|当前|带我|教我|请问|为什么|怎么|如何|在哪|哪里|能否|提供|检查|查询|查一下|查看|打开|进入|执行|暂停|创建|新建|新增|保存|更新|写一|派任务|添加|补充|预览|删除|发布|投稿|改写|生成|给我写|帮我|请帮我)|[？?]$/u', $text)) {
            return $text;
        }
        // 点选手机示例会提交一整句。显式任务编号或创作指令优先，不能把指令拼进上一条回执。
        if (!$revision && ($slot['type'] ?? '') === 'body'
            && (str_starts_with($text, $slot['prefix'] ?? '') ||
                preg_match('/^(?:(?:请|帮我|请帮我|我要|我想)*(?:提交|填写|交|补交)(?:一个|一份)?(?:任务)?(?:文字)?回执|(?:给|为)(?:任务)?(?:[「“"]|[#＃])|数字人口播[：:]|短剧剧本[：:]|今天有哪些任务|今日任务|第一次用|新品怎么推广|给.+派任务)/u', $text))) {
            return $text;
        }
        $value = trim($revision ? $parts[1] : $text);
        if ($value === '' || in_array($value, ['好', '行', '是', '是的', 'OK', 'ok', '可以', '确定', '不用了', '谢谢'], true)) {
            return $text;
        }
        switch ($slot['type']) {
            case 'choice':
                if (!in_array($value, $slot['choices'], true)) {
                    return $text;
                }
                break;
            case 'recipient':
                $who = preg_replace('/^(?:给|安排给|让|交给|指派给)/u', '', $value);
                $match = preg_split('/[，,：\n]|(?=今天|今日|明天|明日|后天|\d{4}-\d{1,2}-)/u', $who, 2);
                $name = trim($match[0]);
                if ($name === '' || mb_strlen($name) > 60 || preg_match('/派.*任务|安排|布置/u', $name)) {
                    return $text;
                }
                $value = $name . '派任务，' . (trim($match[1] ?? '') ?: $slot['tail']);
                break;
            case 'requirements':
                if (preg_match('/派.*任务|给.+(?:安排|布置)|^让/u', $value)) {
                    return $text;
                }
                if (!preg_match('/今天|今日|明天|明日|后天|\d{4}-\d{1,2}-/u', $value) && $slot['due']) {
                    $value = $slot['due'] . '前：' . $value;
                } elseif ($slot['brief'] && preg_match('/(?:[时点](?:半|\d+分)?|[:：]\d{2})\s*(?:前|之前)?[。！!]?\s*$/u', $value)) {
                    $value .= '：' . $slot['brief'];
                }
                break;
            case 'name':
                if (mb_strlen($value) > 128 || preg_match('/派任务|执行任务|创建|新建|删除|保存|发布|投稿/u', $value)) {
                    return $text;
                }
                break;
            case 'body':
                break;
            default:
                return $text;
        }
        return ($slot['prefix'] ?? '') . $value . ($slot['suffix'] ?? '');
    }
}
