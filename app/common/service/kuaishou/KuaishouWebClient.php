<?php

declare(strict_types=1);

namespace app\common\service\kuaishou;

use app\common\service\app\aigc_llm\agent\AgentMediaReader;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\share\ShareServiceException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Throwable;

/** Website OAuth and video publishing for a user-confirmed submission. */
final class KuaishouWebClient
{
    private const ORIGIN = 'https://open.kuaishou.com';
    private const SCOPES = ['user_info', 'user_video_publish'];
    private const MAX_VIDEO_BYTES = 100 * 1024 * 1024;
    private const FRAGMENT_BYTES = 8 * 1024 * 1024;
    private const DOWNLOAD_TIMEOUT = 25;
    private const PUBLISH_TIMEOUT = 90;

    private readonly ClientInterface $http;

    public function __construct(
        private readonly string $appId,
        private readonly string $appSecret,
        ?ClientInterface $http = null
    ) {
        $this->http = $http ?? new Client();
    }

    public function authorizeUrl(string $redirectUri, string $state): string
    {
        return self::ORIGIN . '/oauth2/authorize?' . http_build_query([
            'app_id' => $this->appId,
            'scope' => implode(',', self::SCOPES),
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token:string,account_name:string} */
    public function account(string $code): array
    {
        $credentials = $this->request('GET', self::ORIGIN . '/oauth2/access_token', [
            'query' => [
                'app_id' => $this->appId,
                'app_secret' => $this->appSecret,
                'code' => $code,
                'grant_type' => 'authorization_code',
            ],
        ], '快手授权失败，请重新授权');
        $token = $credentials['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new ShareServiceException('未取得快手授权，请重新授权');
        }
        $scopes = $credentials['scopes'] ?? [];
        if (!is_array($scopes)
            || !in_array('user_info', $scopes, true)
            || !in_array('user_video_publish', $scopes, true)) {
            throw new ShareServiceException('请确认网站应用已开通快手视频发布权限，并同意账号信息和视频发布授权');
        }

        $profile = $this->request('GET', self::ORIGIN . '/openapi/user_info', [
            'query' => $this->userQuery($token),
        ], '未能读取授权的快手账号，请重新授权');
        $name = $profile['user_info']['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new ShareServiceException('未能识别授权的快手账号，请重新授权');
        }
        return ['access_token' => $token, 'account_name' => trim($name)];
    }

    /** @return array{photo_id:string} */
    public function publish(string $accessToken, string $videoUrl, string $caption): array
    {
        $deadline = microtime(true) + self::PUBLISH_TIMEOUT;
        $directory = sys_get_temp_dir() . '/publish-kuaishou-' . bin2hex(random_bytes(16));
        if (!mkdir($directory, 0700)) {
            throw new ShareServiceException('暂时无法准备快手素材');
        }
        $video = $directory . '/video';
        $cover = $directory . '/cover.jpg';

        try {
            self::downloadVideo($videoUrl, $video);
            self::makeCover($video, $cover);
            $query = $this->userQuery($accessToken);
            $upload = $this->request('POST', self::ORIGIN . '/openapi/photo/start_upload', [
                'query' => $query,
                'timeout' => self::uploadTimeout($deadline),
            ], '快手暂时无法发起视频上传');
            $uploadToken = $upload['upload_token'] ?? null;
            if (!is_string($uploadToken) || $uploadToken === '') {
                throw new ShareServiceException('快手未返回视频上传凭据，请重试');
            }
            [$gateway, $gatewayCurl] = self::uploadGateway($upload['endpoint'] ?? null);
            $uploadQuery = ['upload_token' => $uploadToken];
            $this->uploadVideo($video, $gateway, $gatewayCurl, $uploadQuery, $deadline);

            $coverFile = fopen($cover, 'rb');
            if ($coverFile === false) {
                throw new ShareServiceException('无法读取快手视频封面');
            }
            try {
                $published = $this->request('POST', self::ORIGIN . '/openapi/photo/publish', [
                    'query' => $query + $uploadQuery,
                    'timeout' => self::uploadTimeout($deadline),
                    'multipart' => [
                        ['name' => 'caption', 'contents' => $caption],
                        [
                            'name' => 'cover',
                            'contents' => $coverFile,
                            'filename' => 'cover.jpg',
                            'headers' => ['Content-Type' => 'image/jpeg'],
                        ],
                    ],
                ], '快手拒绝了发布请求', true);
            } finally {
                if (is_resource($coverFile)) {
                    fclose($coverFile);
                }
            }
            $photoId = $published['video_info']['photo_id'] ?? null;
            if (!is_string($photoId) || trim($photoId) === '' || strlen($photoId) > 128) {
                throw new KuaishouPublishUncertain();
            }
            return ['photo_id' => $photoId];
        } finally {
            foreach ([$video, $cover] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            @rmdir($directory);
        }
    }

    private function userQuery(string $accessToken): array
    {
        return ['app_id' => $this->appId, 'access_token' => $accessToken];
    }

    private static function downloadVideo(string $url, string $path): void
    {
        try {
            $connection = self::pinnedConnection($url);
        } catch (Throwable) {
            throw new ShareServiceException('快手视频素材地址不可访问');
        }
        $destination = fopen($path, 'xb');
        if ($destination === false) {
            throw new ShareServiceException('无法保存快手视频临时文件');
        }
        $received = 0;
        $handle = curl_init($url);
        if ($handle === false) {
            fclose($destination);
            throw new ShareServiceException('快手素材下载服务暂不可用');
        }
        try {
            curl_setopt_array($handle, $connection + [
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::DOWNLOAD_TIMEOUT,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXFILESIZE => self::MAX_VIDEO_BYTES,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use ($destination, &$received): int {
                    $received += strlen($data);
                    if ($received > self::MAX_VIDEO_BYTES) {
                        return 0;
                    }
                    return (int)fwrite($destination, $data);
                },
            ]);
            $ok = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $oversize = $received > self::MAX_VIDEO_BYTES || curl_errno($handle) === CURLE_FILESIZE_EXCEEDED;
        } finally {
            curl_close($handle);
            fclose($destination);
        }
        if ($oversize) {
            throw new ShareServiceException('快手网页发布支持 100 MB 以内的视频，请使用较小的视频');
        }
        if ($ok === false || $status !== 200 || $received === 0) {
            throw new ShareServiceException('暂时无法下载快手视频素材，请检查素材后重试');
        }
    }

    private static function makeCover(string $video, string $cover): void
    {
        try {
            AgentMediaReader::command([
                '/usr/bin/ffmpeg', '-v', 'error', '-nostdin', '-y',
                '-protocol_whitelist', 'file', '-format_whitelist', 'mov',
                '-enable_drefs', '0', '-threads', '1', '-i', $video, '-map', '0:v:0', '-frames:v', '1',
                '-vf', 'scale=960:960:force_original_aspect_ratio=decrease',
                '-threads', '1', '-q:v', '3', '-update', '1', $cover,
            ], 10);
        } catch (Throwable) {
            throw new ShareServiceException('无法生成快手视频封面，请检查视频格式和服务端 FFmpeg');
        }
        $size = is_file($cover) ? filesize($cover) : false;
        if ($size === false || $size === 0 || $size >= 10 * 1024 * 1024) {
            throw new ShareServiceException('生成的快手视频封面不可用');
        }
    }

    private static function uploadGateway(mixed $endpoint): array
    {
        if (!is_string($endpoint)
            || !preg_match('~^(?:(https?)://)?((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62})/?$~iD', trim($endpoint, " \t\r\n"), $matches)
            || strlen($matches[2]) > 253) {
            throw new ShareServiceException('快手返回的上传网关地址格式无效');
        }
        // Bare hosts use the HTTP scheme documented by Kuaishou.
        $scheme = $matches[1] !== '' ? strtolower($matches[1]) : 'http';
        $host = strtolower($matches[2]);
        if (!str_ends_with($host, '.gifshow.com') && !str_ends_with($host, '.kuaishou.com')) {
            throw new ShareServiceException('快手上传网关域名未受信任');
        }
        $gateway = $scheme . '://' . $host;
        try {
            return [$gateway, self::pinnedConnection($gateway)];
        } catch (Throwable) {
            throw new ShareServiceException('快手上传网关暂不可用，请重试');
        }
    }

    private static function pinnedConnection(string $url): array
    {
        [$host, $ip] = OpenSafeHttp::resolve($url, false);
        $https = parse_url($url, PHP_URL_SCHEME) === 'https';
        $port = $https ? 443 : 80;
        $pinnedIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        return [
            CURLOPT_RESOLVE => filter_var($host, FILTER_VALIDATE_IP) ? [] : [$host . ':' . $port . ':' . $pinnedIp],
            CURLOPT_PROTOCOLS => $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_PROXY => '',
        ];
    }

    private function uploadVideo(string $video, string $gateway, array $curl, array $query, float $deadline): void
    {
        $file = fopen($video, 'rb');
        if ($file === false) {
            throw new ShareServiceException('无法读取待上传的快手视频');
        }
        try {
            $size = filesize($video);
            if ($size !== false && $size < 10 * 1024 * 1024) {
                $this->uploadPart($gateway . '/api/upload', $curl, $query, $file, $deadline);
                return;
            }

            $count = 0;
            while (!feof($file)) {
                $bytes = fread($file, self::FRAGMENT_BYTES);
                if ($bytes === false || ($bytes === '' && !feof($file))) {
                    throw new ShareServiceException('读取快手视频分片失败');
                }
                if ($bytes !== '') {
                    $this->uploadPart(
                        $gateway . '/api/upload/fragment', $curl, $query + ['fragment_id' => $count], $bytes, $deadline
                    );
                    $count++;
                }
            }
            $this->request('POST', $gateway . '/api/upload/complete', [
                'query' => $query + ['fragment_count' => $count],
                'curl' => $curl,
                'timeout' => self::uploadTimeout($deadline),
            ], '快手合并视频分片失败，请重试');
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    private function uploadPart(string $url, array $curl, array $query, mixed $body, float $deadline): void
    {
        $this->request('POST', $url, [
            'query' => $query,
            'curl' => $curl,
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'expect' => false,
            'body' => $body,
            'timeout' => self::uploadTimeout($deadline),
        ], '快手视频上传失败，请重试');
    }

    private static function uploadTimeout(float $deadline): float
    {
        $remaining = $deadline - microtime(true);
        if ($remaining < 1) {
            throw new ShareServiceException('准备快手视频超时，请稍后重试');
        }
        return min(15, $remaining);
    }

    private function request(string $method, string $url, array $options, string $failure, bool $final = false): array
    {
        try {
            $response = $this->http->request($method, $url, $options + [
                'http_errors' => false,
                'allow_redirects' => false,
                'proxy' => '',
                'connect_timeout' => 5,
                'timeout' => 12,
            ]);
            $status = $response->getStatusCode();
            $result = json_decode($response->getBody()->read(65536), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            // Keep provider URLs containing credentials out of application errors and logs.
            throw $final ? new KuaishouPublishUncertain() : new ShareServiceException($failure);
        }
        $code = $result['result'] ?? null;
        if ($status < 200 || $status >= 300
            || (!is_int($code) && (!is_string($code) || !ctype_digit($code)))) {
            throw $final ? new KuaishouPublishUncertain() : new ShareServiceException($failure);
        }
        if ((int)$code !== 1) {
            throw new ShareServiceException($failure . '（快手错误码 ' . (int)$code . '）');
        }
        return $result;
    }
}
