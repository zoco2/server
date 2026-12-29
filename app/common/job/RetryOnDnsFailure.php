<?php

declare(strict_types=1);

namespace app\common\job;

/** 仅在队列主机解析失败、请求尚未发出时允许原消息短暂退避一次。 */
interface RetryOnDnsFailure
{
}
