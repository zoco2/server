<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

/** 仅接收可直接播放的短视频。在服务端保持原始文件，不运行转码器或执行上传内容。 */
final class Clip
{
    public static function store(string $path, string $folder): string
    {
        $size = filesize($path);
        Problem::need($size >= 64 && $size <= 30 * 1024 * 1024, '视频需在 30 MB 以内', 'photo');
        Problem::need(
            in_array((new \finfo(FILEINFO_MIME_TYPE))->file($path), ['video/mp4', 'video/quicktime'], true),
            '请选择 MP4 或 MOV 视频',
            'photo',
        );
        $fp = fopen($path, 'rb');
        try {
            $ftyp = $moov = $mdat = false;
            for ($i = 0; $i < 1024 && !feof($fp); $i++) {
                $offset = ftell($fp);
                if ($offset === $size) {
                    break;
                }
                $head = fread($fp, 8);
                if (strlen($head) !== 8) {
                    break;
                }
                $box = substr($head, 4);
                $length = unpack('N', $head)[1];
                if ($length === 1) {
                    $long = fread($fp, 8);
                    if (strlen($long) !== 8) {
                        break;
                    }
                    $length = unpack('J', $long)[1];
                } elseif ($length === 0) {
                    $length = $size - $offset;
                }
                if ($length < 8 || $length > $size - $offset) {
                    break;
                }
                if ($box === 'ftyp' && $offset === 0) {
                    $ftyp = true;
                }
                if ($box === 'moov' && $length >= 40 && $length < 4194304) {
                    $meta = fread($fp, $offset + $length - ftell($fp));
                    $moov =
                        str_contains($meta, 'vide') && (str_contains($meta, 'avc1') || str_contains($meta, 'avc3'));
                }
                if ($box === 'mdat' && $length > 32) {
                    $mdat = true;
                }
                fseek($fp, $offset + $length);
            }
            Problem::need(
                $ftyp && $moov && $mdat && ftell($fp) === $size,
                '请使用 H.264 编码的 MP4 或 MOV 视频',
                'photo',
            );
        } finally {
            fclose($fp);
        }
        if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
            throw new Problem('视频存储目录不可用');
        }
        $name = bin2hex(random_bytes(24)) . '.mp4';
        Problem::need(copy($path, $folder . $name), '视频保存失败');
        return $name;
    }
}
