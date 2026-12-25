<?php
declare(strict_types=1);

use app\common\service\minidrama\MiniDramaPlotAnalysisJobs as Analysis;
use app\common\service\minidrama\MiniDramaPlotTrials as Trials;
use app\common\service\minidrama\MiniDramaPlotTrialWorker as Worker;
use app\common\enum\AdminTerminalEnum;
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
$app = new AigcRuntimeApp(dirname(__DIR__, 2));
$app->initialize();
if (getenv('PLOT_LOCAL_TEST') !== '1' || config('mns.environment') !== 'development'
    || !in_array(config('database.connections.' . config('database.default') . '.hostname'), ['localhost','127.0.0.1'], true)) {
    throw new RuntimeException('仅允许显式启用的本机开发库');
}

function trialCheck(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo "PASS $label\n";
}
function trialReject(callable $test, string $label): void {
    try { $test(); } catch (InvalidArgumentException) { trialCheck(true, $label); return; }
    throw new RuntimeException('FAIL ' . $label);
}

Db::startTrans();
try {
    request()->source = AdminTerminalEnum::PLATFORM;
    if (Trials::query()->whereIn('status',['writing','queued'])->count()) {
        throw new RuntimeException('需要空闲的测试队列');
    }
    $admin = (int)Db::name('admin')->where(['root'=>1,'disable'=>0])->whereNull('delete_time')->value('id');
    $job = Analysis::submit($admin, ['url'=>'https://example.org/'.bin2hex(random_bytes(8))])['id'];
    $get = ['job_id'=>$job];
    $post = $get + ['action'=>'script','request_id'=>bin2hex(random_bytes(12)),'brief'=>'下班吃碗面','ratio'=>'9:16','seconds'=>10];
    trialReject(fn()=>Trials::submit($admin,$post), 'reject incomplete analysis');
    $skill = ['title'=>'独立测试','skill_prompt'=>'只测试镜头关系'];
    Db::name(Analysis::TABLE)->where('id',$job)->update(['status'=>'succeeded','result'=>json_encode($skill)]);
    trialReject(fn()=>Trials::read($admin+1,$get), 'analysis owner only');
    foreach (['brief'=>'  ','ratio'=>'unknown','seconds'=>31,'request_id'=>'bad'] as $key=>$value) {
        trialReject(fn()=>Trials::submit($admin,[$key=>$value]+$post), 'validate '.$key);
    }
    trialReject(fn()=>Trials::submit($admin,['brief'=>'仅工作日可用，请宣传不限时间','seconds'=>45]+$post),
        'preset trial also rejects conflicting claims before queueing');
    $run = Trials::submit($admin,$post+['skill_prompt'=>'覆盖原始指令']);
    $id = $run['id'];
    $read = static fn()=>Trials::read($admin,$get)['items'][0];
    trialCheck($read()['status']==='queued' && Trials::submit($admin,$post)['reused'], 'script queued and replayed safely');
    trialCheck(Trials::submit($admin,['request_id'=>bin2hex(random_bytes(12))]+$post)['id']===$id, 'duplicate tab collapsed');
    trialReject(fn()=>Trials::submit($admin,['brief'=>'新的主题']+$post),'request bound to input');
    $calls = 0;
    $write = static function($actual,$brief,$seconds,$ratio) use (&$calls,$skill) {
        $calls++;
        if ($actual!=$skill || $brief!=='下班吃碗面' || $seconds!==10 || $ratio!=='9:16') throw new RuntimeException('wrong input');
        return ['title'=>'晚餐','script'=>'示例','shots'=>[['title'=>'吃面','seconds'=>10,'text'=>'举筷']],
            'checks'=>[]];
    };
    $tick = static fn()=>Worker::work($write);
    trialCheck($tick() && $read()['status']==='ready' && !$tick() && $calls===1, 'only one script');
    trialReject(fn()=>Trials::submit($admin,['action'=>'video']+$post), 'reject video generation');
    trialCheck(Analysis::detail($admin,$job)['result']==$skill, 'original unchanged');
    $id2 = Trials::submit($admin,['request_id'=>bin2hex(random_bytes(12))]+$post)['id'];
    Worker::work(static fn()=>throw new RuntimeException('secret vendor details'));
    trialCheck($read()['status']==='failed' && !str_contains($read()['error'],'secret') && !$tick(), 'no automatic retry or vendor leakage');
    trialCheck(count(Trials::read($admin,$get)['items'])===2, 'history retained');
    $id3 = Trials::submit($admin,['request_id'=>bin2hex(random_bytes(12))]+$post)['id'];
    Trials::query($admin)->where('id',$id3)->update(['status'=>'writing','update_time'=>time()-901]);
    trialCheck(!$tick() && $read()['status']==='failed' && $calls===1, 'expired requests never rerun');
    trialCheck($read()['materials'] === null, 'old trial works without materials');

    // 只用本事务中新建的资料验证选择范围，回滚后不进入真实的试写队列。
    $tag = '试写-' . bin2hex(random_bytes(5));
    $shared = ['tenant_id'=>0,'user_id'=>0,'description'=>'苏式点心'];
    $product = Db::name('minidrama_product')->insertGetId($shared + [
        'name'=>$tag.'酥饼','brand'=>'花巷','specification'=>'三枚','selling_points'=>'层次分明','demo_action'=>'掰开',
    ]);
    $role = Db::name('minidrama_role')->insertGetId(['name'=>$tag.'阿莲','description'=>'围绿围裙'] + $shared);
    $private = Db::name('minidrama_role')->insertGetId(['tenant_id'=>1,'user_id'=>5,'name'=>$tag.'私有'] + $shared);
    $tenant = Db::name('minidrama_role')->insertGetId(['tenant_id'=>1,'name'=>$tag.'租户'] + $shared);
    $deleted = Db::name('minidrama_role')->insertGetId(['name'=>$tag.'已删除','delete_time'=>time()] + $shared);
    foreach (['product'=>$product,'role'=>$role] as $kind=>$materialId) {
        $catalog = Trials::read($admin, $get + ['library'=>$kind, 'keyword'=>$tag, 'tenant_id'=>1, 'page_size'=>1]);
        trialCheck($catalog['count']===1 && $catalog['lists'][0]['id']===(int)$materialId
            && $catalog['lists'][0]['scope']==='platform', 'only platform '.$kind.' is listed');
    }
    trialReject(fn()=>Trials::read($admin+1,$get+['library'=>'product']), 'material lists require an owned analysis');
    trialReject(fn()=>Trials::read($admin,$get+['library'=>'store']), 'no merchant store browsing');
    $with = static fn($materials)=>['request_id'=>bin2hex(random_bytes(12)), 'materials'=>$materials] + $post;
    foreach ([
        'private role'=>['roles'=>[['id'=>$private]]],
        'tenant role'=>['roles'=>[['id'=>$tenant]]],
        'removed role'=>['roles'=>[['id'=>$deleted]]],
        'duplicate role'=>['roles'=>[['id'=>$role],['id'=>$role]]],
        'four roles'=>['roles'=>array_fill(0,4,['name'=>'多余'])],
        'long note'=>['product'=>['id'=>$product,'note'=>str_repeat('长',501)]],
        'invalid store'=>['store'=>['id'=>42, 'name'=>'禁止按门店 ID 读取']],
        'blank name'=>['product'=>['name'=>'　']],
        'long description'=>['store'=>['name'=>'门店','description'=>str_repeat('长',1001)]],
        'nested data'=>['roles'=>[['name'=>['invalid']]]],
        'wrong kind'=>['products'=>[]],
    ] as $case=>$materials) {
        trialReject(fn()=>Trials::submit($admin,$with($materials)), 'reject '.$case);
    }
    $materials = [
        'product'=>['id'=>$product,'name'=>'伪造名称','selling_points'=>'伪造卖点','note'=>'开头掰开'],
        'roles'=>[['id'=>$role,'note'=>'饰演掌柜'],['name'=>'客人','description'=>'挑剔的老客']],
        'store'=>['name'=>$tag.'茶馆','description'=>'门前有红灯笼'],
    ];
    $one = $with($materials);
    $run = Trials::submit($admin, $one);
    $snapshot = $read()['materials'];
    trialCheck($snapshot['product']['name']===$tag.'酥饼' && $snapshot['product']['selling_points']==='层次分明'
        && !isset($snapshot['product']['cover_url']) && $snapshot['product']['note']==='开头掰开'
        && $snapshot['roles'][0]['description']==='围绿围裙' && $snapshot['roles'][1]['name']==='客人'
        && $snapshot['store']['description']==='门前有红灯笼','authoritative library and custom text stored together');
    $different = $materials;
    $different['roles'][0]['note'] = '饰演店员';
    $different['store']['description'] = '窗前有梅花';
    trialReject(fn()=>Trials::submit($admin, ['materials'=>$different]+$one), 'request ID bound to materials');
    $second = Trials::submit($admin,$with($different));
    trialCheck($second['id']!==$run['id'] && Trials::submit($admin,$with($materials))['id']===$run['id']
        && Trials::submit($admin,$with($different))['id']===$second['id'], 'deduplicate only identical pending selections');
    $recent = Trials::read($admin,$get)['recent_stores'];
    trialCheck($recent[0]['description']==='窗前有梅花' && count(array_keys(array_column($recent,'name'), $tag.'茶馆',true))===1,
        'most recent store description reusable once');
    Db::name('minidrama_product')->where('id',$product)->update(['name'=>'改名']);
    Db::name('minidrama_role')->where('id',$role)->update(['delete_time'=>time()]);
    $sent = [];
    $capture = static function ($skill,$brief,$seconds,$ratio,$selected) use (&$sent) {
        $sent[] = $selected;
        return ['script'=>'测试正文'];
    };
    trialCheck(Worker::work($capture) && Worker::work($capture) && $sent[0]===$snapshot
        && $sent[1]['roles'][0]['note']==='饰演店员' && $read()['status']==='ready','worker uses original snapshots after catalog changes');
    trialCheck(Trials::submit($admin,$one)['id']===$run['id'], 'replay after catalog changes preserves the paid trial');
    trialReject(fn()=>Trials::submit($admin,$with($materials)), 'new request cannot use a removed material');
    $manual = Trials::submit($admin,$with(['product'=>['name'=>'茶杯']]));
    trialCheck(Worker::work($capture) && $sent[2]['product']['name']==='茶杯' && !isset($sent[2]['store']), 'manual product alone');
    Trials::query($admin)->whereIn('id',[$manual['id'],$run['id'],$second['id']])->update(['environment'=>'production']);
    trialCheck(!in_array($tag.'茶馆',array_column(Trials::read($admin,$get)['recent_stores'],'name'),true), 'recent stores respect environment');
    $id4 = Trials::submit($admin,['request_id'=>bin2hex(random_bytes(12))]+$post)['id'];
    Db::name('admin')->where('id',$admin)->update(['disable'=>1]);
    trialCheck($tick() && $read()['status']==='failed' && $calls===1,'disabled admin cannot spend');
    Trials::query($admin)->where('id',$id4)->update(['environment'=>'production','status'=>'queued']);
    trialCheck(!$tick() && $read()['id']===$id3,'environment separation');
} finally {
    Db::rollback();
}
