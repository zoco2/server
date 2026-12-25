<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use think\Response;

/** 为原生播放器提供单段 Range 读取，避免整段视频进入 PHP 内存。 */
final class MiniDramaPlotStream extends Response
{
    private function __construct(private string $path, private int $offset, private int $length, int $status)
    {
        $this->init('', $status);
    }

    public static function file(string $path, string $type, string $range, bool $head): Response
    {
        $size = (int)filesize($path);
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
                return response('', 416, $headers + ['Content-Range' => "bytes */$size"]);
            }
            $code = 206;
            $headers['Content-Range'] = "bytes $start-$end/$size";
        }
        $headers['Content-Length'] = (string)($end - $start + 1);
        return (new self($path, $start, $head ? 0 : $end - $start + 1, $code))->header($headers);
    }

    protected function sendData(string $data): void
    {
        if (!$this->length || !($file = @fopen($this->path, 'rb'))) {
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
