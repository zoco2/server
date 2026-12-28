<?php
declare(strict_types=1);

use app\common\service\minidrama\MiniDramaPlotAudience as Audience;
use app\common\service\minidrama\MiniDramaPlotBackground as Background;
use app\common\service\minidrama\MiniDramaPlotSkills as Skills;
use app\common\enum\FileEnum;
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
$app = new AigcRuntimeApp(dirname(__DIR__, 2));
$app->initialize();
$config = config('database.connections.' . config('database.default'));
if (!in_array($config['hostname'], ['127.0.0.1','localhost'], true) || getenv('PLOT_LOCAL_TEST') !== '1') {
    throw new RuntimeException('仅允许显式启用的本机测试库');
}
function expectPlot(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo "PASS $label\n";
}
function deniedPlot(callable $fn, string $label): void {
    try { $fn(); } catch (InvalidArgumentException $e) { expectPlot(true, $label); return; }
    throw new RuntimeException("FAIL $label");
}

Db::startTrans();
try {
    $admin = 2147483001;
    [$one, $two] = Audience::search([], $admin)['items'];
    $t = (int)$one['tenant_id'];
    $u = (int)$one['user_id'];
    $name = '剧情范围测试' . bin2hex(random_bytes(4));
    $data = ['title'=>$name, 'category'=>'电商', 'skill_prompt'=>'测试返回的 Skill', 'enabled'=>1, 'sort'=>1, 'audience'=>'selected'];
    deniedPlot(fn()=>Skills::adminSave($data, $admin), 'empty audience rejected');
    deniedPlot(fn()=>Skills::adminSave($data + ['recipients'=>[['tenant_id'=>$t+999,'user_id'=>$u]]], $admin), 'tenant mismatch rejected');
    $result = Skills::adminSave($data + ['recipients'=>[$one]], $admin);
    $id = $result['id'];
    expectPlot(Skills::adminList(['keyword'=>$name])['items'][0]['recipient_count']==1, 'list and audience count');
    expectPlot(count(Audience::search([], $admin)['recent'])===1 && !Audience::search([], $admin+1)['recent'], 'last selection isolated by admin');
    $filter = ['keyword'=>$name,'selected_id'=>$id];
    $visible = Skills::catalog($filter, $t, $u);
    expectPlot($visible['count']===1 && !isset($visible['selected']['skill_prompt']) && !isset($visible['items'][0]['recipients']), 'assigned account and safe projection');
    expectPlot(Skills::findEnabled($id,$t,$u)['skill_prompt']===$data['skill_prompt'], 'script generation allowed');
    foreach ([[0,0],[$t+1,$u],[(int)$two['tenant_id'],(int)$two['user_id']]] as [$tenant,$user]) {
        $invisible = Skills::catalog($filter, $tenant, $user);
        expectPlot(!$invisible['count'] && !$invisible['total_count'] && !$invisible['selected'], 'hidden in catalog, counts and selected lookup');
        deniedPlot(fn()=>Skills::findEnabled($id,$tenant,$user), 'direct generation denied');
    }
    Db::name(Skills::TABLE)->where('id',$id)->update(['use_count'=>999999]);
    expectPlot(Skills::hotList(1,$t,$u)[0]['id']===$id && Skills::hotList(1)[0]['id']!==$id, 'hot list scope');
    $file = ['type'=>FileEnum::IMAGE_TYPE, 'source'=>FileEnum::SOURCE_ADMIN, 'storage_scope'=>'platform',
        'storage_engine'=>'local', 'uri'=>'uploads/images/'.$name.'.jpg', 'name'=>'cover.jpg'];
    $coverId = (int)Db::name('file')->insertGetId($file);
    $result = Skills::adminSave(['cover_file_id'=>$coverId, 'cover_url'=>'https://example.org/temporary'] + $result, $admin);
    $url = $result['cover_url'];
    expectPlot($result['cover_file_id']===$coverId && str_contains($url, 'uploads/images/'), 'preview stored platform file');
    expectPlot(Skills::adminList(['keyword'=>$name])['items'][0]['cover_url']===$url
        && Skills::hotList(1,$t,$u)[0]['cover_url']===$url && Skills::catalog($filter,$t,$u)['items'][0]['cover_url']===$url,
        'admin, hot and catalog covers match');
    deniedPlot(fn()=>Skills::adminSave(['card_background_file_id'=>$coverId] + $result, $admin), 'ordinary cover cannot be used as a background');
    $bgId = (int)Db::name('file')->insertGetId(['uri'=>Background::DIRECTORY.'/bg-'.$name.'.jpg'] + $file);
    $result = Skills::adminSave(['card_background_file_id'=>$bgId] + $result, $admin);
    $card = Skills::catalog($filter,$t,$u)['items'][0];
    expectPlot($result['card_background_file_id']===$bgId && str_contains($card['card_background_url'], '/bg-')
        && $card['cover_url']===$url && !isset($card['card_background_file_id']), 'separate preset background, no internal id on PC');
    unset($result['card_background_file_id']);
    $result = Skills::adminSave($result,$admin);
    expectPlot($result['card_background_file_id']===$bgId, 'old editor preserves background');
    $newBgId = (int)Db::name('file')->insertGetId(['uri'=>Background::DIRECTORY.'/other-'.$name.'.jpg'] + $file);
    $result = Skills::adminSave(['card_background_file_id'=>$newBgId] + $result, $admin);
    expectPlot($result['card_background_file_id']===$newBgId && $result['cover_url']===$url, 'background replaced independently');
    Db::name('file')->where('id', $newBgId)->update(['delete_time'=>time()]);
    expectPlot(Skills::catalog($filter,$t,$u)['items'][0]['card_background_url']==='', 'deleted background has no broken link');
    deniedPlot(fn()=>Skills::adminSave($result,$admin), 'deleted background rejected');
    $result = Skills::adminSave(['card_background_file_id'=>null] + $result, $admin);
    expectPlot($result['card_background_url']==='' && $result['cover_url']===$url, 'clearing background preserves cover');
    $nextId = (int)Db::name('file')->insertGetId(['uri'=>'uploads/images/next-'.$name.'.jpg'] + $file);
    $result = Skills::adminSave(['cover_file_id'=>$nextId] + $result, $admin);
    expectPlot($result['cover_url']!==$url && Skills::hotList(1,$t,$u)[0]['id']===$id, 'replace preserves ranking');
    Db::name('file')->where('id', $coverId)->update(['delete_time'=>time()]);
    deniedPlot(fn()=>Skills::adminSave(['cover_file_id'=>$coverId] + $result, $admin), 'deleted image rejected');
    $result = Skills::adminSave(['cover_url'=>'', 'cover_file_id'=>null] + $result, $admin);
    expectPlot(Skills::hotList(1,$t,$u)[0]['cover_url']==='', 'cover cleared');
    $result['recipients'] = [$two];
    $edited = Skills::adminSave($result,$admin);
    deniedPlot(fn()=>Skills::findEnabled($id,$t,$u), 'recipient removed');
    deniedPlot(fn()=>Skills::adminSave($result,$admin), 'stale edit denied');
    $edited['audience']='all';
    Skills::adminSave($edited,$admin);
    expectPlot(Skills::findEnabled($id,$t,$u)['id']===$id && Audience::search([], $admin)['recent'][0]['user_id']==$two['user_id'], 'all users and retain last selection');
    Skills::adminStatus($id,false);
    deniedPlot(fn()=>Skills::findEnabled($id,$t,$u), 'disabled unavailable');
    $mine = Skills::createMine($t,$u, $data + ['source_video_url'=>'https://example.org/video.mp4', 'card_background_file_id'=>$bgId]);
    expectPlot($mine['is_mine'] && $mine['card_background_url']==='', 'personal plots always use the built-in artwork');
    $private = $mine['id'];
    expectPlot(Skills::recordDetail($private)['skill_prompt']===$data['skill_prompt'] && Skills::adminList(['keyword'=>$name], true)['count']===1, 'private record and skill read');
    deniedPlot(fn()=>Skills::adminStatus($private,false), 'private status protected');
    deniedPlot(fn()=>Skills::adminDelete($private), 'private delete protected');
    deniedPlot(fn()=>Skills::adminSave(['id'=>$private]+$edited,$admin), 'private overwrite protected');
    Skills::adminDelete($id);
    expectPlot(Skills::catalog($filter,$t,$u)['mine_count']===1, 'original private record survives');
} finally {
    Db::rollback();
}
