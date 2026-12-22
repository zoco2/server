<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\model\minidrama\MiniDramaAsset;
use app\common\model\minidrama\MiniDramaProject;
use app\common\model\minidrama\MiniDramaShot;
use app\common\service\FileService;
use InvalidArgumentException;

final class MiniDramaVideoReferences
{
    private const URL_TTL_SECONDS = 3600;
    private const KINDS = ['角色' => 'role', '商品' => 'product', '图片' => 'image', '视频' => 'video', '音频' => 'audio'];

    public static function sources(int $user, MiniDramaProject $project, MiniDramaShot $shot): array
    {
        $values = (array)($project['form_values_json'] ?? []);
        $bindings = (array)($shot['bindings_json'] ?? []);
        $projectRoles = array_map('intval', (array)($values['role_ids'] ?? []));
        $projectFiles = array_map('intval', (array)($values['reference_file_ids'] ?? []));
        $projectProduct = MiniDramaLibrary::id($values['product_id'] ?? null);
        $attachedFiles = (array)($bindings['reference_file_ids'] ?? []);
        $attached = ['role' => (array)($bindings['role_ids'] ?? [])]
            + array_fill_keys(array_keys(MiniDramaMaterialMentions::FILE_LABELS), $attachedFiles);
        $authorized = ['role' => $projectRoles, 'product' => $projectProduct === null ? [] : [$projectProduct]]
            + array_fill_keys(array_keys(MiniDramaMaterialMentions::FILE_LABELS), $projectFiles);
        [$mentions, $aliases] = self::mentions($user, $shot, $authorized, $attached);
        $roles = array_values(array_unique(array_intersect(
            array_merge($attached['role'], $mentions['role']), $projectRoles
        )));
        $usesProduct = ($bindings['use_product'] ?? false) === true || $mentions['product'] !== [];
        $productId = $usesProduct ? $projectProduct : null;
        $fileIds = array_values(array_unique(array_intersect(
            array_merge($attachedFiles, $mentions['image'], $mentions['video'], $mentions['audio']), $projectFiles
        )));
        $sources = MiniDramaLibrary::videoCovers($user, $roles, $productId);
        foreach (MiniDramaReferenceMaterials::generationFiles($user, $fileIds) as $file) {
            $kind = MiniDramaReferenceMaterials::FILE_KINDS[(int)$file['type']];
            $sources[$kind . ':' . $file['id']] = ['name' => (string)$file['name'], 'asset' => $file, 'kind' => $kind];
        }
        foreach (MiniDramaMaterialMentions::FILE_LABELS as $kind => $label) {
            foreach ($mentions[$kind] as $id) {
                if (!isset($sources[$kind . ':' . $id])) {
                    throw new InvalidArgumentException('分镜中的 @' . $label . ' 引用必须是' . $label . '素材');
                }
            }
        }
        foreach ($aliases as $sourceKey => $tokens) {
            $sources[$sourceKey]['mention_aliases'] = $tokens;
        }
        $storeId = $values['store_id'] ?? null;
        $token = MiniDramaMaterialMentions::storeToken($shot['prompt_template'] . "\n" . $shot['dialogue'], $storeId);
        if ($token !== null || !empty($bindings['use_store'])) {
            if ($storeId === null) {
                throw new InvalidArgumentException('请先为剧本关联门店');
            }
            $sources['store:' . $storeId] = self::storeSource($user, $storeId, (string)$shot['prompt_template'], $sources);
        }
        return $sources;
    }

    public static function storeSource(int $user, int $storeId, string $prompt, array &$sources = []): array
    {
        $material = MiniDramaStores::generation($user, $storeId, $prompt);
        [$store, $photo, $file] = $material;
        $label = ($material[3] ?? '') ?: '门店实景';
        $details = [$store, $file['uri'] ?? null, $file['storage_scope'] ?? null,
            $file['storage_engine'] ?? null, $file['storage_domain'] ?? null];
        $identity = [(int)($photo['id'] ?? 0), (int)($photo['file_id'] ?? 0),
            hash('sha256', json_encode($details, JSON_THROW_ON_ERROR))];
        foreach ($photo ? $sources : [] as $key => $source) {
            $asset = $source['asset'];
            if ($key === 'image:' . $photo['file_id'] || ($asset instanceof MiniDramaAsset
                && (int)$asset['user_id'] === $user && (int)$asset['file_id'] === (int)$photo['file_id'])) {
                $sources[$key]['name'] .= '（' . $label . '）';
                $file = null;
                break;
            }
        }
        return [
            'name' => $label, 'store' => $store, 'asset' => $file, 'store_identity' => $identity,
        ];
    }

