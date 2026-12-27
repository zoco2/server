<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

/** 常见卡点优先给出能现场核对的步骤。无法从当前权限核实的原因不作判断。 */
final class Troubleshooting
{
    public static function answer(Actor $actor, Guides $guides, string $text, string $context): ?array
    {
        if (mb_strlen($text) > 140 || preg_match('/[：:\n]|^(?:不要|取消|撤销|不用|别|保存|新增|提交|创建|新建|暂停|填写|写一|更新|添加|派任务|请帮我写|帮我写)/u', $text)) {
            return null;
        }
        $mobile = (bool)$actor->mobile;
        if (preg_match('/(?:为什么|怎么|已经|又|重复|多|乱|会不会|有没有).{0,10}(?:扣费|扣了|预占|扣算力|扣款)|(?:算力|费用|扣费|预占).{0,10}(?:没退|不对|多了|退回|扣了|冻结|重复|对不上|去哪)/u', $text)) {
            $title = '先核对原来的记录，避免重复提交';
            $rows = ['在助手「待处理」中打开原对话。仍在等待结算时点「核对结果」，只会读取原单。',
                '对照确认前的预占和完成后的实际消耗。其他业务的费用请在对应任务记录和算力明细核对。',
                '如果显示待核实，请保留调用编号和提交时间，交给管理员核对。不要发送密码或验证码。'];
            $target = $mobile ? 'me' : 'billing';
        } elseif (preg_match('/(?:任务|派单).{0,12}(?:没收到|找不到|没看到|不显示|没有了|看不到|不见|在哪儿找)|(?:没收到|收不到|找不到|看不到|没看到|没有).{0,7}(?:派单|员工任务|经营任务|任务)/u', $text)) {
            $title = '核对任务的接收人和筛选条件';
            $rows = $mobile ? ['核对「我的」里的身份和所在门店，确认任务派给本人或所在门店。',
                '在任务列表清除日期和搜索条件，再按任务标题查找。已提交的任务需要切换筛选查看。',
                '仍然找不到时，请派单人确认是否已创建、撤回，或仍待门店分派。']
                : ['先区分手机经营任务、员工发稿任务和定时计划。三类任务的记录分开。',
                    '手机经营任务可以告诉我品牌和任务标题。接收人还要核对账号、门店和日期筛选。'];
            $target = $mobile ? 'tasks' : ($context === 'plans' ? 'plans' : 'publish');
        } elseif (preg_match('/(?:素材|上传|文件|图片|照片).{0,12}(?:传不上|上传不了|失败|报错|太大|没反应|卡住)|(?:传不上|无法上传|上传不了).{0,7}(?:照片|图片|视频|文件|素材)/u', $text)) {
            $title = '先检查文件和上传入口';
            $rows = ['核对当前入口要求的文件类型、大小和数量。只改文件扩展名不能转换格式。',
                '先用一份符合要求的小文件试传。手机上还要核对照片或文件访问权限。',
                '网络恢复后先查列表，确认没有成功记录再重试。若仍失败，请保留页面提示和文件信息。'];
            $target = $mobile ? 'library' : 'materials';
        } elseif (preg_match('/(?:生成|出片|视频|成片|稿件|诊断|投稿|数字人|短剧).{0,16}(?:卡住|转圈|报错|失败|中断|没结果|没出来|没生成|没反应|一直|不动|找不到|没有结果)|(?:找不到|没找到|卡在).{0,7}(?:生成的|作品|成片|生成中)/u', $text)) {
            $title = '先找生成记录，再判断是否需要重试';
            $rows = ['核对账号和提交时间，查看原任务的状态和失败提示。',
                '如果仍在处理，先刷新原记录。若记录明确失败，按提示检查输入内容、素材和可用算力。',
                '若已扣费但没有结果，保留编号与时间，先请管理员核对，避免重复发起。'];
            $target = $mobile ? 'movies' : match (true) {
                (bool)preg_match('/稿件|宣传稿|文章/u', $text) => 'articles',
                (bool)preg_match('/短剧/u', $text) => 'dramaRecords',
                (bool)preg_match('/诊断/u', $text) => 'geoRecords',
                (bool)preg_match('/投稿/u', $text) => 'orders',
                default => self::recordPage($context),
            };
        } elseif (preg_match('/(?:按钮|下一步|确定|提交|保存|生成).{0,6}(?:灰色|是灰的|灰了|不能点|点不了|点不动|没反应)|(?:没权限|没有权限|提示无权|权限不足|没有这个入口|看不到入口)/u', $text)) {
            $title = '确认当前身份和未满足的条件';
            $rows = ['查看按钮附近和各字段下方的提示，检查必填项、选中内容以及是否仍在上传或生成。',
                $mobile ? '核对当前门店和身份。员工不能替店长验收或分派任务。' : '核对登录的商家账号和品牌归属，涉及费用时再检查可用算力。',
                '页面提示无权访问时，请负责人核实分配范围。不要共享登录信息。'];
            $target = $context ?: ($mobile ? 'me' : 'home');
        } else {
            return null;
        }
        $answer = ['text' => $title, 'rows' => $rows, 'canAskModel' => Writing::available($actor)];
        if ($guides->has($target)) {
            $guide = $guides->guide($target);
            $answer += ['topic' => $target, 'links' => $guide['links'], 'suggestions' => ['教我' . $guide['text']]];
        }
        if (!$mobile && StoreTasks::enabled() && str_contains($title, '任务的接收人')) {
            $answer['suggestions'][] = '查看手机经营任务';
        }
        return $answer;
    }

    private static function recordPage(string $context): string
    {
        return match ($context) {
            'drama', 'dramaRecords' => 'dramaRecords',
            'geo', 'geoRecords' => 'geoRecords',
            'orders', 'media' => 'orders',
            'article', 'articles' => 'articles',
            'avatar', 'clip', 'editing', 'remix' => $context,
            default => 'works',
        };
    }
}
