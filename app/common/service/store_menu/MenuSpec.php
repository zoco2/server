<?php
declare(strict_types=1);

namespace app\common\service\store_menu;

use app\api\logic\mobile_ops\Problem;

/** 门店名称从授权门店读取。金额全程以十进制文本保存，不依赖模型辨认或生成数字。 */
final class MenuSpec
{
    public const MODEL = 'gpt-image-2.6';
    public const PROVIDER = 'power_market';
    public const STYLES = [
        'fresh' => ['清新自然', '柔和日光，清爽的松绿和浅米色，自然材质，克制的植物点缀'],
        'warm' => ['温暖质感', '暖阳和低饱和陶土色，柔和侧光，温润的原木或细腻布纹'],
        'ink' => ['简约高级', '深石墨色和浅金色，高级画册的静物摄影，干净的轮廓光'],
        'festive' => ['节日上新', '朱红色和米金色，节日橱窗布置，少量丝带，明快而精致'],
    ];
    public const SHAPES = ['3:4' => [1440, 1920], '1:1' => [1600, 1600]];
    public const MAX_ITEMS = 12;

    public static function draft(array $value): array
    {
        $style = $value['style'] ?? '';
        $size = $value['size'] ?? '';
        Problem::need(is_string($style) && isset(self::STYLES[$style]), '请选择设计风格', 'style');
        Problem::need(is_string($size) && isset(self::SHAPES[$size]), '请选择图片比例', 'size');
        $rows = $value['items'] ?? null;
        Problem::need(is_array($rows) && array_is_list($rows) && count($rows) >= 1 && count($rows) <= self::MAX_ITEMS,
            '请添加 1 至 12 个报价项目', 'items');
        $items = [];
        foreach ($rows as $index => $row) {
            $line = '第 ' . ($index + 1) . ' 项';
            Problem::need(is_array($row), '请检查' . $line, 'items');
            $price = $row['price'] ?? '';
            Problem::need(is_string($price) && preg_match('/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?\z/', $price),
                $line . '价格应为 0 到 999999.99 元，最多两位小数', "items.{$index}.price");
            $items[] = [
                'name' => self::text($row, 'name', 20, $line . '名称', true),
                'price' => $price,
                'unit' => self::text($row, 'unit', 6, $line . '单位'),
            ];
        }
        return [
            'title' => self::text($value, 'title', 18, '菜单标题', true),
            'items' => $items, 'style' => $style, 'size' => $size,
            'note' => self::text($value, 'note', 36, '底部说明'),
            'brief' => self::text($value, 'brief', 160, '画面要求'),
        ];
    }

    private static function text(array $row, string $key, int $limit, string $label, bool $required = false): string
    {
        $value = Problem::text($row, $key, $limit, $label, $required);
        Problem::need(!preg_match('/[\p{Cc}\p{Cf}\p{Cs}\p{Co}\x{1F000}-\x{1FAFF}]/u', $value),
            $label . '请使用常用文字和标点', $key);
        return $value;
    }

    public static function prompt(array $draft): string
    {
        $subjects = implode('、', array_column($draft['items'], 'name'));
        $art = self::STYLES[$draft['style']][1];
        $direction = $draft['brief'] ? '画面偏好：' . $draft['brief'] : '';
        return "拍摄一张真实可商用风格的门店菜单封面照片。经营项目为「{$subjects}」。"
            . "选择最有代表性的一至三个产品或服务场景，主体集中在画面中间横向三分之一区域，"
            . "上下可以大幅裁切。{$art}。{$direction}。"
            . '只输出满版照片，不要绘制价目表或菜单版面，严禁出现文字、数字、标志、水印、二维码或边框。';
    }
}
