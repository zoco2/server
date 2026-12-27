<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\Problem;
use app\common\service\DefaultWorkGroup;
use think\facade\Db;

/** 同一活动的四类分组、营销文案与话题共同预览和提交，不引入额外的资产存储。 */
final class Campaign
{
    public const SAMPLE = "准备活动资料：春茶上新\n文案：新茶到店，周末来尝一杯春天的味道。\n话题：#春茶上新 #周末探店";

    public static function prepare(Actor $actor, string $text): ?array
    {
        if ($actor->mobile || !preg_match('/^(?:(?:请|帮我|我想|我要)\s*)*(?:准备|新建|创建|整理|保存)?(?:一套)?活动资料\s*[：:]?\s*(.*)$/us', $text, $match)) {
            return null;
        }
        $parsed = preg_match('/^([^\r\n，,；;]+?)\s*[，,；;\r\n]\s*(?:文案|正文)\s*[：:]\s*(.+?)\s*[，,；;\r\n]\s*(?:话题|标签)\s*[：:]\s*(.+)$/us', $match[1], $m);
        if (!$parsed) {
            return ['text' => '请写明活动名称、文案和话题，分三行发送。', 'example' => self::SAMPLE];
        }
        $name = trim(preg_replace('/^[“「"]|[”」"]$/u', '', trim($m[1])));
        $body = trim($m[2]);
        Problem::need($name !== '' && $name !== DefaultWorkGroup::NAME && mb_strlen($name) <= 100,
            '请给出 1 至 100 字的活动名称，不能使用默认分组', 'text');
        Problem::need($body !== '', '请填写本次活动文案', 'text');
        $topics = array_values(array_unique(preg_split('/[、，,；;#＃\s]+/u', $m[3], -1, PREG_SPLIT_NO_EMPTY)));
        Problem::need(count($topics) > 0 && count($topics) <= 10, '请提供 1 至 10 个话题，用 # 分隔', 'text');
        foreach ($topics as $topic) {
            Problem::need(mb_strlen($topic) <= 100, '每个话题最多 100 字', 'text');
        }
        $existing = self::groups($actor, $name);
        $missing = array_diff_key(Operations::GROUPS, $existing);
        $rows = [];
        if ($missing) {
            $rows[] = '新建 · ' . implode('、', $missing);
        }
        if ($existing) {
            $rows[] = '沿用同名分组 · ' . implode('、', array_intersect_key(Operations::GROUPS, $existing));
        }
        $rows[] = '保存 1 条文案 · ' . $name;
        $rows[] = '添加 ' . count($topics) . ' 个话题 · #' . implode(' #', $topics);
        return [
            'text' => '准备「' . $name . '」活动资料', 'detail' => $body, 'rows' => $rows, 'topic' => 'works',
            'note' => '文案和话题会分别存入对应活动组。沿用已有分组设置，不生成图片或视频，也不对外发布。',
            'confirm' => '确认保存活动资料',
            '_plan' => ['kind' => 'campaign', 'name' => $name, 'types' => array_keys($missing),
                'existing' => $existing, 'body' => $body, 'topics' => $topics],
        ];
    }

    public static function groups(Actor $actor, string $name, bool $lock = false): array
    {
        $groups = Db::name('work_group')->where($actor->owner + ['name' => $name])
            ->whereNull('delete_time')->order('id')->field('id,type')->lock($lock)->select()->toArray();
        $map = [];
        foreach ($groups as $group) {
            $type = $group['type'];
            Problem::need(isset(Operations::GROUPS[$type]) && !isset($map[$type]),
                '找到多个同名分组，请先在成片库核对名称', '', 409);
            $map[$type] = (int)$group['id'];
        }
        return $map;
    }
}
