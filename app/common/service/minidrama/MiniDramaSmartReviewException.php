<?php

declare(strict_types=1);

namespace app\common\service\minidrama;

/** 只传递可安全展示给创作者的固定提示。 */
final class MiniDramaSmartReviewException extends \InvalidArgumentException
{
}
