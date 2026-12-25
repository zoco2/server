<?php
declare(strict_types=1);

use app\common\service\minidrama\MiniDramaPlotAnalysisJobs as Jobs;
use app\common\service\minidrama\MiniDramaPlotMedia as Media;
use think\facade\Db;
use think\Response;

require dirname(__DIR__, 2) . '/runtime-loader.php';
$app = new AigcRuntimeApp(dirname(__DIR__, 2));
$app->initialize();
if (getenv('PLOT_LOCAL_TEST') !== '1' || config('mns.environment') !== 'development'
    || !in_array(config('database.connections.' . config('database.default') . '.hostname'), ['localhost','127.0.0.1'], true)) {
    throw new RuntimeException('仅允许显式启用的本机开发库');
}
function checkMedia(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAIL ' . $message);
    echo 'PASS ' . $message . "\n";
}
function bodyOf(Response $response): string
{
    ob_start();
    (new ReflectionMethod($response, 'sendData'))->invoke($response, '');
    return ob_get_clean();
}

$dir = sys_get_temp_dir() . '/plot-preview-test-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$app->env->set('minidrama.plot_media_root', $dir);
$app->env->set('model_hub.api_key', bin2hex(random_bytes(24)));
Db::startTrans();
try {
    $admin = (int)Db::name('admin')->where(['root'=>1, 'disable'=>0])->whereNull('delete_time')->value('id');
    $id = Jobs::submit($admin, ['url'=>'https://example.org/' . bin2hex(random_bytes(6)) . '.mp4'])['id'];
    $job = Jobs::detail($admin, $id);
    checkMedia(!isset($job['video_url']), 'no placeholder media for unresolved jobs');
    $ffmpeg = getenv('FFMPEG_BINARY') ?: env('ffmpeg_binary', env('ffmpeg.binary', 'ffmpeg'));
    $fixture = $dir . '/clip.mp4';
    $process = proc_open([$ffmpeg,'-loglevel','error','-f','lavfi','-i','color=blue:size=90x160:rate=2',
        '-frames:v','2','-c:v','mpeg4',$fixture], [], $pipes);
    checkMedia(is_resource($process) && proc_close($process)===0, 'created local clip');
    $bytes = file_get_contents($fixture);
    Media::store($admin, $job, static fn($path) => copy($fixture, $path));
    $item = Jobs::detail($admin, $id);
    $listed = array_column(Jobs::listing($admin, [])['items'], null, 'id')[$id];
    checkMedia(isset($listed['poster_url'], $listed['video_url']) && !isset($listed['result']), 'list offers preview without Skill');
    checkMedia(Media::links($admin+1, $job) === [] && Jobs::mediaJob($admin+1, $id)===null, 'admin scopes are isolated');
    $video = explode('ticket=', $item['video_url'])[1];
    $poster = explode('ticket=', $item['poster_url'])[1];
    $img = Media::serve($poster, '', false);
    checkMedia($img->getHeader('Content-Type')==='image/jpeg' && str_starts_with(bodyOf($img), "\xff\xd8"), 'real JPEG thumbnail');
    $response = Media::serve($video, 'bytes=5-25', false);
    checkMedia($response->getCode() === 206 && $response->getHeader('Content-Range')==='bytes 5-25/'.strlen($bytes)
        && bodyOf($response)===substr($bytes,5,21), 'exact bytes for seeking');
    checkMedia(bodyOf(Media::serve($video, 'bytes=-11', false))===substr($bytes,-11), 'suffix seek');
    checkMedia(Media::serve($video,'bytes=99999999-',false)->getCode()===416, 'unsatisfiable range');
    checkMedia(bodyOf(Media::serve($video, '', true))==='', 'HEAD returns no body');
    checkMedia(Media::serve(str_replace('.poster.', '.video.', $poster), '', false)->getCode()===404, 'poster does not authorize video');
    Db::name('admin')->where('id',$admin)->update(['disable'=>1]);
    checkMedia(Media::serve($video,'',false)->getCode()===404, 'disabled owner loses access');
} finally {
    Db::rollback();
    foreach (glob($dir . '/*/*') as $file) unlink($file);
    foreach (glob($dir . '/*') as $file) is_dir($file) ? rmdir($file) : unlink($file);
    rmdir($dir);
}
