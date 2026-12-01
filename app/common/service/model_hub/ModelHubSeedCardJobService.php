<?php

declare(strict_types=1);

namespace app\common\service\model_hub;

use app\common\service\wenan\SeedCardJobService;

/** Model Hub 任务由独立 Worker 认领，共用种草卡生成和入库规则。 */
final class ModelHubSeedCardJobService extends SeedCardJobService
{
    protected const TABLE = 'model_hub_seed_card_job';

    protected static function generate(array $job, array $params): string
    {
        return ModelHubSeedCardService::generate($job, $params);
    }

    /** 模型输出要符合旧版提示词的单条字数，整段正文不能作为一条标题入库。 */
    protected static function parse(string $text, bool $topic): array
    {
        $items = parent::parse($text, $topic);
        if ($topic) {
            // "# 话题" 和 "#话题" 都按同一个标签去重。
            $items = array_unique(array_map(
                static fn(string $item): string => '#' . preg_replace('/\A[#＃]+/u', '', $item),
                $items
            ));
        }
        return array_filter($items, static function (string $item) use ($topic): bool {
            if ($topic) {
                $length = mb_strlen(substr($item, 1), 'UTF-8'); // 解析后话题统一带一个半角 #。
                return $length >= 2 && $length <= 15;
            }
            $length = mb_strlen($item, 'UTF-8');
            return $length >= 15 && $length <= 50 && !preg_match('/[#＃]/u', $item);
        });
    }
}
