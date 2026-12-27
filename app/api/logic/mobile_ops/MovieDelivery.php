<?php
declare(strict_types=1);

namespace app\api\logic\mobile_ops;

use app\common\service\storage\StorageConfigService;
use OSS\OssClient;
use think\facade\Db;

/** 本机没有公网域名时，使用站点既有的私有对象和短签名。报价阶段只构造占位地址。 */
final class MovieDelivery
{
    private static function config(int $tenant): array
    {
        try {
            $cfg = StorageConfigService::getEffectiveConfig($tenant);
            if (($cfg['default'] ?? '') !== 'aliyun' || !class_exists(OssClient::class)) {
                return [];
            }
            $a = $cfg['engine']['aliyun'] ?? [];
            foreach (['access_key', 'secret_key', 'bucket', 'domain'] as $k) {
                if (empty($a[$k])) {
                    return [];
                }
            }
            $a['domain'] = rtrim($a['domain'], '/');
            $host = (string) parse_url($a['domain'], PHP_URL_HOST);
            if (
                $a['domain'] !== 'https://' . $host ||
                !str_contains($host, '.') ||
                !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
                filter_var($host, FILTER_VALIDATE_IP)
            ) {
                return [];
            }
            $a['destination'] = hash('sha256', $a['domain'] . '/' . $a['bucket']);
            return $a;
        } catch (\Throwable) {
            return [];
        }
    }

    public static function available(int $tenant): bool
    {
        return self::config($tenant) !== [];
    }

    private static function client(array $a): OssClient
    {
        $oss = new OssClient($a['access_key'], $a['secret_key'], $a['domain'], true);
        $oss->setConnectTimeout(5);
        $oss->setTimeout(45);
        return $oss;
    }

    public static function native(Scope $s, array $d): bool
    {
        return $s->role === 'brand' &&
            !$d['recording'] &&
            count(array_filter($d['clips'], fn($c) => !empty($c['pc']))) === count($d['clips']);
    }

    public static function link(array $row, int $position, bool $live): string
    {
        $tenant = (int) $row['tenant_id'];
        $cfg = self::config($tenant);
        Problem::need($cfg, '本站还未配置可供模型读取的私有存储或 HTTPS 素材域名');
        [$ext, $type] = match ($position) {
            100 => ['mp3', 'audio/mpeg'],
            101 => ['mp4', 'video/mp4'],
            default => ['jpg', 'image/jpeg'],
        };
        $key = 'mobile-creation/tmp/' . bin2hex(random_bytes(24)) . '.' . $ext;
        if (!$live) {
            return $cfg['domain'] . '/' . $key;
        }
        [$path, $mime] = self::source($row, $position);
        Problem::need($mime === $type && is_file($path), '原素材已失效');
        try {
            $oss = self::client($cfg);
            Db::name('mobile_movie_delivery')->insert([
                'object_key' => $key,
                'tenant_id' => $tenant,
                'movie_id' => $row['id'],
                'revision' => $row['revision'],
                'expires_at' => time() + 3900,
                'destination' => $cfg['destination'],
            ]);
            $oss->uploadFile($cfg['bucket'], $key, $path, [
                OssClient::OSS_CONTENT_TYPE => $type,
                OssClient::OSS_HEADERS => [
                    OssClient::OSS_OBJECT_ACL => OssClient::OSS_ACL_TYPE_PRIVATE,
                    'x-oss-forbid-overwrite' => 'true',
                ],
            ]);
            $url = $oss->signUrl($cfg['bucket'], $key, 3600, OssClient::OSS_HTTP_GET);
            Problem::need(
                str_starts_with($url, $cfg['domain'] . '/' . $key . '?') && parse_url($url, PHP_URL_QUERY),
                '私有素材签名失败',
            );
            return $url;
        } catch (\Throwable) {
            throw new Problem('临时素材上传或签名失败，请检查站点存储权限');
        }
    }

    public static function source(array $row, int $pos): array
    {
        $s = MovieSpec::scope($row);
        Problem::allow($s->ai);
        $d = MovieSpec::read($row);
        if ($d['store']) {
            $s->store($d['store']);
        }
        if ($pos === 100) {
            return [(new Recordings($s))->get($d['recording'])['path'], 'audio/mpeg'];
        }
        $lib = new Library($s);
        if ($pos === 101) {
            $id = (int) ($d['sourceAsset'] ?? $row['asset_id']);
            $asset = $s
                ->rows('asset')
                ->where(['author' => $s->memberId, 'id' => $id])
                ->whereNull('deleted_at')
                ->find();
            Problem::allow($id && $asset && !empty($d['edit']['id']) && $d['kind'] === 'avatar', '找不到剪辑原片');
            $part = $lib->media($id, 1);
            Problem::allow($part['video']);
            return [$part['path'], 'video/mp4'];
        }
        $part = $d['clips'][$pos] ?? null;
        Problem::allow($part && !$part['video']);
        return [$lib->media($part['id'], $part['revision'])['path'], 'image/jpeg'];
    }

    public static function release(array $row): void
    {
        $where = ['tenant_id' => $row['tenant_id'], 'movie_id' => $row['id'], 'revision' => $row['revision']];
        Db::name('mobile_movie_ref')->where($where)->delete();
        Db::name('mobile_movie_delivery')
            ->where($where)
            ->update(['expires_at' => time()]);
    }

    public static function cleanup(): void
    {
        $q = Db::name('mobile_movie_delivery')->where('expires_at', '<=', time())->order('expires_at')->limit(8);
        foreach ($q->select() as $r) {
            $key = $r['object_key'];
            $cfg = self::config((int) $r['tenant_id']);
            try {
                if (
                    !$cfg ||
                    !hash_equals($cfg['destination'], $r['destination']) ||
                    !preg_match('~^mobile-creation/tmp/[a-f0-9]{48}\.(jpg|mp3|mp4)$~D', $key)
                ) {
                    throw new \RuntimeException();
                }
                self::client($cfg)->deleteObject($cfg['bucket'], $key);
                Db::name('mobile_movie_delivery')->where('object_key', $key)->delete();
            } catch (\Throwable) {
                Db::name('mobile_movie_delivery')
                    ->where('object_key', $key)
                    ->update(['expires_at' => time() + 600]);
            }
        }
    }
}
