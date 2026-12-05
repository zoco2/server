<?php

declare(strict_types=1);

namespace app\common\model\minidrama;

use think\db\Query;

final class MiniDramaTemplateCategory extends MiniDramaModel
{
    protected $name = 'minidrama_template_category';

    public static function ordered(Query $query): Query
    {
        return $query->order(['sort' => 'desc', 'name' => 'asc', 'id' => 'asc']);
    }
}
