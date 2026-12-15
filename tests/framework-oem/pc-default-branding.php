<?php

declare(strict_types=1);

use app\common\enum\AdminTerminalEnum;
use app\common\service\ConfigService;
use think\App;
use think\DbManager;

// php tests/framework-oem/pc-default-branding.php [vendor/autoload.php]
$root = dirname(__DIR__, 2);
$loader = require $argv[1] ?? $root . '/vendor/autoload.php';
$loader->setPsr4('app\\', $root . '/app');
require_once dirname((new ReflectionClass(App::class))->getFileName(), 2) . '/helper.php';

// Do not initialize site services or connect to the configured database.
new App($root);
config(require $root . '/config/project.php', 'project');
$manager = new DbManager();
$manager->setConfig([
    'default' => 'branding_test',
    'connections' => ['branding_test' => [
        'type' => 'sqlite',
        'database' => ':memory:',
        'prefix' => 'la_',
        'fields_cache' => false,
    ]],
]);
$db = $manager->connect();
$db->execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY, sn TEXT, tactics INTEGER, delete_time INTEGER)');
$db->execute("INSERT INTO la_tenant (id, sn, tactics) VALUES (1, 'shared', 0), (2, 'split', 1), (3, 'custom', 0)");
$db->execute('CREATE TABLE la_tenant_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT)');
$db->execute('CREATE TABLE la_tenant_config_split (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT)');
$db->execute("INSERT INTO la_tenant_config (tenant_id, type, name, value) VALUES
    (3, 'website', 'pc_title', '自定义站点'),
    (3, 'website', 'pc_logo', 'uploads/custom.png')");

function checkPcBranding(int $tenantId, string $title, string $logo): void
{
    request()->tenantId = $tenantId;
    $actualTitle = ConfigService::get('website', 'pc_title');
    $actualLogo = ConfigService::get('website', 'pc_logo');
    if ($actualTitle !== $title || $actualLogo !== $logo) {
        throw new RuntimeException(
            "Tenant {$tenantId} expected branding {$title} / {$logo}, got {$actualTitle} / {$actualLogo}"
        );
    }
}

$fixture = sys_get_temp_dir() . '/pc-default-branding-' . bin2hex(random_bytes(5));
mkdir($fixture . '/oem', 0755, true);
$manifest = $fixture . '/oem/brand.json';
$GLOBALS['AIGC_RUNTIME_SITE_ROOT'] = $fixture;
request()->source = AdminTerminalEnum::USER;
try {
    $defaultLogo = 'resource/image/tenantapi/default/zoco_logo.png';
    checkPcBranding(1, '中翱集团', $defaultLogo);
    checkPcBranding(2, '中翱集团', $defaultLogo);
    if (!is_file($root . '/public/' . $defaultLogo)) {
        throw new RuntimeException('The default PC logo must exist in public resources');
    }
    checkPcBranding(3, '自定义站点', 'uploads/custom.png');

    file_put_contents($manifest, json_encode([
        'schema_version' => 1,
        'name' => 'OEM 自定义站点',
        'slug' => 'test-oem',
        'logo' => 'oem-assets/v1/customer.png',
        'seo_title' => 'OEM 专属标题',
    ], JSON_THROW_ON_ERROR));
    checkPcBranding(1, 'OEM 专属标题', 'oem-assets/v1/customer.png');
    checkPcBranding(3, '自定义站点', 'uploads/custom.png');
} finally {
    unset($GLOBALS['AIGC_RUNTIME_SITE_ROOT']);
    if (is_file($manifest)) {
        unlink($manifest);
    }
    rmdir($fixture . '/oem');
    rmdir($fixture);
}

echo "PASS shared and split tenant PC defaults, bundled logo and saved/OEM branding precedence\n";
