<?php
declare(strict_types=1);

namespace app\common\service;

/** Read-only card data. Don't expose the graph, inactive results or file receipts. */
final class InfiniteCanvasLibrary
{
    public static function summary(string $document): array
    {
        $doc = json_decode($document, true);
        if (!is_array($doc['nodes'] ?? null)) {
            return [];
        }
        $counts = ['image' => 0, 'video' => 0, 'audio' => 0, 'text' => 0];
        $labels = $copy = $direct = $stored = $rank = [];
        $hasVideo = false;
        $add = static function (array &$items, $text, int $limit): void {
            if (is_string($text) && count($items) < 64 && trim($text) !== '') {
                $items[mb_substr(trim($text), 0, $limit)] = true;
            }
        };
        foreach ($doc['nodes'] as $node) {
            $kind = $node['kind'] ?? '';
            if (!is_string($kind) || !isset($counts[$kind])) {
                continue;
            }
            ++$counts[$kind];
            $add($labels, $node['sourceMeta']['label'] ?? null, 64);
            $add($labels, $node['title'] ?? null, 96);
            $add($labels, $node['assetName'] ?? null, 96);
            $add($copy, $node['text'] ?? null, 320);
            $add($copy, $node['generationDraft']['prompt'] ?? null, 200);
            if (is_array($node['studio']['shots'] ?? null)) {
                foreach ($node['studio']['shots'] as $shot) {
                    $add($copy, $shot['description'] ?? null, 160);
                    $add($copy, $shot['dialogue'] ?? null, 160);
                }
            }
            if ($kind !== 'image' && $kind !== 'video') {
                continue;
            }
            $asset = $node['assetId'] ?? $node['localAssetId'] ?? '';
            $url = $node['remoteUrl'] ?? $node['preview'] ?? '';
            // Older saved nodes sometimes keep the URL solely on the active version.
            if (!$url && is_array($node['generationHistory'] ?? null)) {
                foreach ($node['generationHistory'] as $version) {
                    if (($asset && $asset === ($version['assetId'] ?? $version['localAssetId'] ?? null))
                        || (!empty($node['activeVersionId']) && $node['activeVersionId'] === ($version['id'] ?? null))) {
                        $url = $version['remoteUrl'] ?? '';
                        break;
                    }
                }
            }
            $asset = is_string($asset) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $asset) ? $asset : '';
            if (is_string($url) && strlen($url) <= 2048 && preg_match('~^(https?://|/media/login-showcase/)~i', $url)) {
                if (isset($direct[$url])) {
                    continue;
                }
                // One active shot, followed by the product and location, as on the current board.
                $source = $node['sourceMeta']['kind'] ?? null;
                $rank[$url] = $kind === 'video' ? ($hasVideo ? 4 : 0)
                    : ($source === 'product' ? 1 : ($source === 'store' ? 2 : 3));
                $hasVideo = $hasVideo || $kind === 'video';
                $direct[$url] = compact('kind', 'url', 'asset');
            } elseif ($asset) {
                $stored[$asset] = compact('kind', 'asset');
            }
        }
        foreach (is_array($doc['groups'] ?? null) ? $doc['groups'] : [] as $group) {
            $add($labels, $group['name'] ?? null, 96);
        }
        uksort($direct, static fn($a, $b) => $rank[$a] <=> $rank[$b]);
        // Only small extracts for local filtering. Large prompts and undo history stay on the server.
        return ['summary' => [
            'counts' => $counts,
            'labels' => mb_substr(implode("\n", array_keys($labels)), 0, 768),
            'text' => mb_substr(implode("\n", array_keys($copy)), 0, 1200),
            'covers' => array_slice(array_merge(array_values($direct), array_values($stored)), 0, 4),
        ]];
    }

    public static function thumbnail(string $bytes): ?string
    {
        $size = @getimagesizefromstring($bytes);
        if (!$size || !$size[0] || !$size[1] || $size[0] * $size[1] > 16000000
            || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            return null;
        }
        $scale = min(1, 480 / max($size[0], $size[1]));
        $w = max(1, (int)round($size[0] * $scale));
        $h = max(1, (int)round($size[1] * $scale));
        $thumb = imagecreatetruecolor($w, $h);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        ob_start();
        try {
            return imagejpeg($thumb, null, 82) ? 'data:image/jpeg;base64,' . base64_encode(ob_get_contents()) : null;
        } finally {
            ob_end_clean();
        }
    }
}
