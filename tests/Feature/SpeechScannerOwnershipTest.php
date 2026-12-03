<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\AgentSpeechTool;
use think\Container;
use think\DbManager;
use think\facade\Db;
use think\Request;

$root = dirname(__DIR__, 2);
$vendor = getenv('COMPOSER_VENDOR_DIR') ?: $root . '/vendor';
require $vendor . '/autoload.php';
require_once $vendor . '/topthink/framework/src/helper.php';
require_once $root . '/app/common/service/app/aigc_llm/agent/AgentSpeechTool.php';

$db = new DbManager();
$db->setConfig(['default' => 'test', 'connections' => [
    'test' => ['type' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
]]);
Container::getInstance()->instance(DbManager::class, $db);
Container::getInstance()->instance('request', new Request());
Db::execute('CREATE TABLE ai_consumption_log (
    id INTEGER PRIMARY KEY, app_task_id INTEGER, tenant_id INTEGER, app_code TEXT,
    action_code TEXT, create_time INTEGER, update_time INTEGER, consume_no TEXT,
    api_code TEXT, run_status TEXT, billing_status TEXT, error_code TEXT, error_message TEXT
)');
Db::execute('CREATE TABLE ai_app_task (id INTEGER PRIMARY KEY, status TEXT, update_time INTEGER)');
Db::execute('CREATE TABLE aigc_llm_agent_step (task_id INTEGER, tool_code TEXT, status TEXT)');

$now = time();
$cases = [
    // These five older collisions would fill the entire scan batch if matched by action alone.
    ['other_app', 'agent_speech', 900, 'reserved', false],
    ['other_app', 'canvas_speech', 899, 'reserved', false],
    ['aigc_llm', 'canvas_speech', 898, 'reserved', false],
    ['aigc_canvas', 'agent_speech', 897, 'reserved', false],
    ['another_app', 'canvas_speech', 896, 'reserved', false],
    ['aigc_llm', 'agent_speech', 500, 'reserved', true],
    ['aigc_canvas', 'canvas_speech', 499, 'reserved', true],
    ['aigc_llm', 'agent_speech', 0, 'reserved', false],
    ['aigc_canvas', 'canvas_speech', 800, 'settled', false],
];
foreach ($cases as $i => [$app, $action, $age, $billing]) {
    $id = $i + 1;
    Db::name('ai_app_task')->insert(['id' => $id, 'status' => 'running', 'update_time' => $now - $age]);
    Db::name('ai_consumption_log')->insert([
        'id' => $id, 'app_task_id' => $id, 'tenant_id' => 1,
        'app_code' => $app, 'action_code' => $action, 'billing_status' => $billing,
        'run_status' => 'running', 'create_time' => $now - 1200, 'update_time' => $now - $age,
        // A missing receipt number sends selected records into the review path without network or file I/O.
        'api_code' => 'tts', 'consume_no' => '', 'error_code' => '', 'error_message' => '',
    ]);
}

AgentSpeechTool::scan();
foreach ($cases as $i => [$app, $action, $age, $billing, $eligible]) {
    $id = $i + 1;
    $log = Db::name('ai_consumption_log')->where('id', $id)->find();
    $task = Db::name('ai_app_task')->where('id', $id)->find();
    $expected = $eligible ? 'needs_review' : 'running';
    if ($log['run_status'] !== $expected || $task['status'] !== $expected ||
        $log['error_code'] !== ($eligible ? 'speech_receipt_uncertain' : '') ||
        $log['billing_status'] !== $billing ||
        (!$eligible && ((int)$log['update_time'] !== $now - $age || (int)$task['update_time'] !== $now - $age))) {
        throw new RuntimeException("Unexpected scan result for row $id ($app/$action, $billing, age $age)");
    }
}
echo "Speech scanner passed: five older collisions skipped, both owned pairs processed, fresh/settled rows untouched.\n";
