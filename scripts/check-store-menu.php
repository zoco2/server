<?php
declare(strict_types=1);

use app\api\logic\mobile_ops\{Identity, Problem, Scope};
use app\common\service\model_hub\{ModelHubMediaWebhook, ModelHubStoreMenu};
use app\common\service\store_menu\{MenuPoster, MenuSpec};
use think\facade\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// 默认只验证校验器与本地排版。--configured 增加只读站点、存储表、Model Hub 目录与报价检查。
$site = in_array('--configured', $argv, true);
$root = dirname(__DIR__);
$input = $output = '';
$failed = false;
$checks = 0;
$verify = static function (bool $ok, string $description) use (&$checks) {
    if (!$ok) throw new RuntimeException($description);
    ++$checks;
};
try {
    if ($site) {
        require $root . '/runtime-loader.php';
        (new AigcRuntimeApp($root))->initialize();
    } else {
        require $root . '/vendor/autoload.php';
        require_once $root . '/vendor/topthink/framework/src/helper.php';
        new think\App($root);
    }
    MenuPoster::check();
    $verify(MenuSpec::MODEL === 'gpt-image-2.6', '模型标识');
    $item = ['name' => '双人套餐', 'price' => '128.90', 'unit' => '套'];
    $draft = [
        'title' => '午间菜单', 'items' => [$item], 'style' => 'fresh',
        'size' => '3:4', 'note' => '每日供应', 'brief' => '自然光',
    ];
    $normalized = MenuSpec::draft($draft);
    $verify($normalized['items'] === [$item], '金额精度');
    $prompt = MenuSpec::prompt($normalized);
    $verify(str_contains($prompt, $item['name']) && !str_contains($prompt, $item['price']), '报价不交给图像模型排字');
    foreach (['0', '0.01', '28', '128.90', '999999.99'] as $price) {
        $test = $draft;
        $test['items'][0]['price'] = $price;
        $verify(MenuSpec::draft($test)['items'][0]['price'] === $price, '合法金额应原样保留');
    }
    $invalid = [
        ['items' => []], ['items' => array_fill(0, 13, $item)], ['title' => ' '],
        ['style' => 'random'], ['size' => '2:3'], ['note' => str_repeat('长', 37)],
        ['brief' => "两行\n内容"], ['title' => '菜单🙂'], ['items' => [['name' => '', 'price' => '8']]],
    ];
    foreach (['', null, 29, ['33'], '30.', '-20', '.5', '05', 'NaN', '1,000', '2e4', '22.011', '1000000'] as $price) {
        $invalid[] = ['items' => [array_replace($item, ['price' => $price])]];
    }
    foreach ($invalid as $case) {
        try {
            MenuSpec::draft(array_replace($draft, $case));
            throw new RuntimeException('无效输入未被拒绝');
        } catch (Problem $e) {
            $verify($e->getCode() === 422 && $e->field !== '', '无效输入应返回具体字段');
        }
    }
    $input = tempnam(sys_get_temp_dir(), 'check-menu-src-');
    $output = tempnam(sys_get_temp_dir(), 'check-menu-out-');
    $verify($input && $output && imagepng(imagecreatetruecolor(960, 720), $input), 'GD 或工作目录异常');
    $menu = ['store_name' => str_repeat('示例门店', 20), 'store_id' => 1, 'draft' => $draft];
    $long = ['name' => str_repeat('餐', 20), 'price' => '999999.99', 'unit' => str_repeat('份', 6)];
    foreach (MenuSpec::SHAPES as $size => [$width, $height]) {
        foreach (array_keys(MenuSpec::STYLES) as $i => $style) {
            $menu['draft'] = MenuSpec::draft(array_replace($draft, [
                'size' => $size, 'style' => $style, 'items' => array_fill(0, [1, 4, 9, 12][$i], $long),
                'note' => str_repeat('字', 36), 'title' => str_repeat('名', 18),
            ]));
            MenuPoster::render($menu, $input, $output);
            $sizeInfo = getimagesize($output);
            $verify($sizeInfo && $sizeInfo[2] === IMAGETYPE_JPEG && $sizeInfo[0] === $width && $sizeInfo[1] === $height,
                '导出尺寸或格式异常');
        }
        if ($site) {
            $offer = ModelHubStoreMenu::quote($menu);
            $verify($offer['model'] === MenuSpec::MODEL && $offer['size'] === $size &&
                is_numeric($offer['reserved_points']) && (float)$offer['reserved_points'] >= 0, '当前 Model Hub 无可用报价');
            echo MenuSpec::MODEL . " {$size} 预计 " . $offer['reserved_points'] . " 点\n";
        }
    }
    if ($site) {
        ModelHubMediaWebhook::config();
        // 使用内存中的身份校验新版经营台导航，检查不依赖真实成员记录。
        $identity = new Identity(1);
        foreach (['brand' => true, 'manager' => true, 'employee' => false] as $role => $canGenerate) {
            $member = $role === 'brand' ? [] : ['role' => $role, 'ai' => $canGenerate, 'store_id' => 1];
            $profile = $identity->profile(new Scope(1, 1, 1, '测试品牌', '测试成员', $member));
            $verify(($profile['storeMenuEnabled'] ?? false) === true && $profile['ai'] === $canGenerate,
                '手机 AI 菜单可见性与生成权限应分开判断 ' . $role);
        }
        foreach ([
            'model_hub_call' => 'id tenant_id user_id call_key capability model status result reserved_points charged_points create_time',
            'tenant_file' => 'id source source_id tenant_id type cid upload_origin name uri storage_scope storage_engine storage_domain delete_time',
            'user_asset_state' => 'tenant_id user_id asset_ref hidden_at trashed_at',
        ] as $table => $columns) {
            $schema = Db::query('SELECT column_name AS col FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?',
                [Db::name($table)->getTable()]);
            $verify(!array_diff(explode(' ', $columns), array_column($schema, 'col')), '检查数据表 ' . $table);
        }
    }
    echo "AI 菜单检查通过 {$checks} 项。本次没有提交模型任务或扣费。\n";
} catch (Throwable $e) {
    $failed = true;
    $detail = get_class($e) === RuntimeException::class ? $e->getMessage() : get_class($e);
    fwrite(STDERR, 'AI 菜单检查未通过，已完成 ' . $checks . ' 项。' . $detail . PHP_EOL);
} finally {
    foreach ([$input, $output] as $path) if ($path && is_file($path)) unlink($path);
}
exit($failed ? 1 : 0);
