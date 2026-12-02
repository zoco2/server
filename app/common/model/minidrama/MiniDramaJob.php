<?php

declare(strict_types=1);

namespace app\common\model\minidrama;

final class MiniDramaJob extends MiniDramaModel
{
    protected $name = 'minidrama_job';
    protected $json = ['input_json'];
    protected $jsonAssoc = true;
}
