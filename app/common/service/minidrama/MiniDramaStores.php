<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use app\common\enum\FileEnum;
use app\common\model\minidrama\MiniDramaAsset;
use InvalidArgumentException;
use RuntimeException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaStores
{
    private const SCENES = 'store';
    private const PRODUCTS = 'store_specialty';

    private static function assets(int $user, array $ids, ?string $kind = null): Query
    {
        return MiniDramaAsset::where([
            'tenant_id' => (int)request()->tenantId, 'user_id' => $user, 'media_kind' => 'image',
        ])->whereIn('target_kind', $kind ? [$kind] : [self::SCENES, self::PRODUCTS])
            ->whereIn('target_id', $ids)->where('file_id', '>', 0)->order('output_no')->order('id');
    }

    public static function requireOwned(int $user, int $id, bool $lock = false): array
    {
        return MiniDramaStoreProfiles::owned($user, $id, $lock);
    }

    public static function list(int $user, array $input): array
    {
        $id = MiniDramaLibrary::id($input['id'] ?? null);
        $query = MiniDramaStoreProfiles::directory($user);
        if ($id !== null) {
            $query->where('id', $id);
        } else {
            $keyword = $input['keyword'] ?? '';
            if (!is_string($keyword) || mb_strlen($keyword, 'UTF-8') > 120) {
                throw new InvalidArgumentException('请输入 120 字以内的门店名称或地址');
            }
            if (trim($keyword) !== '') {
                $pattern = '%' . strtr(trim($keyword), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $where = [];
                $params = [];
                foreach (['name', 'province', 'city', 'district', 'address'] as $field) {
                    $where[] = "LOWER($field) LIKE LOWER(:store_$field) ESCAPE '!'";
                    $params['store_' . $field] = $pattern;
                }
                $query->whereRaw('(' . implode(' OR ', $where) . ')', $params);
            }
        }
        $page = $id ? 1 : min(1_000_000, MiniDramaLibrary::id($input['page_no'] ?? 1));
        $size = $id ? 1 : min(100, MiniDramaLibrary::id($input['page_size'] ?? 20));
        $count = (clone $query)->count();
        if ($id && $count > 1) {
            throw new InvalidArgumentException('门店编号冲突');
        }
        $rows = $query->order('id', 'desc')->page($page, $size)->select()->all();
        return ['items' => array_values(self::describe($user, $rows)), 'count' => $count];
    }

    public static function lookup(int $user, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) {
            return [];
        }
        return self::describe($user, MiniDramaStoreProfiles::directory($user)->whereIn('id', $ids)->select()->all());
    }

    private static function details(array $row): array
    {
        $address = array_map(static fn(string $field): string => trim((string)$row[$field]), ['province', 'city', 'district', 'address']);
        return [
            'id' => (int)$row['id'], 'name' => trim((string)$row['name']),
            'address' => implode('', array_unique($address)), 'intro' => trim((string)$row['intro']),
            'business_hours' => trim((string)$row['business_hours']),
        ];
    }

    private static function media(array $row): array
    {
        return json_decode($row['media_json'] ?? '{}', true, flags: JSON_THROW_ON_ERROR)
            + ['storefront_file_ids' => [], 'interior_file_ids' => [], 'other_file_ids' => [], 'specialties' => []];
    }

    private static function group(array $media, array $assets): array
    {
        $scenes = $assets[self::SCENES] ?? [];
        $images = ['storefront_images' => [], 'interior_images' => [], 'other_images' => []];
        foreach ($scenes as $fileId => $asset) {
            $group = in_array($fileId, $media['storefront_file_ids'], true) ? 'storefront_images'
                : (in_array($fileId, $media['interior_file_ids'], true) ? 'interior_images' : 'other_images');
            $images[$group][] = $asset;
        }
        $images['images'] = array_merge(...array_values($images));
        $images['specialties'] = [];
        foreach ($media['specialties'] as $item) {
            $images['specialties'][] = [
                'name' => $item['name'], 'description' => $item['description'],
                'image' => $assets[self::PRODUCTS][$item['file_id']] ?? null,
            ];
        }
        return $images;
    }

    private static function describe(int $user, array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $assets = self::assets($user, array_column($rows, 'id'))->whereNull('delete_time')->select()->toArray();
        $photos = MiniDramaReferenceMaterials::describe($user, array_unique(array_column($assets, 'file_id')));
        $files = array_column($photos, null, 'id');
        $images = [];
        foreach ($assets as $asset) {
            $file = $files[$asset['file_id']] ?? null;
            if (($file['kind'] ?? null) === 'image') {
                $images[$asset['target_id']][$asset['target_kind']][$file['id']] = [
                    'id' => (int)$asset['id'], 'file_id' => $file['id'], 'url' => $file['url'],
                ];
            }
        }
        $result = [];
        foreach ($rows as $row) {
            if (isset($result[(int)$row['id']])) {
                throw new InvalidArgumentException('门店编号冲突');
            }
            $result[(int)$row['id']] = self::details($row) + ['logo_url' => (string)$row['logo_url']]
                + self::group(self::media($row), $images[$row['id']] ?? []);
        }
        return $result;
    }

    public static function save(int $user, array $input): array
    {
        if (!MiniDramaStoreProfiles::available()) {
            throw new RuntimeException('门店资料表尚未升级');
        }
        $id = MiniDramaLibrary::id($input['id'] ?? null);
        [$fields, $media, $scenes] = MiniDramaStoreProfiles::normalize($input);
        $products = array_values(array_unique(array_filter(array_column($media['specialties'], 'file_id'))));
        return Db::transaction(static function () use ($user, $id, $fields, $media, $scenes, $products): array {
            $row = $id ? self::requireOwned($user, $id, true) : null;
            self::requireImages($user, array_unique([...$scenes, ...$products]));
            $id = MiniDramaStoreProfiles::write($user, $row, $fields, $media);
            self::replace($user, $id, self::SCENES, $scenes);
            self::replace($user, $id, self::PRODUCTS, $products);
            return self::describe($user, [self::requireOwned($user, $id)])[$id];
        });
    }

    public static function photos(int $user, array $input): array
    {
        $id = MiniDramaLibrary::id($input['id'] ?? null) ?? throw new InvalidArgumentException('请选择门店');
        $ids = MiniDramaReferenceMaterials::normalizeIds($input['file_ids'] ?? null);
        if (count($input['file_ids']) > 9) {
            throw new InvalidArgumentException('门店实景图最多 9 张');
        }
        return Db::transaction(static function () use ($user, $id, $ids): array {
            $store = self::requireOwned($user, $id, true);
            self::requireImages($user, $ids);
            if (isset($store['profile_id'])) {
                $media = self::media($store);
                $media['storefront_file_ids'] = array_values(array_intersect($ids, $media['storefront_file_ids']));
                $media['interior_file_ids'] = array_values(array_intersect($ids, $media['interior_file_ids']));
                $media['other_file_ids'] = array_values(array_diff($ids, $media['storefront_file_ids'], $media['interior_file_ids']));
                MiniDramaStoreProfiles::write($user, $store, [], $media);
                $store['media_json'] = json_encode($media, JSON_THROW_ON_ERROR);
            }
            self::replace($user, $id, self::SCENES, $ids);
            return self::describe($user, [$store])[$id];
        });
    }

    private static function replace(int $user, int $id, string $kind, array $ids): void
    {
        $positions = array_flip($ids);
        $assets = self::assets($user, [$id], $kind)->where(static function (Query $query) use ($ids) {
            $query->whereNull('delete_time');
            if ($ids) {
                $query->whereOr('file_id', 'in', $ids);
            }
        });
        foreach ($assets->lock(true)->select() as $asset) {
            $file = (int)$asset['file_id'];
            if (isset($positions[$file])) {
                $asset->save(['output_no' => $positions[$file] + 1, 'delete_time' => null]);
                unset($positions[$file]);
            } elseif ($asset['delete_time'] === null) {
                $asset->save(['delete_time' => time()]);
            }
        }
        foreach ($positions as $file => $index) {
            MiniDramaAsset::create([
                'user_id' => $user, 'target_kind' => $kind, 'target_id' => $id, 'media_kind' => 'image',
                'file_id' => $file, 'output_no' => $index + 1,
            ]);
        }
    }

    private static function requireImages(int $user, array $ids): array
    {
        $files = MiniDramaReferenceMaterials::generationFiles($user, $ids);
        foreach ($files as $file) {
            if ((int)$file['type'] !== FileEnum::IMAGE_TYPE) {
                throw new InvalidArgumentException('门店实景图仅支持图片');
            }
        }
        return $files;
    }

    private static function choose(array $media, string $prompt): array
    {
        $prompt = preg_replace('/^\h*(?:台词|对白|旁白|解说|口播)\h*[：:].*$/mu', '', $prompt);
        $prompt = preg_replace('/@(?:门店|(?:素材|图片)\d+)\h*「[^」\r\n]*」/u', '', $prompt);
        $action = '/特写|近景|展示|展现|呈现|聚焦|对准|端上|端出|端起|递上|拿起|拿出|举起|倒入|倒出|冲泡|品尝|品鉴|试吃|试喝|切开|拉丝|出锅|装盘|开箱|拆开/u';
        foreach (preg_split('/[。！？；!?\r\n;]+/u', $prompt) as $sentence) {
            if (!preg_match($action, $sentence)) {
                continue;
            }
            $best = null;
            foreach ($media['specialties'] as $item) {
                $position = mb_stripos($sentence, $item['name'], 0, 'UTF-8');
                if ($position === false) {
                    continue;
                }
                $score = [mb_strlen($item['name'], 'UTF-8'), -$position];
                if (!$best || $score > $best['score']) {
                    $best = $item + ['score' => $score];
                }
            }
            if ($best) {
                if ($best['image']) {
                    return [$best['image'], '特色产品「' . $best['name'] . '」'];
                }
                break;
            }
        }
        $inside = '内景|店内|店里|室内|进店|进入店内|大堂|大厅|前台|柜台|吧台|收银台|用餐区|餐桌|后厨|包间|包厢|货架';
        $outside = '门头|门面|外景|店外|室外|门口|招牌|街景|外观|外立面';
        // 衔接可能提到上一段的地点。与商家端预览一致，场景无法判断时才看全文。
        preg_match('/^\h*场景\h*[：:]([^\r\n]*)/mu', $prompt, $scene);
        $location = "/($inside)|$outside/u";
        if (!preg_match($location, $scene[1] ?? '', $match)) {
            preg_match($location, $prompt, $match);
        }
        if (!empty($match[1]) && $media['interior_images']) {
            return [$media['interior_images'][0], '内景'];
        }
        foreach (['storefront_images' => '门头', 'interior_images' => '内景', 'other_images' => '门店实景'] as $key => $label) {
            if ($media[$key]) {
                return [$media[$key][0], $label];
            }
        }
        return [null, ''];
    }

    private static function generationMaterials(int $user, int $id): array
    {
        $row = self::requireOwned($user, $id);
        $store = self::details($row);
        $assets = self::assets($user, [$id])->whereNull('delete_time')->select()->all();
        $files = array_map(static fn(MiniDramaAsset $asset): int => (int)$asset['file_id'], $assets);
        $valid = array_column(MiniDramaReferenceMaterials::mentionDetails($user, array_unique($files)), 'kind', 'id');
        $photos = [];
        foreach ($assets as $asset) {
            if (($valid[$asset['file_id']] ?? null) === 'image') {
                $photos[$asset['target_kind']][$asset['file_id']] = $asset;
            }
        }
        $media = self::group(self::media($row), $photos);
        $store['specialty_products'] = implode('；', array_map(static fn(array $item): string =>
            $item['name'] . ($item['description'] === '' ? '' : '：' . $item['description']), $media['specialties']));
        return [$store, $media];
    }

    /** 起草整片时按分类和档案顺序交付所有门头、内景。旧门店没有分类时沿用首张实景。 */
    public static function scriptReferences(int $user, int $id): array
    {
        [$store, $media] = self::generationMaterials($user, $id);
        $labels = [];
        foreach (['storefront_images' => '门店门头', 'interior_images' => '门店内景'] as $group => $label) {
            foreach ($media[$group] as $asset) {
                $labels[(int)$asset['file_id']] = $label;
            }
        }
        if (!$labels && $media['other_images']) {
            $labels[(int)$media['other_images'][0]['file_id']] = '门店实景';
        }
        return [$store, $labels];
    }

    public static function generation(int $user, int $id, string $prompt = ''): array
    {
        [$store, $media] = self::generationMaterials($user, $id);
        [$photo, $label] = self::choose($media, $prompt);
        $file = $photo ? self::requireImages($user, [(int)$photo['file_id']])[0] : null;
        return [$store, $photo, $file, $label];
    }
}
