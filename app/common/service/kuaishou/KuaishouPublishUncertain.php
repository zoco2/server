<?php

declare(strict_types=1);

namespace app\common\service\kuaishou;

use RuntimeException;

final class KuaishouPublishUncertain extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('快手发布结果暂未确认，请先到快手检查作品列表');
    }
}
