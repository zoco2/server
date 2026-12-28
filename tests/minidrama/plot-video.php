<?php

declare(strict_types=1);

use app\common\enum\FileEnum;
use app\common\service\minidrama\MiniDramaPlotAnalysisJobs as Jobs;
use app\common\service\minidrama\MiniDramaPlotAudience as Audience;
use app\common\service\minidrama\MiniDramaPlotSkills as Skills;
use app\common\service\minidrama\MiniDramaPlotVideo as Video;
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
$app = new AigcRuntimeApp(dirname(__DIR__, 2));
$app->initialize();
$config = config('database.connections.' . config('database.default'));
if (!in_array($config['hostname'], ['127.0.0.1', 'localhost'], true) || getenv('PLOT_LOCAL_TEST') !== '1'
    || config('mns.environment') !== 'development') {
    throw new RuntimeException('仅允许显式启用的本机开发库');
}
function checkVideo(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo "PASS $label\n";
}
function rejectVideo(callable $fn, string $label): void
{
    try { $fn(); } catch (InvalidArgumentException) { checkVideo(true, $label); return; }
    throw new RuntimeException('FAIL ' . $label);
}

$uri = Video::DIRECTORY . '/test-' . bin2hex(random_bytes(10)) . '/source.webm';
$path = public_path() . $uri;
Db::startTrans();
try {
    $admin = (int)Db::name('admin')->where(['root'=>1, 'disable'=>0])->whereNull('delete_time')->value('id');
    $jobs = Db::name(Jobs::TABLE)->where('environment', 'development');
    if (!$admin || (clone $jobs)->whereIn('status', ['queued','resolving','analyzing'])->count()) {
        throw new RuntimeException('需要空闲的本地分析队列和启用的超管');
    }
    $owner = Audience::search([], $admin)['items'][0];
    $tenant = (int)$owner['tenant_id'];
    $user = (int)$owner['user_id'];
    mkdir(dirname($path), 0700, true);
    file_put_contents($path, 'invalid');
    rejectVideo(fn() => Video::validate($path, 'mp4'), 'invalid bytes');
    file_put_contents($path, "\x1a\x45\xdf\xa3" . str_repeat("\0", 32));
    Video::validate($path, 'WEBM');
    rejectVideo(fn() => Video::validate($path, 'mp4'), 'incorrect extension');
    $file = ['type' => FileEnum::VIDEO_TYPE, 'uri' => $uri, 'storage_engine' => 'local',
        'storage_scope' => 'platform', 'storage_domain' => 'https://example.org', 'name' => 'source.webm'];
    $url = 'https://example.org/' . $uri;
    $platform = (int)Db::name('file')->insertGetId($file + ['source' => FileEnum::SOURCE_ADMIN]);
    $image = (int)Db::name('file')->insertGetId(['type' => FileEnum::IMAGE_TYPE,'source' => FileEnum::SOURCE_ADMIN] + $file);
    $personal = (int)Db::name('tenant_file')->insertGetId($file + ['source' => FileEnum::SOURCE_USER,
        'source_id' => $user, 'tenant_id' => $tenant]);
    rejectVideo(fn() => Video::url($personal, $tenant, $user + 1), 'other user cannot analyze video');
    rejectVideo(fn() => Video::url($personal, $tenant + 1, $user), 'other tenant cannot analyze video');
    rejectVideo(fn() => Jobs::submit($admin,['video_file_id' => $image]), 'image rejected');
    $input = ['video_file_id' => $platform];
    rejectVideo(fn() => Jobs::submit($admin,$input + ['url' => $url]), 'ambiguous source rejected');
    $draft = ['title' => '上传剧情测试', 'category' => '电商', 'skill_prompt' => '测试内容'];
    $mine = Skills::analyzeFromUrl($tenant, $user, ['video_file_id' => $personal], null,
        static function ($source, $media) use ($url, $draft, $personal) {
            checkVideo($media['video_url'] === $url && $source === Video::PREFIX . $personal, 'uploaded video reaches extraction');
            return $draft;
        })['skill'];
    checkVideo($mine['is_mine'] && !isset($mine['source_video_url']) && !isset($mine['source_video_file_id']), 'PC hides source');
    $record = Skills::adminList(['keyword' => $draft['title']], true)['items'][0];
    checkVideo($record['user_uploaded_video'] && !$record['source_video_url'], 'listing omits private playback URL');
    $detail = Skills::recordDetail($mine['id']);
    checkVideo($detail['source_video_url'] === $url && $detail['user_uploaded_video']
        && !isset($detail['source_video_file_id']), 'review resolves owner, no transferable id');
    $id = Jobs::submit($admin,$input)['id'];
    checkVideo(Jobs::submit($admin,$input)['id'] === $id, 'duplicate job reused');
    checkVideo((clone $jobs)->where('id',$id)->value('source_url') === Video::PREFIX . $platform, 'queue stores id only');
    checkVideo(Jobs::detail($admin,$id)['video_file_id'] === $platform, 'retry uses file id');
    Jobs::work(static function ($source, $ready) use ($input, $draft, $platform) {
        checkVideo($source === $input, 'worker receives stable file reference');
        $ready();
        return $draft + ['source_video_url' => Video::PREFIX . $platform];
    });
    $result = Jobs::detail($admin, $id)['result'];
    checkVideo($result['source_video_url'] === $url && $result['source_video_file_id'] === $platform, 'analysis result resolves source');
    $saved = Skills::adminSave($result + ['audience' => 'all'], $admin);
    checkVideo($saved['source_video_file_id'] === $platform && $saved['source_video_url'] === $url, 'preset keeps platform reference');
    rejectVideo(fn() => Skills::adminSave(['source_video_url' => Video::PREFIX . $platform] + $draft, $admin), 'forged locator denied');
    Db::name('file')->where('id', $platform)->update(['delete_time' => time()]);
    rejectVideo(fn() => Jobs::submit($admin, $input), 'deleted video rejected');
    checkVideo(Skills::adminDetail($saved['id'])['source_video_url'] === '', 'deleted video has no broken link');
    $saved = Skills::adminSave(['source_video_file_id' => null, 'source_video_url' => 'https://example.org/link'] + $saved, $admin);
    checkVideo($saved['source_video_url'] === 'https://example.org/link', 'legacy link still editable');
} finally {
    Db::rollback();
    if (is_file($path)) unlink($path);
    if (is_dir(dirname($path))) rmdir(dirname($path));
}
