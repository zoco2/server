<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaPlotPromptVersions as Versions;
use app\common\service\minidrama\MiniDramaPlotSkills as Skills;
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
$app = new AigcRuntimeApp(dirname(__DIR__, 2));
$app->initialize();
$config = config('database.connections.' . config('database.default'));
if (!in_array($config['hostname'], ['127.0.0.1', 'localhost'], true) || getenv('PLOT_LOCAL_TEST') !== '1'
    || config('mns.environment') !== 'development') {
    throw new RuntimeException('仅允许显式启用的本机开发库');
}

function promptCheck(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $label);
    }
    echo "PASS $label\n";
}

function invalidPrompt(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (InvalidArgumentException) {
        promptCheck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL ' . $label);
}

Db::startTrans();
try {
    $actor = Db::name('admin')->where(['root' => 1, 'disable' => 0])->whereNull('delete_time')->field('id,name')->find();
    if (!$actor) {
        throw new RuntimeException('需要启用的本地超管');
    }
    $admin = (int)$actor['id'];
    $editor = trim((string)$actor['name']) ?: '管理员 #' . $admin;
    Db::name('minidrama_plot_analysis_job')->field('prompt_version,prompt_rules')->where('id', 0)->find();
    foreach (['extractPrompt', 'savePrompt'] as $action) {
        $count = Db::name('system_menu')->where(['type' => 'A', 'perms' => 'minidrama.plotSkill/' . $action])->count();
        promptCheck((int)$count === 1, 'single menu permission ' . $action);
    }

    $before = Versions::settings();
    $base = $before['version'];
    promptCheck($before['default_prompt'] === Skills::EXTRACT_RULES && $before['protocol'] === Skills::EXTRACT_PROTOCOL,
        'editable rules and protected output protocol are separate');
    promptCheck(Versions::detail(0)['prompt'] === Skills::EXTRACT_RULES, 'version zero is the built-in prompt');
    if ($base === 0) {
        promptCheck($before['history'] === [] && $before['update_time'] === 0 && $before['prompt'] === Skills::EXTRACT_RULES,
            'empty history uses built-in rules');
    }
    $input = ['version' => $base, 'prompt' => "保留对白停顿。\n用动作收尾。", 'editor' => '伪造', 'protocol' => '伪造'];
    invalidPrompt(fn() => Versions::save(0, $input), 'invalid administrator rejected');
    invalidPrompt(fn() => Versions::save($admin, ['prompt' => '正文']), 'version is required even for the first save');
    foreach ([-1, false, 'x', [], $base + 1] as $version) {
        invalidPrompt(fn() => Versions::save($admin, ['version' => $version] + $input), 'invalid or future version rejected');
    }
    foreach (['', " \t\n　", [], str_repeat('字', 12001)] as $prompt) {
        invalidPrompt(fn() => Versions::save($admin, ['prompt' => $prompt] + $input), 'invalid prompt rejected');
    }

    $first = Versions::save($admin, $input);
    promptCheck($first === Versions::settings() && $first['version'] === $base + 1 && $first['prompt'] === $input['prompt']
        && $first['protocol'] === Skills::EXTRACT_PROTOCOL, 'save returns complete settings with protected protocol');
    $metadata = $first['history'][0];
    promptCheck($metadata === ['version' => $base + 1, 'editor' => $editor, 'update_time' => $first['update_time']]
        && $first['update_time'] > 0, 'history has server-side editor and no prompt body');
    invalidPrompt(fn() => Versions::save($admin, $input), 'another tab cannot overwrite the first save');
    invalidPrompt(fn() => Versions::save($admin, ['version' => 0] + $input), 'stale default version rejected');

    $long = str_repeat('镜', 12000);
    $second = Versions::save($admin, ['version' => (string)$first['version'], 'prompt' => $long]);
    promptCheck(Versions::current() === ['version' => $base + 2, 'prompt' => $long], 'latest 12000-character rules read without a cache');
    promptCheck(Skills::extractionPrompt() === $long . "\n\n" . Skills::EXTRACT_PROTOCOL
        && Skills::extractionPrompt($first['prompt']) === $input['prompt'] . "\n\n" . Skills::EXTRACT_PROTOCOL,
        'new analyses use latest rules while queued snapshots keep the old rules');
    invalidPrompt(fn() => Versions::save($admin, ['version' => $first['version']] + $input), 'stale custom version rejected');
    $old = Versions::detail($first['version']);
    promptCheck($old === $metadata + ['prompt' => $input['prompt']], 'historical content is immutable');
    $restored = Versions::save($admin, ['version' => $second['version'], 'prompt' => $old['prompt']]);
    promptCheck($restored['prompt'] === $input['prompt'] && $restored['version'] === $base + 3
        && array_slice($restored['history'], 1) === $second['history'], 'restoring a version appends a new entry');
    invalidPrompt(fn() => Versions::detail($restored['version'] + 1), 'unknown version rejected');
} finally {
    Db::rollback();
}
