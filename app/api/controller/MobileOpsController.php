<?php
declare(strict_types=1);

namespace app\api\controller;

use app\api\logic\mobile_ops\{
    Identity,
    Directory,
    Tasks,
    Library,
    Creation,
    Problem,
    Scope,
    Tools,
    MovieProjects,
    StudioCatalog,
    MovieHub,
    PcLibrary,
    MaterialFeed,
    Promotion,
};
use think\facade\Log;

/**
 * 移动端使用独立的 Access-Token。默认登录中间件的商家 token 不能代表员工，
 * 也不向员工签发可访问 PC 业务接口的 token。所有业务操作统一经过 resolve。
 */
final class MobileOpsController extends BaseApiController
{
    public array $notNeedLogin = ['run', 'reference'];

    /** 网关只能获取当前已确认生成单的一张图片或一段声音，URL 不包含用户会话。 */
    public function reference()
    {
        try {
            Problem::allow($this->request->isGet() || $this->request->method() === 'HEAD');
            [$path, $type] = MovieHub::reference(
                (int) ($this->request->tenantId ?? 0),
                (string) $this->request->get('ticket', ''),
            );
            return response($this->request->isGet() ? file_get_contents($path) : '', 200, [
                'Content-Type' => $type,
                'Content-Length' => (string) filesize($path),
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable) {
            return response('', 404, ['Cache-Control' => 'no-store']);
        }
    }

    public function run()
    {
        header('Cache-Control: no-store');
        $op = '';
        try {
            Problem::need($this->request->isPost(), '请使用 POST 请求', '', 405);
            $tenant = (int) ($this->request->tenantId ?? 0);
            Problem::allow($tenant > 0);
            $json = str_starts_with(strtolower((string) $this->request->header('content-type')), 'application/json');
            $v = $json ? json_decode($this->request->getInput(), true, 32) : $this->request->post();
            Problem::need(is_array($v) && ($json || ($v['op'] ?? null) === 'upload'), '请使用 JSON 请求');
            $op = Problem::text($v, 'op', 32, '操作');
            $token = (string) $this->request->header('Access-Token', '');
            $auth = new Identity($tenant);
            if (in_array($op, ['ownerLogin', 'memberLogin', 'verifyInvite', 'wechat', 'activate', 'pick'], true)) {
                $auth->throttle('auth', 90);
                $r = match ($op) {
                    'ownerLogin' => $auth->ownerLogin($v),
                    'memberLogin' => $auth->memberLogin($v, 'password'),
                    'verifyInvite' => $auth->memberLogin($v, 'invite'),
                    'wechat' => $auth->memberLogin($v, 'wechat'),
                    'activate', 'pick' => $auth->confirm($token, $v, $op === 'pick'),
                };
                return $this->data($r);
            }
            if ($op === 'logout') {
                $auth->end($token);
                return $this->data(['ok' => true]);
            }
            $s = $auth->resolve($token);
            // 供既有模型的商家作用域调用，角色权限在每个移动操作中再次校验。
            $this->request->userId = $s->user;
            $dir = new Directory($s);
            return $this->data(
                match ($op) {
                    'storeMenu' => (new \app\api\logic\StoreMenu($tenant, $s->user, $s))->run($v),
                    'assistant' => (new \app\api\logic\assistant\Conversation(
                        new \app\api\logic\assistant\Actor($tenant, $s->user, $s),
                    ))->run($v),
                    'profile' => ['me' => $auth->profile($s), 'stores' => $dir->stores()],
                    'metrics' => (new Tasks($s))->metrics(),
                    'brands' => $auth->brands($s),
                    'switchBrand' => $auth->switchBrand($s, $token, $v),
                    'changePassword' => $auth->changePassword($s, $v),
                    'endAll' => $auth->endAll($s),
                    'brandProfile' => $dir->brandProfile(),
                    'saveSection' => $dir->brandProfile($v),
                    'stores' => ['list' => $dir->stores()],
                    'saveStore' => $dir->saveStore($v),
                    'members' => $dir->members($v),
                    'saveMember' => $dir->saveMember($v),
                    'bind' => $dir->bind($v),
                    'tasks',
                    'createTask',
                    'task',
                    'finish',
                    'cancelTask',
                    'delegate',
                    'review',
                    'plans',
                    'plan',
                    'planState',
                    'planGroups',
                    'createPlan'
                        => (new Tasks($s))->run($op, $v),
                    'assets',
                    'asset',
                    'saveAsset',
                    'removeAsset',
                    'upload',
                    'image',
                    'clipPart',
                    'knowledge',
                    'saveKnowledge',
                    'importCopy'
                        => (new Library($s))->run($op, $v),
                    'contentFeed' => (new MaterialFeed($s))->read($v),
                    'promotion' => (new Promotion($s))->read($v),
                    'pcSpeechList', 'pcSpeechPreview', 'pcIndex', 'pcBrowse', 'pcRead', 'pcCopy', 'useMedia' => (new PcLibrary(
                        $s,
                    ))->run($op, $v),
                    'clipTemplates',
                    'dramaGallery',
                    'dramaTemplate',
                    'dramaStores',
                    'dramaPlots',
                    'dramaProject'
                        => (new StudioCatalog($s))->run($op, $v),
                    'movieModels',
                    'movieVoicePreview',
                    'movieVoice',
                    'movieSound',
                    'movieList',
                    'movieSave',
                    'movieDetail',
                    'movieQuote',
                    'movieLaunch',
                    'movieCancel',
                    'movieRestore'
                        => (new MovieProjects($s))->run($op, $v),
                    'quote', 'write' => (new Creation($s))->run($op, $v),
                    'lottery',
                    'saveLottery',
                    'nfc',
                    'nfcBind',
                    'nfcPrepare',
                    'nfcVerified',
                    'storefront',
                    'storeCampaign',
                    'saveFront',
                    'storeCode'
                        => (new Tools($s))->run($op, $v),
                    default => throw new Problem('操作不存在', '', 404),
                },
            );
        } catch (Problem $e) {
            $errors = $e->field ? [$e->field => $e->getMessage()] : [];
            return $this->fail($e->getMessage(), ['fieldErrors' => $errors], $e->getCode(), 0)->code($e->getCode());
        } catch (\Throwable $e) {
            $safe = preg_match('/^[a-zA-Z]+$/D', $op) ? $op : 'invalid';
            Log::error(
                'mobile_ops ' . $safe . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine(),
            );
            return $this->fail('服务暂不可用，请稍后重试', [], 500, 0)->code(500);
        }
    }
}
