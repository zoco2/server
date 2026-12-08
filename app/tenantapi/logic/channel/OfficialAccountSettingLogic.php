<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

namespace app\tenantapi\logic\channel;

use app\common\logic\BaseLogic;
use app\common\service\ConfigService;
use app\common\service\FileService;

/**
 * 公众号设置逻辑
 * Class OfficialAccountSettingLogic
 * @package app\tenantapi\logic\channel
 */
class OfficialAccountSettingLogic extends BaseLogic
{
    /**
     * @notes 获取公众号配置
     * @return array
     * @author ljj
     * @date 2022/2/16 10:08 上午
     */
    public function getConfig()
    {
        $qrCode = ConfigService::get('oa_setting', 'qr_code', '');
        $appId = (string)ConfigService::get('oa_setting', 'app_id', '');
        return [
            'name' => ConfigService::get('oa_setting', 'name', ''),
            'original_id' => ConfigService::get('oa_setting', 'original_id', ''),
            'qr_code' => $qrCode === '' ? '' : FileService::getFileUrl($qrCode),
            'app_id' => $appId,
            'configured' => $appId !== '' && (string)ConfigService::get('oa_setting', 'app_secret', '') !== '',
            'managed_by_platform' => true,
        ];
    }
}
