<?php

namespace app\common\service\smart_edit;

use Exception;
use OSS\OssClient;
use app\common\service\ConfigService;

/**
 * 智能剪辑的阿里云配置。
 *
 * 完全独立：AccessKey / SecretKey / 地域 / Bucket / 域名 都在这里配置，
 * 不读取、不依赖任何其他存储设置。智能剪辑的素材与成片都放在这套配置指向的 Bucket 里。
 *
 * 配置保存在 la_config（type=smart_edit, name=aliyun），不新建表。
 */
class SmartEditImsConfigService
{
    private const TYPE = 'smart_edit';
    private const NAME = 'aliyun';

    /** 签名 URL 有效期：提交后要排队才开始拉取素材，放宽到 6 小时 */
    private const SIGNED_URL_TTL = 21600;

    /**
     * 读取原始配置（不做校验）。
     *
     * @return array{region:string,access_key:string,secret_key:string,bucket:string,domain:string,private_access:bool,output_prefix:string}
     */
    public static function getPlatform(): array
    {
        $data = ConfigService::getPlatform(self::TYPE, self::NAME, []);
        $data = is_array($data) ? $data : [];

        return [
            'region' => trim((string)($data['region'] ?? '')),
            'access_key' => trim((string)($data['access_key'] ?? '')),
            'secret_key' => trim((string)($data['secret_key'] ?? '')),
            'bucket' => trim((string)($data['bucket'] ?? '')),
            'domain' => trim((string)($data['domain'] ?? '')),
            'private_access' => !empty($data['private_access']),
            'output_prefix' => trim((string)($data['output_prefix'] ?? 'smart-edit-output')),
        ];
    }

    /**
     * 读取并校验，缺项时抛出可读提示。
     *
     * @throws Exception
     */
    public static function requirePlatform(): array
    {
        $config = self::getPlatform();

        $missing = [];
        if ($config['region'] === '') {
            $missing[] = '地域';
        }
        if ($config['access_key'] === '' || $config['secret_key'] === '') {
            $missing[] = 'AccessKey';
        }
        if ($config['bucket'] === '') {
            $missing[] = 'Bucket';
        }
        if ($config['domain'] === '') {
            $missing[] = '访问域名';
        }
        if ($missing !== []) {
            throw new Exception('请平台管理员在「基础配置 → 智能剪辑」填写：' . implode('、', $missing));
        }

        return $config;
    }

    public static function savePlatform(array $params): void
    {
        ConfigService::set(self::TYPE, self::NAME, self::normalizeInput($params));
    }

    private static function normalizeInput(array $params): array
    {
        return [
            'region' => trim((string)($params['region'] ?? '')),
            'access_key' => trim((string)($params['access_key'] ?? '')),
            'secret_key' => trim((string)($params['secret_key'] ?? '')),
            'bucket' => trim((string)($params['bucket'] ?? '')),
            'domain' => trim((string)($params['domain'] ?? '')),
            'private_access' => !empty($params['private_access']),
            'output_prefix' => trim((string)($params['output_prefix'] ?? '')) ?: 'smart-edit-output',
        ];
    }

    /** 后台读写直连 OSS。播放域名可能经过 CDN，回源时改写 HEAD 会导致签名失效。 */
    public static function originClient(array $config): OssClient
    {
        $region = (string)($config['region'] ?? '');
        if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $region)) {
            throw new Exception('智能剪辑 OSS 地域无效');
        }
        return new OssClient(
            (string)$config['access_key'],
            (string)$config['secret_key'],
            "https://oss-{$region}.aliyuncs.com"
        );
    }

    /** 只在提交 IMS 时签发，分镜转存后即可读取，无需等待 CDN 缓存更新。 */
    public static function signedOriginUrl(array $config, string $uri): string
    {
        return self::originClient($config)->signUrl(
            (string)$config['bucket'], ltrim($uri, '/'), self::SIGNED_URL_TTL, OssClient::OSS_HTTP_GET
        );
    }

    /**
     * 上传内容到这套配置指向的 Bucket。
     *
     * IMS 只能拉 OSS 上的在线资源，所以 TTS 产物、字幕附件这类后端生成的文件
     * 必须写进这套 Bucket，落到租户通用存储里 IMS 是读不到的。
     *
     * @param array  $config SmartEditImsConfigService::requirePlatform() 的结果
     * @param string $key    对象 key
     * @param string $content 文件二进制内容
     * @param string $mime   Content-Type，如 audio/mpeg
     */
    public static function putObject(array $config, string $key, string $content, string $mime = 'application/octet-stream'): void
    {
        $key = ltrim($key, '/');
        if ($key === '' || str_contains($key, '..')) {
            throw new Exception('对象 key 非法');
        }
        if ($content === '') {
            throw new Exception('上传内容为空');
        }

        try {
            self::originClient($config)->putObject((string)$config['bucket'], $key, $content, [
                OssClient::OSS_CONTENT_TYPE => $mime,
            ]);
        } catch (\OSS\Core\OssException $e) {
            throw new Exception('上传到阿里云 OSS 失败：' . $e->getMessage());
        }
    }

    /**
     * 生成后端产物的对象 key，按年月分目录，避免单目录文件过多。
     *
     * @param array  $config   SmartEditImsConfigService::requirePlatform() 的结果
     * @param string $prefix   业务前缀，如 dubbing
     * @param string $filename 文件名
     */
    public static function generatedKey(array $config, string $prefix, string $filename): string
    {
        $prefix = trim($prefix, '/') ?: 'smart-edit-generated';
        return $prefix . '/' . date('Ym') . '/' . ltrim($filename, '/');
    }

    /**
     * 对象 key -> 可被 IMS 拉取的完整地址。
     */
    public static function objectUrl(array $config, string $uri): string
    {
        $key = ltrim($uri, '/');
        if (!empty($config['private_access'])) {
            $client = new OssClient(
                (string)$config['access_key'],
                (string)$config['secret_key'],
                (string)$config['domain'],
                true
            );
            return $client->signUrl((string)$config['bucket'], $key, self::SIGNED_URL_TTL, OssClient::OSS_HTTP_GET);
        }
        return self::joinUrl((string)$config['domain'], $key);
    }

    /**
     * 用已落库的域名拼地址（不读当前配置，避免改配置导致历史成片失效）。
     */
    public static function joinUrl(string $domain, string $uri): string
    {
        return rtrim(trim($domain), '/') . '/' . ltrim($uri, '/');
    }
}
