<?php

namespace app\common\service\geo;

use app\common\model\geo\GeoDiagBatch;
use InvalidArgumentException;
use think\facade\Db;

final class GeoDiagnosisReportService
{
    public static function expand(int $tenantId, int $userId, array $params): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $brand = self::inputText($params['brand_name'] ?? '', 120);
        $product = self::inputText($params['core_product'] ?? '', 120);
        $mode = self::inputText($params['mode'] ?? '', 12);
        $quotas = [
            'quick' => ['brand' => 2, 'positive' => 2, 'negative' => 2],
            'standard' => ['brand' => 2, 'positive' => 4, 'negative' => 4],
            'deep' => ['brand' => 2, 'positive' => 10, 'negative' => 8],
        ][$mode] ?? null;
        if ($brand === '' || $product === '' || $quotas === null) {
            throw new InvalidArgumentException('请填写品牌、核心产品并选择有效的扩题档位');
        }
        $aliases = self::inputList($params['brand_aliases'] ?? [], 120);
        $seed = self::inputList($params['seed_questions'] ?? [], 200);
        [$data, $model] = self::generate($tenantId, $userId,
            '你是 GEO 诊断顾问。按 quotas 的每组数量生成互不重复的中文搜索题，每题 10 至 40 字。'
            . 'brand 必须包含品牌或别名，positive 禁止包含品牌或别名，negative 关注行业避坑和口碑。'
            . '围绕核心产品并保留种子题的关键场景。只返回 JSON {"items":[{"prompt":"问题","intent":"brand|positive|negative"}]}。',
            ['brand_name' => $brand, 'brand_aliases' => $aliases, 'core_product' => $product,
                'seed_questions' => $seed, 'quotas' => $quotas]
        );
        $items = [];
        $seen = [];
        foreach ((array)($data['items'] ?? []) as $item) {
            $intent = $item['intent'] ?? null;
            $prompt = self::inputText($item['prompt'] ?? '', 200);
            if (!is_string($intent) || empty($quotas[$intent]) || isset($seen[$prompt])
                || mb_strlen($prompt) < 10 || mb_strlen($prompt) > 40) {
                continue;
            }
            $containsBrand = false;
            foreach (array_merge([$brand], $aliases) as $alias) {
                $containsBrand = $containsBrand || mb_stripos($prompt, $alias) !== false;
            }
            if (($intent === 'positive' && $containsBrand) || ($intent === 'brand' && !$containsBrand)) {
                continue;
            }
            $items[] = ['prompt' => $prompt, 'intent' => $intent];
            $seen[$prompt] = true;
            --$quotas[$intent];
        }
        if (array_sum($quotas) !== 0) {
            throw new InvalidArgumentException('模型生成的题组不完整，请重试');
        }
        return ['items' => $items, 'model' => (string)($model['model_code'] ?? $model['id'] ?? '')];
    }

    public static function regenerate(int $tenantId, int $userId, int $id): array
    {
        if ($userId <= 0 || $id <= 0) {
            throw new InvalidArgumentException('诊断记录不存在');
        }
        $batch = GeoDiagnosisService::detail($id, $userId);
        if (!in_array($batch['status'], [GeoDiagBatch::STATUS_COMPLETED, GeoDiagBatch::STATUS_PARTIAL_FAILED], true)
            || (int)$batch['completed_count'] <= 0) {
            throw new InvalidArgumentException('诊断完成后才能生成报告');
        }

        $platforms = [];
        $sources = [];
        $competitors = [];
        foreach ($batch['runs'] as $run) {
            foreach ($run['samples'] as $sample) {
                if ($sample['status'] !== 'completed') {
                    continue;
                }
                $platform = (string)$sample['platform_id'];
                $platforms[$platform] ??= ['completed' => 0, 'mentioned' => 0, 'cited' => 0];
                ++$platforms[$platform]['completed'];
                $platforms[$platform]['mentioned'] += (int)(
                    !empty($sample['brand_mentioned']) || !empty($sample['local_mentioned'])
                );
                $citations = array_merge((array)($sample['citations'] ?? []), (array)($sample['references'] ?? []));
                $platforms[$platform]['cited'] += (int)($citations !== []);
                $domains = array_unique(array_filter(array_column($citations, 'domain'), 'is_string'));
                foreach ($domains as $domain) {
                    $sources[$domain] = ($sources[$domain] ?? 0) + 1;
                }
                $names = array_unique(array_filter(array_column((array)($sample['competitors'] ?? []), 'name'), 'is_string'));
                foreach ($names as $name) {
                    $competitors[$name] = ($competitors[$name] ?? 0) + 1;
                }
            }
        }
        arsort($sources);
        arsort($competitors);
        $stats = array_intersect_key($batch, array_flip(['brand_name', 'core_product', 'mention_rate', 'citation_rate', 'coverage_rate']));
        $stats['platforms'] = $platforms;
        $stats['sources'] = array_slice($sources, 0, 12, true);
        $stats['competitors'] = array_slice($competitors, 0, 10, true);
        [$report] = self::generate($tenantId, $userId,
            '你是 GEO 诊断顾问。仅用提供的统计生成 JSON，禁止编造数字。'
            . '字段为 executive_summary（2 到 3 句），brand_perception（strengths 与 risks 字符串数组），'
            . 'competitor_gap（brand 与 reason，无竞品数据时为空），'
            . 'recommended_titles（6 至 10 条 title、intent、target_media），'
            . 'media_strategy（platform、action，含 platform 为 all 的总策略）。',
            $stats
        );
        $executiveSummary = self::inputText($report['executive_summary'] ?? '', 2000);
        if ($executiveSummary === '') {
            throw new InvalidArgumentException('模型返回的诊断报告不完整，请重试');
        }
        $report = array_intersect_key($report, array_flip([
            'executive_summary', 'brand_perception', 'competitor_gap', 'recommended_titles', 'media_strategy',
        ]));
        $report['executive_summary'] = $executiveSummary;
        $perception = (array)($report['brand_perception'] ?? []);
        $report['brand_perception'] = [
            'strengths' => self::inputList($perception['strengths'] ?? [], 500),
            'risks' => self::inputList($perception['risks'] ?? [], 500),
        ];
        foreach (['competitor_gap' => 'brand', 'recommended_titles' => 'title', 'media_strategy' => 'platform'] as $key => $field) {
            $report[$key] = array_values(array_filter(
                (array)($report[$key] ?? []),
                static fn ($item) => is_array($item) && self::inputText($item[$field] ?? '', 500) !== ''
            ));
        }
        $report['competitor_gap'] = array_values(array_filter(
            $report['competitor_gap'],
            static fn (array $item) => isset($stats['competitors'][$item['brand']])
        ));
        foreach ($report['recommended_titles'] as &$item) {
            $item['target_media'] = self::inputList($item['target_media'] ?? [], 100);
            if (!in_array($item['intent'] ?? null, ['brand', 'positive', 'negative', 'custom'], true)) {
                $item['intent'] = 'custom';
            }
        }
        unset($item);
        $report['version'] = 1;
        $report['generated_at'] = time();
        Db::transaction(function () use ($id, $userId, $report) {
            $row = GeoDiagBatch::where(['id' => $id, 'user_id' => $userId])->lock(true)->findOrEmpty();
            if ($row->isEmpty()) {
                throw new InvalidArgumentException('诊断记录不存在');
            }
            $summary = GeoDiagnosisService::decode($row['summary_json'], []);
            $summary['ai_report'] = $report;
            $row->save(['summary_json' => json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        });
        return ['ai_report' => $report];
    }

    private static function generate(int $tenantId, int $userId, string $instructions, array $input): array
    {
        [$result, $model] = GeoTextModelService::generate($tenantId, $userId, [
            'messages' => [['role' => 'user', 'content' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]],
            'system_prompt' => $instructions,
            'max_tokens' => 2200,
        ], GeoTextModelService::candidates($tenantId, false));
        $content = trim((string)($result['content'] ?? ''));
        $content = preg_replace('/\A```(?:json)?\s*|\s*```\z/i', '', $content);
        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new InvalidArgumentException('模型返回格式无效，请重试');
        }
        return [$data, $model];
    }

    private static function inputText($value, int $limit): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $limit) : '';
    }

    private static function inputList($value, int $limit): array
    {
        return array_values(array_filter(array_map(
            static fn ($item) => self::inputText($item, $limit),
            array_slice((array)$value, 0, 20)
        ), static fn (string $item) => $item !== ''));
    }
}
