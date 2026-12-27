<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\model_hub\{ModelHubRuntimeService as Runtime, ModelHubVideoClient};

/** 每段只读取已结算的原单。尺寸、帧率和音轨归一后再拼接。 */
final class MovieJoin
{
    public static function merge(Scope $s, array $row, array $d, array $videos): string
    {
        $dir = MovieMedia::temp($s);
        try {
            $list = '';
            [$w, $h] = array_map('intval', explode('x', $d['size']));
            Problem::need($w > 0 && $h > 0, '尺寸不正确');
            $scale = min(1, 2304 / max($w, $h), sqrt(2304000 / ($w * $h)));
            $box = (int) (floor(($w * $scale) / 2) * 2) . ':' . (int) (floor(($h * $scale) / 2) * 2);
            $rate = MovieMedia::bitrate($d['seconds']);
            foreach ($videos as $i => $step) {
                $key = MovieHub::key($row + ['segment' => (int) $step['seq']]);
                $call = Runtime::findReceiptForUser($s->user, $key, 'video');
                Problem::allow(
                    $call &&
                        $call['status'] === 'settled' &&
                        (int) $call['id'] === (int) $step['remote_id'] &&
                        (int) ($call['result']['mobile_movie_id'] ?? 0) === (int) $row['id'],
                    '片段未就绪',
                );
                $id = $call['result']['gateway_video_id'] ?? '';
                Problem::need(ModelHubVideoClient::isVideoId($id), '片段尚未归档');
                $source = $dir . '/source';
                $type = ModelHubVideoClient::configured()->downloadForMerge($id, $source);
                $format = $type === 'video/webm' ? 'matroska' : 'mov';
                $args = MovieMedia::input($source, $format);
                $has = MovieMedia::hasSound($dir, $source, $format);
                if (!$has) {
                    array_push($args, '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo');
                }
                $seconds = (int) $step['seconds'];
                MovieMedia::run(
                    $dir,
                    [
                        ...$args,
                        '-map',
                        '0:v:0',
                        '-map',
                        $has ? '0:a:0' : '1:a:0',
                        '-vf',
                        "scale=$box:force_original_aspect_ratio=decrease:force_divisible_by=2,pad=$box:(ow-iw)/2:(oh-ih)/2,setsar=1,fps=25,tpad=stop_mode=clone:stop_duration=$seconds",
                        '-af',
                        'aresample=44100,aformat=channel_layouts=stereo,apad',
                        '-t',
                        (string) $seconds,
                        '-threads',
                        '2',
                        '-c:v',
                        'libx264',
                        '-pix_fmt',
                        'yuv420p',
                        '-preset',
                        'veryfast',
                        '-crf',
                        '19',
                        '-maxrate',
                        $rate,
                        '-bufsize',
                        '2M',
                        '-c:a',
                        'aac',
                        '-b:a',
                        '128k',
                        '-map_metadata',
                        '-1',
                        "segment$i.mp4",
                    ],
                    75,
                );
                @unlink($source);
                $list .= "file 'segment$i.mp4'\n";
            }
            file_put_contents($dir . '/index.txt', $list);
            MovieMedia::run($dir, [
                '-protocol_whitelist',
                'file',
                '-f',
                'concat',
                '-safe',
                '1',
                '-i',
                'index.txt',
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
}
