<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

/** “填入”只修改输入框。它与用户直接键入相同，不能授权任何业务操作。 */
final class QuickActions
{
    public static function menu(Actor $actor, bool $ai): array
    {
        $mobile = $actor->mobile;
        $write = Availability::flag('writes_enabled');
        $items = [];
        $add = static function (string $title, string $prompt) use (&$items) {
            $items[] = compact('title', 'prompt');
        };
        $add('新手入门', '我是新手，应该从哪里开始');
        $add('推广门店与新品', '如何推广门店');
        if (!$mobile) {
            $add('从品牌诊断到投稿', '如何从诊断到投稿');
        }
        if ($mobile) {
            $add('查待处理任务', '我有哪些待处理任务');
            if ($mobile->role !== 'employee') {
                $add('查待验收任务', '查看待验收任务');
                if ($write) {
                    $add('派经营任务', '帮我派任务');
                }
            }
            $add('查作品进度', '我的作品进度');
            $add('查个人草稿', '查看我的草稿');
            if ($write) {
                $add('提交文字回执', '提交回执');
                $add('保存个人草稿', '保存草稿：');
            }
        } else {
            $add('检查品牌资料', '检查 GEO 诊断资料');
            $add('查算力余额', '我的可用算力还有多少');
            $add('查投稿进度', '查看最近的投稿记录');
            $add('查诊断进度', '查看最近的 GEO 诊断记录');
            $add('检查员工发稿准备', '检查员工发稿准备情况');
            if (StoreTasks::enabled()) {
                $add('查经营任务', '查看手机经营任务');
                if ($write) {
                    $add('派任务给手机端', '帮我派经营任务');
                }
            }
            if ($write) {
                $add('准备整套活动资料', Campaign::SAMPLE);
                $add('创建活动分组', '为「春季上新」创建活动分组');
                $add('创建成片组', '创建成片组「春季上新」，每条最多使用 3 次');
                $add('新建素材夹', '新建图片素材夹「新品照片」');
                $add('保存文案', '保存文案：');
                $add('添加话题', '添加话题：');
                $add('暂停计划任务', '暂停计划「计划名称」');
            }
        }
        if (!$mobile || $mobile->role === 'brand') {
            $add('查门店与员工', '我有几家门店');
            if ($write) {
                $add('补充品牌资料', '补充企业介绍：');
            }
        }
        $add('带入数字人口播', '数字人口播：');
        $add($mobile ? '填写短剧剧本' : '填写短剧想法', $mobile ? '短剧剧本：' : '短剧想法：');
        if (!$mobile) {
            $add('填写宣传稿选题', '宣传稿选题：');
        }
        if ($ai) {
            $add('写营销文案', '帮我写一段门店活动的朋友圈文案，活动是');
            $add('起草口播脚本', '帮我写一条 30 秒的口播脚本，产品卖点是');
            $add('复查文案', '合规复查：');
        }
        return $items;
    }
}
