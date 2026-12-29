<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use think\Response;

/** 为原生播放器提供单段 Range 读取，避免整段视频进入 PHP 内存。 */
final class MiniDramaPlotStream extends Response
{
    /** @param string|resource $source 永久文件的路径或 tmpfile() 句柄。 */
    private function __construct(private mixed $source, private int $offset, private int $length, int $status)
    {
        $this->init('', $status);
    }

    public static function file(string $path, string $type, string $range, bool $head): Response
    {
        return self::serve($path, (int)filesize($path), $type, $range, $head);
    }

    /** @param resource $stream */
    public static function temporary($stream, string $type, string $range): Response
    {
        return self::serve($stream, (int)fstat($stream)['size'], $type, $range, false);
    }

    private static function serve(mixed $source, int $size, string $type, string $range, bool $head): Response
    {
        $headers = [
            'Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, no-transform', 'Referrer-Policy' => 'no-referrer',
            'Accept-Ranges' => 'bytes', 'X-Accel-Buffering' => 'no',
        ];
        $start = 0;
        $end = $size - 1;
        $code = 200;
        if (!$head && preg_match('/\Abytes=(\d*)-(\d*)\z/i', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
            $start = $m[1] === '' ? max(0, $size - (int)$m[2]) : (int)$m[1];
            if ($m[1] !== '' && $m[2] !== '') {
                $end = min($end, (int)$m[2]);
            }
            if ($start > $end) {
                if (is_resource($source)) {
                    fclose($source);
                }
                return response('', 416, $headers + ['Content-Range' => "bytes */$size", 'Content-Length' => '0']);
            }
            $code = 206;
            $headers['Content-Range'] = "bytes $start-$end/$size";
        }
        $headers['Content-Length'] = (string)($end - $start + 1);
        return (new self($source, $start, $head ? 0 : $end - $start + 1, $code))->header($headers);
    }

    protected function sendData(string $data): void
    {
        if (!$this->length) {
            return;
        }
        $file = is_string($this->source) ? @fopen($this->source, 'rb') : $this->source;
        if (!is_resource($file)) {
            return;
        }
        try {
            if (fseek($file, $this->offset) !== 0) {
                return;
            }
            $left = $this->length;
            while ($left > 0 && !connection_aborted()) {
                $chunk = fread($file, min(262144, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $left -= strlen($chunk);
                echo $chunk;
                flush();
            }
        } finally {
            fclose($file);
        }
    }
}
