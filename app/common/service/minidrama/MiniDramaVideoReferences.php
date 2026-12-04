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
    private const KINDS = ['角色' => 'role', '商品' => 'product', '图片' => 'image'];

    public static function sources(int $user, MiniDramaProject $project, MiniDramaShot $shot): array
    {
        $values = (array)($project['form_values_json'] ?? []);
        $bindings = (array)($shot['bindings_json'] ?? []);
        $projectRoles = array_map('intval', (array)($values['role_ids'] ?? []));
        $projectFiles = array_map('intval', (array)($values['reference_file_ids'] ?? []));
        $projectProduct = MiniDramaLibrary::id($values['product_id'] ?? null);
        $attached = ['role' => (array)($bindings['role_ids'] ?? []), 'image' => (array)($bindings['reference_file_ids'] ?? [])];
        [$mentions, $aliases] = self::mentions($user, $shot, ['role' => $projectRoles, 'image' => $projectFiles,
            'product' => $projectProduct === null ? [] : [$projectProduct]], $attached);
        $roles = array_values(array_unique(array_intersect(
            array_merge($attached['role'], $mentions['role']), $projectRoles
        )));
        $usesProduct = ($bindings['use_product'] ?? false) === true || $mentions['product'] !== [];
        $productId = $usesProduct ? $projectProduct : null;
        $fileIds = array_values(array_unique(array_intersect(
            array_merge($attached['image'], $mentions['image']), $projectFiles
        )));
        $sources = MiniDramaLibrary::videoCovers($user, $roles, $productId);
        foreach (MiniDramaReferenceMaterials::imageFiles($user, $fileIds) as $file) {
            $sources['image:' . $file['id']] = ['name' => (string)$file['name'], 'asset' => $file];
        }
        foreach ($mentions['image'] as $id) {
            if (!isset($sources['image:' . $id])) {
                throw new InvalidArgumentException('分镜中的 @图片 引用必须是图片素材');
            }
        }
        foreach ($aliases as $sourceKey => $tokens) {
            $sources[$sourceKey]['mention_aliases'] = $tokens;
        }
        return $sources;
    }

    private static function mentions(int $user, MiniDramaShot $shot, array $authorized, array $attached): array
    {
        // 旧版模板或 AI 起草可能只保存了正文中的标记，仍按当前项目的关联校验使用范围。
        preg_match_all(MiniDramaMaterialMentions::PATTERN, (string)$shot['prompt_template'] . "\n" . (string)$shot['dialogue'],
            $matches, PREG_SET_ORDER);
        $mentions = ['role' => [], 'product' => [], 'image' => []];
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
        $images = array_filter(MiniDramaReferenceMaterials::mentionDetails($user, $ids),
            static fn(array $file): bool => $file['kind'] === 'image');
        return array_column($images, 'name', 'id');
    }

    public static function manifest(array $sources): array
    {
        return array_map(static function (array $source): array {
            $asset = $source['asset'];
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
        $numbers = array_flip(array_keys($sources));
        $aliases = [];
        $names = [];
        foreach ($sources as $key => $source) {
            foreach ($source['mention_aliases'] ?? [] as $token) {
                $aliases[$token] = $numbers[$key];
            }
            $name = preg_replace('/\s+/u', ' ', $source['name']) ?? '';
            $names[] = '图片' . ($numbers[$key] + 1) . '为' . $name;
        }
        $prompt = preg_replace_callback(MiniDramaMaterialMentions::PATTERN,
            static function (array $match) use ($numbers, $aliases): string {
                $kind = self::KINDS[$match[1]] ?? null;
                $index = $aliases[$match[0]] ?? ($kind === null ? null : ($numbers[$kind . ':' . $match[2]] ?? null));
                return $index === null ? $match[0] : '图片' . ($index + 1);
            }, $prompt) ?? $prompt;
        return '参考图对应：' . implode('；', $names) . "。\n" . $prompt;
    }

    public static function urls(array $sources): array
    {
        $urls = [];
        foreach ($sources as $source) {
            $asset = $source['asset'];
            $url = $asset instanceof MiniDramaAsset
                ? MiniDramaLibrary::assetDto($asset, signedUrlTtlSeconds: self::URL_TTL_SECONDS)['url']
                : FileService::getFileUrlByStorage((string)$asset['uri'], (string)$asset['storage_scope'],
                    (string)$asset['storage_engine'], (string)$asset['storage_domain'], self::URL_TTL_SECONDS);
            $parts = parse_url($url);
            if (empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidArgumentException('分镜参考图片暂时无法读取，请重新选择素材');
            }
            $urls[] = $url;
        }
        return $urls;
    }
}
