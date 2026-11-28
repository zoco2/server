<?php

declare(strict_types=1);

namespace app\common\model\ai;

use app\common\model\BaseModel;
use think\db\Query;

/** 新 Runtime 的调用记录，由当前租户上下文隔离。 */
final class ModelHubCall extends BaseModel
{
    protected $name = 'model_hub_call';
    protected $json = ['result'];
    protected $jsonAssoc = true;
    protected $autoWriteTimestamp = 'int';

    public function db($scope = []): Query
    {
        // ThinkORM 实例保存时传入 null，继续应用 BaseModel 的作用域。
        return parent::db($scope ?? []);
    }
}
