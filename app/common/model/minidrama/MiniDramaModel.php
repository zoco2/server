<?php

declare(strict_types=1);

namespace app\common\model\minidrama;

use app\common\model\BaseModel;
use think\db\Query;

abstract class MiniDramaModel extends BaseModel
{
    protected $autoWriteTimestamp = 'int';

    public function db($scope = []): Query
    {
        // 保存模型实例时同样保留 BaseModel 的租户作用域。
        return parent::db($scope ?? []);
    }
}