    private static function mentions(int $user, MiniDramaShot $shot, array $authorized, array $attached): array
    {
        // 旧版模板或 AI 起草可能只保存了正文中的标记，仍按当前项目的关联校验使用范围。
        preg_match_all(MiniDramaMaterialMentions::PATTERN, (string)$shot['prompt_template'] . "\n" . (string)$shot['dialogue'],
            $matches, PREG_SET_ORDER);
        $mentions = array_fill_keys(self::KINDS, []);
        $aliases = [];
        $namesByKind = [];
        foreach ($matches as [$token, $label, $rawId, $name]) {
            if (!isset(self::KINDS[$label])) {
                continue;
            }
            $kind = self::KINDS[$label];
            $id = MiniDramaLibrary::id($rawId);
            if (!in_array($id, $authorized[$kind], true)) {
                $resolved = null;
                if ($id !== null && !empty($attached[$kind])) {
                    $namesByKind[$kind] ??= self::materialNames($user, $kind, $authorized[$kind]);
                    $resolved = MiniDramaMaterialMentions::uniqueNamedId($namesByKind[$kind], $name);
                }
                // 只找回已绑定到本分镜的同名素材，避免重新引用已移除或仅在项目内的资料。
                if ($resolved === null || !in_array($resolved, array_map('intval', $attached[$kind]), true)) {
                    throw new InvalidArgumentException('分镜中的 @' . $label . ' 引用已失效，请重新选择素材');
                }
                $id = $resolved;
                $aliases[$kind . ':' . $id][] = $token;
            }
            $mentions[$kind][] = $id;
        }
        return [$mentions, $aliases];
    }

    private static function materialNames(int $user, string $kind, array $ids): array
    {
        if ($kind === 'role') {
            $roles = MiniDramaLibrary::scriptReferenceDetails($user, $ids, null)['role_references'];
            return array_map(static fn(array $role): string => $role['name'], $roles);
        }
        $files = array_filter(MiniDramaReferenceMaterials::mentionDetails($user, $ids),
            static fn(array $file): bool => $file['kind'] === $kind);
        return array_column($files, 'name', 'id');
    }

    public static function manifest(array $sources): array
    {
        return array_map(static function (array $source): array {
            $asset = $source['asset'];
            if (isset($source['store'])) {
                return $source['store_identity'];
            }
            $fileIdentity = $asset instanceof MiniDramaAsset ? (int)$asset['file_id'] : hash('sha256', json_encode([
                $asset['uri'], $asset['storage_scope'], $asset['storage_engine'], $asset['storage_domain'],
            ], JSON_THROW_ON_ERROR));
            return [(int)$asset['id'], $fileIdentity];
        }, $sources);
    }

    public static function prompt(string $prompt, array $sources): string
    {
        if ($sources === []) {
            return $prompt;
        }
        $counts = array_fill_keys(array_keys(MiniDramaMaterialMentions::FILE_LABELS), 0);
        $markers = [];
        $aliases = [];
        $names = [];
        $store = null;
        foreach ($sources as $key => $source) {
            if (isset($source['store'])) {
                $store = $source['store'];
                if (!$source['asset']) {
                    continue;
                }
            }
            $kind = $source['kind'] ?? 'image';
            $marker = MiniDramaMaterialMentions::FILE_LABELS[$kind] . ++$counts[$kind];
            $markers[$key] = $marker;
            foreach ($source['mention_aliases'] ?? [] as $token) {
                $aliases[$token] = $marker;
            }
            $name = preg_replace('/\s+/u', ' ', $source['name']) ?? '';
            $names[] = $marker . '为' . $name;
        }
        $prompt = preg_replace_callback(MiniDramaMaterialMentions::PATTERN,
            static function (array $match) use ($markers, $aliases): string {
                $kind = self::KINDS[$match[1]];
                return $aliases[$match[0]] ?? $markers[$kind . ':' . $match[2]] ?? $match[0];
            }, $prompt) ?? $prompt;
        if ($store) {
            $prompt = preg_replace_callback(MiniDramaMaterialMentions::STORE, static fn(): string => $store['name'], $prompt);
            $details = [];
            foreach (['name' => '名称', 'address' => '地址', 'intro' => '简介', 'business_hours' => '营业时间', 'specialty_products' => '特色产品'] as $key => $label) {
                if (($store[$key] ?? '') !== '' && ($key !== 'name' || !str_contains($prompt, $store[$key]))) {
                    $details[] = $label . '：' . preg_replace('/\s+/u', ' ', $store[$key]);
                }
            }
            if ($details) {
                $prompt = '【门店资料】' . implode('；', $details) . "\n" . $prompt;
            }
        }
        $heading = $counts['video'] || $counts['audio'] ? '参考素材对应：' : '参考图对应：';
        return ($names ? $heading . implode('；', $names) . "。\n" : '') . $prompt;
    }

    public static function counts(array $sources): array
    {
        $counts = array_fill_keys(array_keys(MiniDramaMaterialMentions::FILE_LABELS), 0);
        foreach ($sources as $source) {
            if ($source['asset'] !== null) {
                $counts[$source['kind'] ?? 'image']++;
            }
        }
        return $counts;
    }

    public static function urls(array $sources): array
    {
        $urls = array_fill_keys(array_keys(MiniDramaMaterialMentions::FILE_LABELS), []);
        foreach ($sources as $source) {
            $asset = $source['asset'];
            if ($asset === null) {
                continue;
            }
            $url = $asset instanceof MiniDramaAsset
                ? MiniDramaLibrary::assetDto($asset, signedUrlTtlSeconds: self::URL_TTL_SECONDS)['url']
                : FileService::getFileUrlByStorage((string)$asset['uri'], (string)$asset['storage_scope'],
                    (string)$asset['storage_engine'], (string)$asset['storage_domain'], self::URL_TTL_SECONDS);
            $parts = parse_url($url);
            if (empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidArgumentException('分镜参考素材暂时无法读取，请重新选择素材');
            }
            $urls[$source['kind'] ?? 'image'][] = $url;
        }
        return $urls;
    }
}
