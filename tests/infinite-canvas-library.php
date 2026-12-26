<?php
declare(strict_types=1);

use app\common\service\InfiniteCanvasLibrary;

require_once __DIR__ . '/../app/common/service/InfiniteCanvasLibrary.php';

function checkLibrary(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

$role = ['kind' => 'image', 'sourceMeta' => ['kind' => 'role'], 'remoteUrl' => 'https://example.org/role'];
$summary = InfiniteCanvasLibrary::summary(json_encode([
    'nodes' => [
        $role, $role,
        ['kind' => 'video', 'activeVersionId' => 'current', 'generationHistory' => [
            ['id' => 'prior', 'remoteUrl' => 'https://example.org/inactive'],
            ['id' => 'current', 'remoteUrl' => 'https://example.org/film'],
        ]],
        ['kind' => 'video', 'remoteUrl' => 'https://example.org/other'],
        ['kind' => 'image', 'sourceMeta' => ['kind' => 'store'], 'remoteUrl' => 'https://example.org/place'],
        ['kind' => 'image', 'sourceMeta' => ['kind' => 'product', 'label' => '茶叶'],
            'remoteUrl' => 'https://example.org/tea', 'cloudFile' => ['receipt' => 'private']],
        ['kind' => 'text', 'text' => str_repeat('试', 400), 'studio' => ['shots' => [['dialogue' => '对白']]]],
        ['kind' => 'audio', 'assetName' => 'sound.mp3'],
        ['kind' => ['unexpected']],
    ],
    'groups' => [['name' => '茶园']],
], JSON_THROW_ON_ERROR))['summary'];
checkLibrary($summary['counts'] === ['image' => 4, 'video' => 2, 'audio' => 1, 'text' => 1], 'Counts');
checkLibrary(array_column($summary['covers'], 'url') === [
    'https://example.org/film', 'https://example.org/tea', 'https://example.org/place', 'https://example.org/role',
], 'Cover order');
checkLibrary(str_contains($summary['labels'], '茶叶') && str_contains($summary['labels'], '茶园'), 'Labels');
checkLibrary(str_contains($summary['text'], '对白') && mb_strlen($summary['text']) < 400, 'Excerpts');
checkLibrary(!str_contains(json_encode($summary), 'private'), 'Do not include file receipts');
checkLibrary(InfiniteCanvasLibrary::summary('invalid') === [], 'Legacy JSON');
checkLibrary(InfiniteCanvasLibrary::thumbnail('not a photo') === null, 'Invalid picture');
if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
    $photo = imagecreatetruecolor(960, 540);
    ob_start();
    imagejpeg($photo);
    $result = InfiniteCanvasLibrary::thumbnail(ob_get_clean());
    $size = getimagesizefromstring(base64_decode(explode(',', $result)[1]));
    checkLibrary($size[0] === 480 && $size[1] === 270, 'Proportional thumbnail');
}
echo "Canvas library tests passed\n";
