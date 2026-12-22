<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaJob;
use app\common\model\minidrama\MiniDramaProject;
use app\common\model\minidrama\MiniDramaShot;
use app\common\service\model_hub\ModelHubCatalogService;
use InvalidArgumentException;
use RuntimeException;

/** 只使用已保存的剧本顺序和当前租户的模型目录决定衔接方式。 */
final class MiniDramaVideoContinuity
{
    public static function context(int $user, MiniDramaProject $project, int $shotId, string $raw, ?array $store = null): array
    {
        $values = (array)$project['form_values_json'];
        $images = [];
        foreach (MiniDramaReferenceMaterials::mentionDetails($user, $values['reference_file_ids'] ?? []) as $file) {
            if ($file['kind'] === 'image') {
                $images[] = $file['id'];
            }
        }
        $shots = [];
        $index = null;
        $query = MiniDramaShot::where(['user_id' => $user, 'project_id' => (int)$project['id']])
            ->whereNull('delete_time')->order('sort_no')->order('id');
        foreach ($query->select() as $shot) {
            $bindings = self::bindings($shot, $values, $images);
            if (!empty($values['store_id']) && (!empty($shot['bindings_json']['use_store'])
                || preg_match(MiniDramaMaterialMentions::STORE, $shot['prompt_template'] . "\n" . $shot['dialogue']))) {
                $bindings['store_id'] = $values['store_id'];
                $bindings['store_material'] = (int)$shot['id'] === $shotId ? $store : null;
            }
            if ((int)$shot['id'] === $shotId) {
                $index = count($shots);
            }
            $shots[] = [
                'id' => (int)$shot['id'], 'name' => (string)$shot['name'],
                'prompt_template' => (string)$shot['prompt_template'], 'dialogue' => (string)$shot['dialogue'],
                'duration_ms' => (int)$shot['duration_ms'],
            ] + $bindings;
        }
        if ($index === null) {
            throw new InvalidArgumentException('分镜已更新，请重新读取剧本');
        }
        if ($store !== null && isset($shots[$index - 1]['store_id'])) {
            $prior = $shots[$index - 1];
            $material = MiniDramaVideoReferences::storeSource($user, $prior['store_id'], $prior['prompt_template']);
            $shots[$index - 1]['store_material'] = $material['store_identity'];
        }
        $plan = MiniDramaContinuity::plan($shots, $shotId, $values, $raw);
        $current = $shots[$index];
        $previous = $shots[$index - 1] ?? null;
        $signature = static fn(array $item): string => hash('sha256', json_encode([
            $item, $item['use_product'] ? $values['product_id'] : null, $values['draft_config']['style'] ?? '',
        ], JSON_THROW_ON_ERROR));
        return $plan + compact('shots', 'current', 'previous', 'values', 'raw') + [
            'signature' => $signature($current), 'previous_signature' => $previous ? $signature($previous) : null,
        ];
    }

    /** 旧项目可能只有正文里的 @ 标记。与视频引用一致，只认当前项目已有的角色、商品和图片。 */
    private static function bindings(MiniDramaShot $shot, array $values, array $images): array
    {
        $refs = (array)$shot['bindings_json'];
        preg_match_all(MiniDramaMaterialMentions::PATTERN, $shot['prompt_template'] . "\n" . $shot['dialogue'],
            $matches, PREG_SET_ORDER);
        foreach ($matches as [, $type, $id]) {
            if ($type === '角色') {
                $refs['role_ids'][] = (int)$id;
            } elseif ($type === '图片') {
                $refs['reference_file_ids'][] = (int)$id;
            } elseif ($type === '商品' && (int)$id === (int)($values['product_id'] ?? 0)) {
                $refs['use_product'] = true;
            }
        }
        return [
            'role_ids' => array_values(array_unique(array_intersect($refs['role_ids'] ?? [], $values['role_ids'] ?? []))),
            'use_product' => !empty($values['product_id']) && !empty($refs['use_product']),
            'reference_file_ids' => array_values(array_unique(array_intersect($refs['reference_file_ids'] ?? [], $images))),
        ];
    }

    /** 参考图和视频只作为附加项。不能占用已绑定的角色、场景、商品或音色名额。 */
    public static function modes(array $catalog, array $options, array $counts, string $relation, int $priorSeconds): array
    {
        if (!in_array($relation, ['match', 'angle'], true)) {
            return [];
        }
        $provider = $options['provider'];
        $model = $options['model'];
        $size = $options['size'];
        $video = [];
        foreach ($catalog['models'] ?? [] as $entry) {
            if (($entry['id'] ?? null) !== $model) {
                continue;
            }
            foreach ($entry['providers'] ?? [] as $offer) {
                if (($offer['id'] ?? null) === $provider) {
                    $video = $offer['model_metadata']['video'] ?? [];
                    break 2;
                }
            }
        }
        $limits = $video['limits'] ?? [];
        $features = $video['features'] ?? [];
        $accepts = static function (int $images, int $videos) use ($catalog, $provider, $model, $size, $counts): bool {
            try {
                ModelHubCatalogService::videoReferenceSku($catalog, $provider, $model, $size,
                    $counts['image'] + $images, $counts['video'] + $videos, $counts['audio']);
                return true;
            } catch (InvalidArgumentException | RuntimeException) {
                return false;
            }
        };
        $modes = [];
        if ($relation === 'match' && ($features['first_frame_image'] ?? false) === true
            && (!array_sum($counts) || ($features['first_frame_with_references'] ?? false) === true)
            && $accepts(0, 0)) {
            $modes[] = 'first_frame';
        }
        if ($accepts(1, 0)) {
            $modes[] = 'image';
        }
        // 不把原视频当作剪辑输入。只有时长、输入组合和计费规格均适配时才用视频参考。
        $combined = (int)($limits['max_combined_video_seconds'] ?? 0);
        if ($relation === 'match' && !$counts['video'] && $priorSeconds > 0
            && $priorSeconds <= ($limits['max_reference_video_seconds'] ?? 0)
            && (!$combined || $priorSeconds + $options['seconds'] <= $combined)
            && $accepts(0, 1)) {
            $modes[] = 'video';
        }
        return $modes;
    }

