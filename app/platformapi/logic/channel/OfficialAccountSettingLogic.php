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

namespace app\platformapi\logic\channel;

use app\common\logic\BaseLogic;
use app\common\service\ConfigService;
use app\common\service\FileService;
use app\common\service\wechat\WechatDomainSettings;

/**
 * 公众号设置逻辑
 * Class OfficialAccountSettingLogic
 * @package app\platformapi\logic\channel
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
        $domainName = request()->host(true);
        $qrCode = ConfigService::get('oa_setting', 'qr_code', '');
        $qrCode = empty($qrCode) ? $qrCode : FileService::getFileUrl($qrCode);
        $config = [
            'name'              => ConfigService::get('oa_setting', 'name', ''),
            'original_id'       => ConfigService::get('oa_setting', 'original_id', ''),
            'qr_code'           => $qrCode,
            'app_id'            => ConfigService::get('oa_setting', 'app_id', ''),
            'app_secret'        => '',
            'url'               => request()->domain() . '/wechat/official-account/callback',
            'token'             => ConfigService::get('oa_setting', 'token'),
            'encoding_aes_key'  => ConfigService::get('oa_setting', 'encoding_aes_key', ''),
            'encryption_type'   => ConfigService::get('oa_setting', 'encryption_type', 1),
            'business_domain'   => ConfigService::get('oa_setting','business_domain',$domainName),
            'js_secure_domain'  => ConfigService::get('oa_setting','js_secure_domain',$domainName),
            'web_auth_domain'   => ConfigService::get('oa_setting','web_auth_domain',$domainName),
        ];
        return $config;
    }

    /**
     * @notes 设置公众号配置
     * @param $params
     * @author ljj
     * @date 2022/2/16 10:08 上午
     */
    public function saveDomains(array $params): void
    {
        foreach(WechatDomainSettings::normalize($params,'official') as $name=>$value) ConfigService::set('oa_setting',$name,$value);
    }

    public function setConfig($params)
    {
        $appId = trim((string)$params['app_id']);
        $secret = trim((string)($params['app_secret'] ?? ''));
        if ($secret === '' && $appId === ConfigService::get('oa_setting', 'app_id', '')) {
            $secret = (string)ConfigService::get('oa_setting', 'app_secret', '');
        }
        if ($secret === '') {
            throw new \InvalidArgumentException('首次配置或更换 AppID 时请填写对应的 AppSecret');
        }
        if ((int)$params['encryption_type'] !== 1 && !preg_match('/^[A-Za-z0-9]{43}$/D', $params['encoding_aes_key'] ?? '')) {
            throw new \InvalidArgumentException('兼容或安全模式需要填写 43 位 EncodingAESKey');
        }
        $this->saveDomains($params);
        $qrCode = trim((string)($params['qr_code'] ?? ''));
        $qrCode = $qrCode === '' ? '' : FileService::getFileUrl($qrCode);

        ConfigService::set('oa_setting','name', $params['name'] ?? '');
        ConfigService::set('oa_setting','original_id', $params['original_id'] ?? '');
        ConfigService::set('oa_setting','qr_code', $qrCode);
        ConfigService::set('oa_setting','app_id',$appId);
        ConfigService::set('oa_setting','app_secret',$secret);
        ConfigService::set('oa_setting','token',$params['token'] ?? '');
        ConfigService::set('oa_setting','encoding_aes_key',$params['encoding_aes_key'] ?? '');
        ConfigService::set('oa_setting','encryption_type',$params['encryption_type']);
    }
}
