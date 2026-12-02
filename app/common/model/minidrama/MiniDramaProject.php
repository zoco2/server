<?php

declare(strict_types=1);

namespace app\common\model\minidrama;

final class MiniDramaProject extends MiniDramaModel
{
    protected $name = 'minidrama_project';
    protected $json = ['form_schema_json', 'form_values_json'];
    protected $jsonAssoc = true;
}
