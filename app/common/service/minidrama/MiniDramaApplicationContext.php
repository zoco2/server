<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;

/** 一键成片智能创作和爆款剧情共用的应用文案。实际规格、素材数据、结构标识及计费均由程序提供。 */
final class MiniDramaApplicationContext
{
    public const SEGMENT = '按剧情走向挑选转场处自然分段，各段可以长短不一。每段时长须在所选视频模型支持的范围内，根据模型最长支持单条生成时长进行合理分段，各段时长之和须符合用户选择的总时长或区间。'
        . '在保证剧情完整性和转场自然的前提下，优先减少视频生成段数。单段视频内可以包含多个镜头、场景变化和剧情转折，无需因镜头切换或场景变化单独分段。';
    public const DEFAULT_BRIEF = '按本次创作指令，输出可直接拍摄的分镜剧本与运营建议。';
    private const LEGACY_BRIEF = '按爆款剧情「智能模式」创作，输出可直接拍摄的分镜剧本与运营建议。';
    public const DEFAULT_FLAG = '【使用默认创作需求】';
    public const OWNERSHIP = '默认属于本次所选门店';

    // 字段和占位符只在此声明。可选说明留空时，模型只收到原有资料。
    public static function fields(): array
    {
        $spec = '分段与规格';
        $user = '创作需求';
        $assets = '素材与选角';
        $prompts = '生图与音色';
        $items = [
            ['segment', $spec, '视频分段', '写入系统指令，按实际模型和片长选择转场。', self::SEGMENT],
            ['model', $spec, '视频模型与单段范围', '商家选择视频模型后传入，范围单位为秒。', '视频模型：{{视频模型}}，单段 {{单段范围}} 秒'],
            ['duration', $spec, '总时长', '用户选择的固定秒数或时长区间。', '总时长：{{总时长}} 秒'],
            ['ratio', $spec, '画面比例', '仅在指定画面比例时传入。', '画面比例：{{画面比例}}'],
            ['style', $spec, '画面风格', '仅在选择风格时传入。', '画面风格：{{画面风格}}'],
            ['fallback', $user, '默认创作需求', '商家未填写创作需求时使用。', self::DEFAULT_BRIEF],
            ['brief', $user, '创作需求模板', '保留手填内容。未填写时，变量使用上方默认需求。', "用户创作需求\n{{创作需求}}"],
            ['topics', $user, '选题与人物关系', '包含已选剧情类型、人设、关系、情节、受众和自定义选题。', '{{选题标签}}'],
            ['casting', $assets, '选角表', '有剧中角色与已有素材的对应关系时传入。', "选角表\n{{角色映射}}"],
            ['ownership', $assets, '商品与门店归属', '同时选择商品和门店时写入商品资料。', self::OWNERSHIP],
            ['product', $assets, '商品资料说明', '选择商品时附加。留空只传商品档案。', ''],
            ['store', $assets, '门店资料说明', '选择门店时附加。留空只传门店档案。', ''],
            ['roles', $assets, '人物资料说明', '选择角色时附加。留空保留人物档案和已有音色。', ''],
            ['images', $assets, '参考图片说明', '有图片时附加一次。留空仍传图片及其用途。', ''],
            ['image_label', $assets, '图片用途标签', '每张图片前的用途，如商品封面、门店门头、门店内景。', '{{图片用途}}'],
            ['role_image', $prompts, '人物生图提示词', '指导模型描述角色形象，应用于商家端的生图设定。', '人物生图提示词写清角色的外貌特征、年龄感、发型、体态、服装配色和辨识细节，保持与剧本和参考形象一致。'],
            ['scene_image', $prompts, '场景生图提示词', '指导模型描述分镜中的场景和已有实景。', '场景生图提示词写清地点、时段、空间布局、关键陈设、光线和氛围。已有实景照片的场景按照片描述。'],
            ['voice', $prompts, '音色提示词', '指导模型描述声音。音色字段长度与无台词标记由输出结构规范控制。', '音色提示词为每位有台词的角色单独写明声音年龄感、声线高低、音质、语速、咬字和说话习惯。优先沿用角色已有的音色设定，跨分镜保持一致，逐句情绪写在对白处。'],
        ];
        $fields = [];
        foreach ($items as [$key, $group, $label, $hint, $value]) {
            preg_match_all('/\{\{[^{}]+\}\}/u', $value, $tokens);
            $fields[$key] = [
                'key' => $key, 'group' => $group, 'label' => $label, 'hint' => $hint,
                'default' => $value, 'tokens' => $tokens[0], 'required' => $value !== '',
            ];
        }
        return $fields;
    }

    public static function defaults(): array
    {
        return array_column(self::fields(), 'default', 'key');
    }

