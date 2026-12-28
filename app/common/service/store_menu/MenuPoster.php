<?php
declare(strict_types=1);

namespace app\common\service\store_menu;

use app\api\logic\mobile_ops\MovieMedia;
use app\api\logic\mobile_ops\Problem;
use GdImage;
use RuntimeException;

/** 模型只负责摄影主图，整张成品的可读信息由同一份已确认的报价排版。 */
final class MenuPoster
{
    private const COLORS = [
        'fresh' => ['F5F6ED', '153F35', '256548', '5E7063', 'D5DECF'],
        'warm' => ['FFF7E9', '49291C', 'A74422', '80604F', 'E7D6BE'],
        'ink' => ['1D2023', 'FFF9EA', 'EBC884', 'C2B9AC', '404447'],
        'festive' => ['A72520', 'FFF5DF', 'FFE095', 'FFDBC3', 'C55747'],
    ];

    public static function font(bool $bold = false): string
    {
        $file = 'HarmonyOS_Sans_SC_' . ($bold ? 'Bold' : 'Regular') . '.ttf';
        $root = root_path();
        foreach ([(string)env('store_menu.font_dir', ''), $root . 'resources/store-menu',
            $root . '../PC/assets/fonts/harmonyos-sans'] as $dir) {
            if ($dir !== '' && is_readable(rtrim($dir, '/') . '/' . $file)) {
                return rtrim($dir, '/') . '/' . $file;
            }
        }
        return MovieMedia::font();
    }

    public static function check(): void
    {
        Problem::need(function_exists('imagettftext') && function_exists('imagecreatefromstring')
            && function_exists('imagejpeg') && self::font() && self::font(true),
            '报价图排版服务未就绪，请联系管理员检查中文字体和 GD 组件', '', 503);
    }

    public static function render(array $menu, string $source, string $destination): void
    {
        self::check();
        $draft = $menu['draft'];
        $dimensions = @getimagesize($source);
        if (!$dimensions || !in_array($dimensions[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $dimensions[0] * $dimensions[1] > 18000000 || min($dimensions[0], $dimensions[1]) < 128) {
            throw new RuntimeException('未能读取菜单主图');
        }
        $photo = @imagecreatefromstring(file_get_contents($source));
        if (!$photo) {
            throw new RuntimeException('门店主图无法解码');
        }
        [$width, $height] = MenuSpec::SHAPES[$draft['size']];
        [$paper, $ink, $accent, $muted, $line] = array_map('hexdec', self::COLORS[$draft['style']]);
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, $paper);
        $count = count($draft['items']);
        $pad = (int)round($width * 0.064);
        $body = $width - 2 * $pad;
        $footer = $draft['note'] === '' ? 78 : 146;
        $header = 255;
        $photoHeight = (int)min($height * 0.47, $height - $footer - $header - max(5, $count) * 70);
        $scale = min(imagesx($photo) / $width, imagesy($photo) / $photoHeight);
        $w = (int)round($width * $scale);
        $h = (int)round($photoHeight * $scale);
        imagecopyresampled($canvas, $photo, 0, 0, intdiv(imagesx($photo) - $w, 2),
            intdiv(imagesy($photo) - $h, 2), $width, $photoHeight, $w, $h);
        unset($photo);
        imagefilledrectangle($canvas, 0, $photoHeight, $width, $photoHeight + 8, $accent);

        $text = static function (string $value, int $x, int $y, int $max, int $heightPx, int $color,
            bool $bold = false, bool $right = false) use ($canvas): int {
            $font = self::font($bold);
            $points = (int)round($heightPx * 0.75);
            do {
                $box = imagettfbbox($points, 0, $font, $value);
                if (!$box) {
                    throw new RuntimeException('字体排版不可用');
                }
                $length = $box[2] - $box[0];
                if ($length <= $max) {
                    break;
                }
                --$points;
            } while ($points >= 11);
            if ($length > $max) {
                throw new RuntimeException('文字过长，请缩短后重试');
            }
            $left = $x - $box[0] - ($right ? $length : 0);
            $baseline = $y - (int)round(($box[5] + $box[1]) / 2);
            if (!imagettftext($canvas, $points, 0, $left, $baseline, $color, $font, $value)) {
                throw new RuntimeException('写入文字失败');
            }
            return $length;
        };
        $text($menu['store_name'], $pad, $photoHeight + 79, $body, 40, $muted);
        $text($draft['title'], $pad, $photoHeight + 171, $body, 86, $ink, true);
        $start = $photoHeight + $header;
        imagefilledrectangle($canvas, $pad, $start - 3, $width - $pad, $start, $ink);
        $rowHeight = min(155, (int)floor(($height - $start - $footer) / $count));
        $fontSize = min(57, (int)round($rowHeight * 0.56));
        foreach ($draft['items'] as $index => $item) {
            $top = $start + $rowHeight * $index;
            $middle = $top + intdiv($rowHeight, 2);
            $price = '¥' . $item['price'] . ($item['unit'] === '' ? '' : ' / ' . $item['unit']);
            $costWidth = $text($price, $width - $pad, $middle, (int)($body * 0.4), $fontSize, $accent, true, true);
            $text($item['name'], $pad, $middle, $body - $costWidth - 62, $fontSize, $ink);
            imagefilledrectangle($canvas, $pad, $top + $rowHeight - 1, $width - $pad, $top + $rowHeight, $line);
        }
        if ($draft['note'] !== '') {
            $text($draft['note'], $pad, $height - 78, $body, 34, $muted);
        }
        if (!imagejpeg($canvas, $destination, 95)) {
            throw new RuntimeException('生成报价图失败');
        }
    }
}
