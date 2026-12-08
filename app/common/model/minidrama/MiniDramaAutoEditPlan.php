<?php

declare(strict_types=1);

namespace app\common\model\minidrama;

final class MiniDramaAutoEditPlan extends MiniDramaModel
{
    protected $name = 'minidrama_auto_edit_plan';
    protected $json = ['options', 'task_ids'];
    protected $jsonAssoc = true;
}
