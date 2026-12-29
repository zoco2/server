<?php

declare(strict_types=1);

namespace app\common\service\smart_edit;

use OSS\Core\OssException;
use think\facade\Log;
use Throwable;

/** 剪辑异常的用户提示和运维信息分别生成，禁止直接透传 SDK 异常和素材链接。 */
final class SmartEditFailure
{
    public const QUEUE = '剪辑任务投递失败，请稍后重试。若仍失败，请联系平台管理员';
    public const CONFIG = '剪辑服务配置异常，请联系平台管理员检查配置';
    public const SUBMIT = '剪辑任务提交失败，请稍后重试';
    public const CLIP = '分镜视频转存失败，请稍后重试剪辑。若仍失败，请联系平台管理员检查存储服务';
    public const TIMEOUT = '分镜视频准备超时，请重新合并';
    public const DUBBING = '配音生成失败，请检查配音设置后重试';
    public const EXPAND = '剪辑任务生成失败，请检查素材后重试';

    private static function configurationError(string $message): bool
    {
        return preg_match(
            '/MNS 配置不完整|MNS 未配置|MNS 环境标识|MNS 队列名|DEV_MNS|禁止使用开发队列|未安装 MNS SDK'
            . '|请平台管理员在「基础配置|智能剪辑 OSS 地域无效|智能剪辑存储已更新/u',
            $message
        ) === 1;
    }

    public static function message(Throwable $error, string $fallback): string
    {
        return self::configurationError($error->getMessage()) ? self::CONFIG : $fallback;
    }

    /** 兼容旧版已经把投递异常写进 error_message 的任务。读取时替换，不改历史账单。 */
    public static function publicMessage(array $row): string
    {
        $text = (string)($row['error_message'] ?? '');
        if ($text === '' || in_array($text, [self::QUEUE, self::CONFIG, self::CLIP, self::TIMEOUT], true)) {
            return $text;
        }
        if (self::configurationError($text)) {
            return self::CONFIG;
        }
        if (preg_match('/发送消息失败|任务投递失败|\bMNS\b|DEV_MNS|aliyun-mns|消息序列化失败/i', $text)) {
            return self::QUEUE;
        }
        // 旧任务可能只有底层异常文本，没有错误码或队列前缀。
        if (preg_match('~https?://|cURL error|RequestId:|access[_-]?key|secret[_-]?key|authorization:|signature=~i', $text)) {
            return self::SUBMIT;
        }
        return match ($row['error_code'] ?? '') {
            'DISPATCH_FAILED' => self::QUEUE,
            'SUBMIT_FAILED' => self::SUBMIT,
            'DUBBING_FAILED' => self::DUBBING,
            'EXPAND_FAILED' => self::EXPAND,
            default => $text,
        };
    }

    /** 只记录白名单字段。OSS HEAD 失败通常没有响应正文，状态只能从异常详情取得。 */
    public static function report(string $stage, string $reference, Throwable $error, int $clip = 0): void
    {
        $http = 0;
        $requestId = $code = '';
        if ($error instanceof OssException) {
            $http = (int)$error->getHTTPStatus();
            $requestId = (string)$error->getRequestId();
            $code = (string)$error->getErrorCode();
        } elseif ($error instanceof ImsApiException) {
            $http = $error->httpStatus;
            $requestId = (string)($error->response['RequestId'] ?? '');
            $code = $error->errorCode;
        } elseif (self::configurationError($error->getMessage())) {
            $code = 'CONFIG';
        } elseif (preg_match('/cURL error (\d+): (Resolving timed out|Could not resolve host)?/i', $error->getMessage(), $match)) {
            $code = isset($match[2]) ? 'DNS' : 'CURL_' . $match[1];
        }
        Log::channel('mns')->error(sprintf(
            '[smart_edit] stage=%s task=%s pid=%d clip=%s exception=%s http=%d code=%s request_id=%s',
            $stage, self::token($reference), getmypid(), $clip > 0 ? $clip : '-',
            self::token(basename(str_replace('\\', '/', get_class($error)))),
            $http, self::token($code), self::token($requestId)
        ));
    }

    private static function token(string $value): string
    {
        return preg_match('/\A[A-Za-z0-9._,-]{1,512}\z/', $value) ? $value : '-';
    }
}
