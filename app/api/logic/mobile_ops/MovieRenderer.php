<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

/** 每段规格一致后再无损拼接。字幕由 GD 排版成透明 PNG，输入文字永远不会成为滤镜表达式。 */
final class MovieRenderer
{
    public static function render(Scope $s, array $d): string
    {
        Problem::need(MovieMedia::ready(), '合成服务缺少 FFmpeg 或中文字体');
        $dir = MovieMedia::temp($s);
        try {
            $library = new Library($s);
            [$w, $h] = match ($d['ratio']) {
                '16:9' => [1280, 720],
                '1:1' => [960, 960],
                default => [720, 1280],
            };
            $audio = $d['recording'] ? (new Recordings($s))->get($d['recording'])['path'] : '';
            $layout = $d['kind'] === 'drama' ? DramaPlan::layout($d) : [];
            $n = $layout ? count($layout) : ($d['kind'] === 'story' ? 3 : count($d['clips']));
            $concat = '';
            for ($i = 0; $i < $n; $i++) {
                $clip = $layout[$i]['clip'] ?? ($d['clips'][$i] ?? $d['clips'][0]);
                $media = $library->media($clip['id'], $clip['revision']);
                $seconds = match ($d['kind']) {
                    'story' => (int) (round((($i + 1) * $d['seconds']) / 3) - round(($i * $d['seconds']) / 3)),
                    'avatar' => $d['duration'],
                    'drama' => $layout[$i]['seconds'],
                    default => $d['pace'],
                };
                $caption = $d['kind'] === 'story' ? $d['lines'][$i] : $clip['caption'];
                $heading = $d['kind'] === 'story' ? $d['subject'] : ($i === 0 ? $d['title'] : '');
                if ($layout) {
                    $heading = $d['subject'] ?: $d['storeName'];
                    $caption = mb_substr(DramaPlan::caption($layout[$i]), 0, DramaPlan::CAPTION_LENGTH);
                }
                if ($d['kind'] === 'avatar') {
                    $heading = '';
                }
                self::overlay($dir, $w, $h, $heading, $caption, $d['tone']);
                self::segment($dir, $media, $audio, $clip['start'], $w, $h, $seconds, $d, $i);
                $concat .= "file 'part" . $i . ".mp4'\n";
            }
            if ($n === 1) {
                return MovieMedia::store($s, $dir . '/part0.mp4');
            }
            file_put_contents($dir . '/list.txt', $concat);
            MovieMedia::run($dir, [
                '-protocol_whitelist',
                'file',
                '-f',
                'concat',
                '-safe',
                '1',
                '-i',
                'list.txt',
                '-c',
                'copy',
                '-movflags',
                '+faststart',
                'out.mp4',
            ]);
            return MovieMedia::store($s, $dir . '/out.mp4');
        } finally {
            MovieMedia::clean($dir);
        }
    }

