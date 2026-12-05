# 平台分享配置

平台管理员通过 **系统设置 → 基础配置 → 分享配置** 管理分享应用凭据。抖音和小红书的分享服务读取同一份平台配置，业务接口按当前租户校验任务和素材归属。快手配置用于保存网站应用凭据，任务发布页当前通过设备的系统分享功能交付素材。

- `GET /platformapi/setting.business_config/detail` 在 `data.share` 下返回应用标识和密钥配置状态。有基础配置保存权限的管理员可查看抖音和小红书的密钥。快手仅返回 `app_id`、`app_secret_set` 和 `configured`。
- `POST /platformapi/setting.business_config/save` 提交 `section=share`，每次保存一个平台。抖音提交 `platform=douyin`、`client_key` 和 `client_secret`。小红书提交 `platform=xiaohongshu`、`app_key` 和 `app_secret`。快手提交 `platform=kuaishou`、`app_id` 和 `app_secret`，保存响应仅返回应用标识和配置状态。

应用标识保持不变且密钥留空时，沿用平台已保存的密钥。更换应用标识时同时提交对应密钥。密钥通过现有的 `WechatCredentialService` 加密后写入平台配置。

接入权限与媒体限制见 [抖音 H5 分享服务](douyin-h5-share.md) 和 [小红书 H5 分享服务](xiaohongshu-h5-share.md)。
