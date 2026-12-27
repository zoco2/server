<?php
declare(strict_types=1);

use app\api\logic\assistant\{Availability, Writing};
use app\api\logic\mobile_ops\Scope;
use app\common\service\DefaultWorkGroup;
use think\facade\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['tenant:', 'require-model', 'require-writes', 'require-visible']);
if (!is_string($options['tenant'] ?? null) || !preg_match('/^[1-9]\d{0,9}$/D', $options['tenant'])) {
    fwrite(STDERR, "用法 php scripts/check-marketing-assistant.php --tenant=1 [--require-visible] [--require-writes] [--require-model]\n");
    exit(2);
}
$tenant = (int)$options['tenant'];
$failures = 0;
$check = static function (bool $ok, string $label, bool $required = true) use (&$failures): void {
    $prefix = $ok ? '通过' : ($required ? '失败' : '提示');
    echo "[$prefix] $label\n";
    if (!$ok && $required) {
        $failures++;
    }
};
try {
    $root = dirname(__DIR__);
    require $root . '/runtime-loader.php';
    (new \AigcRuntimeApp($root))->initialize();
    $check(is_file($root . '/config/install.lock'), '美拓站点已安装，存在安装标记');
    $check(extension_loaded('mbstring') && extension_loaded('pdo_mysql') && PHP_VERSION_ID >= 80200, 'PHP 8.2+、mbstring 和 pdo_mysql');
    $check(method_exists(DefaultWorkGroup::class, 'createTextItemInGroup')
        && class_exists(\app\api\logic\mobile_ops\Tasks::class)
        && class_exists(\app\api\logic\assistant\Conversation::class), '业务服务与助手代码');
    $tables = [
        'assistant_thread' => 'id tenant_id user_id client brand_id member_id store_id actor_role title created_at updated_at archived_at',
        'assistant_turn' => 'id thread_id request_hash payload_hash question answer operation snapshot state expires_at decided_at feedback created_at updated_at',
        'assistant_audit' => 'id tenant_id user_id member_id thread_id turn_id operation event target_id created_at',
        'assistant_rate' => 'bucket hits expires_at',
        'work_group' => 'id tenant_id user_id type name max_uses delete_time',
        'work_item' => 'id tenant_id user_id type group_id delete_time',
        'user_task_plan' => 'id tenant_id user_id name status update_time',
        'tenant_file' => 'id tenant_id source_id source type delete_time',
        'user_file_cate' => 'id tenant_id user_id pid type name delete_time',
        'minidrama_project' => 'id tenant_id user_id delete_time',
        'minidrama_product' => 'id tenant_id user_id delete_time',
        'minidrama_role' => 'id tenant_id user_id delete_time',
        'image_human_avatar' => 'id tenant_id user_id status source media_type delete_time',
        'aigc_music_asset' => 'id tenant_id user_id status asset_type auth_status audit_status delete_time',
        'mobile_member' => 'id tenant_id user_id brand_id store_id staff_id role enabled ai activated_at revision',
        'mobile_task' => 'id tenant_id user_id brand_id author title brief platform due_at needs_review request_key',
        'mobile_recipient' => 'id tenant_id user_id brand_id store_id member_id task_id submitted_at reviewer done_at report',
        'mobile_asset' => 'id tenant_id user_id brand_id author type title body visibility file_key request_key revision deleted_at',
        'mobile_receipt' => 'id tenant_id user_id brand_id task_id recipient_id member_id attempt report decision',
        'model_hub_call' => 'id tenant_id user_id call_key status result charged_points',
    ];
    $mobile = explode(' ', 'member session limit asset task recipient attachment audit cover submission receipt movie recording movie_ref movie_worker pc_image movie_step movie_delivery');
    foreach ($mobile as $table) {
        $tables['mobile_' . $table] ??= '';
    }
    $scoped = [
        'user' => 'id tenant_id is_disable delete_time',
        'merchant_brand' => 'id tenant_id user_id name delete_time',
        'merchant_store' => 'id tenant_id user_id name brand_id delete_time',
        'merchant_staff' => 'id tenant_id user_id store_id delete_time',
        'merchant_copy' => 'id tenant_id user_id',
        'merchant_topic' => 'id tenant_id user_id',
        'geo_diag_batch' => 'id tenant_id user_id',
        'geo_order' => 'id tenant_id user_id',
    ];
    foreach ($scoped as $table => $columns) {
        $tables[$table] = $columns;
    }
    $missing = [];
    foreach ($tables as $table => $columns) {
        try {
            $name = isset($scoped[$table]) ? Scope::table($tenant, $table) : $table;
            $full = Db::name($name)->getTable();
            $meta = Db::query('SELECT column_name AS col FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?', [$full]);
            $actual = array_column($meta, 'col');
            if (!$actual || ($columns && array_diff(explode(' ', $columns), $actual))) {
                $missing[] = $table;
            }
        } catch (\Throwable) {
            $missing[] = $table;
        }
    }
    $check(!$missing, count($tables) . ' 张表及关键字段' . ($missing ? '，待核对 ' . implode('、', $missing) : ''));
    $table = Db::name('assistant_turn')->getTable();
    $keys = Db::query("SELECT index_name FROM information_schema.statistics
        WHERE table_schema=DATABASE() AND table_name=? AND non_unique=0
        GROUP BY index_name HAVING COUNT(*)=1 AND MAX(column_name)='request_hash' AND MAX(sub_part) IS NULL", [$table]);
    $check((bool)$keys, '请求防重唯一索引');
    $engines = Db::query("SELECT COUNT(*) AS total FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name IN (?,?,?,?) AND engine='InnoDB'",
        array_map(static fn($key) => Db::name('assistant_' . $key)->getTable(), ['thread', 'turn', 'audit', 'rate']));
    $check((int)$engines[0]['total'] === 4, '助手表支持事务');
    $check(Availability::enabled($tenant), '站点 ' . $tenant . ' 助手入口已开放', isset($options['require-visible']));
    $check(Availability::flag('writes_enabled'), '助手业务写入已开启', isset($options['require-writes']));
    $check(Availability::flag('mobile_tasks_enabled'), '电脑端可查询和分派经营任务', false);
    $quote = Writing::configuredQuote();
    $ai = Availability::flag('model_enabled') && $quote;
    $check($ai, 'AI 写作开关、本地模型配置和预占单价' . ($ai ? '，' . $quote['model'] . ' 预占 ' . $quote['points'] . ' 算力' : ''), isset($options['require-model']));
    echo "本次只读检查未发起模型调用，实际连通性和计费仍需在授权环境验收。\n";
} catch (\Throwable $e) {
    $check(false, '运行时或数据库不可用，请核对部署版本、站点与连接配置。异常类型 ' . get_class($e));
}
exit($failures ? 1 : 0);
