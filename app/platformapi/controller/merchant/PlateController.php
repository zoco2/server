<?php

namespace app\platformapi\controller\merchant;

use app\common\service\merchant\NfcCodeService;
use app\api\logic\merchant\StoreDesignLogic;
use app\common\model\tenant\Tenant;
use app\common\service\tenant\TenantContractService;
use app\common\service\tenant\TenantUrlService;
use app\platformapi\controller\BaseAdminController;

class PlateController extends BaseAdminController
{
    public array $notNeedLogin = ['page', 'storefront'];

    public function page()
    {
        if (!$this->request->isGet()) {
            return response('', 405)->header(['Allow' => 'GET']);
        }
        // 快手回传的 code 是授权码。回调地址用 plate_code 保留码牌身份。
        $callbackPlateCode = $this->request->get('plate_code');
        $code = $callbackPlateCode ?? $this->request->get('code');
        $code = is_string($code) ? $code : '';
        $binding = NfcCodeService::publicBinding($code);
        $bound = $binding === null ? null : (int)$binding['store_id'] > 0;
        $headers = ['Cache-Control' => 'no-store'];
        if ($callbackPlateCode !== null) {
            $headers['Referrer-Policy'] = 'no-referrer';
        }
        if ($bound && is_file($entry = app()->getRootPath() . 'public/platform/plate.html')) {
            return response(file_get_contents($entry))->header($headers);
        }
        $message = match ($bound) {
            null => '码牌不存在',
            false => '没有绑定商家',
            true => '码牌已绑定商家',
        };
        $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>码牌</title><style>body{margin:0;min-height:100dvh;display:grid;place-items:center;'
            . 'font-family:system-ui,sans-serif;color:#171717;background:#f5f7fa}h1{font-size:1.25rem}</style>'
            . '</head><body><main><h1>' . $message . '</h1></main></body></html>';

        return response($html, $bound === null ? 404 : 200)->header($headers);
    }

    public function storefront()
    {
        if (!$this->request->isGet()) {
            return response('', 405)->header(['Allow' => 'GET']);
        }
        $code = $this->request->get('code');
        $code = is_string($code) ? $code : '';
        $binding = NfcCodeService::publicBinding($code);
        $tenantId = (int)($binding['tenant_id'] ?? 0);
        $storeId = (int)($binding['store_id'] ?? 0);
        $tenant = ($tenantId > 0 && $storeId > 0) ? Tenant::find($tenantId) : null;
        $page = ($tenant && TenantContractService::enforceTenantActive($tenant))
            ? StoreDesignLogic::storefront($storeId, $tenantId)
            : [];
        $links = $page ? TenantUrlService::links($tenant->toArray()) : [];
        $tenantHost = TenantUrlService::normalizeHost($links['subdomain']['pc'] ?? '');
        return json([
            'tenant_api_origin' => $tenantHost !== '' ? 'https://' . $tenantHost : null,
            'storefront' => $page ?: null,
            'store_url' => $page ? '/pc/storefront/' . $storeId . '?tenant_id=' . $tenantId : null,
        ], $page ? 200 : 404)->header(['Cache-Control' => 'no-store']);
    }
}
