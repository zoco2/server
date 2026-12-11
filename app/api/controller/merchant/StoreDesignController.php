<?php

namespace app\api\controller\merchant;

use app\api\controller\BaseApiController;
use app\api\logic\merchant\StoreDesignLogic;
use app\api\validate\merchant\StoreDesignValidate;
use app\common\service\douyin\DouyinH5ShareService;
use app\common\service\kuaishou\KuaishouStorefrontPublishService;
use app\common\service\publish_task\PublishTaskShareContent;
use app\common\service\publish_task\StorefrontShareMaterials;
use app\common\service\share\ShareServiceException;
use app\common\service\xiaohongshu\XiaohongshuH5ShareService;

/**
 * 门店装修草稿。
 */
class StoreDesignController extends BaseApiController
{
    public array $notNeedLogin = ['storefront', 'videoShare', 'kuaishouPrepare', 'kuaishouAuthorize', 'kuaishouAccount', 'kuaishouPublish'];

    public function kuaishouPrepare()
    {
        return $this->kuaishouResponse([KuaishouStorefrontPublishService::class, 'prepare']);
    }

    public function kuaishouAuthorize()
    {
        return $this->kuaishouResponse([KuaishouStorefrontPublishService::class, 'authorize']);
    }

    public function kuaishouAccount()
    {
        return $this->kuaishouResponse([KuaishouStorefrontPublishService::class, 'account']);
    }

    public function kuaishouPublish()
    {
        return $this->kuaishouResponse([KuaishouStorefrontPublishService::class, 'publish']);
    }

    private function kuaishouResponse(callable $action)
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        $storeId = $this->publishStoreId();
        if ($storeId === false) {
            return $this->fail('门店不存在');
        }
        try {
            $context = StoreDesignLogic::storefrontPublishContext($storeId, 'kuaishou');
            $response = $this->data($action($context, $this->request->post(false)));
        } catch (\InvalidArgumentException | ShareServiceException $e) {
            $response = $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error(sprintf(
                '[storefront] kuaishou tenant=%d store=%d exception=%s at %s:%d',
                (int)($this->request->tenantId ?? 0), $storeId, get_class($e), basename($e->getFile()), $e->getLine()
            ));
            $response = $this->fail('暂时无法处理快手发布，请稍后检查快手作品状态');
        }
        return $response->header(['Cache-Control' => 'private, no-store']);
    }

    public function videoShare()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请使用 POST 请求');
        }
        $platform = $this->request->post('platform');
        if (!is_string($platform) || !isset(StoreDesignLogic::VIDEO_FEATURES[$platform])) {
            return $this->fail('不支持的投稿平台');
        }

        $storeId = $this->publishStoreId();
        if ($storeId === false) {
            return $this->fail('门店不存在');
        }

        try {
            $context = StoreDesignLogic::storefrontPublishContext($storeId, $platform);
            $shareSession = $this->request->post('share_session', null, null);
            $prepared = StorefrontShareMaterials::prepare(
                $context, $platform, $shareSession,
                $this->request->post('page_claim', null, null)
            );
            $materials = $prepared['materials'];
            $recoveryPage = null;
            if ($platform === 'xiaohongshu' && $shareSession !== null
                && $this->request->post('retry_signature', false, null) === true) {
                $recoveryPage = (string)($this->request->header('referer') ?: $this->request->header('origin'));
            }
            $result = match ($platform) {
                'douyin' => ['schema' => (new DouyinH5ShareService())->createShare(PublishTaskShareContent::douyin($materials))['schema']],
                'xiaohongshu' => (new XiaohongshuH5ShareService())->createShare(
                    PublishTaskShareContent::xiaohongshu($materials), $recoveryPage, (string)$this->request->header('user-agent')
                ),
                'kuaishou' => array_intersect_key($materials, ['video' => true]),
            };
            return $this->data($result + $prepared)->header(['Cache-Control' => 'private, no-store']);
        } catch (\InvalidArgumentException | ShareServiceException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('门店投稿准备失败', ['store_id' => $storeId, 'platform' => $platform, 'exception' => get_class($e)]);
            return $this->fail('暂时无法准备投稿，请重试');
        }
    }

    private function publishStoreId(): int|false
    {
        $input = $this->request->get('store_id');
        return is_int($input) || is_string($input)
            ? filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
    }

    /** @return \think\response\Json */
    public function storefront()
    {
        $params = (new StoreDesignValidate())->get()->goCheck('detail');
        $result = StoreDesignLogic::storefront((int)$params['store_id']);
        if ($result === []) {
            return $this->fail(StoreDesignLogic::getError());
        }
        return $this->data($result + ['tenant_id' => (int)$this->request->tenantId]);
    }

    /**
     * @notes 读取门店装修
     * @return \think\response\Json
     */
    public function detail()
    {
        $params = (new StoreDesignValidate())->get()->goCheck('detail');
        $result = StoreDesignLogic::detail($params);
        if ($result === [] && StoreDesignLogic::hasError()) {
            return $this->fail(StoreDesignLogic::getError());
        }
        return $this->data($result);
    }

    /**
     * @notes 保存门店装修
     * @return \think\response\Json
     */
    public function save()
    {
        // 全局 trim 会把 JSON 布尔值 false 转成空字符串。
        $params = (new StoreDesignValidate())->post()->goCheck('save', [
            'config' => $this->request->post('config', null, null),
        ]);
        $result = StoreDesignLogic::save($params);
        if ($result === [] && StoreDesignLogic::hasError()) {
            return $this->fail(StoreDesignLogic::getError());
        }
        return $this->data($result);
    }

    /**
     * @notes 品牌下门店装修摘要
     * @return \think\response\Json
     */
    public function summaries()
    {
        $params = (new StoreDesignValidate())->get()->goCheck('summaries');
        $result = StoreDesignLogic::summaries((int)($params['brand_id'] ?? 0));
        if ($result === [] && StoreDesignLogic::hasError()) {
            return $this->fail(StoreDesignLogic::getError());
        }
        return $this->data($result);
    }
}