    public static function encode(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function validate(string $input): string
    {
        $values = json_decode($input, true);
        $fields = self::fields();
        if (!is_array($values) || array_diff_key($values, $fields) || array_diff_key($fields, $values)) {
            throw new InvalidArgumentException('应用上下文字段不匹配，请刷新后再保存');
        }
        $clean = [];
        foreach ($fields as $key => $field) {
            $label = $field['label'];
            $value = $values[$key];
            if (!is_string($value) || ($field['required'] && !preg_match('/\S/u', $value))) {
                throw new InvalidArgumentException("请填写「{$label}」");
            }
            $value = trim($value);
            $rest = str_replace($field['tokens'], '', $value, $count);
            if ($count !== count($field['tokens']) || str_contains($rest, '{{') || str_contains($rest, '}}')
                || array_filter($field['tokens'], static fn($token) => substr_count($value, $token) !== 1)) {
                throw new InvalidArgumentException("请完整保留「{$label}」的变量，每个变量使用一次");
            }
            if (preg_match('/【(?:视频分段|生图设定|设定结束|运营建议|建议结束)】/u', $value)) {
                throw new InvalidArgumentException("「{$label}」不能重复插入固定结构标记");
            }
            $clean[$key] = $value;
        }
        return self::encode($clean);
    }

    public static function current(): array
    {
        $row = MiniDramaPlotModelPrompts::current(MiniDramaPlotModelPrompts::TARGET_CONTEXT);
        return json_decode($row['prompt'], true, 512, JSON_THROW_ON_ERROR) + self::defaults();
    }

    /** 只替换工作台结构化参数。用户正文始终作为完整变量插入，不解析其中的模板语法。 */
    private static function formatPlan(string $plan, array $templates): string
    {
        $out = [];
        $topics = [];
        $cast = [];
        $castOffset = null;
        foreach (explode("\n", $plan) as $line) {
            if (preg_match('/^(剧情类型|人设标签|核心关系|情节设计|观感偏好|使用场景|商品呈现|目标受众|自定义选题)：/u', $line)) {
                $topics[] = $line;
            } elseif (preg_match('/^视频模型：(.+)，单段 (\d+–\d+) 秒$/u', $line, $parts)) {
                $out[] = strtr($templates['model'], ['{{视频模型}}' => $parts[1], '{{单段范围}}' => $parts[2]]);
            } elseif (preg_match('/^总时长：(\d+(?:–\d+)?) 秒$/u', $line, $parts)) {
                $out[] = str_replace('{{总时长}}', $parts[1], $templates['duration']);
            } elseif (preg_match('/^画面(比例|风格)：(.+)$/u', $line, $parts)) {
                $out[] = str_replace('{{画面'.$parts[1].'}}', $parts[2], $templates[$parts[1] === '比例' ? 'ratio' : 'style']);
            } elseif ($line === '选角表') {
                $castOffset = count($out);
            } elseif (str_starts_with($line, '剧中角色「')) {
                $cast[] = $line;
            } elseif ($line !== '') {
                $out[] = $line;
            }
        }
        if ($cast) {
            $table = str_replace('{{角色映射}}', implode("\n", $cast), $templates['casting']);
            array_splice($out, $castOffset ?? count($out), 0, [$table]);
        }
        if ($topics) {
            array_unshift($out, str_replace('{{选题标签}}', implode("\n", $topics), $templates['topics']));
        }
        return implode("\n", $out);
    }

    public static function apply(array $context, array $templates, bool $images = false): array
    {
        $parts = explode("\n用户创作需求\n", $context['故事灵感'], 2);
        if (count($parts) === 2) {
            [$plan, $brief] = $parts;
            $plan = rtrim($plan);
            if (str_ends_with($plan, self::DEFAULT_FLAG)) {
                $plan = rtrim(substr($plan, 0, -strlen(self::DEFAULT_FLAG)));
                if (in_array($brief, [self::DEFAULT_BRIEF, self::LEGACY_BRIEF], true)) {
                    $brief = $templates['fallback'];
                }
            }
            $context['故事灵感'] = self::formatPlan($plan, $templates) . "\n\n"
                . str_replace('{{创作需求}}', $brief, $templates['brief']);
        }
        $product = !empty($context['商品']);
        $store = !empty($context['门店']);
        if ($product && $store) {
            $context['商品']['归属'] = $templates['ownership'];
        }
        foreach (['product' => $product, 'store' => $store, 'roles' => !empty($context['人物']), 'images' => $images] as $key => $enabled) {
            if ($enabled && $templates[$key] !== '') {
                $context['素材说明'][] = $templates[$key];
            }
        }
        return $context;
    }
}
