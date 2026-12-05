<?php

namespace app\api\controller\merchant;

use app\api\controller\BaseApiController;
use app\api\logic\merchant\StoreDesignLogic;
use app\api\validate\merchant\StoreDesignValidate;
use app\common\model\merchant\MerchantStore;
use app\common\service\douyin\DouyinH5ShareService;
use app\common\service\kuaishou\KuaishouStorefrontPublishService;
use app\common\service\publish_task\PublishTaskMaterialService;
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
        $input = $this->request->get('store_id');
        $storeId = is_int($input) || is_string($input)
            ? filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($storeId === false) {
            return $this->fail('门店不存在');
        }
        try {
            $context = StoreDesignLogic::storefrontVideoContext($storeId, 'kuaishou');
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
        $features = StoreDesignLogic::VIDEO_FEATURES;
        if (!is_string($platform) || !isset($features[$platform])) {
            return $this->fail('不支持的投稿平台');
        }

        $storeId = (int)$this->request->get('store_id', 0);
        $tenantId = (int)$this->request->tenantId;
        $storefront = StoreDesignLogic::storefront($storeId);
        if (!in_array($features[$platform], array_column($storefront['visible_features'] ?? [], 'code'), true)) {
            return $this->fail('门店暂未开放此投稿入口');
        }
        $ownerId = (int)MerchantStore::where('tenant_id', $tenantId)->where('id', $storeId)
            ->where('status', 1)->value('user_id');
        if ($ownerId <= 0) {
            return $this->fail('门店页面暂不可用');
        }

        try {
            $groupId = (int)($storefront['storefront']['video_group_ids'][$features[$platform]] ?? 0);
            $video = PublishTaskMaterialService::pickStorefrontVideo($tenantId, $ownerId, $groupId);
            if (empty($video['url'])) {
                return $this->fail('该入口的成片组暂无可投稿的视频');
            }
            if ($platform === 'kuaishou') {
                $result = ['video' => $video];
            } elseif ($platform === 'douyin') {
                $result = (new DouyinH5ShareService())->createShare(['video_path' => $video['url']]);
                $result = ['schema' => $result['schema']];
            } else {
                $result = (new XiaohongshuH5ShareService())->createShare(['type' => 'video', 'video' => $video['url']]);
            }
            return $this->data($result)->header(['Cache-Control' => 'private, no-store']);
        } catch (ShareServiceException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('门店视频投稿准备失败', ['store_id' => $storeId, 'platform' => $platform, 'exception' => get_class($e)]);
            return $this->fail('暂时无法准备投稿，请重试');
        }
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
