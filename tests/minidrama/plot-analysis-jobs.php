<?php

declare(strict_types=1);

use app\common\service\minidrama\MiniDramaPlotAnalysisJobs as Jobs;
use app\common\service\minidrama\MiniDramaPlotPromptVersions as Versions;
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
$app = new AigcRuntimeApp(dirname(__DIR__, 2));
$app->initialize();
$config = config('database.connections.' . config('database.default'));
if (!in_array($config['hostname'], ['127.0.0.1','localhost'], true) || getenv('PLOT_LOCAL_TEST') !== '1'
    || config('mns.environment') !== 'development') {
    throw new RuntimeException('仅允许显式启用的本机开发库');
}

function jobCheck(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo "PASS $label\n";
}
function invalidJob(callable $fn, string $label): void
{
    try { $fn(); } catch (InvalidArgumentException) { jobCheck(true, $label); return; }
    throw new RuntimeException('FAIL ' . $label);
}

Db::startTrans();
try {
    $admin = (int)Db::name('admin')->where(['root'=>1, 'disable'=>0])->whereNull('delete_time')->value('id');
    $jobs = static fn() => Db::name(Jobs::TABLE)->where('environment', 'development');
    if (!$admin || $jobs()->whereIn('status', ['queued','resolving','analyzing'])->count()) {
        throw new RuntimeException('需要空闲的本地分析队列和启用的超管');
    }
    foreach (['invalid', 'https://127.0.0.1/a', 'http://localhost:8080/'] as $bad) {
        invalidJob(fn()=>Jobs::submit($admin,['url'=>$bad]),'reject bad source');
    }
    $link = 'https://example.org/Abcd';
    $input = ['url'=>'测试标题 '.$link, 'request_id'=>bin2hex(random_bytes(16))];
    $before = Versions::current();
    $id=Jobs::submit($admin,$input)['id'];
    $after = Versions::save($admin, ['version' => $before['version'], 'prompt' => '排队后修改的指令']);
    $snapshot = $jobs()->where('id', $id)->find();
    jobCheck($snapshot['prompt_rules'] === $before['prompt']
        && (int)$snapshot['prompt_version'] === $before['version'], 'queued job retains its actual prompt');
    jobCheck(!array_key_exists('prompt_rules', Jobs::detail($admin,$id))
        && !array_key_exists('prompt_rules', Jobs::listing($admin,[])['items'][0]), 'job visibility does not grant access to extraction rules');
    jobCheck(Jobs::detail($admin,$id)['status']==='queued','submit returns before any model processing');
    jobCheck(Jobs::submit($admin,['url'=>$link])['id']===$id,'cross-tab duplicate reuses pending task');
    invalidJob(fn()=>Jobs::detail($admin+1,$id),'other admin denied');
    jobCheck(!in_array($id,array_column(Jobs::listing($admin+1,[])['items'],'id')),'private task list');
    $hits=0;
    $mock = static function(array $data,callable $ready) use (&$hits,$admin,$id,$link) {
        $hits++;
        jobCheck($data['url']===$link && Jobs::detail($admin,$id)['status']==='resolving','resolving media in worker');
        $ready();
        jobCheck(Jobs::detail($admin,$id)['status']==='analyzing','model stage visible');
        jobCheck(Jobs::submit($admin,$data)['id']===$id,'running deduplication');
        jobCheck(!Jobs::work(static fn()=>[]),'another worker cannot take same job');
        return ['title'=>'示例','skill_prompt'=>'有效的指令','source_video_url'=>$link];
    };
    jobCheck(Jobs::work($mock) && $hits===1,'exactly one execution');
    $complete=Jobs::detail($admin,$id);
    jobCheck($complete['status']==='succeeded' && $complete['result']['skill_prompt']==='有效的指令','result persisted after completion');
    jobCheck(!array_key_exists('result',Jobs::listing($admin,[])['items'][0]),'list omits private prompt');
    jobCheck(Jobs::submit($admin,$input)['id']===$id,'lost HTTP response does not trigger duplicate');
    $failed=Jobs::submit($admin,['url'=>$link])['id'];
    jobCheck((int)Jobs::detail($admin,$failed)['prompt_version'] === $after['version']
        && $jobs()->where('id',$failed)->value('prompt_rules') === $after['prompt'], 'next submission uses edited rules');
    Jobs::work(static function ($data,$ready){$ready();throw new RuntimeException('raw vendor error xyz');});
    $item=Jobs::detail($admin,$failed);
    jobCheck($item['status']==='failed' && !str_contains($item['error'],'xyz') && !$item['result'],'failure stored without provider internals');
    $expired=Jobs::submit($admin,['url'=>$link])['id'];
    $jobs()->where('id',$expired)->update(['status'=>'analyzing','update_time'=>time()-901]);
    jobCheck(!Jobs::work($mock) && Jobs::detail($admin,$expired)['status']==='failed' && $hits===1,'interrupted model not resubmitted');
    $other=Jobs::submit($admin,['url'=>$link])['id'];
    $jobs()->where('id',$other)->update(['environment'=>'production']);
    jobCheck(!Jobs::work($mock) && !Jobs::listing($admin,[])['active'],'development ignores production jobs');
    invalidJob(fn()=>Jobs::detail($admin,$other),'environment isolation');
} finally {
    Db::rollback();
}
