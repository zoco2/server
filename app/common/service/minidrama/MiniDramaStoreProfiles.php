<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

use InvalidArgumentException;
use RuntimeException;
use think\db\exception\PDOException;
use think\db\Query;
use think\facade\Db;

final class MiniDramaStoreProfiles
{
    private const TABLE = 'minidrama_store_profile';
    private const FIELDS = ['name' => 100, 'address' => 255, 'business_hours' => 64, 'intro' => 1000, 'logo_url' => 500];
    private const OFFSET = 4_503_599_627_370_496;

    private static function fields(string $table): array
    {
        try {
            $query = Db::name($table);
            return $query->getConnection()->getTableFields($query->getTable());
        } catch (PDOException $error) {
            if (($error->getData()['PDO Error Info']['SQLSTATE'] ?? '') !== '42S02') {
                throw $error;
            }
        } catch (\PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') {
                throw $error;
            }
        }
        return [];
    }

    public static function available(): bool
    {
        return in_array('media_json', self::fields(self::TABLE), true);
    }

    private static function scope(int $user): array
    {
        $tenant = (int)(request()->tenantId ?? 0);
        if ($tenant <= 0 || $user <= 0) {
            throw new InvalidArgumentException('请先登录');
        }
        $owner = Db::name('tenant')->where('id', $tenant)->whereNull('delete_time')->field('sn,tactics')->find();
        if (!$owner) {
            throw new InvalidArgumentException('租户不存在');
        }
        $table = 'merchant_store';
        if ((int)$owner['tactics'] === 1) {
            if (!preg_match('/\A[a-zA-Z0-9_]+\z/', (string)$owner['sn'])) {
                throw new RuntimeException('租户分表标识无效');
            }
            $table .= '_' . $owner['sn'];
        }
        return [$tenant, self::fields($table) ? $table : null];
    }

    private static function profiles(int $tenant, int $user): Query
    {
        return Db::name(self::TABLE)->where(['tenant_id' => $tenant, 'user_id' => $user])->whereNull('delete_time');
    }

    public static function directory(int $user): Query
    {
        [$tenant, $merchant] = self::scope($user);
        $enabled = self::available();
        $parts = [];
        if ($enabled) {
            $query = self::profiles($tenant, $user)->whereNull('merchant_store_id');
            $parts[] = $query->fieldRaw('CAST(id + ' . self::OFFSET . " AS SIGNED) AS id, name, '' AS province, '' AS city, '' AS district,
                address, intro, business_hours, logo_url, media_json")->buildSql(false);
        }
        if ($merchant) {
            $query = Db::name($merchant)->alias('s')->where(['s.tenant_id' => $tenant, 's.user_id' => $user])
                ->whereNull('s.delete_time');
            $fields = 's.id,s.name,s.province,s.city,s.district,s.address,s.intro,s.business_hours,s.logo_url,NULL AS media_json';
            if ($enabled) {
                $query->leftJoin(self::TABLE . ' p', 'p.tenant_id=s.tenant_id AND p.user_id=s.user_id AND p.merchant_store_id=s.id')
                    ->whereNull('p.delete_time');
                $fields = "s.id,COALESCE(p.name,s.name) AS name,CASE WHEN p.id IS NULL THEN s.province ELSE '' END AS province,
                    CASE WHEN p.id IS NULL THEN s.city ELSE '' END AS city,CASE WHEN p.id IS NULL THEN s.district ELSE '' END AS district,
                    COALESCE(p.address,s.address) AS address,COALESCE(p.intro,s.intro) AS intro,
                    COALESCE(p.business_hours,s.business_hours) AS business_hours,COALESCE(p.logo_url,s.logo_url) AS logo_url,p.media_json";
            }
            $parts[] = $query->fieldRaw($fields)->buildSql(false);
        }
        if (!$parts) {
            throw new RuntimeException('门店资料库尚未启用');
        }
        return Db::table('(' . implode(' UNION ALL ', $parts) . ') stores');
    }

    public static function owned(int $user, int $id, bool $lock): array
    {
        [$tenant, $merchant] = self::scope($user);
        $base = $merchant ? Db::name($merchant)->where(['tenant_id' => $tenant, 'user_id' => $user, 'id' => $id])
            ->whereNull('delete_time')->field('id,name,province,city,district,address,intro,business_hours,logo_url')
            ->lock($lock)->find() : null;
        $profile = null;
        if (self::available()) {
            if ($id > self::OFFSET) {
                $profile = self::profiles($tenant, $user)->whereNull('merchant_store_id')
                    ->where('id', $id - self::OFFSET)->lock($lock)->find();
                if ($profile && $base) {
                    throw new InvalidArgumentException('门店编号冲突');
                }
            }
            if ($base) {
                $profile = Db::name(self::TABLE)->where(['tenant_id' => $tenant, 'user_id' => $user, 'merchant_store_id' => $id])
                    ->lock($lock)->find();
                if (isset($profile['delete_time'])) {
                    throw new InvalidArgumentException('门店已移除');
                }
            }
        }
        if ($profile) {
            return ['id' => $id, 'profile_id' => (int)$profile['id'], 'province' => '', 'city' => '', 'district' => ''] + $profile;
        }
        return $base ?? throw new InvalidArgumentException('门店不存在或无权使用');
    }

    private static function text(mixed $value, int $limit, bool $required = false): string
    {
        if (!is_string($value) || ($required && trim($value) === '') || mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($required ? "请填写 {$limit} 字以内的名称" : "请输入 {$limit} 字以内的内容");
        }
        return trim($value);
    }

    public static function normalize(array $input): array
    {
        $fields = [];
        foreach (self::FIELDS as $key => $limit) {
            $fields[$key] = self::text($input[$key] ?? '', $limit, $key === 'name');
        }
        $logo = $fields['logo_url'];
        if ($logo !== '' && !preg_match('~^/?uploads/[^?#\s]+$~uD', $logo)) {
            $url = parse_url($logo);
            if (!in_array($url['scheme'] ?? null, ['http', 'https'], true) || empty($url['host'])
                || isset($url['user']) || isset($url['pass']) || preg_match('/[\x00-\x1F]/', $logo)) {
                throw new InvalidArgumentException('门店标志地址无效');
            }
        }
        $items = array_key_exists('specialties', $input) ? $input['specialties'] : [];
        if (!is_array($items) || !array_is_list($items) || count($items) > 6) {
            throw new InvalidArgumentException('特色产品最多 6 项');
        }
        $media = [];
        $scenes = [];
        foreach (['storefront_file_ids', 'interior_file_ids', 'other_file_ids'] as $key) {
            $files = array_key_exists($key, $input) ? $input[$key] : [];
            $ids = MiniDramaReferenceMaterials::normalizeIds($files);
            if (count($ids) !== count($files) || array_intersect($ids, $scenes)) {
                throw new InvalidArgumentException('门店实景图不能重复');
            }
            $media[$key] = $ids;
            array_push($scenes, ...$ids);
        }
        if (count($scenes) > 9) {
            throw new InvalidArgumentException('门店实景图最多 9 张');
        }
        $media['specialties'] = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('特色产品资料无效');
            }
            $media['specialties'][] = [
                'name' => self::text($item['name'] ?? '', 100, true),
                'description' => self::text($item['description'] ?? '', 300),
                'file_id' => MiniDramaLibrary::id($item['file_id'] ?? null),
            ];
        }
        return [$fields, $media, $scenes];
    }

    public static function write(int $user, ?array $row, array $fields, array $media): int
    {
        $tenant = (int)request()->tenantId;
        $data = $fields + ['media_json' => json_encode($media, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'update_time' => time()];
        if (isset($row['profile_id'])) {
            self::profiles($tenant, $user)->where('id', $row['profile_id'])->update($data);
            return $row['id'];
        }
        [$tenant, $merchant] = self::scope($user);
        $id = (int)Db::name(self::TABLE)->insertGetId($data + [
            'tenant_id' => $tenant, 'user_id' => $user, 'merchant_store_id' => $row['id'] ?? null, 'create_time' => time(),
        ]);
        if ($row) {
            return (int)$row['id'];
        }
        if ($id <= 0 || $id >= self::OFFSET || ($merchant && Db::name($merchant)->where([
            'tenant_id' => $tenant, 'user_id' => $user, 'id' => self::OFFSET + $id,
        ])->value('id'))) {
            throw new RuntimeException('门店编号冲突');
        }
        return self::OFFSET + $id;
    }
}
