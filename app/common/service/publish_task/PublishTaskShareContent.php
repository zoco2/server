<?php

declare(strict_types=1);

namespace app\common\service\publish_task;

/** Build the same platform payload from employee or storefront materials. */
final class PublishTaskShareContent
{
    public static function douyin(array $materials): ?array
    {
        if (!empty($materials['video']['url'])) {
            $content = ['video_path' => $materials['video']['url']];
        } elseif (!empty($materials['finished_image']['url'])) {
            $content = ['image_path' => $materials['finished_image']['url']];
        } else {
            return null;
        }

        $title = trim($materials['copy']['text'] ?? '');
        if ($title !== '') {
            $content['title'] = $title;
        }
        $topic = self::topic($materials);
        if ($topic !== '') {
            $content['hashtag_list'] = [$topic];
        }
        return $content;
    }

    public static function xiaohongshu(array $materials): ?array
    {
        if (!empty($materials['video']['url'])) {
            return ['type' => 'video', 'video' => $materials['video']['url']];
        }
        if (!empty($materials['finished_image']['url'])) {
            return ['type' => 'normal', 'images' => [$materials['finished_image']['url']]];
        }
        return null;
    }

    public static function kuaishouCaption(array $materials, string $defaultTitle): string
    {
        $caption = trim($materials['copy']['text'] ?? '');
        if ($caption === '') {
            $caption = trim($materials['video']['title'] ?? '') ?: $defaultTitle;
        }
        $topic = self::topic($materials);
        if ($topic === '') {
            return mb_substr($caption, 0, 500);
        }
        $suffix = ' #' . mb_substr($topic, 0, 497);
        return rtrim(mb_substr($caption, 0, 500 - mb_strlen($suffix))) . $suffix;
    }

    private static function topic(array $materials): string
    {
        return trim($materials['topic']['text'] ?? '', "# \t\n\r\0\x0B");
    }
}
