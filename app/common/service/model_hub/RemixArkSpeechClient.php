<?php
declare(strict_types=1);

namespace app\common\service\model_hub;

use InvalidArgumentException;

final class RemixArkSpeechClient extends ModelHubBillingClient
{
    public const MODEL = 'doubao-seed-2-1-lite-260915';

    public function quoteForFile(): array
    {
        try {
            $catalog = $this->catalog();
        } catch (\RuntimeException $e) {
            throw new InvalidArgumentException('暂时无法读取 Model Hub 转写报价，请稍后重试。', 0, $e);
        }
        return self::price($catalog);
    }

    public static function price(array $catalog): array
    {
        $available = false;
        foreach ($catalog['models'] as $model) {
            if (($model['id'] ?? '') !== self::MODEL) continue;
            foreach ($model['providers'] ?? [] as $route) {
                if (($route['id'] ?? '') === 'ark' && in_array('transcription', $route['capabilities'] ?? [], true)) {
                    $available = true;
                }
            }
        }
        foreach ($catalog['skus'] as $sku) {
            if (!$available || ($sku['model'] ?? '') !== self::MODEL || ($sku['capability'] ?? '') !== 'transcription'
                || ($sku['variant'] ?? null) !== '' || ($sku['enabled'] ?? false) !== true
                || empty($sku['id']) || empty($sku['version']) || count($sku['rates'] ?? []) !== 1
                || ($sku['rates'][0]['metric'] ?? '') !== 'requests') continue;
            $nano = self::parseNano($sku['rates'][0]['price_nano'] ?? null);
            if ($nano === null) continue;
            $points = self::points($nano, true);
            return ['tenant' => $points, 'user' => $points, 'snapshot' => [
                'model' => self::MODEL, 'provider' => 'ark', 'capability' => 'transcription',
                // AiConsumptionLog treats any nested sku_id as a local power_market_sku primary key.
                'model_hub_sku_id' => $sku['id'], 'version' => $sku['version'], 'price_nano' => $nano,
            ]];
        }
        throw new InvalidArgumentException('Model Hub 未启用方舟 Seed 2.1 Lite 按次转写。');
    }

    public function sign(array $input): string
    {
        return hash_hmac('sha256', json_encode($input, JSON_THROW_ON_ERROR), $this->apiKey);
    }

    public function transcribe(string $audio, float $seconds, string &$requestId): ?array
    {
        // Only storyboard clips require timestamps. Plain transcription avoids
        // losing a complete short-video transcript to invalid subtitle timing.
        $format = $seconds > 45 ? 'srt' : 'json';
        $ch = curl_init($this->baseUrl . '/audio/transcriptions');
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 240,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->apiKey, 'X-Model-Hub-Provider: ark', 'X-Remix-STT: 1'],
            CURLOPT_POSTFIELDS => ['model' => self::MODEL, 'response_format' => $format,
                'file' => new \CURLFile($audio, 'audio/wav', 'speech.wav')],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$requestId): int {
                if (preg_match('/^X-Request-ID:\s*(req_[a-zA-Z0-9_-]{1,96})\s*$/i', $header, $match)) $requestId = $match[1];
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $part) use (&$body): int {
                if (strlen($body) + strlen($part) > 4194304) return 0;
                $body .= $part;
                return strlen($part);
            },
        ]);
        try {
            $complete = curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if (!$complete || $http !== 200) {
                if ($complete && in_array($http, [400,401,402,403,404,413,415,422,429], true)) return ['status' => 'failed'];
                return ($this->finalCharge($requestId)['status'] ?? '') === 'released' ? ['status' => 'failed'] : null;
            }
            return self::decode($body, $format, $seconds);
        } finally {
            curl_close($ch);
        }
    }

    public static function decode(string $body, string $format, float $seconds): ?array
    {
        if ($format === 'json') {
            $text = json_decode($body, true)['text'] ?? null;
            return is_string($text) ? ['status'=>'done', 'transcript'=>trim($text), 'sentences'=>[]] : null;
        }
        $lines = $sentences = [];
        $previous = 0;
        $valid = true;
        foreach (preg_split('/\R\R+/', trim(str_replace("\r\n", "\n", $body)), -1, PREG_SPLIT_NO_EMPTY) as $block) {
            if (!preg_match('/^\d+\n(\d+):(\d\d):(\d\d),(\d{3}) --> (\d+):(\d\d):(\d\d),(\d{3})\n(.+)$/su', $block, $m)) return null;
            $start = $m[1]*3600 + $m[2]*60 + $m[3] + $m[4]/1000;
            $end = $m[5]*3600 + $m[6]*60 + $m[7] + $m[8]/1000;
            if ($start < $previous || $end <= $start || $end > $seconds + 0.5) $valid = false;
            $previous = $end;
            $sentences[] = compact('start', 'end');
            $lines[] = trim($m[9]);
        }
        return ['status'=>'done', 'transcript'=>implode("\n", $lines), 'sentences'=>$valid ? $sentences : []];
    }
}