    private static function segment(
        string $dir,
        array $m,
        string $audio,
        int $start,
        int $w,
        int $h,
        int $seconds,
        array $d,
        int $i,
    ): void {
        $fr = $seconds * 25;
        $box = $w . ':' . $h;
        $args = [];
        if ($m['video']) {
            $args = ['-ss', (string) $start, ...MovieMedia::input($m['path'])];
        } else {
            $args = ['-protocol_whitelist', 'file', '-f', 'image2', '-pattern_type', 'none', '-i', $m['path']];
        }
        $args = [...$args, '-protocol_whitelist', 'file', '-i', 'caption.png'];
        $sound = '2:a';
        if ($audio !== '') {
            $args = [...$args, ...MovieMedia::input($audio, 'mp3')];
        } elseif ($m['video'] && !$d['mute'] && MovieMedia::hasSound($dir, $m['path'])) {
            $sound = '0:a:0';
        } else {
            $args = [...$args, '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo'];
        }
        if ($d['fit'] === 'cover') {
            $layout = "[0:v:0]scale=$box:force_original_aspect_ratio=increase:force_divisible_by=2,crop=$box,setsar=1";
        } else {
            $layout =
                "[0:v:0]split=2[b][f];[b]scale=$box:force_original_aspect_ratio=increase:force_divisible_by=2,crop=$box," .
                "boxblur=30:2,eq=brightness=-0.13:saturation=0.85,setsar=1[bg];[f]scale=$box:force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1[fg];" .
                '[bg][fg]overlay=(W-w)/2:(H-h)/2,setsar=1';
        }
        if ($m['video']) {
            $layout .= ",fps=25,tpad=stop_mode=clone:stop_duration=$seconds,trim=duration=$seconds,setpts=PTS-STARTPTS";
        } else {
            $zoom =
                $d['tone'] === '简约留白' || $d['kind'] === 'avatar'
                    ? '1'
                    : ($i % 2 === 0
                        ? "1+0.045*on/$fr"
                        : "1.045-0.045*on/$fr");
            $layout .=
                ",zoompan=z='$zoom':x='iw/2-iw/zoom/2':y='ih/2-ih/zoom/2':d=$fr:s=" .
                $w .
                'x' .
                $h .
                ':fps=25,setsar=1';
        }
        $fade =
            $d['tone'] === '节奏快剪' ? '' : ',fade=t=in:st=0:d=0.12,fade=t=out:st=' . ($seconds - 0.13) . ':d=0.13';
        $filter =
            $layout .
            "[picture];[picture][1:v]overlay=0:0:repeatlast=1$fade,format=yuv420p[out];" .
            "[$sound]aresample=44100,aformat=channel_layouts=stereo,apad,atrim=duration=$seconds,asetpts=PTS-STARTPTS[voice]";
        MovieMedia::run($dir, [
            ...$args,
            '-filter_complex',
            $filter,
            '-map',
            '[out]',
            '-map',
            '[voice]',
            '-t',
            (string) $seconds,
            '-c:v',
            'libx264',
            '-preset',
            'veryfast',
            '-crf',
            '19',
            '-maxrate',
            MovieMedia::bitrate($d['seconds']),
            '-bufsize',
            '4M',
            '-threads',
            '2',
            '-pix_fmt',
            'yuv420p',
            '-r',
            '25',
            '-c:a',
            'aac',
            '-b:a',
            '128k',
            '-map_metadata',
            '-1',
            '-movflags',
            '+faststart',
            "part$i.mp4",
        ]);
        Problem::need(filesize($dir . "/part$i.mp4") > 1000, '所选视频片段为空，请调整起始秒数');
    }

    private static function overlay(string $dir, int $w, int $h, string $heading, string $caption, string $tone): void
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagealphablending($im, true);
        $font = MovieMedia::font();
        $ink = imagecolorallocate($im, 255, 255, 255);
        $shade = imagecolorallocatealpha($im, 5, 16, 30, 46);
        $gold = imagecolorallocate($im, 255, 224, 87);
        $accent = $tone === '节奏快剪' ? $gold : $ink;
        if ($heading !== '') {
            $text = mb_strimwidth(preg_replace('/\s+/u', ' ', $heading), 0, $w > 900 ? 42 : 26, '…', 'UTF-8');
            $size = 30;
            $x = (int) ($w * 0.07);
            $y = (int) ($h * 0.13);
            for ($j = 0; $j <= $h * 0.29; $j += 2) {
                $alpha = min(127, (int) (45 + (82 * $j) / ($h * 0.29)));
                imagefilledrectangle($im, 0, $j, $w, $j + 1, imagecolorallocatealpha($im, 5, 18, 36, $alpha));
            }
            imagettftext($im, $size, 0, $x + 1, $y + 2, $shade, $font, $text);
            imagettftext($im, $size, 0, $x, $y, $accent, $font, $text);
            if ($tone !== '简约留白') {
                imagefilledrectangle($im, $x, $y + 18, $x + 60, $y + 23, $gold);
            }
        }
        if ($caption !== '') {
            $size = $w > 800 ? 26 : 24;
            $lines = [];
            $line = '';
            foreach (mb_str_split(preg_replace('/\s+/u', ' ', $caption)) as $char) {
                $box = imagettfbbox($size, 0, $font, $line . $char);
                if ($box[2] > $w * 0.82) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $char;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $base = (int) ($h * 0.83) - (count($lines) - 1) * 50;
            foreach ($lines as $k => $text) {
                $y = $base + $k * 50;
                $width = imagettfbbox($size, 0, $font, $text)[2];
                $x = (int) (($w - $width) / 2);
                imagefilledrectangle($im, $x - 13, $y - 35, $x + $width + 13, $y + 10, $shade);
                imagettftext($im, $size, 0, $x, $y, $ink, $font, $text);
            }
        }
        Problem::need(imagepng($im, $dir . '/caption.png'), '字幕排版失败');
    }
}
