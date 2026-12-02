<?php

declare(strict_types=1);

namespace app\common\model\minidrama;

final class MiniDramaShot extends MiniDramaModel
{
    protected $name = 'minidrama_shot';
    protected $json = ['bindings_json', 'model_options_json'];
    protected $jsonAssoc = true;
}