    /** 视频参考走独立 SKU。仅在目录按输出秒计费、与原预占相同且能锁定版本时允许自动加入。 */
    public static function videoQuote(array $catalog, array $options, array $counts, array $approved): ?array
    {
        $sku = ModelHubCatalogService::videoReferenceSku($catalog, $options['provider'], $options['model'],
            $options['size'], $counts['image'], 1, $counts['audio']);
        $rate = $sku['rates'][0] ?? [];
        if (($rate['metric'] ?? '') !== 'video_seconds'
            || (int)$rate['price_nano'] * $options['seconds'] !== $approved['estimated_amount_nano']) {
            return null;
        }
        return ['sku_id' => $sku['id'], 'price_version' => $sku['version'], 'provider' => $options['provider'],
            'estimated_amount_nano' => $approved['estimated_amount_nano']];
    }

    public static function link(int $user, array $input, array $options, array $context, array $counts, array $quote): array
    {
        $previous = $context['previous'];
        $current = $context['current'];
        $paired = MiniDramaLibrary::id($input['previous_shot_id'] ?? null);
        if ($paired && $paired !== ($previous['id'] ?? null)) {
            throw new InvalidArgumentException('分镜顺序已变化，请重新获取报价');
        }
        if (!$previous || !in_array($context['relation'], ['match', 'angle'], true)
            || array_diff($previous['role_ids'], $current['role_ids'])
            || ($previous['use_product'] && !$current['use_product'])) {
            return [];
        }

        // 同批次绑定前段新回执，单独重做时只考虑相邻分镜最新一次匹配的成片。
        $job = $paired ? null : self::latest($user, $options['project_id'], $previous['id']);
        if (!$paired && (!$job || $job['status'] !== 'completed' || !self::matches($job, $context))) {
            return [];
        }
        $seconds = $job ? (int)($job['input_json']['seconds'] ?? 0) : (int)ceil($previous['duration_ms'] / 1000);
        $catalog = ModelHubCatalogService::snapshot();
        $modes = self::modes($catalog, $options, $counts, $context['relation'], $seconds);
        $video = null;
        if (in_array('video', $modes, true)) {
            $video = self::videoQuote($catalog, $options, $counts, $quote);
            if (!$video) {
                $modes = array_values(array_diff($modes, ['video']));
            }
        }
        if (!$modes) {
            return [];
        }
        return ['shot_id' => $previous['id'], 'job_id' => $paired ? 0 : (int)$job['id'],
            'signature' => $context['previous_signature'], 'modes' => $modes] + ($video ? ['video_quote' => $video] : []);
    }

    public static function bind(int $user, array $input, array $options, array $context, array $link): array
    {
        if (!$link) {
            return [];
        }
        $jobId = $link['job_id'] ?: MiniDramaLibrary::id($input['previous_job_id'] ?? null);
        $job = self::latest($user, $options['project_id'], $link['shot_id']);
        if (!$jobId || !$job || (int)$job['id'] !== $jobId || !self::matches($job, $context)
            || $context['previous_signature'] !== $link['signature']) {
            throw new InvalidArgumentException('前段视频与当前剧本不匹配，请重新获取报价');
        }
        $link['job_id'] = $jobId;
        return $link + ['phase' => 'waiting'];
    }

    private static function latest(int $user, int $project, int $shot): ?MiniDramaJob
    {
        return MiniDramaJob::where(['user_id' => $user, 'project_id' => $project, 'shot_id' => $shot,
            'action' => 'shot_video'])->order('id', 'desc')->find();
    }

    public static function matches(MiniDramaJob $job, array $context): bool
    {
        $input = $job['input_json'];
        $prior = $context['previous'];
        if (!$prior || $prior['id'] !== (int)$job['shot_id']
            || (isset($input['shot_signature']) && $input['shot_signature'] !== $context['previous_signature'])) {
            return false;
        }
        // 角色、商品 ID 不变时也可能已经重画、换封面。核对实际文件，避免把旧外观重新带入。
        $user = (int)$job['user_id'];
        $projectId = (int)$job['project_id'];
        $shot = MiniDramaShot::where(['id' => $prior['id'], 'project_id' => $projectId, 'user_id' => $user])
            ->whereNull('delete_time')->find();
        if (!$shot) {
            return false;
        }
        try {
            $sources = MiniDramaVideoReferences::sources($user, MiniDramaScripts::project($user, $projectId), $shot);
            $manifest = MiniDramaVideoReferences::manifest($sources);
        } catch (InvalidArgumentException | RuntimeException) {
            return false;
        }
        $saved = $input['reference_assets'] ?? [];
        ksort($manifest);
        ksort($saved);
        if ($saved !== $manifest) {
            return false;
        }
        if (isset($input['shot_signature'])) {
            return true;
        }
        // 老任务没有指纹。按当时的素材编号规则还原全部正文、图例和台词，逐字匹配才允许复用。
        $text = trim($prior['prompt_template']);
        if (trim($prior['dialogue']) !== '') {
            $text .= "\n台词：" . trim($prior['dialogue']);
        }
        return $text !== '' && MiniDramaVideoReferences::prompt($text, $sources) === ($input['prompt'] ?? null);
    }
}
