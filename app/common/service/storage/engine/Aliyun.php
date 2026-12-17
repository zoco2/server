<?php

namespace app\common\service\storage\engine;

use app\common\service\storage\engine\Server;
use OSS\OssClient;
use OSS\Core\OssException;
use OSS\Http\RequestCore_Exception;
use app\common\service\storage\StorageOperationTimeout;

/**
 * 阿里云存储引擎 (OSS)
 * Class Qiniu
 * @package app\common\library\storage\engine
 */
class Aliyun extends Server
{
    private $config;
    private array $uploadResponseHeaders = [];

    /**
     * 构造方法
     * Aliyun constructor.
     * @param $config
     */
    public function __construct($config)
    {
        parent::__construct();
        $this->config = $config;
    }

    /**
     * 执行上传
     * @param $save_dir (保存路径)
     * @return bool|mixed
     */
    public function upload($save_dir)
    {
        $this->uploadResponseHeaders = [];
        try {
            $ossClient = new OssClient(
                $this->config['access_key'],
                $this->config['secret_key'],
                $this->config['domain'],
                true
            );
            StorageOperationTimeout::oss($ossClient,$this->config);
            $response = $ossClient->uploadFile(
                $this->config['bucket'],
                $save_dir . '/' . $this->fileName,
                $this->getRealPath(),
                !empty($this->fileInfo['mime']) ? [OssClient::OSS_CONTENT_TYPE => $this->fileInfo['mime']] : []
            );
            if (is_array($response)) {
                $this->uploadResponseHeaders = array_intersect_key(array_change_key_case($response), [
                    'etag' => true,
                    'x-oss-version-id' => true,
                    'x-oss-server-side-encryption' => true,
                ]);
            }
        } catch (OssException $e) {
            $this->error = $e->getMessage();
            return false;
        }
        return true;
    }

    public function getUploadResponseHeaders(): array
    {
        return $this->uploadResponseHeaders;
    }

    public function copyWithinBucket(string $sourceKey, string $destinationKey, string $etag, ?string $versionId): bool
    {
        $etag = trim($etag);
        if ($etag === '' || strpbrk($etag, "*,\r\n") !== false) {
            return false;
        }
        $options = [OssClient::OSS_HEADERS => ['x-oss-copy-source-if-match' => $etag]];
        if ($versionId !== null && $versionId !== '' && $versionId !== 'null') {
            $options[OssClient::OSS_VERSION_ID] = rawurlencode($versionId);
        }
        try {
            $ossClient = new OssClient(
                $this->config['access_key'],
                $this->config['secret_key'],
                $this->config['domain'],
                true
            );
            StorageOperationTimeout::oss($ossClient, $this->config + ['operation_timeout' => 15]);
            $bucket = $this->config['bucket'];
            $ossClient->copyObject($bucket, $sourceKey, $bucket, $destinationKey, $options);
        } catch (OssException | RequestCore_Exception $e) {
            $this->error = $e->getMessage();
            return false;
        }
        return true;
    }

    /**
     * Notes: 抓取远程资源
     * @param $url
     * @param null $key
     * @return mixed|void
     * @author 张无忌(2021/3/2 14:36)
     */
    public function fetch($url, $key = null)
    {
        try {
            $ossClient = new OssClient(
                $this->config['access_key'],
                $this->config['secret_key'],
                $this->config['domain'],
                true
            );
            StorageOperationTimeout::oss($ossClient,$this->config);

            $content = file_get_contents($url);
            $ossClient->putObject(
                $this->config['bucket'],
                $key,
                $content
            );
        } catch (OssException $e) {
            $this->error = $e->getMessage();
            return false;
        }
        return true;
    }

    /**
     * 删除文件
     * @param $fileName
     * @return bool|mixed
     */
    public function delete($fileName)
    {
        try {
            $ossClient = new OssClient(
                $this->config['access_key'],
                $this->config['secret_key'],
                $this->config['domain'],
                true
            );
            StorageOperationTimeout::oss($ossClient,$this->config);
            $ossClient->deleteObject($this->config['bucket'], $fileName);
        } catch (OssException $e) {
            $this->error = $e->getMessage();
            return false;
        }
        return true;
    }

    /**
     * 返回文件路径
     * @return mixed
     */
    public function getFileName()
    {
        return $this->fileName;
    }

}
